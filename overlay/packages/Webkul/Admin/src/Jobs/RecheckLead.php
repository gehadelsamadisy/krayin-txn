<?php

namespace Webkul\Admin\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use Throwable;
use Webkul\Admin\Support\Contact\LeadRecheckRun;
use Webkul\Admin\Support\Contact\LeadTriageService;
use Webkul\Lead\Models\Lead;

/**
 * The lead check for one lead, on the "database" connection, queue
 * "default" (krayin-queue worker). Started by "Re-check all" and "Check new
 * leads" (LeadTriageController), so the web request answers at once instead
 * of running every check itself (it used to hit the server's time limit).
 * Each job adds itself to the run's progress (LeadRecheckRun), also when the
 * check fails, so the progress line always finishes.
 */
class RecheckLead implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public function __construct(public int $leadId, public string $runKey) {}

    public function handle(LeadTriageService $triage): void
    {
        $review = null;

        try {
            if ($lead = Lead::query()->find($this->leadId)) {
                $review = (bool) $triage->check($lead)['review'];
            }
        } catch (Throwable $exception) {
            Log::warning('Lead re-check failed.', ['lead_id' => $this->leadId, 'error' => $exception->getMessage()]);
            LeadRecheckRun::tick($this->runKey, 'failed');

            return;
        }

        LeadRecheckRun::tick($this->runKey, $review === null ? 'failed' : ($review ? 'review' : 'ready'));
    }
}
