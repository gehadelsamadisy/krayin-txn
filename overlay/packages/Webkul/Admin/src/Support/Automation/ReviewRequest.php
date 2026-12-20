<?php

namespace Webkul\Admin\Support\Automation;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use Webkul\Admin\Support\BulkEmail\Unsubscribes;
use Webkul\Admin\Support\Contact\BookingEmail;
use Webkul\Admin\Support\Contact\BookingLinkGuard;
use Webkul\Admin\Support\Contact\PipelineEvents;
use Webkul\Contact\Models\Person;
use Webkul\Lead\Models\Lead;

/**
 * "Thank you for choosing us, rate us on Google": an email to the customer
 * after the job, i.e. when the assigned worker presses "Mark done" on the
 * visit in My work (MyWorkController::done). Sent a set time later (default
 * 2 h, Follow-ups: review_request_after_hours; 0 = right away), so a visit
 * marked done by mistake can still be put back: "Mark not done" before then
 * cancels it.
 *
 * Planned as an entry in txn_scheduled_messages (kind review_request, with
 * activity_id; Leads > Scheduled messages) and sent by the same queue job as
 * the follow-ups (MessageScheduler::run). Stage moves never cancel it (the
 * visit-done move happens right after it is planned); a STOP reply does
 * (CustomerOptOut cancels all of the contact's entries).
 *
 * Rules:
 *   - Email engine on + "Google review email" on (Automation). Ships off.
 *   - A Google review link on Company & sender; none = nothing planned, logged.
 *   - Once per customer: a contact already sent one (or with one waiting) is
 *     not asked again for a later visit.
 *   - Email only (Yelp customers too: their Yelp relay address), never the
 *     Yelp chat or a text. The email guard and the unsubscribed list apply.
 *   - Before sending it checks again that the visit is still marked done.
 *
 * Wording on Settings > TXN Settings > Emails ("Google review email"),
 * including the button label; per-service wording works as for the others.
 */
final class ReviewRequest
{
    public const KIND = 'review_request';

    public function __construct(private MessageScheduler $scheduler) {}

    /** Email engine on and its "Google review email" switch on. */
    public static function enabled(): bool
    {
        return Automation::rule('email.review_request');
    }

    /** Same table and column as the visit reminder. */
    public static function ready(): bool
    {
        return VisitReminder::ready();
    }

    /** The Google review link (Company & sender), or ''. */
    public static function reviewUrl(): string
    {
        return trim((string) config('lead_messages.google_review_url'));
    }

    /** A worker marked the visit done ($done) or not done again. Never throws. */
    public function visitDone(int $activityId, bool $done): void
    {
        try {
            if (! self::ready()) {
                return;
            }

            $done ? $this->plan($activityId) : $this->cancelFor($activityId, 'The visit was marked not done');
        } catch (Throwable $exception) {
            Log::error('Google review email could not be planned.', ['activity_id' => $activityId, 'error' => $exception->getMessage()]);
        }
    }

    /** Plans the email for this finished visit. Returns the new entry's id, or null when none is due. */
    public function plan(int $activityId): ?int
    {
        if (! self::enabled()) {
            return null;
        }

        $activity = DB::table('activities')->find($activityId);

        if (! $activity || ! $this->isDone($activity)) {
            return null;
        }

        [$person, $lead] = $this->customerOf($activityId);

        if (! $person) {
            return null;
        }

        $name = PipelineEvents::name($person);

        if (self::reviewUrl() === '') {
            PipelineEvents::record('review_request_skipped', "No Google review email to {$name}: no Google review link is set (Settings > TXN Settings > Company & sender)", ['activity_id' => $activityId], $lead, $person);

            return null;
        }

        if ($this->alreadyAsked((int) $person->id)) {
            PipelineEvents::record('review_request_skipped', "No Google review email to {$name}: they were already sent one (once per customer)", ['activity_id' => $activityId], $lead, $person);

            return null;
        }

        $hours = max(0, (int) config('follow_ups.review_request_after_hours', 2));
        $due = CarbonImmutable::now('UTC')->addHours($hours);

        $id = (int) DB::table('txn_scheduled_messages')->insertGetId([
            'kind' => self::KIND,
            'follow_up_id' => null,
            'person_id' => $person->id,
            'lead_id' => $lead?->id,
            'activity_id' => $activityId,
            'due_at' => $due->toDateTimeString(),
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $row = DB::table('txn_scheduled_messages')->find($id);
        $this->scheduler->queue($row);

        PipelineEvents::record('review_request_scheduled', "Scheduled the Google review email to {$name} for {$this->scheduler->when($row->due_at)} (visit marked done)", [
            'scheduled_id' => $id, 'activity_id' => $activityId, 'due_at' => $row->due_at,
        ], $lead, $person);

        return $id;
    }

    public function cancelFor(int $activityId, string $reason): int
    {
        return self::ready() ? $this->scheduler->cancelWhere(fn ($q) => $q->where('kind', self::KIND)->where('activity_id', $activityId), $reason) : 0;
    }

    /**
     * After the settings are saved: switched off → pending emails cancelled;
     * on → pending ones re-timed to the current hours (counted from when the
     * visit was marked done; one whose new time has passed goes out now).
     * Visits marked done while it was off are not picked up.
     */
    public function sync(): void
    {
        if (! self::ready()) {
            return;
        }

        if (! self::enabled()) {
            $this->scheduler->cancelWhere(fn ($q) => $q->where('kind', self::KIND), 'Google review email switched off (Settings > TXN Settings > Automation)');

            return;
        }

        $hours = max(0, (int) config('follow_ups.review_request_after_hours', 2));

        foreach (DB::table('txn_scheduled_messages')->where('kind', self::KIND)->where('status', 'pending')->get() as $row) {
            $activity = $row->activity_id ? DB::table('activities')->find($row->activity_id) : null;
            $doneAt = $activity ? data_get(json_decode((string) $activity->additional, true) ?: [], 'txn.done_at') : null;

            if (! $doneAt) {
                continue;
            }

            $due = CarbonImmutable::parse((string) $doneAt)->utc()->addHours($hours);
            $due = $due->isPast() ? CarbonImmutable::now('UTC')->addMinute() : $due;

            // Whole minutes, so an unchanged setting doesn't move it by seconds.
            if (abs(CarbonImmutable::parse($row->due_at, 'UTC')->diffInMinutes($due, false)) >= 1) {
                $this->scheduler->changeTime((int) $row->id, $due, 'the new Google review email hours');
            }
        }
    }

    /**
     * The entry's work at its time (or "Send now"): checks the visit again,
     * then emails. $manual: staff pressed Send now (the switch doesn't stop it).
     *
     * @return array{status: string, reason: string}
     */
    public function send(object $row, bool $manual = false): array
    {
        $activity = $row->activity_id ? DB::table('activities')->find($row->activity_id) : null;

        if (! $activity || ! $this->isDone($activity)) {
            return ['status' => 'cancelled', 'reason' => 'the visit is no longer marked done'];
        }

        if (! $manual && ! self::enabled()) {
            return ['status' => 'cancelled', 'reason' => 'the Google review email is switched off'];
        }

        $person = Person::find($row->person_id);
        $lead = $row->lead_id ? Lead::find($row->lead_id) : null;

        if (! $person) {
            return ['status' => 'cancelled', 'reason' => 'the customer no longer exists'];
        }

        $url = self::reviewUrl();

        if ($url === '') {
            return ['status' => 'failed', 'reason' => 'no Google review link is set (Settings > TXN Settings > Company & sender)'];
        }

        $to = BookingLinkGuard::personEmails($person)[0] ?? null;

        if (! $to) {
            $result = ['status' => 'failed', 'reason' => 'no email address'];
        } elseif (Unsubscribes::ready() && Unsubscribes::isSuppressed($to)) {
            $result = ['status' => 'cancelled', 'reason' => "{$to} is on the unsubscribed list"];
        } elseif (config('txn.guard_email', true) && ! in_array(strtolower($to), array_map('strtolower', (array) config('mail_guard.allowed_recipients', [])), true)) {
            $result = ['status' => 'failed', 'reason' => 'email blocked by the guard'];
        } else {
            try {
                $mail = app(BookingEmail::class);
                $message = $mail->appointmentChange(self::KIND, $person, $lead, [
                    'starts_at' => $activity->schedule_from ? CarbonImmutable::parse((string) $activity->schedule_from, (string) config('slot_finder.timezone')) : null,
                    'property_address' => (string) ($activity->location ?? ''),
                    'url' => $url,
                ]);
                $mail->send(self::KIND, $to, $message['data'], $person, $lead);
                $result = ['status' => 'sent', 'reason' => "by email ({$to})"];
            } catch (Throwable $exception) {
                $result = ['status' => 'failed', 'reason' => 'email failed: '.$exception->getMessage()];
            }
        }

        PipelineEvents::record('review_request_sent', 'Google review email to '.PipelineEvents::name($person).": {$result['reason']}", [
            'activity_id' => $activity->id, 'result' => $result['reason'], 'scheduled_id' => $row->id,
        ], $lead, $person);

        return $result;
    }

    /** Marked done by a worker (not a cancelled visit, which is stored as done too). */
    private function isDone(object $activity): bool
    {
        $additional = json_decode((string) $activity->additional, true) ?: [];

        return $activity->type === 'meeting' && $activity->is_done && data_get($additional, 'txn.done_at');
    }

    /** One per customer: one already sent, being sent or waiting. */
    private function alreadyAsked(int $personId): bool
    {
        return DB::table('txn_scheduled_messages')->where('kind', self::KIND)->where('person_id', $personId)
            ->whereIn('status', ['pending', 'sending', 'sent'])->exists();
    }

    /** [Person, ?Lead] of a visit: its first linked contact and newest lead. */
    private function customerOf(int $activityId): array
    {
        $personId = DB::table('person_activities')->where('activity_id', $activityId)->value('person_id');
        $leadId = DB::table('lead_activities')->where('activity_id', $activityId)->orderByDesc('lead_id')->value('lead_id');

        return [$personId ? Person::find($personId) : null, $leadId ? Lead::find($leadId) : null];
    }
}
