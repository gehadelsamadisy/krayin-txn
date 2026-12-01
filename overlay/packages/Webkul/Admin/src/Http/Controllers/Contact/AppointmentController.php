<?php

namespace Webkul\Admin\Http\Controllers\Contact;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Throwable;
use Webkul\Activity\Models\ActivityProxy;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\Admin\Models\Worker;
use Webkul\Admin\Support\Contact\AppointmentService;
use Webkul\Admin\Support\Contact\BookingEmail;
use Webkul\Admin\Support\Contact\BookingLinkGuard;
use Webkul\Admin\Support\Contact\SlotSuggestionService;
use Webkul\Admin\Support\Portal\VisitThread;
use Webkul\Admin\Support\Portal\WorkerPortal;
use Webkul\Contact\Models\Person;
use Webkul\Lead\Models\Lead;

/**
 * Customer appointments made, moved and cancelled by staff
 * (Contacts > Appointments; buttons on leads, contacts and worker schedules).
 * The work is done by AppointmentService. Permissions (acl.php):
 * appointments (view), appointments.create, and the admin-only
 * appointments.reschedule / appointments.cancel.
 */
class AppointmentController extends Controller
{
    public function __construct(private AppointmentService $appointments) {}

    // =========================================================================
    // Book
    // =========================================================================

    public function create(Request $request): View
    {
        $validated = $request->validate([
            'person' => ['nullable', 'integer'],
            'lead' => ['nullable', 'integer'],
            'worker' => ['nullable', 'integer'],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'time' => ['nullable', 'date_format:H:i'],
        ]);

        $lead = filled($validated['lead'] ?? null) ? Lead::query()->find($validated['lead']) : null;
        $person = filled($validated['person'] ?? null)
            ? Person::query()->find($validated['person'])
            : $lead?->person;

        return view('admin::contacts.appointments.book', [
            'person' => $person,
            'lead' => $lead,
            'customer' => $person ? $this->customerData($person) : null,
            'workers' => $this->workerOptions(),
            'preset' => [
                'worker' => $validated['worker'] ?? null,
                'date' => $validated['date'] ?? null,
                'time' => $validated['time'] ?? null,
            ],
            'calcomReady' => filled(config('calcom.api_key')),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'person_id' => ['required', 'integer', 'exists:persons,id'],
            'lead_id' => ['nullable', 'integer', 'exists:leads,id'],
            'worker_id' => ['required', 'integer', 'exists:workers,id'],
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'in_calcom' => ['nullable', 'boolean'],
            'note' => ['nullable', 'string', 'max:2000'],
            'force' => ['nullable', 'boolean'],
        ], [
            'worker_id.required' => 'Choose who does the visit.',
            'date.required' => 'Choose the day.',
            'time.required' => 'Choose the time.',
        ]);

        $person = Person::query()->findOrFail($validated['person_id']);
        $lead = filled($validated['lead_id'] ?? null) ? Lead::query()->where('person_id', $person->id)->find($validated['lead_id']) : null;
        $worker = Worker::query()->findOrFail($validated['worker_id']);
        $start = $this->at($validated['date'], $validated['time']);

        if ($start->lt(CarbonImmutable::now(config('slot_finder.timezone'))->subMinutes(5))) {
            throw ValidationException::withMessages(['schedule' => 'That time has already passed. Pick a time in the future.']);
        }

        $activity = $this->appointments->book(
            $person,
            $lead,
            $worker,
            $start,
            (bool) ($validated['in_calcom'] ?? false),
            $validated['note'] ?? null,
            (bool) ($validated['force'] ?? false)
        );

        return redirect()
            ->route('admin.appointments.show', $activity->id)
            ->with('success', "Booked {$person->name} with {$worker->name} on ".$start->format('l, M j \a\t g:i A').'.');
    }

    // =========================================================================
    // Look-ups for the booking form (JSON)
    // =========================================================================

    /** Contacts matching ?q= (name, email or phone), with their leads. */
    public function customers(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        if (mb_strlen($q) < 2) {
            return response()->json(['data' => []]);
        }

        $like = '%'.addcslashes($q, '%_\\').'%';
        $persons = Person::query()
            ->where(fn ($query) => $query
                ->where('name', 'like', $like)
                ->orWhereRaw('CAST(emails AS CHAR) LIKE ?', [$like])
                ->orWhereRaw('CAST(contact_numbers AS CHAR) LIKE ?', [$like]))
            ->orderBy('name')
            ->limit(12)
            ->get();

        return response()->json(['data' => $persons->map(fn (Person $person) => $this->customerData($person))->values()]);
    }

    /** The best times for a contact (same engine as booking links). */
    public function suggest(Request $request, SlotSuggestionService $slots, BookingEmail $mail): JsonResponse
    {
        $validated = $request->validate([
            'person' => ['required', 'integer'],
            'lead' => ['nullable', 'integer'],
        ]);

        $person = Person::query()->findOrFail($validated['person']);
        $lead = filled($validated['lead'] ?? null) ? Lead::query()->find($validated['lead']) : null;

        try {
            $result = $slots->suggestForPerson($person, null, CarbonImmutable::now(config('slot_finder.timezone')), $mail->serviceCategory($lead));
        } catch (Throwable $exception) {
            return response()->json(['status' => 'ERROR', 'message' => 'Times could not be worked out: '.$exception->getMessage(), 'options' => []]);
        }

        $messages = [
            SlotSuggestionService::NO_LOCATION => 'The contact has no address Krayin can find on the map, so no times can be suggested. Choose a time yourself.',
            SlotSuggestionService::OUT_OF_AREA => 'This address is outside the service area. Choose a time yourself if you still want to book.',
            SlotSuggestionService::NO_STAFF => 'No active worker does this service. Choose a worker yourself.',
            SlotSuggestionService::NO_SLOTS => 'No free times in the coming days. Choose a time yourself.',
        ];

        return response()->json([
            'status' => $result['status'],
            'message' => $messages[$result['status']] ?? null,
            'options' => collect($result['options'] ?? [])->map(fn ($option) => [
                'date' => substr($option['value'], 0, 10),
                'time' => substr($option['value'], 11, 5),
                'label' => $option['label'],
                'worker_id' => $option['worker_id'],
                'worker' => $option['worker'],
                'color' => $option['worker_color'],
                'drive' => $option['extra_drive_minutes'],
                'late' => $option['late'],
            ])->values(),
        ]);
    }

    /** Can this worker take this time? {ok, problem}. */
    public function check(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'worker' => ['required', 'integer', 'exists:workers,id'],
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'ignore' => ['nullable', 'integer'],
            'minutes' => ['nullable', 'integer', 'min:15', 'max:720'],
        ]);

        $worker = Worker::query()->findOrFail($validated['worker']);
        $start = $this->at($validated['date'], $validated['time']);
        $end = $start->addMinutes((int) ($validated['minutes'] ?? config('slot_finder.visit_minutes')));
        $problem = $this->appointments->problem($worker, $start, $end, $validated['ignore'] ?? null);

        return response()->json([
            'ok' => $problem === null,
            'problem' => $problem,
            'text' => $problem ?? "{$worker->name} is free ".$start->format('D M j, g:i A').' – '.$end->format('g:i A').'.',
        ]);
    }

    // =========================================================================
    // One appointment: details, reschedule, cancel
    // =========================================================================

    public function show(int $id): View
    {
        $activity = $this->visit($id);
        [$person, $lead] = $this->appointments->customerOf($activity);
        $additional = is_array($activity->additional) ? $activity->additional : (json_decode((string) $activity->additional, true) ?: []);
        $start = CarbonImmutable::parse($activity->schedule_from);
        $cancelled = $activity->is_done && str_starts_with((string) $activity->title, 'Cancelled');
        VisitThread::markRead($activity->id, 'admin');

        return view('admin::contacts.appointments.show', [
            'messages' => VisitThread::messages($activity->id),
            'photos' => VisitThread::photos($activity->id),
            'problem' => VisitThread::problem($activity),
            'activity' => $activity,
            'person' => $person,
            'lead' => $lead,
            'customer' => $person ? $this->customerData($person) : null,
            'start' => $start,
            'end' => $activity->schedule_to ? CarbonImmutable::parse($activity->schedule_to) : $start->addMinutes($this->appointments->lengthMinutes($activity)),
            'assigned' => $activity->workers()->orderBy('name')->get(),
            'workers' => $this->workerOptions(),
            'status' => $cancelled ? 'cancelled' : ($activity->is_done ? 'done' : ($start->isPast() ? 'past' : 'upcoming')),
            'inCalcom' => $this->appointments->isCalcom($activity),
            'history' => array_reverse((array) data_get($additional, 'txn.staff_actions', [])),
            'workerNotes' => array_reverse((array) data_get($additional, 'txn.worker_notes', [])),
            'minutes' => $this->appointments->lengthMinutes($activity),
            'canReschedule' => bouncer()->hasPermission('appointments.reschedule'),
            'canCancel' => bouncer()->hasPermission('appointments.cancel'),
        ]);
    }

    public function reschedule(Request $request, int $id): RedirectResponse|Response
    {
        if (! bouncer()->hasPermission('appointments.reschedule')) {
            return $this->forbidden();
        }

        $activity = $this->visit($id);
        $validated = $request->validate([
            'worker_id' => ['required', 'integer', 'exists:workers,id'],
            'date' => ['required', 'date_format:Y-m-d'],
            'time' => ['required', 'date_format:H:i'],
            'reason' => ['required', 'string', 'max:500'],
            'force' => ['nullable', 'boolean'],
        ], [
            'reason.required' => 'Say why the visit is moved (kept in the history).',
        ]);

        $worker = Worker::query()->findOrFail($validated['worker_id']);
        $start = $this->at($validated['date'], $validated['time']);

        if ($start->lt(CarbonImmutable::now(config('slot_finder.timezone')))) {
            throw ValidationException::withMessages(['schedule' => 'That time has already passed. Pick a time in the future.']);
        }

        $result = $this->appointments->reschedule($activity, $worker, $start, $validated['reason'], (bool) ($validated['force'] ?? false));

        return redirect()
            ->route('admin.appointments.show', $result['activity']->id)
            ->with('success', 'Moved to '.$start->format('l, M j \a\t g:i A')." with {$worker->name}. Customer: ".(implode(', ', $result['notice']) ?: 'no contact details').'.');
    }

    public function cancel(Request $request, int $id): RedirectResponse|Response
    {
        if (! bouncer()->hasPermission('appointments.cancel')) {
            return $this->forbidden();
        }

        $activity = $this->visit($id);
        // Second step: the word CANCEL must be typed (any case), so a visit is never cancelled by a slip.
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
            'confirm' => ['required', 'string', function ($attribute, $value, $fail) {
                if (mb_strtoupper(trim((string) $value)) !== 'CANCEL') {
                    $fail('Type CANCEL to confirm.');
                }
            }],
        ], [
            'reason.required' => 'Say why the visit is cancelled (kept in the history).',
            'confirm.required' => 'Type CANCEL to confirm.',
        ]);

        $result = $this->appointments->cancel($activity, $validated['reason']);

        return redirect()
            ->route('admin.appointments.show', $result['activity']->id)
            ->with('success', 'Appointment cancelled. Customer: '.(implode(', ', $result['notice']) ?: 'no contact details').'.');
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /**
     * "Admins only" as a real 403. Krayin's error handler (debug off) shows its
     * error page with status 200, so abort(403) would look like a success.
     */
    // =========================================================================
    // Field visits: chat with the worker, "Can't finish", photos (VisitThread)
    // =========================================================================

    /** Contacts > Workers > Visit messages: visits with a chat, unread and problems first. */
    public function messages(): View
    {
        $threads = VisitThread::threadsForAdmins();
        $ids = $threads->pluck('activity_id')->all();
        $activities = ActivityProxy::modelClass()::query()->whereIn('id', $ids)->get()->keyBy('id');
        $cards = WorkerPortal::visitCards($activities->values())->keyBy('id');

        return view('admin::contacts.appointments.messages', [
            'threads' => $threads->map(fn ($thread) => [
                'thread' => $thread,
                'card' => $cards[$thread->activity_id] ?? null,
                'workers' => isset($activities[$thread->activity_id]) ? VisitThread::assignedWorkers($activities[$thread->activity_id])->pluck('name')->implode(', ') : '',
            ])->sortByDesc(fn ($row) => [(int) (($row['card']['status'] ?? '') === 'problem'), (int) $row['thread']->unread, $row['thread']->id])->values(),
        ]);
    }

    /** An admin's answer to the worker (texted to the worker). */
    public function message(Request $request, int $id): RedirectResponse
    {
        $activity = $this->visit($id);
        $validated = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
        ], ['body.required' => 'Write a message first.']);

        VisitThread::post($activity, 'admin', trim($validated['body']), 'message', null, auth()->guard('user')->user());

        return redirect()->to(route('admin.appointments.show', $id).'#chat')->with('success', 'Sent to the worker.');
    }

    /** Closes the worker's "Can't finish" report (the visit stays not done). */
    public function problemHandled(Request $request, int $id): RedirectResponse
    {
        $activity = $this->visit($id);

        if (VisitThread::clearProblem($activity)) {
            $note = trim((string) $request->input('note', ''));
            VisitThread::post($activity, 'admin', 'Problem marked handled.'.($note !== '' ? "\n".mb_substr($note, 0, 1000) : ''), 'resolved', null, auth()->guard('user')->user());
        }

        return redirect()->to(route('admin.appointments.show', $id).'#chat')->with('success', 'Problem marked handled.');
    }

    public function photo(int $photo)
    {
        $row = DB::table('txn_visit_photos')->find($photo) ?? abort(404);

        return VisitThread::photoResponse($row);
    }

    private function forbidden(): Response
    {
        return response()->view('admin::errors.index', ['errorCode' => 403], 403);
    }

    /** A customer visit (meeting) by id, or 404. */
    private function visit(int $id)
    {
        return ActivityProxy::modelClass()::query()->where('type', 'meeting')->findOrFail($id);
    }

    private function at(string $date, string $time): CarbonImmutable
    {
        return CarbonImmutable::createFromFormat('!Y-m-d H:i', "{$date} {$time}", config('slot_finder.timezone'));
    }

    private function workerOptions()
    {
        return Worker::query()
            ->orderByDesc('is_active')
            ->orderBy('priority')
            ->orderBy('name')
            ->get(['id', 'name', 'is_active', 'calendar_color', 'services']);
    }

    /** What the forms show about a contact: name, phone, email, address, leads. */
    private function customerData(Person $person): array
    {
        $address = null;

        try {
            $address = app(SlotSuggestionService::class)->storedAddress($person)['address'] ?? null;
        } catch (Throwable) {
        }

        return [
            'id' => $person->id,
            'name' => $person->name,
            'phone' => data_get($person->contact_numbers, '0.value'),
            'email' => BookingLinkGuard::personEmails($person)[0] ?? null,
            'address' => $address,
            'leads' => DB::table('leads')
                ->where('person_id', $person->id)
                ->orderByDesc('id')
                ->limit(20)
                ->get(['id', 'title'])
                ->map(fn ($lead) => ['id' => $lead->id, 'title' => trim(preg_replace('/\s*\[TXN-[A-Z]+-[^\]]*\]/', '', (string) $lead->title))])
                ->values()
                ->all(),
            'url' => route('admin.contacts.persons.view', $person->id),
        ];
    }
}
