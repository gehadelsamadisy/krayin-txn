<?php

namespace Webkul\Admin\Http\Controllers\Lead;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;
use Throwable;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\Admin\Support\Ai\ReplyBookingEngine;
use Webkul\Admin\Support\Contact\PipelineEvents;
use Webkul\Contact\Models\Person;

/**
 * Human Review Needed (sidebar; route admin.leads.ai_reviews): what waits for
 * a person (Support\Contact\HumanReview):
 *  - new leads with a problem (stage with the Needs review role: out of area,
 *    missing service, address not found ...), with the lead check's reason;
 *  - customer replies the AI handed over (txn_ai_reviews): a chosen time, a
 *    question, details, anything unclear, or anything while the AI guard is on. Approve books the chosen
 * time in Cal.com and sends the confirmation (ReplyBookingEngine::decide);
 * "Mark handled" closes it without booking (staff answered themselves).
 */
class AiReviewsController extends Controller
{
    public function index(Request $request, ReplyBookingEngine $engine): View
    {
        $status = in_array($request->query('status'), ['pending', 'approved', 'rejected', 'all'], true) ? $request->query('status') : 'pending';
        $ready = ReplyBookingEngine::ready();

        $rows = $ready ? DB::table('txn_ai_reviews as r')
            ->leftJoin('persons as p', 'p.id', '=', 'r.person_id')
            ->leftJoin('leads as l', 'l.id', '=', 'r.lead_id')
            ->leftJoin('users as u', 'u.id', '=', 'r.decided_by')
            ->select('r.*', 'p.name as person_name', 'l.title as lead_title', 'u.name as decided_by_name')
            ->when($status !== 'all', fn ($q) => $q->where('r.status', $status))
            ->orderByRaw("r.status = 'pending' DESC")
            ->orderByDesc('r.id')
            ->limit(100)
            ->get() : collect();

        $workers = DB::table('workers')->pluck('name', 'id');

        // For each pending row: the link's open times and the details to check.
        $rows = $rows->map(function ($row) use ($engine, $workers) {
            $row->times = [];
            $row->details = [];
            $link = $row->status === 'pending' && $row->link_id ? DB::table('calcom_booking_links')->find($row->link_id) : null;

            if ($link) {
                $slotWorkers = json_decode((string) $link->slot_workers, true) ?: [];

                foreach ($engine->openTimes($link) as $slot) {
                    $row->times[$slot] = PipelineEvents::slotLabel($slot, $link->timezone).(isset($workers[$slotWorkers[$slot] ?? 0]) ? ' ('.$workers[$slotWorkers[$slot]].')' : '');
                }

                $answers = json_decode((string) $link->ai_answers, true) ?: [];
                $person = Person::query()->find($row->person_id);

                try {
                    foreach ($person ? $engine->neededDetails($link, $person) : [] as $key => $label) {
                        $row->details[$key] = ['label' => $label, 'value' => $answers[$key] ?? ''];
                    }
                } catch (Throwable) {
                }

                $row->booked = (bool) $link->ai_booked_at;
            }

            $row->ai = json_decode((string) $row->ai_result, true) ?: [];

            return $row;
        });

        return view('admin::leads.ai-reviews', [
            'rows' => $rows,
            'status' => $status,
            'ready' => $ready,
            'counts' => $ready ? DB::table('txn_ai_reviews')->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->all() : [],
            'engineOn' => \Webkul\Admin\Support\Automation\Automation::on('ai'),
            'guardOn' => (bool) config('txn.guard_ai_booking', true),
            'canDecide' => bouncer()->hasPermission('ai_reviews.decide'),
            'channels' => ReplyBookingEngine::CHANNELS,
            'problemLeads' => in_array($status, ['pending', 'all'], true) ? \Webkul\Admin\Support\Contact\HumanReview::problemLeads() : collect(),
            'recheck' => \Webkul\Admin\Support\Contact\LeadRecheckRun::status('review'),
        ]);
    }

    /** POST leads/ai-reviews/{id}/decide: decision = approve | reject, slot, details[key]. */
    public function decide(Request $request, int $id, ReplyBookingEngine $engine): RedirectResponse
    {
        abort_unless(bouncer()->hasPermission('ai_reviews.decide'), 403);

        $decision = $request->input('decision') === 'approve' ? 'approve' : 'reject';
        $fields = array_filter(array_map(fn ($value) => is_scalar($value) ? trim((string) $value) : '', (array) $request->input('details', [])), fn ($value) => $value !== '');

        $result = $engine->decide($id, $decision, auth()->guard('user')->id(), $request->input('slot') ?: null, $fields);

        return redirect()->route('admin.leads.ai_reviews')
            ->with($result['ok'] ? 'success' : 'error', $result['message']);
    }
}
