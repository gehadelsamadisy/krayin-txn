<?php

/*
 * Flexible schedules and staff appointments check:
 *  - WorkerAvailability: breaks, visit-time choice per weekday, a worker's
 *    changed day (even on a holiday), holidays over several days and every
 *    year, company special hours, time off; the old [start, end] hours form.
 *  - Working hours page (Settings) and worker form save the new fields; the old Workers address redirects.
 *  - Appointments booked in Krayin only (no Cal.com call): on the schedule,
 *    a busy worker refused unless "book anyway"; moved and cancelled by an
 *    admin; a role without the admin permissions gets 403.
 *
 * Run inside the Krayin container, after the migrations:
 *   php tests/schedule-appointments-check.php
 *
 * One database transaction, rolled back at the end. Mail goes to the array
 * driver; the check customer has no phone, email or Yelp lead: nothing is sent.
 * Exit code = number of failed checks.
 */

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Admin\Models\ScheduleOverride;
use Webkul\Admin\Models\Worker;
use Webkul\Admin\Models\WorkerScheduleSetting;
use Webkul\Admin\Support\Contact\WorkerAvailability;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
$app->instance('request', Request::create('/admin'));
config(['mail.default' => 'array', 'queue.default' => 'sync', 'cache.default' => 'array', 'calcom.api_key' => null]);

$pass = new class { public function handle($request, $next) { return $next($request); } };
foreach ([
    Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
    Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
    App\Http\Middleware\VerifyCsrfToken::class,
] as $class) {
    $app->instance($class, $pass);
}

// Nothing can leave: the check customer has no email, phone or Yelp lead, mail
// goes to the array driver and Cal.com has no key.

$call = function (string $method, string $uri, array $params = []) use ($kernel) {
    $request = Request::create($uri, $method, $params);
    $request->headers->set('Accept', $method === 'GET' && str_contains($uri, '/check') ? 'application/json' : 'text/html');
    app()->instance('request', $request);

    return $kernel->handle($request);
};

// What a response was, for failure details: status, redirect, validation error, error page text.
$why = function ($response): string {
    $parts = ['HTTP '.$response->getStatusCode()];
    if ($response->isRedirect()) { $parts[] = '-> '.$response->headers->get('Location'); }
    $errors = session('errors');
    if ($errors && method_exists($errors, 'all') && $errors->all()) { $parts[] = 'errors: '.implode(' | ', $errors->all()); }
    $exception = $response->exception ?? null;
    if ($exception) { $parts[] = get_class($exception).': '.$exception->getMessage().' @ '.basename($exception->getFile()).':'.$exception->getLine(); }
    if (! $response->isRedirect() && ! $exception) { $parts[] = mb_substr(trim(preg_replace('/\s+/', ' ', strip_tags((string) $response->getContent()))), 0, 200); }

    return implode('; ', $parts);
};

$results = [];
$check = function (string $name, bool $ok, string $detail = '') use (&$results) {
    $results[] = compact('name', 'ok', 'detail');
};

$tz = config('slot_finder.timezone');
config(['slot_finder.slot_times' => ['09:00', '11:00', '13:00', '15:00', '17:00'], 'slot_finder.visit_minutes' => 60]);

DB::beginTransaction();

try {
    $adminId = DB::table('users')->join('roles', 'roles.id', '=', 'users.role_id')
        ->where('roles.permission_type', 'all')->where('users.status', 1)->value('users.id');
    $admin = Webkul\User\Models\User::find($adminId);
    auth()->guard('user')->setUser($admin);

    WorkerScheduleSetting::query()->updateOrCreate(['id' => 1], [
        'default_work_hours' => array_fill_keys(range(1, 5), ['09:00', '18:00']),
        'holidays' => [],
    ]);
    ScheduleOverride::query()->delete();

    // A Monday a few weeks ahead, so nothing real is in the way.
    $monday = CarbonImmutable::now($tz)->addWeeks(6)->startOfWeek(CarbonImmutable::MONDAY);
    $day = fn (int $offset) => $monday->addDays($offset);
    $at = fn (CarbonImmutable $d, string $time) => CarbonImmutable::createFromFormat('!Y-m-d H:i', $d->toDateString().' '.$time, $tz);

    $make = fn (string $name, array $extra = []) => Worker::query()->create($extra + [
        'name' => $name, 'is_active' => true, 'start_address' => '1 Check St, Houston, TX',
        'home_latitude' => 29.76, 'home_longitude' => -95.37, 'priority' => 9,
    ])->load('timeOffs');

    // ---------------------------------------------------------------- engine
    $company = $make('Flex Company Hours');
    $fresh = fn () => new WorkerAvailability($tz);

    $check('Company hours: Monday 9-6 gives all five slots', $fresh()->slotTimes($company, $day(0)) === ['09:00', '11:00', '13:00', '15:00', '17:00']);
    $check('Company hours: Saturday is a day off', $fresh()->slotTimes($company, $day(5)) === []);

    $breaks = $make('Flex Breaks', ['work_hours' => [1 => [['09:00', '12:00'], ['14:00', '18:00']]]]);
    $check('Break 12-2: 9 and 11, then 3 and 5 (1 PM is skipped)', $fresh()->slotTimes($breaks, $day(0)) === ['09:00', '11:00', '15:00', '17:00'], implode(',', $fresh()->slotTimes($breaks, $day(0))));
    $check('Own week: Tuesday blank = day off', $fresh()->slotTimes($breaks, $day(1)) === []);

    $legacy = $make('Flex Legacy', ['work_hours' => [1 => ['13:00', '18:00']]]);
    $check('Old [start, end] hours still read', $fresh()->slotTimes($legacy, $day(0)) === ['13:00', '15:00', '17:00']);

    $picky = $make('Flex Picky', ['slot_times' => [1 => ['11:00', '15:00'], 2 => []]]);
    $check('Chosen visit times: Monday only 11 and 3', $fresh()->slotTimes($picky, $day(0)) === ['11:00', '15:00']);
    $check('Chosen visit times: Tuesday none ticked = none offered', $fresh()->slotTimes($picky, $day(1)) === []);
    $check('Chosen visit times: Wednesday not set = every time that fits', count($fresh()->slotTimes($picky, $day(2))) === 5);

    // Company holiday over two days, a yearly one, a worker's changed day on a holiday.
    WorkerScheduleSetting::query()->whereKey(1)->update(['holidays' => [
        ['date' => $day(1)->toDateString(), 'end_date' => $day(2)->toDateString(), 'name' => 'Two-day check', 'yearly' => false],
        ['date' => $day(3)->subYears(2)->toDateString(), 'end_date' => null, 'name' => 'Yearly check', 'yearly' => true],
    ]]);
    $check('Holiday over two days: both days closed', $fresh()->slotTimes($company, $day(1)) === [] && $fresh()->slotTimes($company, $day(2)) === []);
    $check('Yearly holiday from two years ago: closed this year too', $fresh()->holidayOn($day(3))['name'] ?? null) === 'Yearly check';
    $check('Day after the holidays: open again', count($fresh()->slotTimes($company, $day(4))) === 5);

    ScheduleOverride::query()->create(['worker_id' => $company->id, 'date' => $day(1)->toDateString(), 'ranges' => [['10:00', '14:00']], 'note' => 'Covering']);
    ScheduleOverride::query()->create(['worker_id' => $company->id, 'date' => $day(5)->toDateString(), 'ranges' => [['09:00', '12:00']]]);
    $check('Worker changed day on a holiday: works 10-2 (11 and 1)', $fresh()->slotTimes($company, $day(1)) === ['11:00', '13:00']);
    $check('Worker changed day on a Saturday: works 9-12', $fresh()->slotTimes($company, $day(5)) === ['09:00', '11:00']);
    $check('Other workers still off on the holiday', $fresh()->slotTimes($breaks, $day(1)) === [] && $fresh()->slotTimes($legacy, $day(1)) === []);

    ScheduleOverride::query()->create(['worker_id' => null, 'date' => $day(4)->toDateString(), 'ranges' => [['09:00', '13:00']], 'note' => 'Close early']);
    $check('Company special hours 9-1: everyone cut (9 and 11)', $fresh()->slotTimes($company, $day(4)) === ['09:00', '11:00']);

    DB::table('worker_time_offs')->insert(['worker_id' => $legacy->id, 'start_date' => $day(0)->toDateString(), 'end_date' => $day(0)->toDateString(), 'start_time' => '15:00', 'end_time' => '16:00', 'type' => 'personal', 'created_at' => now(), 'updated_at' => now()]);
    $check('Part-day time off 3-4 takes out the 3 PM slot', $fresh()->slotTimes($legacy->fresh()->load('timeOffs'), $day(0)) === ['13:00', '17:00']);
    $check('problem(): outside hours named', str_starts_with((string) $fresh()->problem($breaks, $at($day(0), '12:30'), $at($day(0), '13:30')), 'Outside work hours'));
    $check('problem(): holiday named', $fresh()->problem($breaks, $at($day(1), '09:00'), $at($day(1), '10:00')) === 'Company holiday: Two-day check');

    // --------------------------------------------------------------- saving
    $r = $call('PUT', route('admin.settings.txn.working_hours.update', [], false), [
        'default_work_hours' => [1 => [['start' => '08:00', 'end' => '12:00'], ['start' => '13:00', 'end' => '17:00']]],
        'holidays' => [['name' => 'Saved holiday', 'date' => $day(7)->toDateString(), 'end_date' => $day(8)->toDateString(), 'yearly' => '1']],
        'special_hours' => [['date' => $day(9)->toDateString(), 'start' => '09:00', 'end' => '12:00', 'note' => 'Saved special']],
    ]);
    $settings = WorkerScheduleSetting::query()->find(1);
    $check('Company page saves two blocks on Monday', ($settings->default_work_hours[1] ?? null) === [['08:00', '12:00'], ['13:00', '17:00']], json_encode($settings->default_work_hours));
    $check('Company page saves a two-day yearly holiday', ($settings->holidays[0]['end_date'] ?? null) === $day(8)->toDateString() && ($settings->holidays[0]['yearly'] ?? false) === true);
    $check('Company page saves special hours', ScheduleOverride::query()->whereNull('worker_id')->whereDate('date', $day(9)->toDateString())->exists());
    $r = $call('PUT', route('admin.settings.txn.working_hours.update', [], false), ['default_work_hours' => [1 => [['start' => '09:00', 'end' => '13:00'], ['start' => '12:00', 'end' => '17:00']]]]);
    $check('Overlapping blocks refused', $r->isRedirect() && session('errors')?->has('default_work_hours.1.start'));
    $hoursPage = $call('GET', route('admin.settings.txn.working_hours', [], false));
    $check('Working hours page opens under Settings', $hoursPage->getStatusCode() === 200 && str_contains((string) $hoursPage->getContent(), 'Default weekly hours'), $why($hoursPage));
    $old = $call('GET', route('admin.contacts.workers.settings', [], false));
    $check('Old Workers address redirects to Settings', $old->isRedirect() && str_contains((string) $old->headers->get('Location'), 'settings/txn/working-hours'), $why($old));
    $check('Worker form opens', $call('GET', route('admin.contacts.workers.edit', $breaks->id, false))->getStatusCode() === 200);

    // ----------------------------------------------------------- appointments
    $worker = $make('Flex Appointment Worker', ['work_hours' => array_fill_keys(range(1, 5), [['08:00', '18:00']])]);
    $other = $make('Flex Appointment Other', ['work_hours' => array_fill_keys(range(1, 5), [['08:00', '18:00']])]);
    $personId = DB::table('persons')->insertGetId(['name' => 'Flex Check Customer', 'emails' => json_encode([]), 'contact_numbers' => json_encode([]), 'created_at' => now(), 'updated_at' => now()]);
    $wed = $day(9)->addDays(-7); // a plain Wednesday, no holiday

    $r = $call('POST', route('admin.appointments.store', [], false), [
        'person_id' => $personId, 'worker_id' => $worker->id, 'date' => $wed->toDateString(), 'time' => '11:00', 'in_calcom' => 0, 'note' => 'Gate code 1',
    ]);
    $visit = $worker->activitiesBetween($at($wed, '00:00'), $at($wed, '23:59'))->where('type', 'meeting')->first();
    $check('Book (Krayin only) -> visit on the worker\'s day', $visit && $r->isRedirect(), 'HTTP '.$r->getStatusCode());
    $check('... linked to the customer, not as a participant', $visit && DB::table('person_activities')->where('activity_id', $visit->id)->where('person_id', $personId)->exists()
        && DB::table('activity_participants')->where('activity_id', $visit->id)->doesntExist());
    $page = $visit ? $call('GET', route('admin.appointments.show', $visit->id, false)) : null;
    // Krayin shows its error page with status 200, so the page must also show the visit.
    $check('Appointment page opens', $page && $page->getStatusCode() === 200 && str_contains((string) $page->getContent(), 'Flex Check Customer') && str_contains((string) $page->getContent(), 'Change this appointment'), $page ? $why($page) : 'no visit');
    $check('Booking page opens with the customer', $call('GET', route('admin.appointments.create', ['person' => $personId], false))->getStatusCode() === 200);

    $r = $call('POST', route('admin.appointments.store', [], false), ['person_id' => $personId, 'worker_id' => $worker->id, 'date' => $wed->toDateString(), 'time' => '11:00', 'in_calcom' => 0]);
    $check('Same time again -> refused (already booked)', $worker->activitiesBetween($at($wed, '11:00'), $at($wed, '12:00'))->count() === 1);
    $r = $call('POST', route('admin.appointments.store', [], false), ['person_id' => $personId, 'worker_id' => $worker->id, 'date' => $wed->toDateString(), 'time' => '11:00', 'in_calcom' => 0, 'force' => 1]);
    $check('... "Book anyway" books it', $worker->activitiesBetween($at($wed, '11:00'), $at($wed, '12:00'))->count() === 2);

    $json = json_decode($call('GET', route('admin.appointments.check', ['worker' => $worker->id, 'date' => $wed->toDateString(), 'time' => '20:00'], false))->getContent(), true);
    $check('Live check: 8 PM is outside hours', ($json['ok'] ?? true) === false && str_starts_with((string) ($json['problem'] ?? ''), 'Outside work hours'), json_encode($json));

    if ($visit) {
        $r = $call('POST', route('admin.appointments.reschedule', $visit->id, false), ['worker_id' => $other->id, 'date' => $wed->toDateString(), 'time' => '15:00', 'reason' => 'Check move']);
        $visit->refresh();
        $check('Admin moves it to 3 PM with the other worker', $visit->schedule_from->format('H:i') === '15:00' && $visit->workers()->pluck('workers.id')->all() === [$other->id], $visit->schedule_from->format('H:i').' — '.$why($r));
        $check('... customer notice recorded (nothing really sent: no contact details)', ! \Illuminate\Support\Facades\Schema::hasTable('txn_events') || DB::table('txn_events')->where('event', 'customer_notified')->where('person_id', $personId)->exists());
        $check('... history kept on the visit', str_contains((string) json_encode($visit->additional), 'Check move'));

        $r = $call('POST', route('admin.appointments.cancel', $visit->id, false), ['reason' => 'Check cancel']);
        $visit->refresh();
        $check('Cancel without typing CANCEL -> refused, still booked', ! $visit->is_done, $why($r));
        $r = $call('POST', route('admin.appointments.cancel', $visit->id, false), ['reason' => 'Check cancel', 'confirm' => 'cancle']);
        $visit->refresh();
        $check('... a misspelled word -> refused', ! $visit->is_done, $why($r));
        $r = $call('POST', route('admin.appointments.cancel', $visit->id, false), ['reason' => 'Check cancel', 'confirm' => ' cancel ']);
        $visit->refresh();
        $check('Admin cancels it with CANCEL typed (any case) -> done, "Cancelled:" title', $visit->is_done && str_starts_with($visit->title, 'Cancelled: '), $why($r));

        // An office role without the admin permissions.
        $roleId = DB::table('roles')->insertGetId(['name' => 'Flex check office', 'description' => 'test', 'permission_type' => 'custom', 'permissions' => json_encode(['appointments', 'appointments.create', 'contacts', 'contacts.workers']), 'created_at' => now(), 'updated_at' => now()]);
        $office = $admin->replicate();
        $office->email = 'flex-check-office@example.invalid';
        $office->role_id = $roleId;
        $office->save();
        auth()->guard('user')->setUser($office->fresh());
        $openVisit = $worker->activitiesBetween($at($wed, '11:00'), $at($wed, '12:00'))->first();
        $r = $call('POST', route('admin.appointments.reschedule', $openVisit->id, false), ['worker_id' => $worker->id, 'date' => $wed->toDateString(), 'time' => '09:00', 'reason' => 'x']);
        $check('Office role: reschedule refused (403)', $r->getStatusCode() === 403, $why($r));
        $r = $call('POST', route('admin.appointments.cancel', $openVisit->id, false), ['reason' => 'x', 'confirm' => 'CANCEL']);
        $check('Office role: cancel refused (403)', $r->getStatusCode() === 403, $why($r));
        $page = $call('GET', route('admin.appointments.show', $openVisit->id, false));
        $check('Office role: page opens without the buttons', $page->getStatusCode() === 200 && ! str_contains($page->getContent(), 'Move appointment'));
        auth()->guard('user')->setUser($admin);
    }

    $check('Worker schedule page opens', $call('GET', route('admin.contacts.workers.schedule', ['worker' => $worker->id, 'date' => $wed->toDateString()], false))->getStatusCode() === 200);
} catch (Throwable $exception) {
    $check('Check script crashed', false, get_class($exception).': '.$exception->getMessage().' @ '.basename($exception->getFile()).':'.$exception->getLine());
} finally {
    DB::rollBack();
}

$failed = 0;
echo "\n== Flexible schedules and appointments\n";
foreach ($results as $result) {
    $failed += $result['ok'] ? 0 : 1;
    echo ($result['ok'] ? '  PASS  ' : '  FAIL  ').$result['name'].($result['detail'] !== '' && ! $result['ok'] ? "  [{$result['detail']}]" : '')."\n";
}
echo "\n".count($results).' checks, '.(count($results) - $failed)." passed, {$failed} failed. Database rolled back.\n";

exit(min($failed, 255));
