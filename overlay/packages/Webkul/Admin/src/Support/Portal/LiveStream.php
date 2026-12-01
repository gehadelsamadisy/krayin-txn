<?php

namespace Webkul\Admin\Support\Portal;

use Closure;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A page that shows new messages the moment they arrive (server-sent events,
 * as Leads > Yelp messages): the page keeps one connection open; this checks
 * a cheap marker twice a second and sends "update" when it changed. Closed
 * after $seconds ("bye"); the browser reconnects by itself.
 *
 * $state: fn () => ['version' => string, ...anything else the page wants, e.g. unread counts].
 */
final class LiveStream
{
    public static function response(Closure $state, int $seconds): StreamedResponse
    {
        return response()->stream(function () use ($state, $seconds) {
            @set_time_limit($seconds + 30);

            if (! app()->runningInConsole()) {
                while (ob_get_level() > 0) {
                    @ob_end_flush();
                }
            }

            $send = function (string $text) {
                echo $text;

                if (! app()->runningInConsole()) {
                    @flush();
                }
            };

            $current = $state();
            $send("retry: 2000\nevent: ready\ndata: ".json_encode($current)."\n\n");

            $until = microtime(true) + $seconds;
            $beat = microtime(true);

            while (microtime(true) < $until) {
                if (connection_aborted()) {
                    return;
                }

                usleep(500000);
                $now = $state();

                if ($now['version'] !== $current['version']) {
                    $current = $now;
                    $send("event: update\ndata: ".json_encode($now)."\n\n");
                    $beat = microtime(true);
                } elseif (microtime(true) - $beat >= 15) {
                    $send(": still here\n\n");
                    $beat = microtime(true);
                }
            }

            $send("event: bye\ndata: {}\n\n");
        }, 200, [
            'Content-Type' => 'text/event-stream',
            'Cache-Control' => 'no-cache, no-transform',
            'X-Accel-Buffering' => 'no',
        ]);
    }
}
