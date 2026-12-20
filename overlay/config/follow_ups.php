<?php

// Follow-ups after a booking link is emailed (Support\Contact\FollowUpService,
// run with `php artisan txn:follow-ups`). Hours count from when the link was
// emailed: 24h reminder (new link), 72h final (no link), then the hand-over
// to Monthly emails. Since 2026-12-02 leads are never marked Lost here.
return [
    'reminder_after_hours' => (int) env('FOLLOW_UP_REMINDER_HOURS', 24),
    'final_after_hours' => (int) env('FOLLOW_UP_FINAL_HOURS', 72),
    // No booking this long after the link was emailed (after the final
    // follow-up) → the lead moves Contacted → Monthly emails (nothing sent).
    'monthly_after_hours' => (int) env('FOLLOW_UP_MONTHLY_HOURS', 96),
    // A still-open time in the original link counts only if it starts at
    // least this long after the reminder is sent.
    'min_hours_before_slot' => (int) env('FOLLOW_UP_MIN_HOURS_BEFORE_SLOT', 3),
    // Written on a lead Krayin closes as Lost (LeadStageService::lost). The
    // follow-ups no longer do; kept for the unsubscribe step (bulk email).
    'lost_reason' => 'No reply to follow-ups',
    // The reminder brings a NEW booking link with freshly picked times and the
    // earlier link is shut off (Support\Contact\LinkRenewer). Off = the
    // reminder reuses the sent link's still-open times, as before.
    'new_link_each_follow_up' => (bool) env('FOLLOW_UP_NEW_LINK', true),
    // "We're coming" reminder (Support\Automation\VisitReminder): sent this many
    // hours before the visit, only for visits booked more than
    // visit_reminder_min_lead_hours before they start. Switches on Automation.
    'visit_reminder_before_hours' => (int) env('VISIT_REMINDER_BEFORE_HOURS', 24),
    'visit_reminder_min_lead_hours' => (int) env('VISIT_REMINDER_MIN_LEAD_HOURS', 48),
    // "Thank you, rate us on Google" email (Support\Automation\ReviewRequest):
    // sent this many hours after a worker presses "Mark done" on the visit
    // (0 = right away). "Mark not done" before then cancels it. Switch on
    // Automation, Google link on Company & sender, wording on Emails.
    'review_request_after_hours' => (int) env('REVIEW_REQUEST_AFTER_HOURS', 2),
    // A customer writes STOP (Bulk emails > STOP words) in the Yelp chat, by
    // text or in an email reply, at any point (Support\Contact\CustomerOptOut):
    // follow-ups and scheduled messages stop, their addresses go on the
    // unsubscribed list and their open leads are marked Lost (a lead with a
    // booked visit is left for staff). On by default.
    'opt_out_enabled' => true,
    'opt_out_lost_reason' => 'Customer replied STOP',
    // One message back in the same channel (Yelp chat or text; never email).
    // Off by default. Placeholders: {first_name} {company} {signature}.
    'opt_out_confirm' => false,
    'opt_out_confirm_text' => "Hi {first_name}, you won't get any more messages from us. If you ever need us, just reply here. - {signature}",
];
