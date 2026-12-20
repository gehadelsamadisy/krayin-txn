<?php

/*
 * Automation engines (Support\Automation\Automation). DEFAULTS ONLY: staff
 * switch them in Settings > TXN Settings > Automation. Everything is OFF
 * until someone turns it on there. The Safety guards still decide who can
 * receive an email, a text or a booking link.
 *
 * Follow-ups are a schedule (Leads > Scheduled messages): each step is sent
 * at its exact time by the krayin-queue worker (MessageScheduler).
 */
return [
    // Master switch: off = no engine does anything.
    'enabled' => false,

    // Email engine: booking link after the lead check, follow-up emails.
    'email' => [
        'enabled' => false,
        'send_link' => true,          // new lead passes the check -> booking link
        'when_fixed' => false,        // also when a Needs Review lead is fixed
        'flows' => ['standard'],      // lead flows that get a link automatically
        'reminder' => true,           // 24h reminder email
        'final' => true,              // 72h final email
        'monthly' => true,            // 96h: move unbooked leads to Monthly emails (nothing sent)
        'cancel_notice' => true,      // email the customer when they cancel a booked visit
        'confirmation' => true,       // email the customer the booked date, time and address
        'visit_reminder' => false,    // "we're coming" reminder before a visit booked well ahead (Follow-ups: hours)
        'review_request' => false,    // "thank you, rate us on Google" after a worker marks the visit done (ReviewRequest)
    ],

    // SMS engine: texts next to the emails above (Twilio, SMS guard).
    // Requirements A7 / A8: the follow-ups go on the same channels as the first message.
    'sms' => [
        'enabled' => false,
        'booking_link' => true,
        'reminder' => true,
        'final' => true,
        'cancel_notice' => true,
        'visit_reminder' => false,    // text with the visit reminder
    ],

    // Staff notifications: an email to staff when something needs a person.
    'staff' => [
        'enabled' => false,
        'recipients' => [],
        'events' => ['needs_review', 'out_of_area', 'no_times', 'send_failed', 'booking_cancelled', 'marked_lost', 'ai_review_needed', 'booking_conflict'],
    ],

    // Monthly bulk email (Support\BulkEmail\BulkSender): on = sent by itself
    // on bulk_mail.monthly_day / monthly_time (needs the scheduler); off =
    // staff press "Send monthly email" on Leads > Bulk emails.
    'bulk' => [
        'enabled' => false,
    ],

    // Cal.com webhook (POST /txn/calcom-webhook): bookings arrive at once.
    'webhook' => [
        'enabled' => false,
        'secret' => env('CALCOM_WEBHOOK_SECRET'),
    ],

    // Yelp messages (POST /txn/yelp-message, YelpMessageController): Zapier
    // posts each Yelp chat message; Krayin saves it in the lead database's
    // yelp_message table (connection msg_db). Own switch, off by default.
    // Field visits (My work, Support\Portal\VisitThread, WorkerVisitNotifier).
    // Own switches, not tied to the master switch; the Safety guards still
    // decide who receives anything. On by default (asked for 2026-12-01).
    'visits' => [
        // New, moved and cancelled visits: a text to the assigned worker (the
        // email to the worker is always sent) and an email to every admin.
        'worker_sms' => true,
        'admin_email' => true,

        // Workers chat (one conversation per worker): a worker writes (or reports
        // "Can't finish") -> email to the admins; an admin answers -> text to the worker.
        'chat_admin_email' => true,
        'chat_worker_sms' => true,

        // The chat pages show new messages the moment they arrive (one open
        // connection per open chat page, closed and reopened every N seconds).
        'live_chat' => true,
        'stream_seconds' => 120,

        // Unread counts kept up to date on every page, no popups (admins: sidebar
        // Workers chat, Yelp, SMS, Mail; workers: the Chat button). One tiny
        // request every N seconds while the tab is in front (UnreadController).
        // (Key names kept from the first version so saved settings still apply.)
        'message_popups' => true,
        'popup_check_seconds' => 10,

        // The bell in the top bar (admins, office staff and workers): visits booked,
        // moved and cancelled, "Can't finish" and "problem handled". Texts and
        // emails still go out as set above (Support\Portal\Notifications).
        'in_app' => true,

        // Files on a lead, any type (Support\Portal\LeadFiles): per file (MB),
        // and per lead (office and workers together; per visit when a visit
        // has no lead). The server's PHP upload limit also applies.
        'photo_max_mb' => 25,
        'photo_max_count' => 50,

        // "Can't finish" reasons, one per line ("Other" is always added).
        'problem_reasons' => "Customer not home\nNo access to the property\nWrong service or job is bigger than booked\nSafety issue (weather, roof, dog)\nCustomer cancelled on site",
    ],

    'yelp' => [
        'enabled' => false,
        'token' => env('YELP_MESSAGES_TOKEN'),

        // Replies typed in Krayin (YelpReplySender): posted to the Zapier
        // Catch Hook of the reply Zap, which sends them in Yelp. Own switch,
        // off by default. While the Yelp reply guard (config/txn.php) is on,
        // only the chats in test_lead_ids (Yelp lead IDs) get replies.
        'reply_enabled' => false,
        'reply_hook' => env('YELP_REPLY_HOOK'),
        'test_lead_ids' => array_values(array_filter(array_map('trim', explode(',', (string) env('YELP_TEST_LEAD_IDS', ''))))),

        // Automatic messages to Yelp customers go in their Yelp chat INSTEAD
        // of email: the booking link, the reminder and final follow-ups, the
        // booking confirmation, the AI's answers, and the notice when staff
        // move or cancel a visit. A message the chat can't take (Yelp replies
        // off, no Zap address, Yelp reply guard, Zapier error) goes by email.
        // Angi customers always get email; texts (SMS engine) go to both.
        // Off: Yelp customers get email too (Yelp's relay address, so it
        // shows in their Yelp inbox). Replies typed in Krayin's Yelp chat are
        // never affected (they follow reply_enabled only).
        'auto_replies' => true,

        // Leads > Yelp messages shows new messages the moment they arrive: the
        // page keeps one connection open (server-sent events) and Krayin sends
        // a notice down it when a message is saved. Off = reload by hand.
        'live_updates' => true,

        // One connection is closed after this many seconds and the browser
        // reconnects by itself (frees the web worker now and then).
        'stream_seconds' => 120,
    ],

    // Email replies (Support\Replies\EmailReplyImporter): every few minutes
    // Krayin reads new emails in each mailbox on Settings > TXN Settings >
    // Mailboxes (Microsoft 365, Mail.ReadWrite) and adds them to the lead and
    // Mail > Inbox. Read-only: nothing is sent. Own switch, off by default.
    // The automatic check needs the scheduler (KRAYIN_SCHEDULER=true);
    // "Check now" on the Mailboxes screen works without it.
    'email_intake' => [
        'enabled' => false,
        'minutes' => 2,          // how often the mailboxes are checked
        'lookback_days' => 3,    // first check of a mailbox: emails this many days back
        'mark_read' => true,     // mark imported emails as read in the mailbox
    ],

    // Incoming texts (POST /txn/sms-inbound, SmsInboundController): Twilio
    // posts each text sent to our number, signed with Krayin's Twilio auth
    // token. Saved in txn_sms_messages, shown on Leads > SMS messages. Never
    // replies. Own switch, off by default. Connected when the Twilio number's
    // "A message comes in" webhook points at public_url.
    'sms_intake' => [
        'enabled' => false,
        // The exact https address given to Twilio (the signature covers it).
        // Empty = the address Krayin sees, which differs behind a proxy.
        'public_url' => env('SMS_INBOUND_PUBLIC_URL'),
    ],

    // AI replies (Support\Ai\ReplyBookingEngine): a customer's message (Yelp,
    // email, text) is read by an AI that only classifies it. The AI sends times
    // (template first_times / new_times, with a new booking link) and books the
    // time a customer picks: missing details asked first (ask_details), then
    // "please confirm" (confirm_booking), booked on the customer's yes (confirmed).
    // Everything else waits for a person on Leads > AI reviews. Runs while the
    // master switch and this switch are on. AI guard (Safety,
    // txn.guard_ai_booking): on = the AI sends nothing except to the test contacts.
    'ai' => [
        'enabled' => false,
        'provider' => env('AI_PROVIDER', 'openai'),      // openai | anthropic
        'model' => env('AI_MODEL', ''),                  // empty = the provider's default below
        'openai_model' => 'gpt-4o-mini',
        'anthropic_model' => 'claude-haiku-5-5',
        'openai_key' => env('OPENAI_API_KEY'),
        'anthropic_key' => env('ANTHROPIC_API_KEY'),
        'min_confidence' => 0.8,     // below this: admin review
        'daily_limit_per_lead' => 5, // AI calls per lead per day; more: admin review
        'max_chars' => 500,          // only the start of a message is read
        'max_rounds' => 3,           // not used since 2026-12-02 (asking for times is always answered)
        'max_detail_asks' => 2,      // times the AI asks for missing details; then a person
        'confirm_before_booking' => true, // ask "please confirm" (time + details) and book on the yes

        // Customer messages. Placeholders: {first_name} {time} {times}
        // {fields} {details} {link} {company} {rep_name} {rep_cell}.
        // A customer who writes (Yelp, email, text) before being offered any times
        // gets times and a booking link right away (template first_times), unless
        // they already have a booked visit (staff read that one in the inbox).
        'offer_times' => true,

        'templates' => [
            'first_times' => 'Hi {first_name}, thanks for reaching out to {company}! We can come {times}. Reply with the number that works for you, or pick a time here: {link}',
            'confirmed' => 'Thanks {first_name}! You are booked for {time}. You will get a confirmation email from us shortly. - {company}',
            'new_times' => 'No problem, {first_name}. Here are the times we can come: {times}. Reply with the number that works for you, or pick a time here: {link} - {company}',
            'ask_details' => 'Great, {time} works! To confirm the visit, please reply with your {fields}. - {company}',
            'confirm_booking' => 'Just to confirm your visit, {first_name}: {time}. {details} Reply YES to book it, or tell us what to change. - {company}',
        ],
        // Per service category {category: {kind: text}} (Support\Contact\ServiceTemplates;
        // Settings > TXN Settings > Emails > Service-specific wording). Empty = the templates above.
        'by_service' => [],
    ],
];
