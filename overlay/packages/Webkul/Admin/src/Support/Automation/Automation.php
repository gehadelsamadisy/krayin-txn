<?php

namespace Webkul\Admin\Support\Automation;

/**
 * The automation engines' switches (config/automation.php, changed in
 * Settings > TXN Settings > Automation). Everything ships OFF.
 *
 *   Email engine     booking link after the lead check, follow-up emails (EmailEngine)
 *   SMS engine       texts next to those emails (used by EmailEngine and the follow-ups)
 *   Staff notifier   an email to staff when something needs a person (StaffNotifier)
 *   Cal.com webhook  bookings arrive at once (CalcomWebhookController); own switch
 *   AI reply booking customer replies to the offered times (Support\Ai\ReplyBookingEngine)
 *
 * An engine runs only when the master switch AND its own switch are on.
 * The Safety guards still decide who may receive anything.
 */
final class Automation
{
    public const ENGINES = [
        'email' => ['Email engine', 'Sends the booking link when a new lead passes the check, then the reminder and final emails, and moves leads that still have not booked to Monthly emails.'],
        'sms' => ['SMS engine', 'Texts the customer next to those emails (Twilio). Wording on Settings > TXN Settings > Emails.'],
        'staff' => ['Staff notifications', 'Emails staff when something needs a person.'],
        'bulk' => ['Monthly email (automatic)', 'Sends the monthly bulk email to every lead in Monthly Emails by itself, once a month on the set day. Off: staff send it from Leads > Bulk emails. Wording, day and time on Bulk emails.'],
        'ai' => ['AI reply booking', 'Reads customer replies (Yelp, email, text). It sends first times to a customer who writes before getting any, fresh times with a new link to anyone asking for times, and books the time a customer picks (asking for missing details first, then for the customer to say yes). Everything else goes to Human Review Needed. Every message to the customer is one of the templates below.'],
    ];

    public const STAFF_EVENTS = [
        'needs_review' => 'A new lead needs review',
        'out_of_area' => 'A lead is outside the service area',
        'no_times' => 'No times could be found for a lead',
        'send_failed' => 'An automatic send failed or was blocked',
        'booking_cancelled' => 'A customer cancelled a booking',
        'marked_lost' => 'A lead was marked Lost',
        'ai_review_needed' => 'A customer reply needs a human (Human Review Needed)',
        'booking_conflict' => 'A booking came in on an old link or for a busy worker',
    ];

    public static function masterOn(): bool
    {
        return (bool) config('automation.enabled', false);
    }

    /** Engine on: master switch and its own switch. */
    public static function on(string $engine): bool
    {
        return self::masterOn() && (bool) config("automation.{$engine}.enabled", false);
    }

    /** A rule of an engine ("email.reminder"), only true while that engine is on. */
    public static function rule(string $key): bool
    {
        return self::on(strtok($key, '.')) && (bool) config("automation.{$key}", false);
    }

    /**
     * The customer's Yelp chat id when this lead's automatic messages go in
     * the Yelp chat INSTEAD of email: "Send automatic replies in the Yelp
     * chat" is on and the lead came from Yelp. Null = email, as for Angi
     * leads. (Texts are separate: the SMS engine, for every lead.)
     */
    public static function yelpChatFor($lead): ?string
    {
        return $lead && self::rule('yelp.auto_replies') ? \Webkul\Admin\Support\Contact\YelpMessageStore::sourceLeadId($lead) : null;
    }

    /** The Cal.com webhook has its own switch (bookings in are not a message out). */
    public static function webhookOn(): bool
    {
        return (bool) config('automation.webhook.enabled', false);
    }

    /** What the clock may do with the follow-ups (FollowUpService::run). */
    public static function followUpGates(): array
    {
        return [
            'reminder' => self::rule('email.reminder'),
            'final' => self::rule('email.final'),
            'monthly' => self::rule('email.monthly'),
            'sms_reminder' => self::rule('email.reminder') && self::rule('sms.reminder'),
        ];
    }

    public static function anyFollowUps(): bool
    {
        $gates = self::followUpGates();

        return $gates['reminder'] || $gates['final'] || $gates['monthly'];
    }
}
