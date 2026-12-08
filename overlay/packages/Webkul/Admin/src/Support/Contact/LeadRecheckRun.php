<?php

namespace Webkul\Admin\Support\Contact;

use Illuminate\Support\Facades\Cache;
use Throwable;
use Webkul\Admin\Jobs\RecheckLead;

/**
 * A background run of the lead check over many leads ("Re-check all" on
 * Human Review Needed, "Check new leads" on the leads list): one queued
 * RecheckLead job per lead, progress in the cache (shared by the web and
 * queue containers through storage/). One run per kind at a time; a run
 * nobody finished (queue worker down) stops counting as running after
 * STALE_MINUTES.
 */
final class LeadRecheckRun
{
    private const STALE_MINUTES = 30;

    /** Queues a check for each lead; returns the run, or null when one is already running. */
    public static function start(string $kind, array $leadIds, ?string $by): ?array
    {
        if (self::running($kind)) {
            return null;
        }

        $key = 'txn.recheck.'.$kind;
        $run = ['key' => $key, 'total' => count($leadIds), 'started_at' => now()->toIso8601String(), 'by' => $by];

        Cache::put($key, $run, now()->addDay());

        foreach (['ready', 'review', 'failed'] as $count) {
            Cache::put("{$key}.{$count}", 0, now()->addDay());
        }

        foreach ($leadIds as $id) {
            RecheckLead::dispatch((int) $id, $key)->onConnection('database')->onQueue('default');
        }

        return $run;
    }

    /** One lead done: outcome ready | review | failed. */
    public static function tick(string $key, string $outcome): void
    {
        try {
            Cache::increment("{$key}.{$outcome}");
        } catch (Throwable) {
        }
    }

    /** The latest run of this kind with its counts, or null. done = ready + review + failed. */
    public static function status(string $kind): ?array
    {
        try {
            $key = 'txn.recheck.'.$kind;
            $run = Cache::get($key);

            if (! is_array($run)) {
                return null;
            }

            foreach (['ready', 'review', 'failed'] as $count) {
                $run[$count] = (int) Cache::get("{$key}.{$count}", 0);
            }

            $run['done'] = $run['ready'] + $run['review'] + $run['failed'];
            $run['finished'] = $run['done'] >= $run['total'];
            $run['stale'] = ! $run['finished'] && now()->diffInMinutes(\Carbon\Carbon::parse($run['started_at'])->toImmutable(), true) > self::STALE_MINUTES;

            return $run;
        } catch (Throwable) {
            return null;
        }
    }

    public static function running(string $kind): bool
    {
        $run = self::status($kind);

        return $run !== null && ! $run['finished'] && ! $run['stale'];
    }
}
