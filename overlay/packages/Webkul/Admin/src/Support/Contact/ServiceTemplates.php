<?php

namespace Webkul\Admin\Support\Contact;

/**
 * Service-specific wording of the customer messages, with fallback to the
 * default wording.
 *
 * The default templates are chosen by message kind only:
 *   email  lead_messages.templates.{kind}.{part}
 *   sms    sms.templates.{kind}
 *   ai     automation.ai.templates.{kind}
 * Each can be overridden per service category (the lead attribute
 * txn_service_category, names as on Settings > Services), stored as one map
 * per channel (Settings > TXN Settings > Emails, "Service-specific wording"):
 *   lead_messages.by_service    {category: {kind: {part: text}}}
 *   sms.by_service              {category: {kind: text}}
 *   automation.ai.by_service    {category: {kind: text}}
 *
 * Resolution, part by part: the service's text when it is set (not empty),
 * else the default text. So an email override may change only the subject;
 * the other parts keep the default. No category, "Unknown", or a category
 * without overrides = the defaults. An entry for a category no longer on the
 * Services list is simply never used.
 *
 * Every method returns RAW templates ({placeholders} not filled in); fill
 * them with BookingEmail::fill() and BookingEmail::vars() / smsVars(), or use
 * the ready renderers in BookingEmail (texts(), smsText(),
 * appointmentChange()).
 *
 * Public API (also used by the cancel / reschedule notifications):
 *   ServiceTemplates::email(string $kind, ?string $category): array   part => template
 *   ServiceTemplates::sms(string $kind, ?string $category): string
 *   ServiceTemplates::ai(string $kind, ?string $category): string
 * Kinds: EMAIL_KINDS, SMS_KINDS, AI_KINDS below.
 */
final class ServiceTemplates
{
    /** Email kinds => their parts (TxnSettings::EMAIL_PARTS without "shared"). */
    public const EMAIL_KINDS = ['link', 'reminder', 'final', 'cancelled', 'rescheduled', 'confirmed', 'visit_reminder', 'review_request'];

    public const SMS_KINDS = ['booking_link', 'reminder', 'final', 'cancelled', 'rescheduled', 'confirmed', 'visit_reminder'];

    public const AI_KINDS = ['first_times', 'confirmed', 'new_times', 'ask_details', 'confirm_booking'];

    /** Channel => config path of its per-service map. */
    public const KEYS = [
        'email' => 'lead_messages.by_service',
        'sms' => 'sms.by_service',
        'ai' => 'automation.ai.by_service',
    ];

    /**
     * Subject, intro, closing (and for the reminder intro_no_times) of email
     * $kind for $category: each part from the service's wording when set,
     * else the default. Unknown kind = [].
     *
     * @return array<string, string> part => raw template
     */
    public static function email(string $kind, ?string $category): array
    {
        if (! in_array($kind, self::EMAIL_KINDS, true)) {
            return [];
        }

        $override = (array) (self::overrides('email', $category)[$kind] ?? []);
        $parts = array_keys(TxnSettings::EMAIL_PARTS[$kind][1] ?? []);

        return collect($parts)->mapWithKeys(fn (string $part) => [
            $part => self::pick($override[$part] ?? null, config("lead_messages.templates.{$kind}.{$part}")),
        ])->all();
    }

    /** Text message $kind for $category; the default when the service has none. */
    public static function sms(string $kind, ?string $category): string
    {
        if (! in_array($kind, self::SMS_KINDS, true)) {
            return '';
        }

        return self::pick(self::overrides('sms', $category)[$kind] ?? null, config("sms.templates.{$kind}"));
    }

    /** AI reply booking message $kind for $category; the default when the service has none. */
    public static function ai(string $kind, ?string $category): string
    {
        if (! in_array($kind, self::AI_KINDS, true)) {
            return '';
        }

        return self::pick(self::overrides('ai', $category)[$kind] ?? null, config("automation.ai.templates.{$kind}"));
    }

    /**
     * The saved overrides of $channel (email, sms, ai) for $category, as
     * stored: email kind => [part => text], sms/ai kind => text. The name
     * matches exactly, else ignoring case and spaces at the ends.
     */
    public static function overrides(string $channel, ?string $category): array
    {
        $category = trim((string) $category);

        if ($category === '' || strcasecmp($category, 'Unknown') === 0 || ! isset(self::KEYS[$channel])) {
            return [];
        }

        $map = (array) config(self::KEYS[$channel], []);

        if (isset($map[$category]) && is_array($map[$category])) {
            return $map[$category];
        }

        foreach ($map as $name => $kinds) {
            if (is_array($kinds) && strcasecmp(trim((string) $name), $category) === 0) {
                return $kinds;
            }
        }

        return [];
    }

    /** How many messages (email + text + AI kinds) $category has its own wording for. */
    public static function customizedCount(?string $category): int
    {
        return collect(array_keys(self::KEYS))->sum(fn (string $channel) => count(array_filter(
            self::overrides($channel, $category),
            fn ($value) => is_array($value) ? array_filter($value, fn ($text) => trim((string) $text) !== '') : trim((string) $value) !== ''
        )));
    }

    /** The service categories staff can word messages for (Settings > Services, in order, no "Unknown"). */
    public static function categories(): array
    {
        return collect((array) config('lead_triage.services', []))
            ->map(fn ($row) => trim((string) ($row['category'] ?? '')))
            ->filter(fn ($name) => $name !== '' && strcasecmp($name, 'Unknown') !== 0)
            ->unique()
            ->values()
            ->all();
    }

    private static function pick(mixed $override, mixed $default): string
    {
        return is_string($override) && trim($override) !== '' ? $override : (string) $default;
    }
}
