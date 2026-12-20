<?php

/*
 * Reminders check (Support\Reminders, ReminderSchedule, RemindersController).
 *
 * Run inside the Krayin container, after the migrations:
 *   php tests/reminders-check.php
 *
 * One database transaction, rolled back at the end. Nothing is sent.
 * Exit code = number of failed checks.
 */

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Webkul\Admin\Support\Reminders\Reminders;
use Webkul\Admin\Support\Reminders\ReminderSchedule;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
$app->instance('request', Request::create('/admin'));
config(['mail.default' => 'array', 'queue.default' => 'sync', 'cache.default' => 'array', 'slot_finder.timezone' => 'America/Chicago', 'automation.visits.in_app' => true]);

$pass = new class { public function handle($request, $next) { return $next($request); } };
foreach ([
    Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
    Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
    App\Http\Middleware\VerifyCsrfToken::class,
] as $class) {
    $app->instance($class, $pass);
}

$results = [];
$section = '';
$check = function (string $name, bool $ok, string $detail = '') use (&$results, &$section) {
    $results[] = compact('section', 'name', 'ok', 'detail');
};
$call = function (string $method, string $uri, array $params = []) use ($kernel) {
    $request = Request::create($uri, $method, $params);
    app()->instance('request', $request);

    return $kernel->handle($request);
};

$tz = 'America/Chicago';
$at = fn (string $local) => CarbonImmutable::parse($local, $tz);
$fmt = fn (?CarbonImmutable $c) => $c ? $c->setTimezone($tz)->format('Y-m-d H:i') : 'none';
$rule = fn (array $r) => $r + ['repeat' => 'none', 'every' => 1, 'days' => [], 'times' => ['09:00'], 'starts_on' => '2027-01-04', 'ends' => 'never'];

// =====================================================================
$section = 'When it rings (repeat rules)';
// =====================================================================
$once = $rule(['times' => ['09:00']]);
$check('Once: rings at its time', $fmt(ReminderSchedule::next($once, $at('2027-01-04 08:00'))) === '2027-01-04 09:00');
$check('Once: nothing after its time', ReminderSchedule::next($once, $at('2027-01-04 09:00')) === null);
$check('Every 2 days', $fmt(ReminderSchedule::next($rule(['repeat' => 'daily', 'every' => 2]), $at('2027-01-04 10:00'))) === '2027-01-06 09:00');
$mwf = $rule(['repeat' => 'weekly', 'days' => [1, 3, 5], 'times' => ['15:00', '09:00']]); // 2027-01-04 is a Monday
$check('Weekly Mon/Wed/Fri at 9 and 3: Monday 10:00 -> Monday 3 PM', $fmt(ReminderSchedule::next($mwf, $at('2027-01-04 10:00'))) === '2027-01-04 15:00');
$check('... Monday 4 PM -> Wednesday 9 AM', $fmt(ReminderSchedule::next($mwf, $at('2027-01-04 16:00'))) === '2027-01-06 09:00');
$check('Every other week on Mon/Wed/Fri: Friday of week 1 -> Monday of week 3', $fmt(ReminderSchedule::next(array_merge($mwf, ['every' => 2]), $at('2027-01-08 16:00'))) === '2027-01-18 09:00',
    $fmt(ReminderSchedule::next(array_merge($mwf, ['every' => 2]), $at('2027-01-08 16:00'))));
$m31 = $rule(['repeat' => 'monthly', 'starts_on' => '2027-01-31']);
$check('Monthly on the 31st: February -> its last day, then March 31', $fmt(ReminderSchedule::next($m31, $at('2027-01-31 10:00'))) === '2027-02-28 09:00'
    && $fmt(ReminderSchedule::next($m31, $at('2027-02-28 10:00'))) === '2027-03-31 09:00');
$check('Yearly on Feb 29 -> Feb 28 in a normal year', $fmt(ReminderSchedule::next($rule(['repeat' => 'yearly', 'starts_on' => '2028-02-29']), $at('2028-03-01 00:00'))) === '2029-02-28 09:00');
$check('Ends after 3 times: only 3', count(ReminderSchedule::upcoming($rule(['repeat' => 'daily', 'ends' => 'after', 'ends_after' => 3]), $at('2027-01-01'), 10)) === 3);
$check('Ends on a date: none after it', $fmt(ReminderSchedule::next($rule(['repeat' => 'daily', 'ends' => 'on', 'ends_on' => '2027-01-05']), $at('2027-01-05 10:00'))) === 'none');
$check('Weekly without a day: never', ReminderSchedule::next($rule(['repeat' => 'weekly', 'days' => []]), $at('2027-01-01')) === null);
$check('Words: "Every weekday at 9:00 AM"', ReminderSchedule::describe($rule(['repeat' => 'weekly', 'days' => [1, 2, 3, 4, 5]])) === 'Every weekday at 9:00 AM');
$check('Words: "Every week on Mon, Wed and Fri at 9:00 AM and 3:00 PM"', ReminderSchedule::describe($mwf) === 'Every week on Mon, Wed and Fri at 9:00 AM and 3:00 PM', ReminderSchedule::describe($mwf));
$m31x = array_merge($m31, ['every' => 2, 'ends' => 'after', 'ends_after' => 5]);
$check('Words: "Every 2 months on the 31st at 9:00 AM, 5 times"', ReminderSchedule::describe($m31x) === 'Every 2 months on the 31st at 9:00 AM, 5 times', ReminderSchedule::describe($m31x));
$check('Words: once, until', str_starts_with(ReminderSchedule::describe($once), 'Once, Mon, Jan 4, 2027 at 9:00 AM')
    && str_ends_with(ReminderSchedule::describe($rule(['repeat' => 'daily', 'ends' => 'on', 'ends_on' => '2027-02-01'])), ', until Feb 1, 2027'));

DB::beginTransaction();

try {
    $adminId = (int) DB::table('users')->join('roles', 'roles.id', '=', 'users.role_id')
        ->where('roles.permission_type', 'all')->where('users.status', 1)->value('users.id');
    $admin = Webkul\User\Models\User::find($adminId);
    auth()->guard('user')->setUser($admin);
    $service = app(Reminders::class);
    $now = CarbonImmutable::now($tz);
    $future = $now->addDays(2);

    // =====================================================================
    $section = 'Saving';
    // =====================================================================
    $refused = function (array $input) use ($service, $adminId) {
        try {
            $service->save($adminId, $input);

            return [];
        } catch (ValidationException $e) {
            return array_keys($e->errors());
        }
    };
    $base = ['title' => 'Call Jane back', 'starts_on' => $future->toDateString(), 'times' => ['10:00'], 'repeat' => 'none'];
    $check('No title -> refused', $refused(['title' => ''] + $base) === ['title']);
    $check('Weekly without a day -> refused', in_array('days', $refused(['repeat' => 'weekly', 'days' => []] + $base), true));
    $check('Once, in the past -> refused ("already passed")', in_array('starts_on', $refused(['starts_on' => $now->subDay()->toDateString()] + $base), true));
    [$id, $next] = $service->save($adminId, $base);
    $row = DB::table('txn_reminders')->find($id);
    $check('Saved for the user, rings at its time', $row && (int) $row->user_id === $adminId && $fmt($next) === $future->toDateString().' 10:00'
        && $fmt(CarbonImmutable::parse($row->next_at, 'UTC')) === $future->toDateString().' 10:00');

    // =====================================================================
    $section = 'Ringing';
    // =====================================================================
    // As if its time came 5 minutes ago (the rule and next_at agree).
    $fiveAgo = $now->subMinutes(5);
    $past = $fiveAgo->utc()->toDateTimeString();
    DB::table('txn_reminders')->where('id', $id)->update(['next_at' => $past, 'starts_on' => $fiveAgo->toDateString(), 'times' => json_encode([$fiveAgo->format('H:i')])]);
    $notesBefore = DB::table('txn_notifications')->where('user_id', $adminId)->where('kind', 'reminder')->count();
    $ringing = $service->due($adminId);
    $row = DB::table('txn_reminders')->find($id);
    $check('Due -> ringing, one-time: nothing left to ring', $ringing->pluck('id')->contains($id) && $row->ringing_at === $past && $row->next_at === null && (int) $row->rang_count === 1);
    $check('... a notification in the bell', DB::table('txn_notifications')->where('user_id', $adminId)->where('kind', 'reminder')->count() === $notesBefore + 1);
    $service->due($adminId);
    $check('Asking again (another open page) doesn\'t ring it twice', DB::table('txn_notifications')->where('user_id', $adminId)->where('kind', 'reminder')->count() === $notesBefore + 1);

    $snoozedAt = $service->snooze($adminId, $id, 10);
    $row = DB::table('txn_reminders')->find($id);
    $check('Snooze 10 min -> not ringing, back in 10 minutes', $row->ringing_at === null && $snoozedAt && abs($snoozedAt->diffInSeconds(CarbonImmutable::now('UTC')->addMinutes(10), true)) < 5);
    DB::table('txn_reminders')->where('id', $id)->update(['snooze_at' => $now->subMinute()->utc()->toDateTimeString()]);
    $service->due($adminId);
    $check('Snooze over -> rings again', DB::table('txn_reminders')->find($id)->ringing_at !== null && DB::table('txn_reminders')->find($id)->snooze_at === null);
    $service->done($adminId, $id);
    $check('Done (one-time) -> finished', DB::table('txn_reminders')->find($id)->done_at !== null);

    [$daily] = $service->save($adminId, ['title' => 'Check the waiting list', 'starts_on' => $now->subDays(10)->toDateString(), 'times' => ['08:00'], 'repeat' => 'daily']);
    DB::table('txn_reminders')->where('id', $daily)->update(['next_at' => $now->subDays(3)->utc()->toDateTimeString()]);
    $before = DB::table('txn_notifications')->where('user_id', $adminId)->where('kind', 'reminder')->count();
    $service->due($adminId);
    $row = DB::table('txn_reminders')->find($daily);
    $check('Daily, 3 days missed -> rings once, next time is in the future', DB::table('txn_notifications')->where('user_id', $adminId)->where('kind', 'reminder')->count() === $before + 1
        && CarbonImmutable::parse($row->next_at, 'UTC')->isFuture() && $row->ringing_at !== null);
    $service->done($adminId, $daily);
    $row = DB::table('txn_reminders')->find($daily);
    $check('Done (repeating) -> keeps going', $row->done_at === null && $row->ringing_at === null && $row->next_at !== null);
    $nextBefore = $row->next_at;
    $service->done($adminId, $daily);
    $row = DB::table('txn_reminders')->find($daily);
    $check('Done before it rings (repeating) -> skips that one, a day later', $row->done_at === null
        && $fmt(CarbonImmutable::parse($row->next_at, 'UTC')) === $fmt(CarbonImmutable::parse($nextBefore, 'UTC')->setTimezone($tz)->addDay()));
    $service->stop($adminId, $daily);
    $check('Stop repeating -> finished, never rings again', DB::table('txn_reminders')->find($daily)->done_at !== null && DB::table('txn_reminders')->find($daily)->next_at === null);

    // =====================================================================
    $section = 'Pages and popup';
    // =====================================================================
    $leadId = (int) DB::table('leads')->orderByDesc('id')->value('id');
    $page = $call('GET', route('admin.reminders.index', [], false));
    $check('Reminders page opens', $page->getStatusCode() === 200 && str_contains((string) $page->getContent(), 'New reminder'), 'HTTP '.$page->getStatusCode());
    if ($leadId) {
        $page = $call('GET', route('admin.reminders.index', ['lead' => $leadId], false));
        $check('"Add reminder" from a lead: the composer opens linked to it', str_contains((string) $page->getContent(), 'name="lead_id" value="'.$leadId.'"'));
        $leadPage = $call('GET', route('admin.leads.view', $leadId, false));
        $check('Lead page has the Reminders card with "Add reminder"', str_contains((string) $leadPage->getContent(), route('admin.reminders.index', ['lead' => $leadId])));
    }

    $response = $call('POST', route('admin.reminders.store', [], false), ['title' => 'Weekly pipeline review', 'starts_on' => $future->toDateString(), 'times' => ['09:00', '15:00'], 'repeat' => 'weekly', 'every' => 1, 'days' => [1, 3, 5], 'ends' => 'never']);
    $made = DB::table('txn_reminders')->where('user_id', $adminId)->where('title', 'Weekly pipeline review')->first();
    $check('New reminder from the form: saved, back to the page', $response->isRedirect() && $made && json_decode($made->times, true) === ['09:00', '15:00'] && json_decode($made->days, true) === [1, 3, 5]);

    $preview = json_decode((string) $call('POST', route('admin.reminders.preview', [], false), ['starts_on' => $future->toDateString(), 'times' => ['09:00'], 'repeat' => 'weekly', 'days' => [1, 2, 3, 4, 5]])->getContent(), true);
    $check('Live summary: "Every weekday at 9:00 AM" and 5 next times', ($preview['summary'] ?? '') === 'Every weekday at 9:00 AM' && count($preview['next'] ?? []) === 5, json_encode($preview));

    DB::table('txn_reminders')->where('id', $made->id)->update(['next_at' => $now->subMinute()->utc()->toDateTimeString()]);
    $json = json_decode((string) $call('GET', route('admin.reminders.ringing', [], false))->getContent(), true);
    $check('Popup call: the due reminder is ringing, with its words', ($json['count'] ?? 0) >= 1 && collect($json['reminders'])->contains(fn ($r) => $r['id'] === (int) $made->id && $r['repeating'] && str_starts_with($r['summary'], 'Every week on Mon, Wed and Fri')));
    $act = json_decode((string) $call('POST', route('admin.reminders.act', $made->id, false), ['action' => 'snooze', 'minutes' => 30])->getContent(), true);
    $check('Popup Snooze (+/- to 30 min) -> snoozed', ($act['ok'] ?? false) && DB::table('txn_reminders')->find($made->id)->snooze_at !== null);

    $dashboard = $call('GET', '/admin/dashboard');
    $check('Every page has the popup and the top-bar Reminders button', str_contains((string) $dashboard->getContent(), 'txnRemSound') && str_contains((string) $dashboard->getContent(), 'id="txn-rem-count"'));

    // Someone else's reminder is invisible.
    $otherId = (int) DB::table('users')->where('id', '!=', $adminId)->value('id');
    if ($otherId) {
        $theirs = DB::table('txn_reminders')->insertGetId(['user_id' => $otherId, 'title' => 'Not yours', 'repeat' => 'none', 'every' => 1, 'times' => '["09:00"]', 'starts_on' => $future->toDateString(), 'ends' => 'never', 'next_at' => $now->subMinute()->utc()->toDateTimeString(), 'created_at' => now(), 'updated_at' => now()]);
        // Refused: Krayin answers with its 404 page (status 404, or its HTML error page), never {"ok": true}.
        $response = $call('POST', route('admin.reminders.act', $theirs, false), ['action' => 'done']);
        $refusedAct = ! (json_decode((string) $response->getContent(), true)['ok'] ?? false)
            && ($response->getStatusCode() === 404 || preg_match('/<title>\s*404\b/', (string) $response->getContent()) || $response->getStatusCode() >= 400);
        $json = json_decode((string) $call('GET', route('admin.reminders.ringing', [], false))->getContent(), true);
        $theirRow = DB::table('txn_reminders')->find($theirs);
        $check('Another user\'s reminder: not shown, not rung, can\'t be touched', $refusedAct && ! collect($json['reminders'])->contains('id', $theirs)
            && $theirRow->ringing_at === null && $theirRow->done_at === null,
            'HTTP '.$response->getStatusCode().', ringing_at '.var_export($theirRow->ringing_at, true).', done_at '.var_export($theirRow->done_at, true));
    }

    $workerRole = \Webkul\Admin\Support\Portal\WorkerPortal::roleId();
    if ($workerRole) {
        $worker = (new Webkul\User\Models\User)->forceFill(['id' => 999999, 'name' => 'Reminder Check Worker', 'role_id' => $workerRole, 'status' => 1]);
        $check('A worker-only login has no reminders', ! Reminders::allowed($worker));
    }
} catch (Throwable $exception) {
    $check('No unexpected error', false, $exception->getMessage().' @ '.basename($exception->getFile()).':'.$exception->getLine());
} finally {
    DB::rollBack();
}

$current = null;
$failed = 0;
foreach ($results as $result) {
    if ($result['section'] !== $current) {
        $current = $result['section'];
        echo PHP_EOL."== {$current}".PHP_EOL;
    }
    $failed += $result['ok'] ? 0 : 1;
    echo '  '.($result['ok'] ? 'PASS' : 'FAIL').'  '.$result['name'].($result['ok'] || $result['detail'] === '' ? '' : "  [{$result['detail']}]").PHP_EOL;
}
echo PHP_EOL.count($results).' checks, '.(count($results) - $failed).' passed, '.$failed.' failed. Database rolled back.'.PHP_EOL;

exit($failed);
