<?php

namespace Webkul\Admin\Http\Controllers\Portal;

use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\Admin\Models\Worker;
use Webkul\Admin\Support\Contact\LeadStageService;
use Webkul\Admin\Support\Contact\PipelineEvents;
use Webkul\Admin\Support\Contact\WorkerRouteService;
use Webkul\Admin\Support\Portal\LeadFiles;
use Webkul\Admin\Support\Portal\VisitThread;
use Webkul\Admin\Support\Portal\WorkerChat;
use Webkul\Admin\Support\Portal\WorkerPortal;
use Webkul\Lead\Repositories\LeadRepository;

/**
 * My work: the logged-in worker's own visits (Support\Portal\WorkerPortal).
 *
 * Every page works only on the worker linked to the logged-in user
 * (workers.user_id) and only on activities assigned to that worker (pivot or
 * worker_id). Any other activity id is 403. A login without a worker gets a
 * friendly "ask the office" page.
 *
 * Marking done and notes update the activity row directly (no
 * activity.update.* events), so Krayin workflows never email participants.
 */
class MyWorkController extends Controller
{
    /** The day: visit cards in time order. */
    public function index(Request $request): View
    {
        if (! $worker = $this->worker()) {
            return $this->notLinked();
        }

        [$day, $today, $now] = $this->day($request);

        $activities = $worker->activitiesBetween($day, $day->addDay())
            ->orderBy('schedule_from')
            ->get()
            ->values();

        return view('admin::portal.my-work.day', [
            'worker' => $worker,
            'day' => $day,
            'today' => $today,
            'cards' => WorkerPortal::visitCards($activities, $now),
        ]);
    }

    /** Monday to Sunday, one list per day. */
    public function week(Request $request): View
    {
        if (! $worker = $this->worker()) {
            return $this->notLinked();
        }

        [$day, $today, $now] = $this->day($request);
        $weekStart = $day->startOfWeek(CarbonImmutable::MONDAY);

        $activities = $worker->activitiesBetween($weekStart, $weekStart->addDays(7))
            ->orderBy('schedule_from')
            ->get()
            ->values();
        $cards = WorkerPortal::visitCards($activities, $now);

        $days = collect(range(0, 6))->map(function (int $offset) use ($weekStart, $cards) {
            $date = $weekStart->addDays($offset);

            return [
                'date' => $date,
                'cards' => $cards->filter(fn ($card) => $card['start'] && $card['start']->isSameDay($date))->values(),
            ];
        });

        return view('admin::portal.my-work.week', compact('worker', 'weekStart', 'today', 'days'));
    }

    /** The day's route on the map (same service as Workers Routes). */
    public function route(Request $request, WorkerRouteService $routes): View
    {
        if (! $worker = $this->worker()) {
            return $this->notLinked();
        }

        [$day, $today] = $this->day($request);

        return view('admin::portal.my-work.route', [
            'worker' => $worker,
            'day' => $day,
            'today' => $today,
            'route' => $routes->dayRoutes(collect([$worker]), $day)[0],
        ]);
    }

    public function show(int $id): View
    {
        if (! $worker = $this->worker()) {
            return $this->notLinked();
        }

        $activity = $this->visit($worker, $id);
        $card = WorkerPortal::visitCards(collect([$activity]))->first();

        return view('admin::portal.my-work.visit', [
            'worker' => $worker,
            'card' => $card,
            'files' => LeadFiles::forVisit($activity->id),
            'reasons' => VisitThread::problemReasons(),
            'filesLeft' => LeadFiles::left(LeadFiles::leadOf($activity->id), $activity->id),
            'maxMb' => LeadFiles::maxMb(),
        ]);
    }

    /** My work > Chat: the worker's one conversation with the office. */
    /**
     * My work > Full schedule: the worker's week as the same timetable the office sees on
     * Workers Schedules (WorkerController::scheduleData), their own visits only.
     */
    public function schedule(Request $request): View
    {
        if (! $worker = $this->worker()) {
            return $this->notLinked();
        }

        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return view('admin::portal.my-work.schedule', app(\Webkul\Admin\Http\Controllers\Contact\WorkerController::class)->scheduleData($worker, $validated['date'] ?? null));
    }

    /** My work: unread office messages for the Chat button and the new-message popup (asked every few seconds). */
    public function chatUnread(): \Illuminate\Http\JsonResponse
    {
        $worker = $this->worker();

        $data = $worker ? \Webkul\Admin\Support\Portal\UnreadCounts::forWorker($worker->id) : ['count' => 0, 'latest' => null];
        // The bell in the top bar.
        $data['notifications'] = \Webkul\Admin\Support\Portal\Notifications::unreadCount((int) auth()->guard('user')->id());

        return response()->json($data)->header('Cache-Control', 'no-store');
    }

    public function chat(Request $request): View
    {
        if (! $worker = $this->worker()) {
            return $this->notLinked();
        }

        WorkerChat::markRead($worker->id, 'worker');

        return view('admin::portal.my-work.chat', [
            'worker' => $worker,
            'messages' => WorkerChat::thread($worker->id),
            'live' => (bool) config('automation.visits.live_chat', true),
        ]);
    }

    /** A message to the office (a normal form post, or the page's own fetch: JSON back). */
    public function chatSend(Request $request)
    {
        $worker = $this->worker() ?? abort(403, 'Your login is not linked to a worker.');

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
        ], ['body.required' => 'Write a message first.']);

        $id = WorkerChat::post($worker, 'worker', trim($validated['body']), 'message', null, auth()->guard('user')->user());

        if ($request->expectsJson() || $request->ajax()) {
            return response()->json(['id' => $id]);
        }

        return redirect()->route('admin.my_work.chat')->with('success', 'Sent to the office.');
    }

    /** Live connection for the chat page and the Chat button's unread count. */
    public function chatStream()
    {
        $worker = $this->worker() ?? abort(403, 'Your login is not linked to a worker.');
        $id = $worker->id;

        return \Webkul\Admin\Support\Portal\LiveStream::response(
            fn () => ['version' => WorkerChat::version($id), 'unread' => WorkerChat::unreadForWorker($id)],
            max(0, (int) config('automation.visits.stream_seconds', 120))
        );
    }

    /** "Can't finish": a reason and a note; the office is told at once. */
    public function problem(Request $request, int $id): RedirectResponse
    {
        $worker = $this->worker() ?? abort(403, 'Your login is not linked to a worker.');
        $activity = $this->visit($worker, $id);

        if (WorkerPortal::isCancelled($activity)) {
            return redirect()->route('admin.my_work.visits.show', $activity->id)->with('warning', 'This visit was cancelled.');
        }

        $reasons = VisitThread::problemReasons();
        $validated = $request->validate([
            'reason' => ['required', 'string', \Illuminate\Validation\Rule::in($reasons)],
            'note' => [$request->input('reason') === 'Other' ? 'required' : 'nullable', 'string', 'max:2000'],
        ], [
            'reason.required' => 'Pick what happened.',
            'reason.in' => 'Pick one of the reasons.',
            'note.required' => 'Say what happened.',
        ]);

        // Also when it was marked done before: it's not done after all.
        VisitThread::reportProblem($activity, $worker, $validated['reason'], trim((string) ($validated['note'] ?? '')), auth()->guard('user')->user());

        return redirect()->to(route('admin.my_work.visits.show', $activity->id).'#chat')->with('success', 'The office has been told.');
    }

    /** Photos and any other files from the visit (several at once; camera, gallery or files on a phone). */
    public function files(Request $request, int $id): RedirectResponse
    {
        $worker = $this->worker() ?? abort(403, 'Your login is not linked to a worker.');
        $activity = $this->visit($worker, $id);
        [$leadId, $personId] = VisitThread::links((int) $activity->id);
        $left = LeadFiles::left($leadId, (int) $activity->id);
        $back = route('admin.my_work.visits.show', $activity->id).'#files';

        if (WorkerPortal::isCancelled($activity)) {
            return redirect()->to($back)->with('warning', 'This visit was cancelled.');
        }

        if ($left <= 0) {
            return redirect()->to($back)->withErrors(['files' => 'This job already has the most files allowed.']);
        }

        [$rules, $messages] = LeadFiles::rules($left);
        $validator = validator($request->all(), $rules, $messages);

        if ($validator->fails()) {
            return redirect()->to($back)->withErrors($validator);
        }

        $user = auth()->guard('user')->user();
        foreach ($request->file('files') as $file) {
            LeadFiles::store($file, $leadId, (int) $activity->id, $worker, $user);
        }

        $count = count($request->file('files'));
        PipelineEvents::record('files_added', "{$worker->name} added {$count} ".($count === 1 ? 'file' : 'files').' to '.VisitThread::visitLine(WorkerPortal::visitCards(collect([$activity]))->first()),
            ['activity_id' => $activity->id, 'worker_id' => $worker->id], $leadId, $personId);

        return redirect()->to($back)->with('success', $count === 1 ? 'File added.' : "{$count} files added.");
    }

    /** One file of the worker's own visit, or of that visit's lead. */
    public function file(int $fileId)
    {
        $worker = $this->worker() ?? abort(403, 'Your login is not linked to a worker.');
        $row = LeadFiles::find($fileId) ?? abort(404);
        abort_unless(LeadFiles::workerCanSee($worker, $row), 403, 'This file is not on your schedule.');

        return LeadFiles::response($row);
    }

    /** Deletes a file the worker added themselves. */
    public function deleteFile(Request $request, int $fileId): RedirectResponse
    {
        $worker = $this->worker() ?? abort(403, 'Your login is not linked to a worker.');
        $row = LeadFiles::find($fileId) ?? abort(404);
        abort_unless(LeadFiles::workerCanDelete($worker, $row), 403, 'You can only delete files you added.');

        LeadFiles::delete($row);
        PipelineEvents::record('file_deleted', "{$worker->name} deleted the file ".LeadFiles::name($row),
            ['activity_id' => $row->activity_id, 'worker_id' => $worker->id], $row->lead_id, $row->activity_id ? VisitThread::links((int) $row->activity_id)[1] : null);

        $visit = (int) $request->input('visit') ?: (int) $row->activity_id;

        return redirect()->to(($visit ? route('admin.my_work.visits.show', $visit) : route('admin.my_work.index')).'#files')->with('success', 'File deleted.');
    }

    /** Mark done (done = 1) or undo (done = 0). Not for cancelled visits. */
    public function done(Request $request, int $id): RedirectResponse
    {
        $worker = $this->worker() ?? abort(403, 'Your login is not linked to a worker.');
        $activity = $this->visit($worker, $id);
        $done = $request->boolean('done', true);

        if (WorkerPortal::isCancelled($activity)) {
            return redirect()->to($this->returnUrl($request, $activity))->with('warning', 'This visit was cancelled.');
        }

        $additional = WorkerPortal::additional($activity);
        $user = auth()->guard('user')->user();

        if ($done && ! empty($additional['txn']['problem'])) {
            // Done after all: the open problem is closed (kept in the history).
            $additional['txn']['problem_history'][] = $additional['txn']['problem'] + ['cleared_at' => now()->toIso8601String()];
            unset($additional['txn']['problem']);
        }

        if ($done) {
            $additional['txn']['done_at'] = now()->toIso8601String();
            $additional['txn']['done_by'] = $user->id;
            $additional['txn']['done_by_name'] = $worker->name;
        } else {
            unset($additional['txn']['done_at'], $additional['txn']['done_by'], $additional['txn']['done_by_name']);
        }

        // Straight to the row: no activity.update.* event, so no workflow emails.
        $activity->is_done = $done ? 1 : 0;
        $activity->additional = json_encode($additional, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $activity->save();

        $card = WorkerPortal::visitCards(collect([$activity]))->first();
        $what = trim(($card['customer'] ?: $card['title']).' '.($card['start'] ? $card['start']->format('D M j, g:i A') : ''));
        PipelineEvents::record(
            $done ? 'visit_done' : 'visit_reopened',
            $done ? "{$worker->name} marked the visit done: {$what}" : "{$worker->name} marked the visit not done: {$what}",
            ['activity_id' => $activity->id, 'worker_id' => $worker->id],
            $this->leadId($activity->id),
            $this->personId($activity->id),
        );

        // The visit's lead follows: Visit done (back to Appointment scheduled on undo).
        // LeadStageService logs the move in the lead's history.
        if (($leadId = $this->leadId($activity->id)) && ($lead = app(LeadRepository::class)->find($leadId))) {
            $stages = app(LeadStageService::class);
            $done ? $stages->visitDone($lead) : $stages->visitReopened($lead);
        }

        // "Thank you, rate us on Google" email, a set time later (Automation switch; never throws).
        // Undo cancels it if it hasn't gone out yet.
        app(\Webkul\Admin\Support\Automation\ReviewRequest::class)->visitDone((int) $activity->id, $done);

        return redirect()->to($this->returnUrl($request, $activity))->with('success', $done ? 'Marked done.' : 'Marked not done.');
    }

    /** Appends a note to additional->txn->worker_notes. */
    public function addNote(Request $request, int $id): RedirectResponse
    {
        $worker = $this->worker() ?? abort(403, 'Your login is not linked to a worker.');
        $activity = $this->visit($worker, $id);

        $validated = $request->validate([
            'note' => ['required', 'string', 'max:2000'],
        ], ['note.required' => 'Write a note first.']);

        $text = trim($validated['note']);
        $additional = WorkerPortal::additional($activity);
        $notes = array_values(array_filter((array) data_get($additional, 'txn.worker_notes', []), 'is_array'));
        $notes[] = ['at' => now()->toIso8601String(), 'by' => $worker->name, 'user_id' => auth()->guard('user')->id(), 'text' => $text];
        $additional['txn']['worker_notes'] = $notes;

        $activity->additional = json_encode($additional, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $activity->save();

        PipelineEvents::record(
            'visit_note',
            "{$worker->name} added a visit note: ".mb_strimwidth($text, 0, 200, '…'),
            ['activity_id' => $activity->id, 'worker_id' => $worker->id],
            $this->leadId($activity->id),
            $this->personId($activity->id),
        );

        return redirect()->to(route('admin.my_work.visits.show', $activity->id).'#notes')->with('success', 'Note saved.');
    }

    private function worker(): ?Worker
    {
        return Worker::forUser(auth()->guard('user')->user());
    }

    /** One of the worker's own activities, or 403. */
    private function visit(Worker $worker, int $id)
    {
        return $worker->assignedActivities()->whereKey($id)->first()
            ?? abort(403, 'This visit is not on your schedule.');
    }

    /** @return array{0: CarbonImmutable, 1: CarbonImmutable, 2: CarbonImmutable} [day, today, now] */
    private function day(Request $request): array
    {
        $timezone = config('slot_finder.timezone');
        $validated = $request->validate(['date' => ['nullable', 'date_format:Y-m-d']]);
        $now = CarbonImmutable::now($timezone);
        $today = $now->startOfDay();
        $day = filled($validated['date'] ?? null)
            ? CarbonImmutable::createFromFormat('!Y-m-d', $validated['date'], $timezone)
            : $today;

        return [$day, $today, $now];
    }

    /** Back to the day list (from = day) or the visit page. */
    private function returnUrl(Request $request, $activity): string
    {
        if ($request->input('from') === 'day' && $start = WorkerPortal::wall($activity->schedule_from)) {
            return route('admin.my_work.index', ['date' => $start->toDateString()]).'#visit-'.$activity->id;
        }

        return route('admin.my_work.visits.show', $activity->id);
    }

    private function notLinked(): View
    {
        return view('admin::portal.my-work.not-linked');
    }

    private function leadId(int $activityId): ?int
    {
        $id = \Illuminate\Support\Facades\DB::table('lead_activities')->where('activity_id', $activityId)->value('lead_id');

        return $id ? (int) $id : null;
    }

    private function personId(int $activityId): ?int
    {
        $id = \Illuminate\Support\Facades\DB::table('person_activities')->where('activity_id', $activityId)->value('person_id');

        return $id ? (int) $id : null;
    }
}
