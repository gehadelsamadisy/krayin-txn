<?php

namespace Webkul\Admin\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Webkul\Admin\Support\Ai\ReplyBookingEngine;

/**
 * One customer reply (Yelp, email or text) for AI reply booking, on the
 * "database" connection, queue "default" (krayin-queue worker), so the
 * intake request answers at once. Tried once: a failure becomes an admin
 * review inside the engine, never a second booking attempt.
 */
class HandleCustomerReply implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    /** @param array{channel: string, leadId: ?int, personId: ?int, text: string, ref: array} $reply */
    public function __construct(public array $reply) {}

    public function handle(ReplyBookingEngine $engine): void
    {
        $engine->handle($this->reply);
    }
}
