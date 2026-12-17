<?php

namespace Webkul\Admin\Http\Controllers\Lead;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\Admin\Support\Contact\PipelineEvents;
use Webkul\Admin\Support\Portal\LeadFiles;
use Webkul\Lead\Models\Lead;

/**
 * The "Files" card on a lead page (leads/files-card.blade.php): any file type,
 * from the office (here) and from the workers on the lead's visits (My work).
 *
 * Permissions (acl.php): opening a file comes with leads.view, adding and
 * deleting with leads.edit. Like the lead page itself, a user who may only
 * see some leads (Krayin's "view permission") reaches only those leads' files.
 */
class LeadFilesController extends Controller
{
    public function store(Request $request, int $id): RedirectResponse
    {
        $lead = $this->lead($id);
        $back = route('admin.leads.view', $lead->id).'#files';
        $left = LeadFiles::left($lead->id);

        if ($left <= 0) {
            return redirect()->to($back)->withErrors(['files' => 'This lead already has the most files allowed ('.LeadFiles::maxCount().'). Delete one first, or raise the limit in Settings > TXN Settings > Automation.']);
        }

        [$rules, $messages] = LeadFiles::rules($left);
        $validator = validator($request->all(), $rules, $messages);

        if ($validator->fails()) {
            return redirect()->to($back)->withErrors($validator);
        }

        $user = auth()->guard('user')->user();
        $names = [];
        foreach ($request->file('files') as $file) {
            LeadFiles::store($file, $lead->id, null, null, $user);
            $names[] = $file->getClientOriginalName();
        }

        $count = count($names);
        PipelineEvents::record('files_added', "{$user->name} added {$count} ".($count === 1 ? 'file' : 'files').' to the lead: '.mb_strimwidth(implode(', ', $names), 0, 300, '…'),
            ['user_id' => $user->id], $lead->id, $lead->person_id);

        return redirect()->to($back)->with('success', $count === 1 ? 'File added.' : "{$count} files added.");
    }

    public function show(int $fileId)
    {
        $row = $this->file($fileId);

        return LeadFiles::response($row);
    }

    public function destroy(int $fileId): RedirectResponse
    {
        $row = $this->file($fileId);
        $leadId = $row->lead_id ?: LeadFiles::leadOf((int) $row->activity_id);
        $user = auth()->guard('user')->user();

        LeadFiles::delete($row);
        PipelineEvents::record('file_deleted', "{$user->name} deleted the file ".LeadFiles::name($row).($row->uploaded_by !== $user->name ? " (added by {$row->uploaded_by})" : ''),
            ['user_id' => $user->id, 'activity_id' => $row->activity_id], $leadId, $leadId ? Lead::query()->whereKey($leadId)->value('person_id') : null);

        return redirect()->to(route('admin.leads.view', $leadId).'#files')->with('success', 'File deleted.');
    }

    /** The lead, if this user may see it (same rule as the lead page). */
    private function lead(int $id): Lead
    {
        $lead = Lead::query()->findOrFail($id);
        $userIds = bouncer()->getAuthorizedUserIds();

        abort_if($userIds && ! in_array($lead->user_id, $userIds), 403, 'This lead is not yours.');

        return $lead;
    }

    /** A file of a lead this user may see. */
    private function file(int $id): object
    {
        $row = LeadFiles::find($id) ?? abort(404);
        $leadId = $row->lead_id ?: ($row->activity_id ? LeadFiles::leadOf((int) $row->activity_id) : null);

        abort_unless($leadId, 404);
        $this->lead($leadId);

        return $row;
    }
}
