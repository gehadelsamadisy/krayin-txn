<?php

namespace Webkul\Admin\Http\Controllers\Lead;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use RuntimeException;
use Throwable;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\Admin\Support\Contact\LeadCsvImportService;
use Webkul\Admin\Support\Contact\LeadDbImportService;
use Webkul\Admin\Support\Contact\LeadRecheckRun;
use Webkul\Admin\Support\Contact\LeadStageService;
use Webkul\Admin\Support\Contact\LeadTriageService;
use Webkul\Admin\Support\Contact\PipelineEvents;
use Webkul\Admin\Support\Contact\StageRoles;
use Webkul\Lead\Models\Lead;

/**
 * "Re-check lead" (lead page) and "Check new leads" (leads list): run the
 * lead check (LeadTriageService). Same as `php artisan txn:triage-leads`.
 * "Import leads (CSV)" (leads list): LeadCsvImportService.
 * "Import from lead database" (leads list): LeadDbImportService.
 */
class LeadTriageController extends Controller
{
    public function check(int $id, LeadTriageService $triage): RedirectResponse
    {
        $result = $triage->check(Lead::findOrFail($id));

        // Toasts don't wrap: the full reason is in the lead's Next Action field.
        return back()->with('success', $result['review']
            ? 'Lead checked: needs review. The reason is under the lead title.'
            : 'Lead checked: '.strtok($result['next_action'], '(').'.');
    }

    /**
     * "Check new leads" (leads list): every lead in Raw Lead or Needs Review,
     * checked in the background (LeadRecheckRun) so the page answers at once.
     */
    public function checkNew(): RedirectResponse
    {
        return $this->checkAll('new', [LeadStageService::RAW_LEAD, LeadStageService::NEEDS_REVIEW], 'new leads');
    }

    /** "Re-check all" (Human Review Needed): every lead in Needs Review, in the background. */
    public function checkReview(): RedirectResponse
    {
        return $this->checkAll('review', [LeadStageService::NEEDS_REVIEW], 'leads in Needs Review');
    }

    private function checkAll(string $kind, array $roles, string $what): RedirectResponse
    {
        if (LeadRecheckRun::running($kind)) {
            return back()->with('warning', "A check of the {$what} is already running. Refresh the page to see how far it is.");
        }

        $ids = Lead::query()
            ->whereIn('lead_pipeline_stage_id', app(StageRoles::class)->stageIds($roles))
            ->orderBy('id')->pluck('id')->all();

        if (! $ids) {
            return back()->with('success', "No {$what} to check.");
        }

        $by = auth()->guard('user')->user()?->name;
        LeadRecheckRun::start($kind, $ids, $by);

        $count = count($ids);
        PipelineEvents::record('leads_checked', "Started checking {$count} {$what} in the background".($by ? " ({$by})" : ''), ['checked' => $count, 'kind' => $kind]);

        return back()->with('success', "Checking {$count} {$what} in the background. Refresh the page in a minute to see the results.");
    }

    /** Upserts the leads in the chosen CSV file; the result is shown above the leads list. */
    public function import(Request $request, LeadCsvImportService $import): RedirectResponse
    {
        $file = $request->file('file');

        if (! $file || ! $file->isValid()) {
            return back()->with('error', 'Choose a CSV file to import.');
        }

        $name = $file->getClientOriginalName();

        if (strtolower($file->getClientOriginalExtension()) !== 'csv' || $file->getSize() > 5 * 1024 * 1024) {
            return back()->with('error', "{$name} is not a CSV file of 5 MB or less.");
        }

        try {
            $result = $import->import($file->getRealPath());
        } catch (RuntimeException $exception) {
            $result = ['errors' => [$exception->getMessage()], 'stopped' => true];
        }

        $result['file'] = $name;

        if ($result['errors']) {
            return back()->with('lead_import', $result)->with('error', "{$name}: nothing imported. See the problems above the leads.");
        }

        return back()->with('lead_import', $result)
            ->with('success', "Leads imported: {$result['created']} new, {$result['updated']} updated, {$result['unchanged']} unchanged.");
    }

    /** Leads received in the last 48 hours, from the lead database (MySQL). Skipped leads are in laravel.log. */
    public function importDb(LeadDbImportService $import): RedirectResponse
    {
        try {
            $result = $import->importRecent(48);
        } catch (Throwable $exception) {
            report($exception);

            return back()->with('error', 'Import from the lead database failed: '.$exception->getMessage());
        }

        $message = "Lead database (last 48 h): {$result['created']} new, {$result['updated']} updated, {$result['unchanged']} unchanged";
        $message .= $result['skipped'] ? ", {$result['skipped']} skipped (see laravel.log)." : '.';

        if ($result['check_left']) {
            $message .= " {$result['check_left']} not checked yet: press Check new leads.";
        }

        return back()->with('success', $message);
    }
}
