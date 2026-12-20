<?php

namespace Webkul\Admin\Support\Reminders;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Webkul\Admin\Support\Portal\Notifications;
use Webkul\Admin\Support\Portal\WorkerPortal;

/**
 * Reminders: each office user's own (never another user's, never workers').
 *
 * Ringing: every open Krayin page asks due() every few seconds
 * (RemindersController::ringing). A reminder whose next_at or snooze_at has
 * passed rings once: ringing_at is set, a notification goes in the bell, and
 * a repeating one moves on to its next time after now (times missed while
 * nobody had Krayin open ring as one). It stays "ringing" (the popup) until
 * staff press Done or Snooze. Two pages asking at once can't ring it twice
 * (the update only happens if the row is still as it was read).
 *
 * Done: a one-time reminder is finished; a repeating one waits for its next
 * time. Stop: the series ends now. Snooze: rings again in N minutes
 * (default 10).
 */
final class Reminders
{
    public const DEFAULT_SNOOZE = 10;

    /** The −/+ steps of the popup's snooze, in minutes. */
    public const SNOOZE_STEPS = [5, 10, 15, 20, 30, 45, 60, 90, 120, 180, 240, 480, 1440];

    public const MAX_TIMES = 12;

    public static function ready(): bool
    {
        static $ready = null;

        return $ready ??= Schema::hasTable('txn_reminders');
    }

    /** Office staff only: a worker-only login (My work) has no reminders. */
    public static function allowed($user): bool
    {
        return $user && ! WorkerPortal::isPortalOnly($user);
    }

    /** The rule of a row, for ReminderSchedule. */
    public static function rule(object $row): array
    {
        return [
            'repeat' => $row->repeat,
            'every' => $row->every,
            'days' => json_decode((string) $row->days, true) ?: [],
            'times' => json_decode((string) $row->times, true) ?: [],
            'starts_on' => substr((string) $row->starts_on, 0, 10),
            'ends' => $row->ends,
            'ends_on' => $row->ends_on ? substr((string) $row->ends_on, 0, 10) : null,
            'ends_after' => $row->ends_after,
        ];
    }

    public function find(int $userId, int $id): ?object
    {
        return DB::table('txn_reminders')->where('user_id', $userId)->where('id', $id)->first();
    }

    // =========================================================================
    // Saving
    // =========================================================================

    /**
     * Checks $input (title, note, starts_on, times[], repeat, every, days[],
     * ends, ends_on, ends_after, lead_id, person_id) and saves it as a new
     * reminder, or over $existing. Returns [id, next ring].
     *
     * @return array{0: int, 1: CarbonImmutable}
     *
     * @throws ValidationException
     */
    public function save(int $userId, array $input, ?object $existing = null): array
    {
        [$data, $next] = $this->check($input);

        $values = $data + [
            'next_at' => $next->utc()->toDateTimeString(),
            // A changed reminder starts fresh: no ring or snooze left from before.
            'snooze_at' => null,
            'ringing_at' => null,
            'done_at' => null,
            'updated_at' => now(),
        ];

        if ($existing) {
            DB::table('txn_reminders')->where('id', $existing->id)->where('user_id', $userId)->update($values);

            return [(int) $existing->id, $next];
        }

        $id = (int) DB::table('txn_reminders')->insertGetId($values + ['user_id' => $userId, 'created_at' => now()]);

        return [$id, $next];
    }

    /**
     * The cleaned row values and the first ring, or the problems.
     *
     * @return array{0: array, 1: CarbonImmutable}
     */
    public function check(array $input): array
    {
        $errors = [];
        $title = trim((string) ($input['title'] ?? ''));
        $note = trim(str_replace("\r\n", "\n", (string) ($input['note'] ?? '')));
        $rule = ReminderSchedule::normalize($input);
        $date = fn ($value) => is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) && strtotime($value) !== false;

        if ($title === '') {
            $errors['title'] = 'Give the reminder a title.';
        } elseif (mb_strlen($title) > 200) {
            $errors['title'] = 'The title can be at most 200 characters.';
        }

        if (mb_strlen($note) > 2000) {
            $errors['note'] = 'The note can be at most 2000 characters.';
        }

        if (! $date($rule['starts_on'])) {
            $errors['starts_on'] = 'Pick the day it starts.';
        }

        if (! $rule['times']) {
            $errors['times'] = 'Add at least one time.';
        } elseif (count($rule['times']) > self::MAX_TIMES) {
            $errors['times'] = 'At most '.self::MAX_TIMES.' times a day.';
        }

        if ($rule['repeat'] === 'weekly' && ! $rule['days']) {
            $errors['days'] = 'Pick at least one day of the week.';
        }

        if ($rule['ends'] === 'on' && (! $date((string) $rule['ends_on']) || (string) $rule['ends_on'] < $rule['starts_on'])) {
            $errors['ends_on'] = 'The end date must be on or after the start.';
        }

        if ($rule['ends'] === 'after' && ((int) ($input['ends_after'] ?? 0) < 1 || (int) ($input['ends_after'] ?? 0) > 999)) {
            $errors['ends_after'] = 'Say how many times: 1 to 999.';
        }

        $leadId = (int) ($input['lead_id'] ?? 0) ?: null;
        $personId = (int) ($input['person_id'] ?? 0) ?: null;

        if ($leadId && ! DB::table('leads')->where('id', $leadId)->exists()) {
            $leadId = null;
        }

        if ($personId && ! DB::table('persons')->where('id', $personId)->exists()) {
            $personId = null;
        }

        $next = null;

        if (! $errors) {
            $next = ReminderSchedule::next($rule, CarbonImmutable::now(ReminderSchedule::timezone()));

            if (! $next) {
                $errors['starts_on'] = $rule['repeat'] === 'none'
                    ? 'That time has already passed. Pick a time in the future.'
                    : 'This repeat has no time left in the future (check the start, the days and the end).';
            }
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return [[
            'title' => $title,
            'note' => $note !== '' ? $note : null,
            'lead_id' => $leadId,
            'person_id' => $personId,
            'repeat' => $rule['repeat'],
            'every' => $rule['every'],
            'days' => $rule['repeat'] === 'weekly' ? json_encode($rule['days']) : null,
            'times' => json_encode($rule['times']),
            'starts_on' => $rule['starts_on'],
            'ends' => $rule['ends'],
            'ends_on' => $rule['ends_on'],
            'ends_after' => $rule['ends_after'],
        ], $next];
    }

    // =========================================================================
    // Ringing
    // =========================================================================

    /** Rings what is due for this user, then returns everything ringing (oldest first). */
    public function due(int $userId): Collection
    {
        if (! self::ready()) {
            return collect();
        }

        $now = CarbonImmutable::now('UTC');
        $nowSql = $now->toDateTimeString();

        $rows = DB::table('txn_reminders')
            ->where('user_id', $userId)
            ->whereNull('done_at')
            ->where(fn ($q) => $q->where('next_at', '<=', $nowSql)->orWhere('snooze_at', '<=', $nowSql))
            ->get();

        foreach ($rows as $row) {
            $this->ring($row, $now);
        }

        return DB::table('txn_reminders')->where('user_id', $userId)->whereNull('done_at')->whereNotNull('ringing_at')
            ->orderBy('ringing_at')->get();
    }

    private function ring(object $row, CarbonImmutable $now): void
    {
        $nowSql = $now->toDateTimeString();
        $changes = ['last_rang_at' => $nowSql, 'updated_at' => $nowSql];
        $rangAt = null;

        if ($row->snooze_at && $row->snooze_at <= $nowSql) {
            $rangAt = $row->snooze_at;
            $changes['snooze_at'] = null;
        }

        if ($row->next_at && $row->next_at <= $nowSql) {
            $rangAt = max((string) $rangAt, (string) $row->next_at);
            // The next time after now: times missed while Krayin was closed ring as this one.
            $next = ReminderSchedule::next(self::rule($row), $now);
            $changes['next_at'] = $next?->utc()->toDateTimeString();
        }

        if (! $rangAt) {
            return;
        }

        $changes['ringing_at'] = $rangAt;

        // Only if nobody rang it in the meantime (another open page).
        $updated = DB::table('txn_reminders')
            ->where('id', $row->id)
            ->where(fn ($q) => $row->next_at === null ? $q->whereNull('next_at') : $q->where('next_at', $row->next_at))
            ->where(fn ($q) => $row->snooze_at === null ? $q->whereNull('snooze_at') : $q->where('snooze_at', $row->snooze_at))
            ->update($changes + ['rang_count' => DB::raw('rang_count + 1')]);

        if ($updated) {
            Notifications::send([$row->user_id], 'reminder', $row->title, $row->note ? mb_strimwidth($row->note, 0, 300, '…') : ReminderSchedule::describe(self::rule($row)), null, $this->link($row)['url'] ?? route('admin.reminders.index'));
        }
    }

    /** Rings again in $minutes (one of the steps, default 10). */
    public function snooze(int $userId, int $id, int $minutes): ?CarbonImmutable
    {
        $minutes = max(1, min(1440, $minutes ?: self::DEFAULT_SNOOZE));
        $at = CarbonImmutable::now('UTC')->addMinutes($minutes);

        $updated = DB::table('txn_reminders')->where('user_id', $userId)->where('id', $id)->whereNull('done_at')
            ->update(['ringing_at' => null, 'snooze_at' => $at->toDateTimeString(), 'updated_at' => now()]);

        return $updated ? $at : null;
    }

    /**
     * Done. Ringing (or snoozed): handled; a one-time reminder is finished, a
     * repeating one waits for its next time. Not rung yet: a one-time reminder
     * is finished early; a repeating one skips its next time.
     */
    public function done(int $userId, int $id): bool
    {
        $row = $this->find($userId, $id);

        if (! $row || $row->done_at) {
            return false;
        }

        $next = $row->next_at;

        if ($row->repeat === 'none') {
            $next = null;
        } elseif (! $row->ringing_at && ! $row->snooze_at && $row->next_at) {
            $next = ReminderSchedule::next(self::rule($row), CarbonImmutable::parse($row->next_at, 'UTC'))?->utc()->toDateTimeString();
        }

        DB::table('txn_reminders')->where('id', $id)->update([
            'ringing_at' => null,
            'snooze_at' => null,
            'next_at' => $next,
            'done_at' => $next ? null : now(),
            'updated_at' => now(),
        ]);

        return true;
    }

    /** Ends a reminder now (a series stops repeating). */
    public function stop(int $userId, int $id): bool
    {
        return DB::table('txn_reminders')->where('user_id', $userId)->where('id', $id)
            ->update(['next_at' => null, 'snooze_at' => null, 'ringing_at' => null, 'done_at' => now(), 'updated_at' => now()]) > 0;
    }

    public function delete(int $userId, int $id): bool
    {
        return DB::table('txn_reminders')->where('user_id', $userId)->where('id', $id)->delete() > 0;
    }

    // =========================================================================
    // For the page, the popup and the cards
    // =========================================================================

    /**
     * A row as the page and the popup show it.
     *
     * @return array{id: int, title: string, note: ?string, repeating: bool, summary: string, next: ?string, next_label: ?string, ringing: bool, ring_label: ?string, ring_ago: ?string, snoozed: ?string, done: bool, link: ?array, sort: string}
     */
    public function present(object $row): array
    {
        $tz = ReminderSchedule::timezone();
        $at = fn ($utc) => $utc ? CarbonImmutable::parse($utc, 'UTC')->setTimezone($tz) : null;
        $next = $at($row->next_at);
        $snooze = $at($row->snooze_at);
        $ringing = $at($row->ringing_at);
        $comes = collect([$next, $snooze])->filter()->sort()->first();

        return [
            'id' => (int) $row->id,
            'title' => (string) $row->title,
            'note' => $row->note,
            'repeating' => $row->repeat !== 'none',
            'summary' => ReminderSchedule::describe(self::rule($row)),
            'next' => $comes?->toIso8601String(),
            'next_label' => $comes ? ReminderSchedule::label($comes) : null,
            'next_day' => $comes?->toDateString(),
            'next_time' => $comes?->format('g:i'),
            'next_meridiem' => $comes?->format('A'),
            'ringing' => (bool) $ringing,
            'ring_label' => $ringing ? ReminderSchedule::label($ringing) : null,
            'ring_ago' => $ringing ? $ringing->diffForHumans() : null,
            'snoozed' => $snooze ? $snooze->format('g:i A') : null,
            'done' => (bool) $row->done_at,
            'done_label' => $row->done_at ? ReminderSchedule::label($at($row->done_at)) : null,
            'link' => $this->link($row),
            'sort' => $comes?->toIso8601String() ?? '9999',
        ];
    }

    /** The lead or contact it is about: [url, label, kind], or null. */
    public function link(object $row): ?array
    {
        if ($row->lead_id && ($title = DB::table('leads')->where('id', $row->lead_id)->value('title'))) {
            return ['url' => route('admin.leads.view', $row->lead_id), 'label' => preg_replace('/\s*\[TXN-[^\]]*\]\s*/', ' ', (string) $title), 'kind' => 'Lead'];
        }

        if ($row->person_id && ($name = DB::table('persons')->where('id', $row->person_id)->value('name'))) {
            return ['url' => route('admin.contacts.persons.view', $row->person_id), 'label' => (string) $name, 'kind' => 'Contact'];
        }

        return null;
    }
}
