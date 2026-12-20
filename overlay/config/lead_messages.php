<?php

// Sender identity and wording of customer messages (requirements §3: "the
// representative name is a setting"). These are the DEFAULTS: staff change
// them in Settings > TXN Settings (Company & sender, Services, Emails), saved
// in the database (Support\Contact\TxnSettings), never in git. The rep's name
// and phone numbers default to the Krayin environment (.env).
return [
    'company' => env('TXN_COMPANY_NAME', 'TXN Home Services'),
    'rep_name' => env('TXN_REP_NAME', ''),
    'rep_cell' => env('TXN_REP_CELL', ''),
    'office_phone' => env('TXN_OFFICE_PHONE', ''),
    // Button and accent colour in emails.
    'accent' => env('TXN_EMAIL_ACCENT', '#0B84C6'),
    // Where the "thank you" email after a finished visit sends customers to
    // rate the company (Support\Automation\ReviewRequest): the Google Business
    // Profile "Ask for reviews" link, e.g. https://g.page/r/XXXX/review.
    // Empty = that email is not sent. Changed on Company & sender.
    'google_review_url' => env('TXN_GOOGLE_REVIEW_URL', ''),

    // Confirmation (requirements A9): the line added for each service
    // category (the lead check's "Service Category"). Roof and siding are the
    // requirements' wording; the others are placeholders until Moe sends his.
    'service_lines' => [
        'Gutter' => "We'll look at your gutters and downspouts and walk you through the options.",
        'Roof replacement' => 'Please make sure someone is home so we can access the roof.',
        'New roof installation' => 'Please make sure someone is home so we can access the roof.',
        'Roof repair' => 'Please make sure someone is home so we can access the roof.',
        'Siding' => "We'll take measurements so we can put your quote together.",
        'Fascia' => "We'll check the fascia and trim and go over what's needed.",
        'default' => "We'll take a look and go over your options with you.",
    ],

    // The booking-link emails (Support\Contact\BookingEmail), part by part.
    // Placeholders: {first_name} {service} {rep_name} {company} {rep_cell}
    // {office_phone} {call} {timezone}; for a cancelled / moved visit also
    // {appointment} {appointment_date} {appointment_time} {property_address}
    // (TxnSettings::PLACEHOLDERS). **text** = bold. An empty part is
    // left out. In the signature, a line whose placeholders are all empty is
    // left out (no "Cell:" without a cell number).
    'templates' => [
        // Shared by all three emails.
        'shared' => [
            'header' => '{company}',
            'greeting' => 'Hi {first_name},',
            'times_heading' => 'Choose your time here:',
            'button' => 'Choose your time',
            'fallback' => "If the button doesn't work, copy this link into your browser:",
            'signature' => "**{rep_name}**\n{company}\nCell: {rep_cell}\nOffice: {office_phone}",
        ],
        // The booking link (staff can still edit subject, intro and closing before sending).
        'link' => [
            'subject' => 'Choose a time for your free estimate | {company}',
            'intro' => 'This is {rep_name} with {company}. Thank you for reaching out about your {service} project. We have these times open for your **free, no-obligation estimate**:',
            'closing' => "Times are in {timezone}. The booking page also asks for any details we still need. The link can be used once; after you book you'll get a confirmation email with options to reschedule or cancel.",
        ],
        // 24h follow-up: with the still-open times, or "call us" when none are left.
        'reminder' => [
            'subject' => 'Still looking for a time for your free estimate? | {company}',
            'intro' => "This is {rep_name} with {company}, following up on your {service} request. We'd still be happy to schedule your **free, no-obligation estimate**. These times are open:",
            'intro_no_times' => "This is {rep_name} with {company}, following up on your {service} request. We'd still be happy to schedule your **free, no-obligation estimate**; just {call} and we'll find a time that works for you.",
            'closing' => "Times are in {timezone}. The booking page also asks for any details we still need. The link can be used once; after you book you'll get a confirmation email with options to reschedule or cancel.",
        ],
        // 72h follow-up: no link; the customer can ask for new times anytime.
        'final' => [
            'subject' => 'Checking in about your estimate | {company}',
            'intro' => "This is {rep_name} with {company}, checking in about your {service} request. No problem if the times we sent didn't work. Just reply to this message anytime and we'll send you new times for your **free, no-obligation estimate**, or {call}.",
        ],
        // The visit was cancelled (Email engine, "Cancellation message"; BookingEmail::appointmentChange). No follow-ups after it.
        'cancelled' => [
            'subject' => 'Your estimate appointment was canceled | {company}',
            'intro' => "Your appointment on {appointment_date} at {appointment_time} has been canceled. If you'd like to reschedule your **free, no-obligation estimate**, just reply to this email or {call} and we'll find a time that works for you.",
        ],
        // The visit was moved to a new time (BookingEmail::appointmentChange).
        'rescheduled' => [
            'subject' => 'Your estimate appointment was moved | {company}',
            'intro' => 'Your appointment with {company} has been moved to **{appointment_date} at {appointment_time}** at {property_address}.',
            'closing' => 'If anything changes, just reply to this email or {call}.',
        ],
        // "We're coming": before a visit booked well ahead (Email engine, "Visit
        // reminder"; VisitReminder). Hours on Settings > TXN Settings > Follow-ups.
        'visit_reminder' => [
            'subject' => 'Reminder: we\'re coming {appointment_date} | {company}',
            'intro' => 'This is a friendly reminder that {company} is coming for your **free, no-obligation {service} estimate** on **{appointment_date} at {appointment_time}** at {property_address}.',
            'closing' => 'If anything changes, use the reschedule or cancel link in your booking email, reply to this email or {call}.',
        ],
        // The customer booked (link, AI reply or staff): the visit written out
        // (Email engine, "Booking confirmation email"; BookingEmail::appointmentChange).
        'confirmed' => [
            'subject' => 'Your free estimate is booked for {appointment_date} | {company}',
            'intro' => 'Thank you for booking with {company}. Your **free, no-obligation {service} estimate** is set for **{appointment_date} at {appointment_time}** at {property_address}.',
            'closing' => 'If anything changes, use the reschedule or cancel link in your booking email, reply to this email or {call}.',
        ],
        // After the job: a worker pressed "Mark done" on the visit (Email engine,
        // "Google review email"; ReviewRequest). The button opens the Google
        // review link (Company & sender). Hours on Follow-ups.
        'review_request' => [
            'subject' => 'Thank you for choosing {company}!',
            'intro' => "Thank you for choosing **{company}** for your {service} project. We hope you're happy with the work.\n\nIf you have a minute, we'd really appreciate it if you could rate us on Google. It only takes a moment and helps other homeowners find us.",
            'button' => 'Rate us on Google',
            'closing' => "If anything isn't right, just reply to this email or {call} and we'll take care of it.",
        ],
    ],

    // Service-specific wording (Support\Contact\ServiceTemplates), changed in
    // Settings > TXN Settings > Emails > "Service-specific wording":
    // {service category: {email kind: {part: text}}}. A part not given here
    // uses the template above. Kinds: link, reminder, final, cancelled,
    // rescheduled. Roof replacement (requirements A4-A6 and follow-ups): the
    // property address and any report come first (ROOFR / EagleView).
    'by_service' => [
        'Roof replacement' => [
            'link' => [
                'subject' => 'Your roof replacement inspection | {company}',
                'intro' => "This is {rep_name} with {company}. Thank you for reaching out about your roof replacement project. We use the property address to pull the ROOFR or EagleView report for your home and verify the roof measurements, size and layout. If you already have a roofing, insurance or inspection report, just reply to this email with it attached. These times are open for your **free, no-obligation on-site roof inspection**:",
                'closing' => "Times are in {timezone}. The booking page asks for the property address and any details we still need. After you book you'll get a confirmation email with options to reschedule or cancel.",
            ],
            'reminder' => [
                'subject' => 'Following up on your roof replacement | {company}',
                'intro' => "This is {rep_name} with {company}, following up on your roof replacement request. We still need the property address so we can pull the ROOFR or EagleView report, and any roofing, insurance or inspection report you have (just reply with it attached). These times are open for your **free, no-obligation on-site roof inspection**:",
                'intro_no_times' => "This is {rep_name} with {company}, following up on your roof replacement request. Please reply with the property address so we can pull the ROOFR or EagleView report, and any roofing, insurance or inspection report you have. Or just {call} and we'll schedule your **free, no-obligation on-site roof inspection**.",
            ],
            'final' => [
                'intro' => "This is {rep_name} with {company}, checking in about your roof replacement request. No problem if the times we sent didn't work. Just reply anytime with the property address and we'll send you new times for your **free, no-obligation on-site roof inspection**, or {call}.",
            ],
        ],
    ],
];
