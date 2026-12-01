<?php

namespace Webkul\Admin\Support\Automation;

use Webkul\Admin\Support\Contact\BookingLinkSender;
use Webkul\Admin\Support\Contact\LeadStageService;
use Webkul\Admin\Support\Contact\PipelineEvents;

/**
 * Reacts to the lead check (txn.lead.checked) and to booking changes
 * (txn.booking.changed):
 *   - Email engine: a NEW lead that passed the check (or, if allowed, a
 *     Needs Review lead that was fixed) is sent its booking link
 *     (BookingLinkSender::sendAutomatic), with the text if the SMS engine allows.
 *   - Staff notifications: needs review, out of area, no times, a failed or
 *     blocked send, a cancelled booking.
 * Staff edits never send a link by themselves: only a new lead, or a fix
 * when "Also when a Needs Review lead is fixed" is on.
 */
final class EmailEngine
{
    public function __construct(
        private BookingLinkSender $sender,
        private StaffNotifier $staff
    ) {}

    public function leadChecked($lead, array $result): void
    {
        $person = $lead->person;
        $name = PipelineEvents::name($person);
        $title = $lead->title ?: "lead {$lead->id}";
        $isNew = (bool) ($result['is_new'] ?? false);
        $becameReview = $result['review'] && ($isNew || ($result['role_before'] ?? null) !== LeadStageService::NEEDS_REVIEW);

        // Staff: a lead that needs a person (only when it first lands there).
        if ($becameReview) {
            ($result['location_status'] ?? null) === 'out'
                ? $this->staff->notify('out_of_area', "Out of area: {$title}", "{$name}'s lead is outside the service area: {$result['location']}.\n\n{$result['next_action']}", $lead, $person)
                : $this->staff->notify('needs_review', "Needs review: {$title}", "{$name}'s lead needs a person:\n\n{$result['next_action']}", $lead, $person);
        }

        $ready = ! $result['review'] && ($result['role_after'] ?? null) === LeadStageService::RAW_LEAD;
        $fixed = ! $isNew && ($result['role_before'] ?? null) === LeadStageService::NEEDS_REVIEW;

        if (! $ready || (! $isNew && ! $fixed)) {
            return;
        }

        if (! Automation::on('email')) {
            if ($isNew) {
                PipelineEvents::record('automation_skipped', "Booking link not sent automatically to {$name}: the Email engine is off", ['reason' => 'engine off'], $lead, $person);
            }

            return;
        }

        if ($fixed && ! Automation::rule('email.when_fixed')) {
            return;
        }

        if (! Automation::rule('email.send_link')) {
            PipelineEvents::record('automation_skipped', "Booking link not sent automatically to {$name}: \"Send the booking link\" is off", ['reason' => 'rule off'], $lead, $person);

            return;
        }

        $flow = (string) ($result['flow'] ?? '');

        if (! in_array($flow, (array) config('automation.email.flows', []), true)) {
            PipelineEvents::record('automation_skipped', "Booking link not sent automatically to {$name}: the {$flow} flow isn't sent automatically", ['reason' => 'flow', 'flow' => $flow], $lead, $person);

            return;
        }

        $outcome = PipelineEvents::as('Automation', 'automation', fn () => $this->sender->sendAutomatic($lead, Automation::rule('sms.booking_link'), Automation::rule('yelp.auto_replies')));

        PipelineEvents::as('Automation', 'automation', fn () => match ($outcome['status']) {
            'out_of_area' => $this->staff->notify('out_of_area', "Out of area: {$title}", "No booking link was sent to {$name}: {$outcome['reason']}.", $lead, $person),
            'no_times' => $this->staff->notify('no_times', "No times for {$title}", "No booking link was sent to {$name}: {$outcome['reason']}. Send times by hand.", $lead, $person),
            'failed', 'blocked' => $this->staff->notify('send_failed', "Booking link not sent: {$title}", "The automatic booking link for {$name} was not sent: {$outcome['reason']}.", $lead, $person),
            default => null,
        });
    }

    /**
     * txn.booking.changed: a cancelled visit tells staff and (Email / SMS
     * engine, "Cancellation email / text") the customer, once, with no
     * follow-ups after it. Not for a booking first seen already cancelled.
     */
    public function bookingChanged(string $event, $activity, $person, $lead, string $summary, bool $isNew = false): void
    {
        if ($event === 'booked') {
            PipelineEvents::as('Automation', 'automation', fn () => $this->confirmation($activity, $person, $lead));

            return;
        }

        if ($event !== 'cancelled') {
            return;
        }

        $this->staff->notify('booking_cancelled', 'Booking cancelled: '.PipelineEvents::name($person), $summary.'.', $lead, $person);

        // Cancelled by staff in Krayin: AppointmentNotifier tells the customer instead.
        if (! $isNew && ! app()->bound('txn.customer_notified_by_staff')) {
            PipelineEvents::as('Automation', 'automation', fn () => $this->cancelNotice($activity, $person, $lead));
        }
    }

    /**
     * Email engine, "Booking confirmation email": the booked date, time and
     * address written out (template "confirmed", by service). Cal.com's own
     * confirmation shows the time in a table that Yelp's relay inbox drops.
     */
    private function confirmation($activity, $person, $lead): void
    {
        if (! $person || ! Automation::rule('email.confirmation')) {
            return;
        }

        $mail = app(\Webkul\Admin\Support\Contact\BookingEmail::class);
        $start = \Carbon\CarbonImmutable::parse($activity->schedule_from);
        $when = $start->format('l, M j \a\t g:i A');
        $name = PipelineEvents::name($person);
        $to = \Webkul\Admin\Support\Contact\BookingLinkGuard::personEmails($person)[0] ?? null;
        $visit = ['starts_at' => $start, 'property_address' => (string) ($activity->location ?? '')];

        // Yelp lead ("Send automatic replies in the Yelp chat" on): in the
        // Yelp chat instead of email (text "Booking confirmed"); by email if
        // the chat message didn't go out.
        $chat = Automation::yelpChatFor($lead);
        $chatStatus = null;

        if ($chat) {
            try {
                $text = $mail->appointmentChange('confirmed', $person, $lead, $visit)['sms'];
                $chatStatus = (string) (app(\Webkul\Admin\Support\Contact\YelpReplySender::class)->sendAutomatic($chat, $text)['status'] ?? 'failed');
            } catch (\Throwable $exception) {
                $chatStatus = 'failed';
            }
        }

        $prefix = $chatStatus && $chatStatus !== 'sent' ? "Yelp chat: {$chatStatus}, so " : '';

        if ($chatStatus === 'sent') {
            $result = 'in the Yelp chat';
        } elseif (! $to) {
            $result = 'no email address';
        } elseif (config('txn.guard_email', true) && ! in_array(strtolower($to), array_map('strtolower', (array) config('mail_guard.allowed_recipients', [])), true)) {
            $result = 'email blocked by the guard';
        } else {
            try {
                $message = $mail->appointmentChange('confirmed', $person, $lead, $visit);
                $mail->send('confirmed', $to, $message['data'], $person, $lead);
                $result = "by email ({$to})";
            } catch (\Throwable $exception) {
                $result = 'email failed: '.$exception->getMessage();
            }
        }

        $result = $prefix.$result;

        PipelineEvents::record('confirmation_sent', "Booking confirmation for {$name} ({$when}): {$result}", ['appointment' => $when, 'result' => $result, 'activity_id' => $activity->id], $lead, $person);
    }

    /** "Your appointment on … has been canceled. To reschedule, call or text us." */
    private function cancelNotice($activity, $person, $lead): void
    {
        $email = Automation::rule('email.cancel_notice');
        $text = Automation::rule('sms.cancel_notice');

        if (! $email && ! $text) {
            return;
        }

        $mail = app(\Webkul\Admin\Support\Contact\BookingEmail::class);
        $when = \Carbon\CarbonImmutable::parse($activity->schedule_from)->format('l, M j \a\t g:i A');
        $name = PipelineEvents::name($person);
        $channels = [];

        if ($email) {
            $to = \Webkul\Admin\Support\Contact\BookingLinkGuard::personEmails($person)[0] ?? null;

            if (! $to) {
                $channels[] = 'no email address';
            } elseif (config('txn.guard_email', true) && ! in_array(strtolower($to), array_map('strtolower', (array) config('mail_guard.allowed_recipients', [])), true)) {
                $channels[] = 'email blocked by the guard';
            } else {
                try {
                    $data = $mail->data($person, $lead, config('slot_finder.timezone'), [], null, 'cancelled');
                    $data['appointment'] = $when;
                    $data = array_merge($data, $mail->texts('cancelled', $data), ['parts' => $mail->sharedParts($data)]);
                    $mail->send('cancelled', $to, $data, $person, $lead);
                    $channels[] = "by email ({$to})";
                } catch (\Throwable $exception) {
                    $channels[] = 'email failed: '.$exception->getMessage();
                }
            }
        }

        if ($text) {
            $sms = app(\Webkul\Admin\Support\Contact\SmsSender::class)->send($person, $mail->smsText($person, $lead, '', 'cancelled', $when), $lead);
            $channels[] = match ($sms['status']) {
                'sent' => "by SMS ({$sms['to']})",
                'blocked' => 'SMS blocked by the guard',
                'skipped' => 'no SMS (no usable phone number)',
                default => 'SMS failed',
            };
        }

        PipelineEvents::record('cancel_notice_sent', "Told {$name} the visit on {$when} was canceled: ".implode(', ', $channels), ['appointment' => $when, 'channels' => $channels], $lead, $person);
    }
}
