<?php

namespace Webkul\Admin\Support\Contact;

use Carbon\CarbonImmutable;
use Throwable;
use Webkul\Admin\Support\Automation\Automation;
use Webkul\Contact\Models\Person;

/**
 * Tells the customer that staff moved or cancelled their visit
 * (AppointmentService). Always sent, on every channel the customer has; the
 * safety guards (Settings > TXN Settings > Safety) still apply to each:
 *
 *   Yelp   Yelp leads while "Send automatic replies in the Yelp chat" is
 *          on (reply Zap): instead of the email.
 *   Email  Only for Krayin-only bookings: for a Cal.com booking, Cal.com
 *          emails the customer itself, so a second email is not sent. Not
 *          when it went in the Yelp chat; yes when the chat message failed.
 *   SMS    When the contact has a usable phone number.
 *
 * Wording: the "rescheduled" / "cancelled" templates for the lead's service
 * (Settings > TXN Settings > Emails), through BookingEmail::appointmentChange.
 * Records one "customer_notified" event saying what went out where.
 */
final class AppointmentNotifier
{
    public function __construct(
        private BookingEmail $mail,
        private SmsSender $sms,
        private YelpReplySender $yelp
    ) {}

    /** @return array<int, string> one line per channel, e.g. "by SMS (+1…)" */
    public function notify(string $kind, $activity, Person $person, $lead, bool $calcomEmailed): array
    {
        $start = CarbonImmutable::parse($activity->schedule_from);
        $when = $start->format('l, M j \a\t g:i A');
        $name = PipelineEvents::name($person);
        $message = $this->mail->appointmentChange($kind, $person, $lead, [
            'starts_at' => $start,
            'property_address' => (string) ($activity->location ?? ''),
        ]);
        $channels = [];

        // Yelp chat (Yelp lead, "Send automatic replies in the Yelp chat" on):
        // instead of the email; the email goes only if this didn't.
        $inChat = false;
        $yelpId = Automation::yelpChatFor($lead);

        if ($yelpId) {
            try {
                $result = $this->yelp->send($yelpId, $message['sms'], auth()->guard('user')->user());
                $inChat = ($result['status'] ?? '') === 'sent';
                $channels[] = $inChat ? 'in the Yelp chat' : 'Yelp: '.($result['message'] ?? 'not sent');
            } catch (Throwable $exception) {
                $channels[] = 'Yelp failed: '.$exception->getMessage();
            }
        }

        // Email
        if ($inChat) {
            // Sent in the Yelp chat instead.
        } elseif ($calcomEmailed) {
            $channels[] = 'Cal.com emailed the customer';
        } else {
            $to = BookingLinkGuard::personEmails($person)[0] ?? null;

            if (! $to) {
                $channels[] = 'no email address';
            } elseif (config('txn.guard_email', true) && ! in_array(strtolower($to), array_map('strtolower', (array) config('mail_guard.allowed_recipients', [])), true)) {
                $channels[] = 'email blocked by the guard';
            } else {
                try {
                    $this->mail->send($kind, $to, $message['data'], $person, $lead);
                    $channels[] = "by email ({$to})";
                } catch (Throwable $exception) {
                    $channels[] = 'email failed: '.$exception->getMessage();
                }
            }
        }

        // SMS
        try {
            $sms = $this->sms->send($person, $message['sms'], $lead);
            $channels[] = match ($sms['status'] ?? 'failed') {
                'sent' => 'by SMS ('.($sms['to'] ?? '').')',
                'blocked' => 'SMS blocked by the guard',
                'skipped' => 'no SMS (no usable phone number)',
                default => 'SMS failed',
            };
        } catch (Throwable $exception) {
            $channels[] = 'SMS failed: '.$exception->getMessage();
        }

        $verb = $kind === 'cancelled' ? 'cancelled' : 'moved to '.$when;

        PipelineEvents::record(
            'customer_notified',
            "Told {$name} the visit was {$verb}: ".implode(', ', $channels),
            ['kind' => $kind, 'appointment' => $when, 'channels' => $channels],
            $lead,
            $person
        );

        return $channels;
    }
}
