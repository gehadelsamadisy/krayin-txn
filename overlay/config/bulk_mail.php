<?php

/*
 * Bulk emails (Leads > Bulk emails, Support\BulkEmail). DEFAULTS ONLY: staff
 * change them in Settings > TXN Settings > Bulk emails.
 *
 * One template to a whole list: the leads in Monthly Emails (live) or a list
 * imported from an event. Sent one email per person, slowly, by the
 * krayin-queue worker. Every email has an Unsubscribe link; a "STOP" reply
 * (Email replies on) works too. Unsubscribed addresses are never emailed
 * again by a bulk send. The email guard (Safety) still decides who receives
 * anything.
 */
return [
    // Off = nothing is sent (no manual send, no automatic monthly email).
    'enabled' => false,

    // Which mail service sends bulk email. "default" = the same one as the
    // booking emails (Connections > Email sending: Microsoft 365 now). Any
    // mailer in config/mail.php works (graph, smtp; ses / mailgun / postmark
    // once their keys are set), so the provider can change without touching
    // the booking emails.
    'mailer' => env('BULK_MAIL_MAILER', 'default'),

    // Sender. Empty = the booking emails' sender (Connections > Email sending).
    // With Microsoft 365 the address must be a mailbox the app may send as.
    'from_address' => env('BULK_MAIL_FROM_ADDRESS', ''),
    'from_name' => env('BULK_MAIL_FROM_NAME', ''),

    // Pace. Microsoft 365 allows about 30 emails a minute and 10,000
    // recipients a day per mailbox, shared with the booking emails.
    'per_minute' => 15,
    'daily_cap' => 2000,

    // The address the unsubscribe link opens (the public https address, e.g.
    // through Cloudflare). Empty = APP_URL.
    'public_url' => env('BULK_MAIL_PUBLIC_URL', ''),

    // Required by law (CAN-SPAM) in every bulk email. Sending is refused while empty.
    'postal_address' => '',

    // Footer under every bulk email. {unsubscribe} becomes the link.
    'footer' => "You are receiving this email because you contacted {company}.\nDon't want these emails? {unsubscribe}, or reply STOP.",
    'unsubscribe_label' => 'Unsubscribe',

    // The public unsubscribe page.
    'page_title' => 'Unsubscribe from {company} emails',
    'page_text' => 'Click the button and we will stop sending you these emails.',
    'page_done' => 'You are unsubscribed. You will not get these emails from {company} again.',

    // A short reply made of one of these (any case) unsubscribes the sender.
    'stop_words' => "stop\nunsubscribe\nremove me\nopt out\nstop emailing me",
    // Longer replies are never read as STOP ("please don't stop calling me").
    'stop_max_words' => 6,

    // Monthly email to the leads in Monthly Emails.
    'monthly_template_id' => null,
    'monthly_day' => 1,
    'monthly_time' => '10:00',
];
