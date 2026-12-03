<?php

namespace Webkul\Admin\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Webkul\Admin\Support\BulkEmail\BulkSender;

/**
 * One batch of a bulk email send (Support\BulkEmail\BulkSender::batch()):
 * sends up to bulk_mail.per_minute emails, then queues itself again a
 * minute later until the send is done. "database" connection, queue
 * "default" (krayin-queue worker; follow-ups on "txn-schedule" go first).
 */
class SendBulkEmails implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 280;

    /** $token: the send's job chain (an older chain's job does nothing). */
    public function __construct(public int $sendId, public ?string $token = null) {}

    public function handle(BulkSender $sender): void
    {
        $sender->batch($this->sendId, $this->token);
    }
}
