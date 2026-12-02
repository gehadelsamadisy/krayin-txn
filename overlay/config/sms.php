<?php

// Twilio SMS (Support\Contact\SmsSender): Krayin's own settings, from the Krayin
// environment (TWILIO_*) or Settings > TXN Settings > Connections. Never put values here.
return [
    'account_sid' => env('TWILIO_ACCOUNT_SID'),
    'auth_token' => env('TWILIO_AUTH_TOKEN'),
    // Messaging Service (preferred) or a sending number.
    'messaging_service_sid' => env('TWILIO_MESSAGING_SERVICE_SID'),
    'from_number' => env('TWILIO_FROM_NUMBER'),

    // While testing, a text leaves only if the number is listed here
    // (comma-separated, any format). Empty = nothing is ever sent.
    'allowed_recipients' => array_values(array_filter(array_map(
        'trim',
        explode(',', (string) env('SMS_ALLOWED_RECIPIENTS', ''))
    ))),

    // Who the customer texts are from ("this is <signature>"). Default; staff
    // change it in Settings > TXN Settings > Company & sender.
    'signature' => env('SMS_SIGNATURE', 'TXN Home Services'),

    // Customer texts. Defaults; staff change them in Settings > TXN Settings >
    // Emails (Text message). Placeholders: TxnSettings::SMS_PLACEHOLDERS.
    'templates' => [
        'booking_link' => 'Hi {first_name}, this is {signature}. Pick a time for your free, no-obligation estimate here: {link}',
        // Sent with the 24h reminder when the SMS engine's "Reminder text" is on.
        'reminder' => 'Hi {first_name}, {signature} here. Your free estimate times are still open: {link}',
        // With the 72h final email (SMS engine, "Final text").
        'final' => "Hi {first_name}, {signature} checking in about your {service} request. No problem if the times didn't work. Message us anytime and we'll send you new times.",
        // When a booked visit is cancelled (SMS engine, "Cancellation text"; BookingEmail::appointmentChange).
        'cancelled' => "Hi {first_name}, your appointment on {appointment_date} at {appointment_time} has been canceled. If you'd like to reschedule your free, no-obligation estimate, just reply here and we'll find a time that works. - {signature}",
        // When a booked visit is moved (BookingEmail::appointmentChange).
        'rescheduled' => 'Hi {first_name}, your appointment with {company} has been moved to {appointment_date} at {appointment_time} at {property_address}. If anything changes, just reply here.',
        // Booking confirmation in the Yelp chat (Yelp leads while "Send automatic
        // replies in the Yelp chat" is on; others get the confirmation email).
        'confirmed' => 'Hi {first_name}, your free estimate with {company} is booked for {appointment_date} at {appointment_time} at {property_address}. If anything changes, just reply here.',
        // "We're coming" reminder before the visit (VisitReminder; also its Yelp chat message).
        'visit_reminder' => "Hi {first_name}, a reminder from {company}: we're coming for your free estimate on {appointment_date} at {appointment_time} at {property_address}. If anything changes, just reply here.",
    ],

    // Service-specific texts (Support\Contact\ServiceTemplates), changed on
    // the same screen: {service category: {kind: text}}; a kind not given
    // uses the template above. Roof replacement: requirements A4-A6.
    'by_service' => [
        'Roof replacement' => [
            'booking_link' => "Hi {first_name}, this is {signature} about your roof replacement request. Pick a time for your free on-site roof inspection here: {link} We'll ask for the property address so we can pull the ROOFR or EagleView report. Have an insurance or inspection report? Just reply with it.",
            'reminder' => 'Hi {first_name}, {signature} here about your roof replacement request. Your free roof inspection times are still open: {link} Have an insurance or inspection report? Just reply with it.',
            'final' => "Hi {first_name}, {signature} checking in about your roof replacement request. No problem if the times didn't work. Message us anytime and we'll send you new times for your free on-site roof inspection.",
        ],
    ],
];
