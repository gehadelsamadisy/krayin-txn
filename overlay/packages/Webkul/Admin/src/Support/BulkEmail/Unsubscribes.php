<?php

namespace Webkul\Admin\Support\BulkEmail;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use Webkul\Admin\Support\Contact\LeadStageService;
use Webkul\Admin\Support\Contact\PipelineEvents;
use Webkul\Admin\Support\Contact\StageRoles;
use Webkul\Lead\Models\Lead;

/**
 * Who must not get bulk email (txn_email_suppressions), and how people get
 * on that list:
 *  - the Unsubscribe link in every bulk email (public page /txn/unsubscribe/{token},
 *    also the one-click unsubscribe Gmail and Outlook show);
 *  - a short "STOP" reply (Email replies must be on; EmailReplyImporter);
 *  - staff, on Leads > Bulk emails > Unsubscribed.
 * Unsubscribing also closes the person's leads that are in Monthly Emails as
 * Lost (reason: Follow-ups > Lost reason), the only way a lead becomes Lost
 * on its own.
 */
final class Unsubscribes
{
    public const REASONS = ['unsubscribed' => 'Unsubscribe link', 'stop_reply' => 'Replied STOP', 'manual' => 'Blocked by staff'];

    public static function isSuppressed(string $email): bool
    {
        return DB::table('txn_email_suppressions')->where('email', strtolower(trim($email)))->exists();
    }

    /** All suppressed addresses (lower case) as a set, for a whole send. */
    public static function set(): array
    {
        return DB::table('txn_email_suppressions')->pluck('email')->flip()->all();
    }

    /**
     * The token in the unsubscribe link: the address and a signature made
     * with APP_KEY, so a link can't be made for someone else's address. Not
     * tied to the host name (the link works on the office and public address).
     */
    public static function token(string $email): string
    {
        $email = strtolower(trim($email));
        $payload = rtrim(strtr(base64_encode($email), '+/', '-_'), '=');

        return $payload.'.'.self::signature($email);
    }

    /** The address in a valid token, else null. */
    public static function emailFromToken(string $token): ?string
    {
        [$payload, $signature] = array_pad(explode('.', $token, 2), 2, '');
        $email = base64_decode(strtr($payload, '-_', '+/'), true);

        if (! is_string($email) || $email === '' || ! hash_equals(self::signature($email), $signature)) {
            return null;
        }

        return BulkLists::email($email);
    }

    /**
     * The public https address the link opens (Bulk emails > public address),
     * or null when none is set: then bulk sending is refused (BulkSender::problems),
     * so the office address never reaches a customer.
     */
    public static function publicBase(): ?string
    {
        $base = rtrim(trim((string) config('bulk_mail.public_url')), '/');

        return str_starts_with(strtolower($base), 'https://') ? $base : null;
    }

    /** The link. Without a public address (test emails only) it uses APP_URL. */
    public static function url(string $email): string
    {
        $base = self::publicBase() ?? rtrim((string) config('app.url'), '/');

        return $base.'/txn/unsubscribe/'.self::token($email);
    }

    /**
     * Puts $email on the list. Returns false when it was already there.
     * $leadsToLost: also close the person's Monthly Emails leads as Lost.
     */
    public static function suppress(string $email, string $reason, ?string $source = null, bool $leadsToLost = true): bool
    {
        $email = strtolower(trim($email));

        $added = DB::table('txn_email_suppressions')->insertOrIgnore([
            'email' => $email,
            'reason' => array_key_exists($reason, self::REASONS) ? $reason : 'manual',
            'source' => $source ? mb_substr($source, 0, 300) : null,
            'created_at' => now(),
        ]) > 0;

        if (! $added) {
            return false;
        }

        // Anything of this address still waiting in a running send is skipped.
        DB::table('txn_bulk_send_items')->where('email', $email)->where('status', 'pending')
            ->update(['status' => 'skipped', 'reason' => 'Unsubscribed']);

        $closed = $leadsToLost ? self::closeMonthlyLeads($email, self::REASONS[$reason] ?? $reason) : 0;

        PipelineEvents::record(
            'bulk_unsubscribed',
            "{$email} unsubscribed from bulk emails (".(self::REASONS[$reason] ?? $reason).')'.($closed ? "; {$closed} Monthly Emails lead(s) marked Lost" : ''),
            ['email' => $email, 'reason' => $reason, 'source' => $source, 'leads_lost' => $closed]
        );

        return true;
    }

    /** Staff take an address off the list (it gets bulk emails again; leads stay as they are). */
    public static function remove(string $email): bool
    {
        $email = strtolower(trim($email));
        $removed = DB::table('txn_email_suppressions')->where('email', $email)->delete() > 0;

        if ($removed) {
            PipelineEvents::record('bulk_unsubscribed', "{$email} taken off the unsubscribed list by staff (gets bulk emails again)", ['email' => $email, 'removed' => true]);
        }

        return $removed;
    }

    /**
     * A customer's email reply: a short STOP-type message unsubscribes the
     * sender, when the address got a bulk email or has a lead in Monthly
     * Emails. A subject that is only a stop word ("Unsubscribe") counts too,
     * whatever the body says. True = handled (no AI answer for it).
     */
    public static function handleReply(string $fromAddress, ?int $personId, string $text, string $subject = ''): bool
    {
        try {
            // Only the whole subject ("Re: Stop by our booth" is not a STOP).
            $subject = preg_replace('/^\s*((re|fw|fwd|aw)\s*:\s*)+/i', '', $subject);
            $subject = trim(preg_replace('/\s+/u', ' ', preg_replace("/[^\p{L}\p{N}' ]+/u", ' ', mb_strtolower($subject))));
            $stop = self::isStopReply($text) || ($subject !== '' && in_array($subject, self::stopWords(), true));

            if (! self::ready() || ! $stop || ! ($email = BulkLists::email($fromAddress))) {
                return false;
            }

            $gotBulk = DB::table('txn_bulk_send_items')->where('email', $email)->where('status', 'sent')->exists();

            if (! $gotBulk && self::monthlyLeads($email, $personId)->isEmpty()) {
                return false;
            }

            if (! self::suppress($email, 'stop_reply', 'Email reply: '.mb_substr(trim($text), 0, 200))) {
                return true; // already unsubscribed: still no AI answer
            }

            return true;
        } catch (Throwable $exception) {
            Log::warning('Bulk emails: a STOP reply could not be handled.', ['from' => $fromAddress, 'error' => $exception->getMessage()]);

            return false;
        }
    }

    /**
     * Whether a reply means "stop emailing me": short (Bulk emails >
     * longest STOP reply), contains a stop word as a whole phrase, and no
     * "don't" / "not" in it ("don't stop", "not unsubscribe").
     */
    public static function isStopReply(string $text): bool
    {
        $clean = mb_strtolower(trim($text));
        $clean = preg_replace("/[’`]/u", "'", $clean);
        $clean = trim(preg_replace('/\s+/u', ' ', preg_replace("/[^\p{L}\p{N}' ]+/u", ' ', $clean)));

        if ($clean === '') {
            return false;
        }

        $words = explode(' ', $clean);

        if (count($words) > max(1, (int) config('bulk_mail.stop_max_words', 6))
            || preg_match("/\b(don't|dont|do not|not|never)\b/u", $clean)) {
            return false;
        }

        foreach (self::stopWords() as $phrase) {
            if (preg_match('/(^| )'.preg_quote($phrase, '/').'( |$)/u', $clean)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> lower case, one phrase each */
    public static function stopWords(): array
    {
        $words = array_map(fn ($line) => trim(preg_replace('/\s+/u', ' ', preg_replace("/[^\p{L}\p{N}' ]+/u", ' ', mb_strtolower($line)))), explode("\n", (string) config('bulk_mail.stop_words', '')));

        return array_values(array_unique(array_filter($words, fn ($word) => $word !== '')));
    }

    public static function ready(): bool
    {
        try {
            return \Illuminate\Support\Facades\Schema::hasTable('txn_email_suppressions');
        } catch (Throwable) {
            return false;
        }
    }

    /** Monthly Emails leads of the contacts with this address -> Lost. */
    private static function closeMonthlyLeads(string $email, string $how): int
    {
        $closed = 0;
        $reason = (string) config('follow_ups.lost_reason', 'Unsubscribed');

        try {
            foreach (self::monthlyLeads($email) as $lead) {
                if (app(LeadStageService::class)->unsubscribed($lead, $reason)) {
                    $closed++;
                    PipelineEvents::record('marked_lost', 'Marked '.($lead->title ?: "lead {$lead->id}")." Lost: the customer unsubscribed ({$how})", ['reason' => $reason], $lead);
                    self::note($lead, 'Unsubscribed from emails', "The customer unsubscribed from the monthly emails ({$how}), so the lead was marked Lost. They will not get bulk emails again.");
                }
            }
        } catch (Throwable $exception) {
            Log::warning('Bulk emails: unsubscribed, but the leads could not be marked Lost.', ['email' => $email, 'error' => $exception->getMessage()]);
        }

        return $closed;
    }

    /** Leads in Monthly Emails whose contact has this address (or is $personId). */
    private static function monthlyLeads(string $email, ?int $personId = null)
    {
        $stageIds = app(StageRoles::class)->stageIds([StageRoles::MONTHLY_EMAILS]);

        if (! $stageIds) {
            return collect();
        }

        $like = '%"'.addcslashes($email, '%_\\').'"%';
        $personIds = DB::table('persons')->whereRaw('LOWER(emails) LIKE ?', [$like])->pluck('id')->all();

        if ($personId) {
            $personIds[] = $personId;
        }

        return $personIds
            ? Lead::query()->with('stage')->whereIn('person_id', array_unique($personIds))->whereIn('lead_pipeline_stage_id', $stageIds)->get()
            : collect();
    }

    private static function note($lead, string $title, string $comment): void
    {
        try {
            $activity = \Webkul\Activity\Models\ActivityProxy::modelClass()::create([
                'type' => 'note',
                'title' => $title,
                'comment' => $comment,
                'is_done' => 1,
                'user_id' => auth()->id() ?: config('calcom.activity_user_id', 1),
            ]);

            $lead->activities()->syncWithoutDetaching([$activity->id]);

            if ($lead->person) {
                $lead->person->activities()->syncWithoutDetaching([$activity->id]);
            }
        } catch (Throwable $exception) {
            Log::warning('Bulk emails: note not saved.', ['lead_id' => $lead->id ?? null, 'error' => $exception->getMessage()]);
        }
    }

    private static function signature(string $email): string
    {
        return substr(hash_hmac('sha256', 'unsubscribe|'.strtolower(trim($email)), (string) config('app.key')), 0, 32);
    }
}
