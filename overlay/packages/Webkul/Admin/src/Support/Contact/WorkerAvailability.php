<?php

namespace Webkul\Admin\Support\Contact;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Webkul\Admin\Models\ScheduleOverride;
use Webkul\Admin\Models\Worker;
use Webkul\Admin\Models\WorkerScheduleSetting;

/**
 * The one place that decides when a worker works. Used by the slot finder,
 * the schedule page, the schedule checker and every manual booking.
 *
 * A worker's working windows on a day, in order of precedence:
 *  1. The worker's own "changed hours" for that date (schedule_overrides with
 *     a worker_id): replaces everything else, even a company holiday, so a
 *     worker can be put on a Saturday or a holiday on purpose.
 *  2. A company holiday (one date, a date range, or the same date every year):
 *     nobody works.
 *  3. The worker's weekly hours, or the company hours when the worker has
 *     none of their own. A day can have several windows (breaks).
 *  4. Company "special hours" for that date (schedule_overrides without a
 *     worker): everyone's windows are cut to those hours (e.g. close at 1 PM).
 * Time off is taken out of slots afterwards (it is not part of the windows,
 * so the schedule page can still show it separately).
 *
 * Hours are stored as {isoDay: [[start, end], ...]} with "HH:MM" strings.
 * The older {isoDay: [start, end]} form is still read.
 *
 * Workers can be a Worker model or the array the slot finder builds
 * (id, work_hours, slot_times, time_off: [{start_date, end_date, start_time, end_time}]).
 */
final class WorkerAvailability
{
    private ?array $companyHours = null;

    private ?array $holidays = null;

    /** "Y-m-d" => [[start, end], ...] */
    private ?array $companySpecial = null;

    /** worker_id => ["Y-m-d" => ['ranges' => [...], 'note' => ...]] */
    private ?array $workerOverrides = null;

    public function __construct(private ?string $timezone = null)
    {
        $this->timezone ??= config('slot_finder.timezone');
    }

    // =========================================================================
    // Public questions
    // =========================================================================

    /**
     * Is the worker still free for a visit starting at $start (any time zone)?
     * Active worker and no open visit overlapping that hour in Krayin. Used
     * before offering a time again (follow-ups) and by the booking safety net.
     */
    public function slotFree(int $workerId, CarbonImmutable $start, ?int $ignoreActivityId = null): bool
    {
        if (! $workerId || ! Worker::query()->whereKey($workerId)->where('is_active', true)->exists()) {
            return false;
        }

        $start = $start->setTimezone($this->timezone);
        $end = $start->addMinutes((int) config('slot_finder.visit_minutes', 60));

        return ! \Illuminate\Support\Facades\DB::table('activities as a')
            ->join('activity_workers as w', 'w.activity_id', '=', 'a.id')
            ->where('w.worker_id', $workerId)
            ->where('a.is_done', 0)
            ->when($ignoreActivityId, fn ($q) => $q->where('a.id', '!=', $ignoreActivityId))
            ->where('a.schedule_from', '<', $end->format('Y-m-d H:i:s'))
            ->where('a.schedule_to', '>', $start->format('Y-m-d H:i:s'))
            ->exists();
    }

    /**
     * Everything the schedule page needs for one day:
     *  windows: [[start, end], ...] "HH:MM" after holidays and overrides;
     *  holiday: ['name' => ...] or null; changed: worker override or null;
     *  special: company special hours or null;
     *  source: 'changed' | 'holiday' | 'worker' | 'company'.
     */
    public function day(Worker|array $worker, CarbonImmutable $day): array
    {
        $data = $this->workerData($worker);
        $date = $day->toDateString();
        $changed = $this->workerOverrides()[$data['id']][$date] ?? null;

        if ($changed) {
            return [
                'windows' => $changed['ranges'],
                'holiday' => null,
                'changed' => $changed,
                'special' => null,
                'source' => 'changed',
            ];
        }

        $holiday = $this->holidayOn($day);

        if ($holiday) {
            return ['windows' => [], 'holiday' => $holiday, 'changed' => null, 'special' => null, 'source' => 'holiday'];
        }

        $own = self::normalizeWeek($data['work_hours'] ?? []);
        $week = $own ?: $this->companyHours();
        $windows = $week[$day->dayOfWeekIso] ?? [];
        $special = $this->companySpecial()[$date] ?? null;

        if ($special) {
            $windows = self::intersect($windows, $special['ranges']);
        }

        return [
            'windows' => $windows,
            'holiday' => null,
            'changed' => null,
            'special' => $special,
            'source' => $own ? 'worker' : 'company',
        ];
    }

    /** Working windows ([[start, end], ...] "HH:MM") on a day. */
    public function windows(Worker|array $worker, CarbonImmutable $day): array
    {
        return $this->day($worker, $day)['windows'];
    }

    /**
     * The slot start times ("HH:MM") a customer could be offered on a day:
     * the worker's slot choice for that weekday (all company slot times when
     * none is chosen), the whole visit inside a working window, and not during
     * time off. Bookings are not looked at here.
     */
    public function slotTimes(Worker|array $worker, CarbonImmutable $day, ?int $visitMinutes = null): array
    {
        $data = $this->workerData($worker);
        $visitMinutes ??= (int) config('slot_finder.visit_minutes');
        $windows = $this->windows($data, $day);

        if (! $windows) {
            return [];
        }

        $times = config('slot_finder.slot_times', []);
        $chosen = self::normalizeSlotChoice($data['slot_times'] ?? [])[$day->dayOfWeekIso] ?? null;

        // A worker override for the date lists hours only: every slot that fits.
        if ($chosen !== null && ! $this->day($data, $day)['changed']) {
            $times = array_values(array_intersect($times, $chosen));
        }

        $open = [];

        foreach ($times as $time) {
            $start = $this->at($day, $time);
            $end = $start->addMinutes($visitMinutes);

            if ($this->insideWindows($windows, $day, $start, $end) && ! $this->onTimeOff($data, $start, $end)) {
                $open[] = $time;
            }
        }

        return $open;
    }

    /** Is [$start, $end) inside the worker's working windows (may span several days)? */
    public function isWorking(Worker|array $worker, CarbonImmutable $start, CarbonImmutable $end): bool
    {
        $data = $this->workerData($worker);

        if (! $start->isSameDay($end) && ! $end->eq($end->startOfDay())) {
            return false;
        }

        $day = $start->startOfDay();

        return $this->insideWindows($this->windows($data, $day), $day, $start, $end);
    }

    /** Does [$start, $end) touch any of the worker's time off? */
    public function onTimeOff(Worker|array $worker, CarbonImmutable $start, CarbonImmutable $end): bool
    {
        $data = $this->workerData($worker);

        for ($day = $start->startOfDay(); $day->lt($end); $day = $day->addDay()) {
            $date = $day->toDateString();

            foreach ($data['time_off'] ?? [] as $entry) {
                if ($date < $entry['start_date'] || $date > $entry['end_date']) {
                    continue;
                }

                if (! $entry['start_time'] || ! $entry['end_time']) {
                    return true;
                }

                if ($start->lt($this->at($day, $entry['end_time'])) && $this->at($day, $entry['start_time'])->lt($end)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Why a time can't be booked, in plain words, or null when it can:
     * "Company holiday: Christmas", "Outside work hours (9:00 AM – 1:00 PM)",
     * "Day off", "Time off".
     */
    public function problem(Worker|array $worker, CarbonImmutable $start, CarbonImmutable $end): ?string
    {
        $data = $this->workerData($worker);
        $info = $this->day($data, $start->startOfDay());

        if ($info['holiday']) {
            return 'Company holiday: '.$info['holiday']['name'];
        }

        if (! $info['windows']) {
            return 'Day off';
        }

        if (! $this->isWorking($data, $start, $end)) {
            return 'Outside work hours ('.self::describe($info['windows']).')';
        }

        if ($this->onTimeOff($data, $start, $end)) {
            return 'Time off';
        }

        return null;
    }

    /** The company holiday on a day: ['name' => ..., 'date' => ...] or null. */
    public function holidayOn(CarbonImmutable $day): ?array
    {
        $date = $day->toDateString();
        $monthDay = $day->format('m-d');

        foreach ($this->holidays() as $holiday) {
            $from = $holiday['date'];
            $to = $holiday['end_date'] ?: $from;

            if (! empty($holiday['yearly'])) {
                $fromMd = substr($from, 5);
                $toMd = substr($to, 5);
                $hit = $fromMd <= $toMd
                    ? ($monthDay >= $fromMd && $monthDay <= $toMd)
                    : ($monthDay >= $fromMd || $monthDay <= $toMd); // over New Year

                if ($hit && $date >= $from) {
                    return $holiday;
                }

                continue;
            }

            if ($date >= $from && $date <= $to) {
                return $holiday;
            }
        }

        return null;
    }

    // =========================================================================
    // Formats
    // =========================================================================

    /**
     * {isoDay: [[start, end], ...]} from either stored form, sorted, empty
     * days dropped.
     */
    public static function normalizeWeek(?array $week): array
    {
        $normalized = [];

        foreach ($week ?? [] as $day => $value) {
            $ranges = self::normalizeRanges($value);

            if ($ranges) {
                $normalized[(int) $day] = $ranges;
            }
        }

        ksort($normalized);

        return $normalized;
    }

    /** [[start, end], ...] from [start, end], [[start, end], ...] or [{start, end}, ...]. */
    public static function normalizeRanges(mixed $value): array
    {
        if (! is_array($value) || ! $value) {
            return [];
        }

        $first = reset($value);

        if (is_string($first)) {
            $value = [$value];
        } elseif (isset($value['start']) || isset($value['end'])) {
            $value = [$value];
        }

        $ranges = [];

        foreach ($value as $range) {
            $start = is_array($range) ? ($range['start'] ?? $range[0] ?? null) : null;
            $end = is_array($range) ? ($range['end'] ?? $range[1] ?? null) : null;

            if (is_string($start) && is_string($end) && $start !== '' && $end !== '' && $start < $end) {
                $ranges[] = [substr($start, 0, 5), substr($end, 0, 5)];
            }
        }

        usort($ranges, fn ($a, $b) => $a[0] <=> $b[0]);

        return $ranges;
    }

    /** {isoDay: ["HH:MM", ...]} — only days with a choice are listed. */
    public static function normalizeSlotChoice(?array $choice): array
    {
        $normalized = [];

        foreach ($choice ?? [] as $day => $times) {
            if (is_array($times)) {
                $normalized[(int) $day] = array_values(array_unique(array_map(fn ($time) => substr((string) $time, 0, 5), $times)));
            }
        }

        return $normalized;
    }

    /** "9:00 AM – 12:00 PM, 1:00 PM – 6:00 PM" */
    public static function describe(array $ranges): string
    {
        $clock = fn (string $time) => CarbonImmutable::createFromFormat('H:i', $time)->format('g:i A');

        return collect($ranges)
            ->map(fn ($range) => $clock($range[0]).' – '.$clock($range[1]))
            ->implode(', ') ?: 'Day off';
    }

    /** Overlap of two sets of windows. */
    public static function intersect(array $a, array $b): array
    {
        $result = [];

        foreach ($a as [$aStart, $aEnd]) {
            foreach ($b as [$bStart, $bEnd]) {
                $start = max($aStart, $bStart);
                $end = min($aEnd, $bEnd);

                if ($start < $end) {
                    $result[] = [$start, $end];
                }
            }
        }

        usort($result, fn ($x, $y) => $x[0] <=> $y[0]);

        return $result;
    }

    // =========================================================================
    // Loading
    // =========================================================================

    /** The array form of a worker (models are converted once per call). */
    public function workerData(Worker|array $worker): array
    {
        if (is_array($worker)) {
            return $worker;
        }

        return [
            'id' => $worker->id,
            'work_hours' => $worker->work_hours ?? [],
            'slot_times' => $worker->slot_times ?? [],
            'time_off' => $worker->timeOffs->map(fn ($entry) => [
                'start_date' => $entry->start_date->toDateString(),
                'end_date' => $entry->end_date->toDateString(),
                'start_time' => $entry->start_time ? substr($entry->start_time, 0, 5) : null,
                'end_time' => $entry->end_time ? substr($entry->end_time, 0, 5) : null,
            ])->all(),
        ];
    }

    private function companyHours(): array
    {
        if ($this->companyHours === null) {
            $this->loadSettings();
        }

        return $this->companyHours;
    }

    private function holidays(): array
    {
        if ($this->holidays === null) {
            $this->loadSettings();
        }

        return $this->holidays;
    }

    private function loadSettings(): void
    {
        $settings = WorkerScheduleSetting::query()->find(1);

        $this->companyHours = self::normalizeWeek($settings?->default_work_hours ?? config('slot_finder.default_work_hours', []));
        $this->holidays = collect($settings?->holidays ?? [])
            ->filter(fn ($holiday) => filled($holiday['date'] ?? null))
            ->map(fn ($holiday) => [
                'date' => $holiday['date'],
                'end_date' => $holiday['end_date'] ?? null,
                'yearly' => (bool) ($holiday['yearly'] ?? false),
                'name' => ($holiday['name'] ?? '') ?: 'Company holiday',
            ])
            ->values()
            ->all();
    }

    private function companySpecial(): array
    {
        if ($this->companySpecial === null) {
            $this->loadOverrides();
        }

        return $this->companySpecial;
    }

    private function workerOverrides(): array
    {
        if ($this->workerOverrides === null) {
            $this->loadOverrides();
        }

        return $this->workerOverrides;
    }

    /** All date overrides (a small table: one row per changed day). */
    private function loadOverrides(): void
    {
        $this->companySpecial = [];
        $this->workerOverrides = [];

        foreach (ScheduleOverride::query()->get() as $row) {
            $entry = [
                'id' => $row->id,
                'ranges' => self::normalizeRanges($row->ranges ?? []),
                'note' => $row->note,
            ];

            if ($row->worker_id) {
                $this->workerOverrides[$row->worker_id][$row->date->toDateString()] = $entry;
            } else {
                $this->companySpecial[$row->date->toDateString()] = $entry;
            }
        }
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    private function insideWindows(array $windows, CarbonImmutable $day, CarbonImmutable $start, CarbonImmutable $end): bool
    {
        foreach ($windows as [$from, $to]) {
            if ($start->gte($this->at($day, $from)) && $end->lte($this->at($day, $to))) {
                return true;
            }
        }

        return false;
    }

    private function at(CarbonImmutable $day, string $time): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d H:i', $day->toDateString().' '.substr($time, 0, 5), $this->timezone);
    }
}
