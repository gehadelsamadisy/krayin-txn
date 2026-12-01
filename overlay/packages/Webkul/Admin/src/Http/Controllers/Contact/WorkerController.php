<?php

namespace Webkul\Admin\Http\Controllers\Contact;

use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\Admin\Models\Worker;
use Webkul\Admin\Models\ScheduleOverride;
use Webkul\Admin\Models\WorkerScheduleSetting;
use Webkul\Admin\Models\WorkerTimeOff;
use Webkul\Admin\Support\Contact\SlotSuggestionException;
use Webkul\Admin\Support\Contact\SlotSuggestionService;
use Webkul\Admin\Support\Contact\WorkerAvailability;
use Webkul\Admin\Support\Contact\WorkerRouteService;
use Webkul\Activity\Models\ActivityProxy;

class WorkerController extends Controller
{
    private const WEEKDAYS = [
        1 => 'Monday',
        2 => 'Tuesday',
        3 => 'Wednesday',
        4 => 'Thursday',
        5 => 'Friday',
        6 => 'Saturday',
        7 => 'Sunday',
    ];

    public function index(): View
    {
        $workers = Worker::query()
            ->with('timeOffs')
            ->orderBy('name')
            ->paginate(25);

        return view('admin::contacts.workers.index', compact('workers'));
    }

    public function create(): View
    {
        return view('admin::contacts.workers.form', [
            'worker' => null,
            'weekdays' => self::WEEKDAYS,
            'changedDays' => collect(),
            'companyHours' => WorkerAvailability::normalizeWeek($this->scheduleSettings()->default_work_hours),
        ]);
    }

    public function store(Request $request, SlotSuggestionService $geocoder): RedirectResponse
    {
        $worker = $this->saveWorker($request, null, $geocoder);

        return redirect()
            ->route('admin.contacts.workers.index')
            ->with('success', "Worker {$worker->name} was registered.");
    }

    public function edit(Worker $worker): View
    {
        $worker->load('timeOffs');

        return view('admin::contacts.workers.form', [
            'worker' => $worker,
            'weekdays' => self::WEEKDAYS,
            'usage' => $this->usage($worker),
            'changedDays' => $worker->scheduleOverrides()
                ->whereDate('date', '>=', CarbonImmutable::now(config('slot_finder.timezone'))->subDays(7)->toDateString())
                ->get(),
            'companyHours' => WorkerAvailability::normalizeWeek($this->scheduleSettings()->default_work_hours),
        ]);
    }

    /**
     * Deletes a worker who was never used: no appointment or task (past,
     * future, cancelled) and no Cal.com booking link offers them. Otherwise
     * refused, so no booking ever loses its worker: make them inactive instead.
     * Their time off goes with them.
     */
    public function destroy(Worker $worker): RedirectResponse
    {
        $usage = $this->usage($worker);

        if ($usage['activities'] || $usage['links']) {
            return redirect()
                ->route('admin.contacts.workers.edit', $worker->id)
                ->withErrors(['delete' => "{$worker->name} can't be deleted: ".$this->usageText($usage).'. Turn off "Available for new appointments" instead; their history stays.']);
        }

        $name = $worker->name;
        $worker->delete();

        return redirect()
            ->route('admin.contacts.workers.index')
            ->with('success', "Worker {$name} was deleted.");
    }

    /**
     * Where a worker is used: appointments and tasks (pivot or the older
     * worker_id column, any status) and booking links that offer them.
     *
     * @return array{activities: int, links: int}
     */
    private function usage(Worker $worker): array
    {
        $activities = DB::table('activities')
            ->where('worker_id', $worker->id)
            ->orWhereExists(fn ($pivot) => $pivot
                ->select(DB::raw(1))
                ->from('activity_workers')
                ->whereColumn('activity_workers.activity_id', 'activities.id')
                ->where('activity_workers.worker_id', $worker->id))
            ->count();

        $links = DB::table('calcom_booking_links')
            ->pluck('slot_workers')
            ->filter(fn ($json) => in_array($worker->id, array_map('intval', (array) json_decode((string) $json, true)), true))
            ->count();

        return ['activities' => $activities, 'links' => $links];
    }

    /** "3 appointments and 1 booking link" */
    private function usageText(array $usage): string
    {
        return collect([
            $usage['activities'] ? $usage['activities'].' '.str('appointment')->plural($usage['activities']) : null,
            $usage['links'] ? $usage['links'].' '.str('booking link')->plural($usage['links']) : null,
        ])->filter()->implode(' and ').' use them';
    }

    public function update(Request $request, Worker $worker, SlotSuggestionService $geocoder): RedirectResponse
    {
        $worker = $this->saveWorker($request, $worker, $geocoder);

        return redirect()
            ->route('admin.contacts.workers.index')
            ->with('success', "Worker {$worker->name} was updated.");
    }

    /**
     * "Schedules" (sidebar / header): this week of the first active worker,
     * by priority then name. The schedule page switches to other workers.
     */
    public function goSchedule(): RedirectResponse
    {
        $worker = Worker::query()->where('is_active', true)->orderBy('priority')->orderBy('name')->first()
            ?? Worker::query()->orderBy('name')->first();

        if (! $worker) {
            return redirect()
                ->route('admin.contacts.workers.index')
                ->with('warning', 'There are no workers yet. Add a worker to see a schedule.');
        }

        return redirect()->route('admin.contacts.workers.schedule', $worker->id);
    }

    /**
     * "Check address" on the worker form: where the map puts a start address,
     * before saving. {ok, lat, lon, label, map_url} or {ok: false, message}.
     */
    public function checkAddress(Request $request, SlotSuggestionService $geocoder): \Illuminate\Http\JsonResponse
    {
        $address = trim((string) $request->query('address', ''));

        if (mb_strlen($address) < 5) {
            return response()->json(['ok' => false, 'message' => 'Type the full address first (street, city, state, ZIP).']);
        }

        try {
            $location = $geocoder->locateWorkerAddress($address);
        } catch (SlotSuggestionException $exception) {
            return response()->json(['ok' => false, 'message' => $exception->getMessage()]);
        }

        $miles = round($geocoder->milesFromServiceCentre((float) $location['lat'], (float) $location['lon']));

        return response()->json([
            'ok' => true,
            'lat' => $location['lat'],
            'lon' => $location['lon'],
            'label' => "Found on the map, {$miles} miles from the service-area centre.",
            'map_url' => 'https://www.openstreetmap.org/?mlat='.$location['lat'].'&mlon='.$location['lon'].'#map=16/'.$location['lat'].'/'.$location['lon'],
        ]);
    }

    /** "Routes" (sidebar / header): today's routes of all workers. */
    public function goRoutes(): RedirectResponse
    {
        return redirect()->route('admin.contacts.workers.routes');
    }

    /**
     * One worker's week (Monday to Sunday) as a calendar: work hours,
     * holidays, time off, appointments and the slot times still open.
     * Activity times are stored as wall time in the slot finder's time zone,
     * so they are compared and shown as stored.
     */
    public function schedule(Request $request, Worker $worker): View
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);

        return view('admin::contacts.workers.schedule', $this->scheduleData($worker, $validated['date'] ?? null) + [
            'workers' => Worker::query()->orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * One worker's week for the timetable (contacts/workers/partials/timetable): the admin
     * Workers Schedules page and the worker's own My work > Full schedule show the same data.
     */
    public function scheduleData(Worker $worker, ?string $date): array
    {
        $timezone = config('slot_finder.timezone');

        $now = CarbonImmutable::now($timezone);
        $today = $now->startOfDay();
        $day = filled($date)
            ? CarbonImmutable::createFromFormat('!Y-m-d', $date, $timezone)
            : $today;
        $weekStart = $day->startOfWeek(CarbonImmutable::MONDAY);

        $worker->load('timeOffs');
        $availability = new WorkerAvailability($timezone);
        $workerData = $availability->workerData($worker);

        $appointments = $worker->activitiesBetween($weekStart, $weekStart->addDays(7))
            ->orderBy('schedule_from')
            ->get();

        $customers = DB::table('person_activities')
            ->join('persons', 'persons.id', '=', 'person_activities.person_id')
            ->whereIn('person_activities.activity_id', $appointments->pluck('id'))
            ->orderBy('persons.name')
            ->get(['person_activities.activity_id', 'persons.id', 'persons.name'])
            ->groupBy('activity_id');

        $wall = fn ($value) => CarbonImmutable::createFromFormat('Y-m-d H:i:s', $value->format('Y-m-d H:i:s'), $timezone);

        $days = collect(range(0, 6))->map(function (int $offset) use ($weekStart, $availability, $workerData, $worker, $appointments, $customers, $wall, $now) {
            $date = $weekStart->addDays($offset);
            $dayEnd = $date->addDay();
            $info = $availability->day($workerData, $date);
            $hours = $info['windows'];
            $holiday = $info['holiday'];

            $timeOffs = $worker->timeOffs
                ->filter(fn ($entry) => $entry->start_date->toDateString() <= $date->toDateString()
                    && $entry->end_date->toDateString() >= $date->toDateString())
                ->values();

            $events = $appointments
                ->map(function ($activity) use ($wall) {
                    $start = $wall($activity->schedule_from);
                    $end = $activity->schedule_to ? $wall($activity->schedule_to) : null;

                    return [
                        'activity' => $activity,
                        'worker_task' => $this->isWorkerTask($activity),
                        'worker_task_type' => $this->workerTaskType($activity),
                        'real_start' => $start,
                        // A missing end, or one not after the start, shows as one hour.
                        'real_end' => $end && $end->gt($start) ? $end : $start->addHour(),
                    ];
                })
                ->filter(fn ($event) => $event['real_start']->lt($dayEnd) && $event['real_end']->gt($date))
                ->map(fn ($event) => $event + [
                    'start' => $event['real_start']->max($date),
                    'end' => $event['real_end']->min($dayEnd),
                    'customers' => $customers[$event['activity']->id] ?? collect(),
                    'cancelled' => $event['activity']->is_done && str_starts_with($event['activity']->title ?? '', 'Cancelled'),
                ])
                ->values();

            $dayActivities = $events->pluck('activity');

            return [
                'date' => $date,
                'hours' => $hours,
                'holiday' => $holiday,
                'changed' => $info['changed'],
                'special' => $info['special'],
                'timeOffs' => $timeOffs,
                'fullDayOff' => $timeOffs->first(fn ($entry) => ! $entry->start_time || ! $entry->end_time),
                'events' => $this->withLanes($events->all()),
                'visits' => $dayActivities->filter(fn ($activity) => ! $activity->is_done && ! $this->isWorkerTask($activity))->count(),
                'workTasks' => $dayActivities->filter(fn ($activity) => ! $activity->is_done && $this->isWorkerTask($activity) && $this->workerTaskType($activity) === 'work')->count(),
                'workRouteStops' => $events->filter(fn ($event) => $event['worker_task'] && $event['worker_task_type'] === 'work' && ! $event['cancelled'])->count(),
                'otherBookings' => $dayActivities->filter(fn ($activity) => ! $activity->is_done && $this->workerTaskType($activity) === 'other')->count(),
                // Only times a customer could still be offered.
                'openSlots' => $holiday ? [] : array_values(array_filter(
                    $this->openSlotTimes($date, $availability, $workerData, $dayActivities),
                    fn (CarbonImmutable $slot) => $slot->gt($now)
                )),
            ];
        });

        // Visible hours: the usual working day, stretched to fit anything outside it.
        $toHour = fn (CarbonImmutable $time) => (int) ceil(($time->hour * 60 + $time->minute) / 60);
        $gridStart = 8;
        $gridEnd = 19;

        foreach ($days as $entry) {
            foreach ($entry['hours'] as [$from, $until]) {
                $gridStart = min($gridStart, (int) substr($from, 0, 2));
                $gridEnd = max($gridEnd, $toHour(CarbonImmutable::createFromFormat('H:i', $until)));
            }

            foreach ($entry['events'] as $event) {
                $gridStart = min($gridStart, $event['start']->hour);
                $gridEnd = max($gridEnd, $event['end']->isSameDay($entry['date']) ? $toHour($event['end']) : 24);
            }
        }

        return [
            'worker' => $worker,
            'weekStart' => $weekStart,
            'today' => $today,
            'now' => $now,
            'days' => $days,
            'usesDefaultHours' => ! $worker->work_hours,
            'gridStart' => $gridStart,
            'gridEnd' => $gridEnd,
        ];
    }

    public function createBooking(Request $request, Worker $worker): View
    {
        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
        ]);
        $timezone = config('slot_finder.timezone');
        $date = filled($validated['date'] ?? null)
            ? CarbonImmutable::createFromFormat('!Y-m-d', $validated['date'], $timezone)
            : CarbonImmutable::now($timezone)->startOfDay();

        return view('admin::contacts.workers.booking', [
            'worker' => $worker,
            'date' => $date,
        ]);
    }

    public function storeBooking(Request $request, Worker $worker): RedirectResponse
    {
        if (! $worker->is_active) {
            throw ValidationException::withMessages([
                'worker' => 'An inactive worker cannot be scheduled.',
            ]);
        }

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'schedule_from' => ['required', 'date_format:Y-m-d\TH:i'],
            'schedule_to' => ['required', 'date_format:Y-m-d\TH:i', 'after:schedule_from'],
            'comment' => ['nullable', 'string', 'max:2000'],
            'booking_type' => ['required', Rule::in(['work', 'other'])],
            'location' => ['required_if:booking_type,work', 'nullable', 'string', 'max:255'],
        ]);

        $timezone = config('slot_finder.timezone');
        $start = CarbonImmutable::createFromFormat('Y-m-d\TH:i', $validated['schedule_from'], $timezone);
        $end = CarbonImmutable::createFromFormat('Y-m-d\TH:i', $validated['schedule_to'], $timezone);

        if ($worker->activitiesBetween($start, $end)->where('activities.is_done', false)->exists()) {
            throw ValidationException::withMessages([
                'schedule_from' => 'This worker already has an activity scheduled during this time.',
            ]);
        }

        if ($this->hasTimeOff($worker, $start, $end)) {
            throw ValidationException::withMessages([
                'schedule_from' => 'This worker has time off during this time.',
            ]);
        }

        Event::dispatch('activity.create.before');

        $activity = DB::transaction(function () use ($validated, $worker, $start, $end) {
            $activity = ActivityProxy::modelClass()::query()->create([
                'title' => $validated['title'],
                'type' => 'task',
                'comment' => $validated['comment'] ?? null,
                'location' => $validated['location'] ?? null,
                'additional' => json_encode([
                    'txn' => [
                        'kind' => 'worker_task',
                        'worker_task_type' => $validated['booking_type'],
                    ],
                ]),
                'schedule_from' => $start->format('Y-m-d H:i:s'),
                'schedule_to' => $end->format('Y-m-d H:i:s'),
                'is_done' => false,
                'user_id' => auth()->guard('user')->user()->id,
                'worker_id' => $worker->id,
            ]);

            $activity->workers()->sync([$worker->id]);

            return $activity;
        });

        Event::dispatch('activity.create.after', $activity);

        return redirect()
            ->to($this->scheduleUrl($worker, $start))
            ->with('success', 'Worker booking was created.');
    }

    /**
     * Every worker's route for one day (or one worker's): their visits in
     * time order from the start address, drawn on a map with drive times.
     */
    public function routes(Request $request, WorkerRouteService $routes): View
    {
        $timezone = config('slot_finder.timezone');

        $validated = $request->validate([
            'date' => ['nullable', 'date_format:Y-m-d'],
            'worker' => ['nullable', 'integer', 'exists:workers,id'],
        ]);

        $now = CarbonImmutable::now($timezone);
        $today = $now->startOfDay();
        $day = filled($validated['date'] ?? null)
            ? CarbonImmutable::createFromFormat('!Y-m-d', $validated['date'], $timezone)
            : $today;
        $selected = $validated['worker'] ?? null;

        $workers = Worker::query()->orderBy('name')->get();
        $shown = $workers
            ->filter(fn (Worker $worker) => $selected ? $worker->id === (int) $selected : $worker->is_active)
            ->values();

        return view('admin::contacts.workers.routes', [
            'day' => $day,
            'today' => $today,
            'now' => $now,
            'workers' => $workers,
            'selected' => $selected ? (int) $selected : null,
            'routes' => $routes->dayRoutes($shown, $day),
        ]);
    }

    public function editTimeOff(Worker $worker, WorkerTimeOff $timeOff): View
    {
        return view('admin::contacts.workers.time-off', compact('worker', 'timeOff'));
    }

    public function updateTimeOff(Request $request, Worker $worker, WorkerTimeOff $timeOff): RedirectResponse
    {
        $validated = $request->validate([
            'time_off' => ['required', 'array', 'size:1'],
            'time_off.0' => ['required', 'array'],
            'time_off.0.start_date' => ['nullable', 'date_format:Y-m-d'],
            'time_off.0.end_date' => ['nullable', 'date_format:Y-m-d'],
            'time_off.0.start_time' => ['nullable', 'date_format:H:i'],
            'time_off.0.end_time' => ['nullable', 'date_format:H:i'],
            'time_off.0.type' => ['nullable', Rule::in(['annual_leave', 'sick', 'personal', 'other'])],
            'time_off.0.note' => ['nullable', 'string', 'max:1000'],
        ]);

        $entries = $this->normalizeTimeOff($validated['time_off']);

        if (! $entries) {
            throw ValidationException::withMessages([
                'time_off.0.start_date' => 'Enter the date range and type, or delete this time off instead.',
            ]);
        }

        $timeOff->update($entries[0]);

        return redirect()
            ->to($this->scheduleUrl($worker, $timeOff->start_date))
            ->with('success', 'Time off was updated.');
    }

    public function destroyTimeOff(Worker $worker, WorkerTimeOff $timeOff): RedirectResponse
    {
        $timeOff->delete();

        return redirect()
            ->to($this->scheduleUrl($worker, $timeOff->start_date))
            ->with('success', 'Time off was deleted.');
    }

    private function scheduleUrl(Worker $worker, $date): string
    {
        return route('admin.contacts.workers.schedule', ['worker' => $worker->id, 'date' => $date->format('Y-m-d')]);
    }

    private function isWorkerTask($activity): bool
    {
        $additional = is_array($activity->additional)
            ? $activity->additional
            : json_decode($activity->additional ?? '', true);

        return data_get($additional, 'txn.kind') === 'worker_task';
    }

    private function workerTaskType($activity): string
    {
        $additional = is_array($activity->additional)
            ? $activity->additional
            : json_decode($activity->additional ?? '', true);

        return data_get($additional, 'txn.worker_task_type', 'work');
    }

    private function hasTimeOff(Worker $worker, CarbonImmutable $start, CarbonImmutable $end): bool
    {
        $timeOffs = $worker->timeOffs()
            ->whereDate('start_date', '<=', $end->toDateString())
            ->whereDate('end_date', '>=', $start->toDateString())
            ->get();

        for ($day = $start->startOfDay(); $day->lt($end); $day = $day->addDay()) {
            $dayStart = $start->max($day);
            $dayEnd = $end->min($day->addDay());

            if ($dayStart->gte($dayEnd)) {
                continue;
            }

            foreach ($timeOffs as $timeOff) {
                if ($day->toDateString() < $timeOff->start_date->toDateString()
                    || $day->toDateString() > $timeOff->end_date->toDateString()) {
                    continue;
                }

                if (! $timeOff->start_time || ! $timeOff->end_time) {
                    return true;
                }

                $offStart = CarbonImmutable::createFromFormat(
                    '!Y-m-d H:i',
                    $day->toDateString().' '.substr($timeOff->start_time, 0, 5),
                    $start->getTimezone()
                );
                $offEnd = CarbonImmutable::createFromFormat(
                    '!Y-m-d H:i',
                    $day->toDateString().' '.substr($timeOff->end_time, 0, 5),
                    $start->getTimezone()
                );

                if ($dayStart->lt($offEnd) && $offStart->lt($dayEnd)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Side-by-side columns for overlapping events: each gets a lane and the
     * number of lanes in its overlapping group. Events must be sorted by start.
     */
    private function withLanes(array $events): array
    {
        $result = [];
        $group = [];
        $groupEnd = null;

        $flush = function () use (&$group, &$result) {
            $laneEnds = [];

            foreach ($group as $index => $event) {
                $lane = 0;

                while (isset($laneEnds[$lane]) && $laneEnds[$lane]->gt($event['start'])) {
                    $lane++;
                }

                $laneEnds[$lane] = $event['end'];
                $group[$index]['lane'] = $lane;
            }

            foreach ($group as $event) {
                $result[] = $event + ['lanes' => count($laneEnds)];
            }

            $group = [];
        };

        foreach ($events as $event) {
            if ($group && $event['start']->gte($groupEnd)) {
                $flush();
                $groupEnd = null;
            }

            $group[] = $event;
            $groupEnd = $groupEnd && $groupEnd->gt($event['end']) ? $groupEnd : $event['end'];
        }

        if ($group) {
            $flush();
        }

        return $result;
    }

    /**
     * Slot times the worker offers that day (WorkerAvailability: hours,
     * holidays, changed days, time off) that open appointments leave free.
     */
    private function openSlotTimes(CarbonImmutable $day, WorkerAvailability $availability, array $workerData, $appointments): array
    {
        $at = fn (string $time) => CarbonImmutable::createFromFormat('!Y-m-d H:i', $day->toDateString().' '.$time, $day->getTimezone());
        $wall = fn ($value) => CarbonImmutable::createFromFormat('Y-m-d H:i:s', $value->format('Y-m-d H:i:s'), $day->getTimezone());
        $open = [];

        foreach ($availability->slotTimes($workerData, $day) as $time) {
            $start = $at($time);
            $end = $start->addMinutes(config('slot_finder.visit_minutes'));

            $busy = $appointments->contains(fn ($activity) => ! $activity->is_done
                && $activity->schedule_to
                && $start->lt($wall($activity->schedule_to))
                && $wall($activity->schedule_from)->lt($end));

            if (! $busy) {
                $open[] = $start;
            }
        }

        return $open;
    }

    public function settings(): View
    {
        $settings = $this->scheduleSettings();

        return view('admin::contacts.workers.settings', [
            'title' => 'Working hours & holidays',
            'info' => 'The company\'s working hours and days (for every worker without hours of their own), holidays and days with special hours.',
            'screen' => 'working-hours',
            'canEdit' => bouncer()->hasPermission('settings.txn.working_hours.edit'),
            'settings' => $settings,
            'weekdays' => self::WEEKDAYS,
            'specialHours' => ScheduleOverride::query()
                ->whereNull('worker_id')
                ->whereDate('date', '>=', CarbonImmutable::now(config('slot_finder.timezone'))->subDays(7)->toDateString())
                ->orderBy('date')
                ->get(),
        ]);
    }

    public function updateSettings(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'default_work_hours' => ['nullable', 'array'],
            'default_work_hours.*' => ['array'],
            'default_work_hours.*.*' => ['array'],
            'default_work_hours.*.*.start' => ['nullable', 'date_format:H:i'],
            'default_work_hours.*.*.end' => ['nullable', 'date_format:H:i'],
            'holidays' => ['nullable', 'array', 'max:100'],
            'holidays.*' => ['array'],
            'holidays.*.date' => ['nullable', 'date_format:Y-m-d'],
            'holidays.*.end_date' => ['nullable', 'date_format:Y-m-d'],
            'holidays.*.name' => ['nullable', 'string', 'max:255'],
            'holidays.*.yearly' => ['nullable', 'boolean'],
            'special_hours' => ['nullable', 'array', 'max:200'],
            'special_hours.*' => ['array'],
            'special_hours.*.date' => ['nullable', 'date_format:Y-m-d'],
            'special_hours.*.start' => ['nullable', 'date_format:H:i'],
            'special_hours.*.end' => ['nullable', 'date_format:H:i'],
            'special_hours.*.note' => ['nullable', 'string', 'max:255'],
        ]);

        $workHours = $this->normalizeWorkHours($validated['default_work_hours'] ?? [], 'default_work_hours');
        $holidays = $this->normalizeHolidays($validated['holidays'] ?? []);
        $special = $this->normalizeOverrides($validated['special_hours'] ?? [], 'special_hours');

        DB::transaction(function () use ($workHours, $holidays, $special) {
            WorkerScheduleSetting::query()->updateOrCreate(
                ['id' => 1],
                ['default_work_hours' => $workHours, 'holidays' => $holidays]
            );

            // Past special days are kept as history; the form shows the last week onwards.
            ScheduleOverride::query()
                ->whereNull('worker_id')
                ->whereDate('date', '>=', CarbonImmutable::now(config('slot_finder.timezone'))->subDays(7)->toDateString())
                ->delete();

            foreach ($special as $entry) {
                ScheduleOverride::query()->updateOrCreate(['worker_id' => null, 'date' => $entry['date']], $entry);
            }
        });

        return redirect()
            ->route('admin.settings.txn.working_hours')
            ->with('success', 'Working hours and holidays were saved.');
    }

    private function saveWorker(
        Request $request,
        ?Worker $worker,
        SlotSuggestionService $geocoder
    ): Worker {
        $validated = $this->validatedData($request, $worker);

        try {
            $location = $geocoder->locateWorkerAddress($validated['start_address']);
        } catch (SlotSuggestionException $exception) {
            throw ValidationException::withMessages(['start_address' => $exception->getMessage()]);
        }

        $workHours = $this->normalizeWorkHours($validated['work_hours'] ?? [], 'work_hours');
        $timeOffs = $this->normalizeTimeOff($validated['time_off'] ?? []);
        $slotTimes = $this->normalizeSlotChoice($validated);
        $changedDays = $this->normalizeOverrides($validated['day_overrides'] ?? [], 'day_overrides');
        $services = collect(preg_split('/\R/', $validated['services_text'] ?? ''))
            ->map(fn (string $service) => trim($service))
            ->filter()
            ->unique(fn (string $service) => mb_strtolower($service))
            ->values()
            ->all();

        return DB::transaction(function () use ($validated, $worker, $location, $workHours, $slotTimes, $changedDays, $timeOffs, $services) {
            $attributes = [
                'name' => $validated['name'],
                'phone' => $validated['phone'] ?? null,
                'email' => $validated['email'] ?? null,
                'notes' => $validated['notes'] ?? null,
                'is_active' => (bool) $validated['is_active'],
                'start_address' => trim($validated['start_address']),
                'home_latitude' => $location['lat'],
                'home_longitude' => $location['lon'],
                'work_hours' => $workHours,
                'slot_times' => $slotTimes,
                'priority' => (int) $validated['priority'],
                'services' => $services,
                'max_visits_per_day' => $validated['max_visits_per_day'] ?: null,
                'calendar_color' => $validated['calendar_color'] ?: null,
            ];

            $worker = $worker
                ? tap($worker)->update($attributes)
                : Worker::query()->create($attributes);

            $worker->timeOffs()->delete();

            foreach ($timeOffs as $timeOff) {
                $worker->timeOffs()->create($timeOff);
            }

            // Changed days: the form lists the last week onwards; older ones stay as history.
            ScheduleOverride::query()
                ->where('worker_id', $worker->id)
                ->whereDate('date', '>=', CarbonImmutable::now(config('slot_finder.timezone'))->subDays(7)->toDateString())
                ->delete();

            foreach ($changedDays as $entry) {
                ScheduleOverride::query()->updateOrCreate(['worker_id' => $worker->id, 'date' => $entry['date']], $entry);
            }

            return $worker;
        });
    }

    private function validatedData(Request $request, ?Worker $worker = null): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'email' => [
                'nullable',
                'email',
                'max:255',
                Rule::unique('workers', 'email')->ignore($worker?->id),
            ],
            'notes' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['required', 'boolean'],
            'start_address' => ['required', 'string', 'max:255'],
            'work_hours' => ['nullable', 'array'],
            'work_hours.*' => ['array'],
            'work_hours.*.*' => ['array'],
            'work_hours.*.*.start' => ['nullable', 'date_format:H:i'],
            'work_hours.*.*.end' => ['nullable', 'date_format:H:i'],
            'pick_slots' => ['nullable', 'boolean'],
            'slot_times' => ['nullable', 'array'],
            'slot_times.*' => ['array'],
            'slot_times.*.*' => ['date_format:H:i'],
            'day_overrides' => ['nullable', 'array', 'max:200'],
            'day_overrides.*' => ['array'],
            'day_overrides.*.date' => ['nullable', 'date_format:Y-m-d'],
            'day_overrides.*.start' => ['nullable', 'date_format:H:i'],
            'day_overrides.*.end' => ['nullable', 'date_format:H:i'],
            'day_overrides.*.note' => ['nullable', 'string', 'max:255'],
            'priority' => ['required', 'integer', 'min:1', 'max:65535'],
            'services_text' => ['nullable', 'string', 'max:5000'],
            'max_visits_per_day' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'calendar_color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'time_off' => ['nullable', 'array', 'max:100'],
            'time_off.*' => ['array'],
            'time_off.*.start_date' => ['nullable', 'date_format:Y-m-d'],
            'time_off.*.end_date' => ['nullable', 'date_format:Y-m-d'],
            'time_off.*.start_time' => ['nullable', 'date_format:H:i'],
            'time_off.*.end_time' => ['nullable', 'date_format:H:i'],
            'time_off.*.type' => ['nullable', Rule::in(['annual_leave', 'sick', 'personal', 'other'])],
            'time_off.*.note' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->normalizeWorkHours($validated['work_hours'] ?? [], 'work_hours');
        $this->normalizeTimeOff($validated['time_off'] ?? []);
        $this->normalizeOverrides($validated['day_overrides'] ?? [], 'day_overrides');

        return $validated;
    }

    /**
     * Weekly hours from the form: {day: [{start, end}, ...]} (several windows
     * a day, e.g. a lunch break). Stored as {isoDay: [[start, end], ...]}.
     * The older {day: {start, end}} form is still accepted.
     */
    private function normalizeWorkHours(array $hours, string $field): array
    {
        $normalized = [];

        foreach (self::WEEKDAYS as $day => $name) {
            $rows = $hours[$day] ?? [];

            if (isset($rows['start']) || isset($rows['end'])) {
                $rows = [$rows];
            }

            $ranges = [];

            foreach ((array) $rows as $index => $row) {
                $start = is_array($row) ? ($row['start'] ?? null) : null;
                $end = is_array($row) ? ($row['end'] ?? null) : null;

                if (blank($start) && blank($end)) {
                    continue;
                }

                if (blank($start) || blank($end) || $start >= $end) {
                    throw ValidationException::withMessages([
                        "{$field}.{$day}.start" => "{$name}: enter both times, and make the end time later than the start time.",
                    ]);
                }

                $ranges[] = [$start, $end];
            }

            usort($ranges, fn ($a, $b) => $a[0] <=> $b[0]);

            for ($i = 1; $i < count($ranges); $i++) {
                if ($ranges[$i][0] < $ranges[$i - 1][1]) {
                    throw ValidationException::withMessages([
                        "{$field}.{$day}.start" => "{$name}: the hours overlap. Each block must start after the one before ends.",
                    ]);
                }
            }

            if ($ranges) {
                $normalized[$day] = $ranges;
            }
        }

        return $normalized;
    }

    /**
     * Which slot times the worker offers per weekday. Off ("every time that
     * fits") stores null. On, a day with nothing ticked offers no times.
     */
    private function normalizeSlotChoice(array $validated): ?array
    {
        if (! ($validated['pick_slots'] ?? false)) {
            return null;
        }

        $allowed = config('slot_finder.slot_times', []);
        $choice = [];

        foreach (array_keys(self::WEEKDAYS) as $day) {
            $choice[$day] = array_values(array_intersect($allowed, $validated['slot_times'][$day] ?? []));
        }

        return $choice;
    }

    /**
     * Changed hours on single dates (a worker's extra or different day, or
     * the company's special hours): [{date, ranges: [[start, end]], note}].
     */
    private function normalizeOverrides(array $entries, string $field): array
    {
        $normalized = [];

        foreach ($entries as $index => $entry) {
            if (collect($entry)->every(fn ($value) => blank($value))) {
                continue;
            }

            $start = $entry['start'] ?? null;
            $end = $entry['end'] ?? null;

            if (blank($entry['date'] ?? null) || blank($start) || blank($end)) {
                throw ValidationException::withMessages([
                    "{$field}.{$index}.date" => 'Enter the date and both times for each changed day.',
                ]);
            }

            if ($start >= $end) {
                throw ValidationException::withMessages([
                    "{$field}.{$index}.start" => 'The end time must be later than the start time.',
                ]);
            }

            $normalized[$entry['date']] = [
                'date' => $entry['date'],
                'ranges' => [[$start, $end]],
                'note' => trim($entry['note'] ?? '') ?: null,
            ];
        }

        ksort($normalized);

        return array_values($normalized);
    }

    private function normalizeTimeOff(array $entries): array
    {
        $normalized = [];

        foreach ($entries as $index => $entry) {
            if (collect($entry)->every(fn ($value) => blank($value))) {
                continue;
            }

            if (blank($entry['start_date'] ?? null) || blank($entry['end_date'] ?? null) || blank($entry['type'] ?? null)) {
                throw ValidationException::withMessages([
                    "time_off.{$index}.start_date" => 'Enter the date range and type for each time-off entry.',
                ]);
            }

            if ($entry['start_date'] > $entry['end_date']) {
                throw ValidationException::withMessages([
                    "time_off.{$index}.end_date" => 'The end date must be on or after the start date.',
                ]);
            }

            $startTime = $entry['start_time'] ?? null;
            $endTime = $entry['end_time'] ?? null;

            if (filled($startTime) !== filled($endTime)) {
                throw ValidationException::withMessages([
                    "time_off.{$index}.start_time" => 'Enter both times for partial-day time off, or leave both blank for the whole day.',
                ]);
            }

            if (filled($startTime) && ($entry['start_date'] !== $entry['end_date'] || $startTime >= $endTime)) {
                throw ValidationException::withMessages([
                    "time_off.{$index}.start_time" => 'Partial-day time off must be on one date and end after it starts.',
                ]);
            }

            $normalized[] = [
                'start_date' => $entry['start_date'],
                'end_date' => $entry['end_date'],
                'start_time' => $startTime ?: null,
                'end_time' => $endTime ?: null,
                'type' => $entry['type'],
                'note' => $entry['note'] ?? null,
            ];
        }

        return $normalized;
    }

    private function normalizeHolidays(array $entries): array
    {
        $normalized = [];

        foreach ($entries as $index => $entry) {
            // The "every year" box alone (hidden 0) doesn't make a row.
            if (collect($entry)->except('yearly')->every(fn ($value) => blank($value))) {
                continue;
            }

            if (blank($entry['date'] ?? null)) {
                throw ValidationException::withMessages([
                    "holidays.{$index}.date" => 'Select a date for each company holiday.',
                ]);
            }

            $date = CarbonImmutable::createFromFormat('!Y-m-d', $entry['date'])->toDateString();
            $endDate = filled($entry['end_date'] ?? null)
                ? CarbonImmutable::createFromFormat('!Y-m-d', $entry['end_date'])->toDateString()
                : null;

            if ($endDate !== null && $endDate < $date) {
                throw ValidationException::withMessages([
                    "holidays.{$index}.date" => 'The last day of a holiday must be on or after its first day.',
                ]);
            }

            $normalized[] = [
                'date' => $date,
                'end_date' => $endDate !== $date ? $endDate : null,
                'yearly' => (bool) ($entry['yearly'] ?? false),
                'name' => trim($entry['name'] ?? '') ?: 'Company holiday',
            ];
        }

        return collect($normalized)
            ->unique('date')
            ->sortBy('date')
            ->values()
            ->all();
    }

    private function scheduleSettings(): WorkerScheduleSetting
    {
        return WorkerScheduleSetting::query()->firstOrCreate(
            ['id' => 1],
            [
                'default_work_hours' => config('slot_finder.default_work_hours', []),
                'holidays' => [],
            ]
        );
    }
}
