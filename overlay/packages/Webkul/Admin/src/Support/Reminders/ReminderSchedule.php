<?php

namespace Webkul\Admin\Support\Reminders;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Generator;

/**
 * When a reminder rings: its repeat rule worked out in the company time zone
 * (slot_finder.timezone). Pure logic, no database.
 *
 * A rule (one txn_reminders row, or the composer's input):
 *   repeat      none | daily | weekly | monthly | yearly
 *   every       1–99: every N days / weeks / months / years
 *   days        weekly: ISO weekdays 1 (Mon) … 7 (Sun)
 *   times       one or more "HH:MM" per day
 *   starts_on   "Y-m-d", the first day (for "none" the only day)
 *   ends        never | on | after;  ends_on "Y-m-d";  ends_after N occurrences
 *
 * Monthly on the 31st rings on the last day of shorter months; yearly on
 * Feb 29 rings on Feb 28 in other years. Occurrences are counted from the
 * start, so "after 10 times" means the first 10 times of the series, whether
 * they rang or were missed.
 */
final class ReminderSchedule
{
    public const REPEATS = ['none' => 'Once', 'daily' => 'Daily', 'weekly' => 'Weekly', 'monthly' => 'Monthly', 'yearly' => 'Yearly'];

    public const DAYS = [1 => 'Mon', 2 => 'Tue', 3 => 'Wed', 4 => 'Thu', 5 => 'Fri', 6 => 'Sat', 7 => 'Sun'];

    public const ENDS = ['never' => 'Never', 'on' => 'On a date', 'after' => 'After a number of times'];

    /** How far ahead a series is searched (about 12 years). */
    private const HORIZON_DAYS = 4400;

    public static function timezone(): string
    {
        return (string) config('slot_finder.timezone', 'America/Chicago');
    }

    /** The first occurrence strictly after $after, or null when the series is over. */
    public static function next(array $rule, CarbonImmutable $after): ?CarbonImmutable
    {
        $after = $after->setTimezone(self::timezone());

        foreach (self::walk($rule) as $at) {
            if ($at->greaterThan($after)) {
                return $at;
            }
        }

        return null;
    }

    /** The next $count occurrences after $after. */
    public static function upcoming(array $rule, CarbonImmutable $after, int $count): array
    {
        $after = $after->setTimezone(self::timezone());
        $found = [];

        foreach (self::walk($rule) as $at) {
            if ($at->greaterThan($after)) {
                $found[] = $at;

                if (count($found) >= $count) {
                    break;
                }
            }
        }

        return $found;
    }

    /** Clean rule: known repeat, every ≥ 1, weekdays 1–7, times "HH:MM" sorted, ends known. */
    public static function normalize(array $rule): array
    {
        $repeat = isset(self::REPEATS[$rule['repeat'] ?? '']) ? (string) $rule['repeat'] : 'none';
        $days = array_values(array_unique(array_filter(array_map('intval', (array) ($rule['days'] ?? [])), fn ($d) => $d >= 1 && $d <= 7)));
        sort($days);
        $times = array_values(array_unique(array_filter(array_map(fn ($t) => self::time((string) $t), (array) ($rule['times'] ?? [])))));
        sort($times);
        $ends = isset(self::ENDS[$rule['ends'] ?? '']) ? (string) $rule['ends'] : 'never';

        return [
            'repeat' => $repeat,
            'every' => max(1, min(99, (int) ($rule['every'] ?? 1))),
            'days' => $days,
            'times' => $times,
            'starts_on' => (string) ($rule['starts_on'] ?? ''),
            'ends' => $repeat === 'none' ? 'never' : $ends,
            'ends_on' => $ends === 'on' ? ($rule['ends_on'] ?? null) : null,
            'ends_after' => $ends === 'after' ? max(1, (int) ($rule['ends_after'] ?? 1)) : null,
        ];
    }

    /** "9:00", "09:00", "9:00:00" -> "09:00"; anything else -> null. */
    public static function time(string $value): ?string
    {
        if (! preg_match('/^(\d{1,2}):(\d{2})(:\d{2})?$/', trim($value), $m) || (int) $m[1] > 23 || (int) $m[2] > 59) {
            return null;
        }

        return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
    }

    /** Every occurrence of the series in order, in the company time zone. */
    private static function walk(array $rule): Generator
    {
        $rule = self::normalize($rule);
        $tz = self::timezone();

        if (! $rule['times'] || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $rule['starts_on']) || ($rule['repeat'] === 'weekly' && ! $rule['days'])) {
            return;
        }

        $start = CarbonImmutable::parse($rule['starts_on'], $tz)->startOfDay();
        $endOn = $rule['ends_on'] && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $rule['ends_on'])
            ? CarbonImmutable::parse($rule['ends_on'], $tz)->endOfDay() : null;
        $limit = $rule['ends_after'];
        $count = 0;
        $span = $rule['repeat'] === 'none' ? 1 : self::HORIZON_DAYS;

        for ($i = 0; $i < $span; $i++) {
            $day = $start->addDays($i);

            if ($endOn && $day->greaterThan($endOn)) {
                return;
            }

            if (! self::matches($rule, $day, $start)) {
                continue;
            }

            foreach ($rule['times'] as $time) {
                [$h, $m] = array_map('intval', explode(':', $time));
                $at = $day->setTime($h, $m);

                if ($endOn && $at->greaterThan($endOn)) {
                    return;
                }

                yield $at;

                if ($limit && ++$count >= $limit) {
                    return;
                }
            }
        }
    }

    private static function matches(array $r, CarbonImmutable $day, CarbonImmutable $start): bool
    {
        $every = $r['every'];
        $days = fn (CarbonImmutable $a, CarbonImmutable $b) => (int) round(abs($a->diffInDays($b, true)));

        return match ($r['repeat']) {
            'none' => $day->isSameDay($start),
            'daily' => $days($start, $day) % $every === 0,
            'weekly' => in_array($day->dayOfWeekIso, $r['days'], true)
                && intdiv($days($start->startOfWeek(CarbonInterface::MONDAY), $day->startOfWeek(CarbonInterface::MONDAY)), 7) % $every === 0,
            'monthly' => $day->day === min($start->day, $day->daysInMonth)
                && (($day->year - $start->year) * 12 + $day->month - $start->month) % $every === 0,
            'yearly' => $day->month === $start->month && $day->day === min($start->day, $day->daysInMonth)
                && ($day->year - $start->year) % $every === 0,
            default => false,
        };
    }

    // =========================================================================
    // Words
    // =========================================================================

    /** "Every Mon, Wed and Fri at 9:00 AM and 3:00 PM, until Jan 31, 2027". */
    public static function describe(array $rule): string
    {
        $r = self::normalize($rule);
        $tz = self::timezone();
        $start = preg_match('/^\d{4}-\d{2}-\d{2}$/', $r['starts_on']) ? CarbonImmutable::parse($r['starts_on'], $tz) : CarbonImmutable::now($tz);
        $times = self::join(array_map(fn ($t) => CarbonImmutable::createFromFormat('H:i', $t, $tz)->format('g:i A'), $r['times'])) ?: 'no time set';
        $n = $r['every'];
        $dayNames = array_map(fn ($d) => self::DAYS[$d], $r['days']);

        $when = match ($r['repeat']) {
            'none' => 'Once, '.$start->format('D, M j, Y'),
            'daily' => $n === 1 ? 'Every day' : "Every {$n} days",
            'weekly' => match (true) {
                $n === 1 && $r['days'] === [1, 2, 3, 4, 5] => 'Every weekday',
                $n === 1 && $r['days'] === [6, 7] => 'Every weekend',
                $n === 1 && count($r['days']) === 7 => 'Every day',
                default => ($n === 1 ? 'Every week' : "Every {$n} weeks").' on '.(self::join($dayNames) ?: 'no day chosen'),
            },
            'monthly' => ($n === 1 ? 'Every month' : "Every {$n} months").' on the '.self::ordinal($start->day),
            'yearly' => ($n === 1 ? 'Every year' : "Every {$n} years").' on '.$start->format('M j'),
            default => '',
        };

        $end = match ($r['ends']) {
            'on' => $r['ends_on'] ? ', until '.CarbonImmutable::parse($r['ends_on'], $tz)->format('M j, Y') : '',
            'after' => ', '.$r['ends_after'].' '.($r['ends_after'] === 1 ? 'time' : 'times'),
            default => '',
        };

        return "{$when} at {$times}{$end}";
    }

    /** "Today, 9:00 AM" / "Tomorrow, 9:00 AM" / "Mon, Dec 22, 9:00 AM" (adds the year when it isn't this year). */
    public static function label(CarbonImmutable $at): string
    {
        $at = $at->setTimezone(self::timezone());
        $now = CarbonImmutable::now(self::timezone());

        $day = match (true) {
            $at->isSameDay($now) => 'Today',
            $at->isSameDay($now->addDay()) => 'Tomorrow',
            $at->isSameDay($now->subDay()) => 'Yesterday',
            $at->year === $now->year => $at->format('D, M j'),
            default => $at->format('D, M j, Y'),
        };

        return $day.', '.$at->format('g:i A');
    }

    public static function ordinal(int $n): string
    {
        $suffix = in_array($n % 100, [11, 12, 13], true) ? 'th' : (['th', 'st', 'nd', 'rd'][$n % 10] ?? 'th');

        return $n.$suffix;
    }

    /** ["a"] -> "a"; ["a","b"] -> "a and b"; ["a","b","c"] -> "a, b and c". */
    public static function join(array $items): string
    {
        $items = array_values($items);

        return count($items) <= 1 ? (string) ($items[0] ?? '') : implode(', ', array_slice($items, 0, -1)).' and '.end($items);
    }
}
