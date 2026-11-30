<?php

namespace Webkul\Admin\Support\Contact;

use Carbon\CarbonImmutable;
use Throwable;
use Webkul\Contact\Models\Person;

/**
 * Tells the customer that staff moved or cancelled their visit
 * (AppointmentService). Always sent, on every channel the customer has; the
 * safety guards (Settings > TXN Settings > Safety) still apply to each:
 *
 *   Email  Only for Krayin-only bookings: for a Cal.com booking, Cal.com
 *          emails the customer itself, so a second email is not sent.
 *   SMS    When the contact has a usable phone number.
 *   Yelp   When the lead came from Yelp (reply Zap).
 *
 * Wording: email kinds "rescheduled" / "cancelled" and SMS templates of the
 * same names (Settings > TXN Settings > Emails, per service when set).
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
        $when = CarbonImmutable::parse($activity->schedule_from)->format('l, M j \a\t g:i A');
        $name = PipelineEvents::name($person);
        $text = $this->text($kind, $person, $lead, $when, (string) ($activity->location ?? ''));
        $channels = [];

        // Email
        if ($calcomEmailed) {
            $channels[] = 'Cal.com emailed the customer';
        } else {
            $to = BookingLinkGuard::personEmails($person)[0] ?? null;

            if (! $to) {
                $channels[] = 'no email address';
            } elseif (config('txn.guard_email', true) && ! in_array(strtolower($to), array_map('strtolower', (array) config('mail_guard.allowed_recipients', [])), true)) {
                $channels[] = 'email blocked by the guard';
            } else {
                try {
                    $data = $this->mail->data($person, $lead, config('slot_finder.timezone'), [], null, $kind);
                    $data['appointment'] = $when;
                    $data = array_merge($data, $this->mail->texts($kind, $data), ['parts' => $this->mail->sharedParts($data)]);
                    $this->mail->send($kind, $to, $data, $person, $lead);
                    $channels[] = "by email ({$to})";
                } catch (Throwable $exception) {
                    $channels[] = 'email failed: '.$exception->getMessage();
                }
            }
        }

        // SMS
        try {
            $sms = $this->sms->send($person, $text, $lead);
            $channels[] = match ($sms['status'] ?? 'failed') {
                'sent' => 'by SMS ('.($sms['to'] ?? '').')',
                'blocked' => 'SMS blocked by the guard',
                'skipped' => 'no SMS (no usable phone number)',
                'off' => 'SMS is not set up',
                default => 'SMS failed',
            };
        } catch (Throwable $exception) {
            $channels[] = 'SMS failed: '.$exception->getMessage();
        }

        // Yelp chat
        $yelpId = $lead ? YelpMessageStore::sourceLeadId($lead) : null;

        if ($yelpId) {
            try {
                $result = $this->yelp->send($yelpId, $text, auth()->guard('user')->user());
                $channels[] = ($result['status'] ?? '') === 'sent' ? 'in the Yelp chat' : 'Yelp: '.($result['message'] ?? 'not sent');
            } catch (Throwable $exception) {
                $channels[] = 'Yelp failed: '.$exception->getMessage();
            }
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

    /** The SMS / Yelp wording, from the SMS template of the same kind. */
    private function text(string $kind, Person $person, $lead, string $when, string $address): string
    {
        $template = config("sms.templates.{$kind}");

        if (filled($template)) {
            $text = $this->mail->smsText($person, $lead, '', $kind, $when);

            if ($text !== '') {
                return $text;
            }
        }

        // No template saved for this kind yet: a plain sentence.
        $first = strtok(trim((string) $person->name), ' ') ?: 'there';
        $company = (string) config('lead_messages.company', '');
        $signature = trim((string) config('sms.signature', ''));

        $body = $kind === 'cancelled'
            ? "Hi {$first}, your appointment on {$when} has been canceled. If you'd like to reschedule your free, no-obligation estimate, just reply here."
            : "Hi {$first}, your appointment".($company ? " with {$company}" : '')." has been moved to {$when}".($address ? " at {$address}" : '').'. If anything changes, just reply here.';

        return trim($body.($signature ? "\n{$signature}" : ''));
    }
}
