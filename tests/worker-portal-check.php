<?php

/*
 * My work check (worker portal): a worker logs in and sees only their own
 * visits; another worker's visit and the rest of Krayin are closed; mark
 * done and notes work without any activity event (no workflow email); the
 * admin links, creates and unlinks worker logins; the Worker role migration
 * can run twice.
 *
 * Run inside the Krayin container, after the migrations:
 *   php tests/worker-portal-check.php
 *
 * One database transaction, rolled back at the end. Outgoing HTTP is faked
 * and mail is faked, so nothing is sent. Test data lives in March 2031.
 * Exit code = number of failed checks.
 */

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Schema;
use Webkul\Admin\Models\Worker;
use Webkul\Admin\Support\Portal\WorkerPortal;
use Webkul\Contact\Repositories\PersonRepository;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
$app->instance('request', Request::create('/admin'));
config(['mail.default' => 'array', 'queue.default' => 'sync', 'cache.default' => 'array']);
Http::fake();
Mail::fake();

$pass = new class { public function handle($request, $next) { return $next($request); } };
foreach ([
    Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
    Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
    App\Http\Middleware\VerifyCsrfToken::class,
] as $class) {
    $app->instance($class, $pass);
}

$call = function (string $method, string $uri, array $params = []) use ($kernel) {
    $request = Request::create($uri, $method, $params);
    app()->instance('request', $request);

    return $kernel->handle($request);
};

// Which mails the fake caught (class and subject), for failure details.
$mailsCaught = function (): string {
    $fake = \Illuminate\Support\Facades\Mail::getFacadeRoot();
    $read = fn (string $prop) => (function () use ($prop) { return property_exists($this, $prop) ? $this->{$prop} : []; })->call($fake);
    $list = [];
    foreach (['mailables' => 'sent', 'queuedMailables' => 'queued'] as $prop => $label) {
        foreach ((array) $read($prop) as $mailable) {
            $list[] = $label.' '.get_class($mailable).(isset($mailable->subject) && $mailable->subject ? ' "'.$mailable->subject.'"' : '').(property_exists($mailable, 'to') && $mailable->to ? ' to '.implode(',', array_column($mailable->to, 'address')) : '');
        }
    }

    return $list ? implode(' | ', $list) : 'none caught (sent through another mailer?)';
};

// How many mails the fake caught (sent + queued). Laravel's Mail::assert* helpers need
// PHPUnit, which the production image doesn't have, so the fake is read directly.
$mailCount = function (): int {
    $fake = \Illuminate\Support\Facades\Mail::getFacadeRoot();

    return (function () { return count($this->mailables ?? []) + count($this->queuedMailables ?? []); })->call($fake);
};
$results = [];
$check = function (string $name, bool $ok, string $detail = '') use (&$results) {
    $results[] = compact('name', 'ok', 'detail');
};

// Krayin renders its HTML error pages with HTTP 200, so also look at the title.
$isError = fn ($response, int $code) => $response->getStatusCode() === $code
    || (bool) preg_match("/<title>\s*{$code}\b/", (string) $response->getContent());
$body = fn ($response) => (string) $response->getContent();
$as = fn ($user) => auth()->guard('user')->setUser($user);
$additional = fn (int $id) => json_decode((string) DB::table('activities')->where('id', $id)->value('additional'), true) ?: [];

DB::beginTransaction();

try {
    $check('workers.user_id column exists (migration ran)', Schema::hasColumn('workers', 'user_id'));

    // Role migration: twice, still one role with the portal keys.
    $roleMigration = require __DIR__.'/../packages/Webkul/Admin/src/Database/Migrations/2026_11_30_000200_create_worker_role.php';
    $roleMigration->up();
    $roleMigration->up();
    $roles = DB::table('roles')->where('name', WorkerPortal::ROLE_NAME)->get();
    $rolePermissions = json_decode((string) ($roles->first()->permissions ?? '[]'), true) ?: [];
    $check('Role migration twice -> exactly one "Worker" role', $roles->count() === 1, $roles->count().' roles');
    $check('Worker role holds the My work keys, nothing else by default', ! array_diff(WorkerPortal::PERMISSIONS, $rolePermissions) && ! array_filter($rolePermissions, fn ($key) => ! str_starts_with($key, 'my_work')), json_encode($rolePermissions));
    $check('WorkerPortal::roleId() finds the same role', WorkerPortal::roleId() === (int) $roles->first()->id);

    $adminId = DB::table('users')->join('roles', 'roles.id', '=', 'users.role_id')
        ->where('roles.permission_type', 'all')->where('users.status', 1)->value('users.id');
    $admin = Webkul\User\Models\User::find($adminId);
    $as($admin);

    $make = fn (string $name) => Worker::query()->create([
        'name' => $name, 'is_active' => true, 'start_address' => '1 Check St, Houston, TX',
        'home_latitude' => 29.76, 'home_longitude' => -95.37, 'priority' => 9,
    ]);
    $workerA = $make('Portal Check Alice');
    $workerB = $make('Portal Check Bob');

    $personA = app(PersonRepository::class)->create([
        'entity_type' => 'persons', 'name' => 'Portal Customer One',
        'emails' => [['label' => 'work', 'value' => 'portal.one@txn-check.example']],
        'contact_numbers' => [['label' => 'work', 'value' => '(713) 555-0111']],
        'user_id' => $adminId,
    ]);
    $personB = app(PersonRepository::class)->create([
        'entity_type' => 'persons', 'name' => 'Portal Customer Two',
        'emails' => [['label' => 'work', 'value' => 'portal.two@txn-check.example']],
        'contact_numbers' => [['label' => 'work', 'value' => '(713) 555-0222']],
        'user_id' => $adminId,
    ]);

    $visit = function (Worker $worker, $person, string $from, string $to, string $title = 'Home visit', bool $done = false) use ($adminId) {
        $id = DB::table('activities')->insertGetId([
            'title' => $title.' - '.$person->name, 'type' => 'meeting', 'is_done' => $done ? 1 : 0, 'user_id' => $adminId,
            'location' => '2 Portal Ave, Houston, TX 77002', 'latitude' => 29.75, 'longitude' => -95.36,
            'comment' => "Booked on Cal.com by {$person->name}\nStatus: accepted\nGate code: 1234",
            'additional' => json_encode(['calcom' => ['uid' => 'portal-check-'.uniqid()]]),
            'schedule_from' => $from, 'schedule_to' => $to, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('activity_workers')->insert(['activity_id' => $id, 'worker_id' => $worker->id]);
        DB::table('person_activities')->insert(['activity_id' => $id, 'person_id' => $person->id]);

        return $id;
    };
    $day = '2031-03-04';
    $visitA = $visit($workerA, $personA, "{$day} 09:00:00", "{$day} 10:00:00");
    $visitB = $visit($workerB, $personB, "{$day} 11:00:00", "{$day} 12:00:00");
    $cancelledA = $visit($workerA, $personA, "{$day} 13:00:00", "{$day} 14:00:00", 'Cancelled: Home visit', true);

    // ---- Login account card (admin) ----
    $edit = $call('GET', route('admin.contacts.workers.edit', $workerA->id, false));
    $check('Worker edit page shows the Login account card with "No login"', $edit->getStatusCode() === 200 && str_contains($body($edit), 'Login account') && str_contains($body($edit), 'No login'), 'HTTP '.$edit->getStatusCode());

    $email = 'portal.worker@txn-check.example';
    $call('POST', route('admin.contacts.workers.login.create', $workerA->id, false), ['login_email' => $email, 'login_password' => 'short']);
    $check('Create login with a short password -> refused', DB::table('users')->where('email', $email)->doesntExist());

    $call('POST', route('admin.contacts.workers.login.create', $workerA->id, false), ['login_email' => $admin->email, 'login_password' => 'long-enough-1']);
    $check('Create login with an email already used by a user -> refused', $workerA->fresh()->user_id === null);

    $response = $call('POST', route('admin.contacts.workers.login.create', $workerA->id, false), ['login_email' => $email, 'login_password' => 'long-enough-1']);
    $workerUser = Webkul\User\Models\User::query()->where('email', $email)->first();
    $check('Create login -> user with role Worker, linked to the worker', $response->isRedirect() && $workerUser && (int) $workerUser->role_id === WorkerPortal::roleId() && (int) $workerA->fresh()->user_id === $workerUser->id);
    $check('Worker::forUser() finds the worker', Worker::forUser($workerUser)?->id === $workerA->id);
    $check('The new user is "portal-only"', $workerUser && WorkerPortal::isPortalOnly($workerUser));
    $check('Admin is not "portal-only"', ! WorkerPortal::isPortalOnly($admin));

    $call('POST', route('admin.contacts.workers.login.link', $workerB->id, false), ['user_id' => $workerUser->id]);
    $check('Link the same user to a second worker -> refused', $workerB->fresh()->user_id === null);

    $call('DELETE', route('admin.contacts.workers.login.unlink', $workerA->id, false));
    $check('Unlink -> worker has no login, user account kept', $workerA->fresh()->user_id === null && Webkul\User\Models\User::query()->whereKey($workerUser->id)->exists());

    $call('POST', route('admin.contacts.workers.login.link', $workerA->id, false), ['user_id' => $workerUser->id]);
    $check('Link an existing user -> linked', (int) $workerA->fresh()->user_id === $workerUser->id);

    $adminPortal = $call('GET', route('admin.my_work.index', [], false));
    $check('Admin without a worker: My work says "not linked"', $adminPortal->getStatusCode() === 200 && str_contains($body($adminPortal), 'linked to a worker yet'));

    // ---- The worker's portal ----
    $workerUser = $workerUser->fresh();
    $as($workerUser);
    $fired = 0;
    Event::listen('activity.update.*', function () use (&$fired) { $fired++; });

    $dayPage = $call('GET', route('admin.my_work.index', ['date' => $day], false));
    $check('Day page opens', $dayPage->getStatusCode() === 200 && str_contains($body($dayPage), 'My work'), 'HTTP '.$dayPage->getStatusCode());
    $check('... shows the own visit with phone and Maps link', str_contains($body($dayPage), 'Portal Customer One') && str_contains($body($dayPage), 'tel:7135550111') && str_contains($body($dayPage), 'google.com/maps/search/?api=1&amp;query='));
    $check('... not the other worker\'s customer', ! str_contains($body($dayPage), '555-0222') && ! str_contains($body($dayPage), 'Portal Customer Two'));
    $check('... the cancelled visit shows as Cancelled', str_contains($body($dayPage), 'Cancelled'));

    $week = $call('GET', route('admin.my_work.week', ['date' => $day], false));
    $check('Week page opens with the visit', $week->getStatusCode() === 200 && str_contains($body($week), 'Portal Customer One'), 'HTTP '.$week->getStatusCode());

    $routePage = $call('GET', route('admin.my_work.route', ['date' => $day], false));
    $check('Route page opens with the stop', $routePage->getStatusCode() === 200 && str_contains($body($routePage), 'Portal Customer One') && str_contains($body($routePage), 'mw-map'), 'HTTP '.$routePage->getStatusCode());

    $own = $call('GET', route('admin.my_work.visits.show', $visitA, false));
    $check('Own visit details open, with the booking answers (gate code)', $own->getStatusCode() === 200 && str_contains($body($own), '(713) 555-0111') && str_contains($body($own), 'Mark done') && str_contains($body($own), 'Gate code: 1234'), 'HTTP '.$own->getStatusCode());

    $other = $call('GET', route('admin.my_work.visits.show', $visitB, false));
    $check('Another worker\'s visit -> 403', $isError($other, 403) && ! str_contains($body($other), '555-0222'), 'HTTP '.$other->getStatusCode());

    $leads = $call('GET', '/admin/leads');
    $check('Leads -> blocked', $isError($leads, 401) || $isError($leads, 403), 'HTTP '.$leads->getStatusCode());

    $search = $call('GET', '/admin/contacts/persons/search', ['query' => 'Portal']);
    $check('Person search (no ACL key in Krayin) -> 403 for a worker', $isError($search, 403) && ! str_contains($body($search), 'Portal Customer Two'), 'HTTP '.$search->getStatusCode());

    $dashboard = $call('GET', '/admin/dashboard');
    $check('Dashboard -> redirected to My work', $dashboard->isRedirect() && str_contains((string) $dashboard->headers->get('Location'), '/my-work'), 'HTTP '.$dashboard->getStatusCode());

    // Sidebar = top-level menu.php items the user has permission for (Krayin filters by key).
    $menu = collect(config('menu.admin'))->filter(fn ($item) => ! str_contains($item['key'], '.') && bouncer()->hasPermission($item['key']))->pluck('key')->values()->all();
    $check('Sidebar for a worker: only My work', $menu === ['my_work'], json_encode($menu));

    // Mark done / undo / notes.
    $call('POST', route('admin.my_work.visits.done', $visitA, false), ['done' => 1]);
    $data = $additional($visitA);
    $check('Mark done -> is_done = 1, done_by / done_at stored', (int) DB::table('activities')->where('id', $visitA)->value('is_done') === 1 && (int) data_get($data, 'txn.done_by') === $workerUser->id && filled(data_get($data, 'txn.done_at')));
    $check('... Cal.com data kept', filled(data_get($data, 'calcom.uid')));

    $call('POST', route('admin.my_work.visits.done', $visitA, false), ['done' => 0]);
    $check('Undo -> is_done = 0', (int) DB::table('activities')->where('id', $visitA)->value('is_done') === 0);
    $call('POST', route('admin.my_work.visits.done', $visitA, false), ['done' => 1]);

    $call('POST', route('admin.my_work.visits.done', $visitB, false), ['done' => 1]);
    $check('Mark another worker\'s visit done -> refused', (int) DB::table('activities')->where('id', $visitB)->value('is_done') === 0);

    $title = DB::table('activities')->where('id', $cancelledA)->value('title');
    $call('POST', route('admin.my_work.visits.done', $cancelledA, false), ['done' => 0]);
    $check('Cancelled visit cannot be reopened', (int) DB::table('activities')->where('id', $cancelledA)->value('is_done') === 1 && DB::table('activities')->where('id', $cancelledA)->value('title') === $title);

    $call('POST', route('admin.my_work.visits.notes', $visitA, false), ['note' => 'Roof measured, 2 skylights.']);
    $notes = data_get($additional($visitA), 'txn.worker_notes', []);
    $check('Add note -> stored with time and name', count($notes) === 1 && $notes[0]['text'] === 'Roof measured, 2 skylights.' && $notes[0]['by'] === $workerA->name && filled($notes[0]['at']));
    $call('POST', route('admin.my_work.visits.notes', $visitB, false), ['note' => 'Should not land']);
    $check('Note on another worker\'s visit -> refused', data_get($additional($visitB), 'txn.worker_notes') === null);

    $shown = $call('GET', route('admin.my_work.visits.show', $visitA, false));
    $check('Visit page shows the note and "Done"', str_contains($body($shown), 'Roof measured, 2 skylights.') && str_contains($body($shown), 'Undo'));

    $check('No activity.update.* event fired (so no workflow email)', $fired === 0, "{$fired} fired");
    $mailOk = $mailCount() === 0;
    $check('No email sent or queued', $mailOk, $mailsCaught());

    if (Schema::hasTable('txn_events')) {
        $check('Event log has "visit_done" and "visit_note"', DB::table('txn_events')->where('event', 'visit_done')->where('person_id', $personA->id)->exists()
            && DB::table('txn_events')->where('event', 'visit_note')->where('person_id', $personA->id)->exists());
    }

    // ---- Google review email (Support\Automation\ReviewRequest): Mark done plans it, undo cancels it ----
    if (Schema::hasColumn('txn_scheduled_messages', 'activity_id')) {
        $reviewConfig = ['automation.enabled' => config('automation.enabled'), 'automation.email.enabled' => config('automation.email.enabled'),
            'automation.email.review_request' => config('automation.email.review_request'), 'lead_messages.google_review_url' => config('lead_messages.google_review_url')];
        config(['automation.enabled' => true, 'automation.email.enabled' => true, 'automation.email.review_request' => true, 'lead_messages.google_review_url' => 'https://g.page/r/portal-check/review']);
        $reviewRow = fn (string $status) => DB::table('txn_scheduled_messages')->where('kind', 'review_request')->where('activity_id', $visitA)->where('status', $status)->orderByDesc('id')->first();
        $mailsBeforeReview = $mailCount();

        $call('POST', route('admin.my_work.visits.done', $visitA, false), ['done' => 0]);
        $call('POST', route('admin.my_work.visits.done', $visitA, false), ['done' => 1]);
        $pendingReview = $reviewRow('pending');
        $check('Mark done (Google review email on) -> review email scheduled for the customer, nothing sent yet', $pendingReview && (int) $pendingReview->person_id === $personA->id && $mailCount() === $mailsBeforeReview,
            json_encode($pendingReview));

        $call('POST', route('admin.my_work.visits.done', $visitA, false), ['done' => 0]);
        $check('Mark not done -> the review email is cancelled', ! $reviewRow('pending') && $reviewRow('cancelled'));

        // Back to done (the checks below expect it), with the email switched back as it was.
        config($reviewConfig);
        $call('POST', route('admin.my_work.visits.done', $visitA, false), ['done' => 1]);
    }

    // ---- Field visits: chat with the office, "Can't finish", photos (VisitThread) ----
    \Illuminate\Support\Facades\Storage::fake('local');
    config([
        'sms.account_sid' => 'AC'.str_repeat('a', 32), 'sms.auth_token' => 'check-token', 'sms.messaging_service_sid' => 'MG'.str_repeat('b', 32),
        'txn.guard_sms' => true, 'sms.allowed_recipients' => ['+17135550199'],
        'automation.visits.worker_sms' => true, 'automation.visits.admin_email' => true,
        'automation.visits.chat_admin_email' => true, 'automation.visits.chat_worker_sms' => true,
        'automation.visits.photo_max_mb' => 10, 'automation.visits.photo_max_count' => 3,
    ]);
    $workerA->update(['phone' => '+1 713 555 0199']);
    $twilioTo = fn () => Http::recorded()->filter(fn ($pair) => str_contains($pair[0]->url(), 'api.twilio.com'))->map(fn ($pair) => $pair[0]->data()['To'] ?? '')->values();
    $chatOf = fn (int $workerId) => DB::table('txn_worker_messages')->where('worker_id', $workerId)->orderBy('id')->get();
    config(['automation.visits.stream_seconds' => 0]);
    $streamed = function ($response): string {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    };

    // The visit was marked done above (a done visit shows "Undo" instead of the two buttons).
    $call('POST', route('admin.my_work.visits.done', $visitA, false), ['done' => 0]);
    $page = $call('GET', route('admin.my_work.visits.show', $visitA, false));
    $check('Visit page (new look): own frame with the Chat button, Mark done / Can\'t finish / Photos, no per-visit chat', $page->getStatusCode() === 200
        && str_contains($body($page), 'class="mw-bar"') && str_contains($body($page), 'mw-bar-chat') && str_contains($body($page), "Can't finish")
        && str_contains($body($page), 'Add photos') && str_contains($body($page), 'Message the office') && ! str_contains($body($page), 'id="chat-body"'), 'HTTP '.$page->getStatusCode());
    $check('... Open in Maps goes to the visit\'s coordinates: Android chooser, Apple Maps, Google Maps, Waze', str_contains($body($page), 'geo:29.750000,-95.360000')
        && str_contains($body($page), 'maps.apple.com/?ll=29.750000,-95.360000') && str_contains($body($page), 'maps/search/?api=1&amp;query=29.750000,-95.360000') && str_contains($body($page), 'waze.com/ul?ll=29.750000,-95.360000'));
    $imported = "Lead source: YELP\nSource lead ID: abc123\nCSV record ID: 114\nService requested: Gutter cleaning\nEmail is proxied: yes\nReceived at: 2026-11-30\nAddress: 1 Main St\nCity: Houston\nState/province: TX\nPostal code: 77002\n\nOriginal lead message:\nTwo-story house, gutters overflow at the back.";
    $check('Worker sees only what the customer wrote, not the import\'s bookkeeping lines', \Webkul\Admin\Support\Portal\WorkerPortal::customerMessage($imported) === 'Two-story house, gutters overflow at the back.'
        && \Webkul\Admin\Support\Portal\WorkerPortal::customerMessage("Lead source: YELP\nCSV record ID: 9") === null
        && \Webkul\Admin\Support\Portal\WorkerPortal::customerMessage('Please call before coming.') === 'Please call before coming.');
    $zip = \Webkul\Admin\Support\Contact\MapsLink::area('77002, USA');
    $check('Lead with only a ZIP code -> Maps shows the ZIP area (search, not a point)', ($zip['area'] ?? false) === true && str_contains($zip['google'], 'query=77002%2C%20USA') && \Webkul\Admin\Support\Contact\MapsLink::area('') === null);
    $check('A visit without coordinates -> Maps by its address', str_contains((string) json_encode(\Webkul\Admin\Support\Contact\MapsLink::for(null, null, '2 Portal Ave, Houston, TX 77002')), 'query=2%20Portal%20Ave'));
    $dayMaps = $call('GET', route('admin.my_work.index', ['date' => $day], false));
    $check('Day list: Maps button with the coordinates', str_contains($body($dayMaps), 'geo:29.750000,-95.360000'));

    // Full schedule: the office's timetable, own visits only, no admin actions.
    $full = $call('GET', route('admin.my_work.schedule', ['date' => $day], false));
    $fullHtml = $body($full);
    $check('Full schedule: the same timetable as Workers Schedules, with the worker\'s visit (opens their visit page)', $full->getStatusCode() === 200 && str_contains($fullHtml, 'ws-calendar') && str_contains($fullHtml, 'Full schedule')
        && str_contains($fullHtml, route('admin.my_work.visits.show', $visitA, false)), 'HTTP '.$full->getStatusCode());
    $check('... not another worker\'s visit', ! str_contains($fullHtml, route('admin.my_work.visits.show', $visitB, false)));
    $check('... Route buttons open My work > Route', str_contains($fullHtml, route('admin.my_work.route', ['date' => $day], false)) && ! str_contains($fullHtml, '/contacts/workers/routes'));
    $check('... no admin actions (Book, Block time, Edit worker, open times)', ! str_contains($fullHtml, 'Book appointment') && ! str_contains($fullHtml, 'Block time') && ! str_contains($fullHtml, 'Edit worker') && ! str_contains($fullHtml, 'class="ws-open"'));
    $check('... a "Full schedule" tab on the other My work pages', str_contains($body($dayMaps), route('admin.my_work.schedule', ['date' => $day], false)) || str_contains($body($dayMaps), route('admin.my_work.schedule', [], false)));

    // Workers chat: one conversation per worker.
    $call('POST', route('admin.my_work.chat.send', [], false), ['body' => 'Running 10 minutes late.']);
    $first = $chatOf($workerA->id)->first();
    $check('Worker writes in the chat -> saved in their own conversation, unread for the admins', $first && $first->sender === 'worker' && $first->body === 'Running 10 minutes late.' && $first->activity_id === null && $first->read_by_admin_at === null);
    \Webkul\Admin\Support\Portal\WorkerChat::post($workerB, 'admin', 'Only for Bob', 'message', null, $admin);
    $chatPage = $call('GET', route('admin.my_work.chat', [], false));
    $check('Chat page shows the worker\'s own conversation only', $chatPage->getStatusCode() === 200 && str_contains($body($chatPage), 'Running 10 minutes late.') && ! str_contains($body($chatPage), 'Only for Bob'), 'HTTP '.$chatPage->getStatusCode());
    $stream = $streamed($call('GET', route('admin.my_work.chat.stream', [], false)));
    $check('... its live connection answers (ready + unread count, then bye)', str_contains($stream, 'event: ready') && str_contains($stream, '"unread"') && str_contains($stream, 'event: bye'), substr($stream, 0, 200));
    $check('Admins who get the email: active users with "All" permissions', in_array($admin->email, \Webkul\Admin\Support\Portal\VisitThread::adminEmails(), true) && ! in_array($workerUser->email, \Webkul\Admin\Support\Portal\VisitThread::adminEmails(), true));

    $call('POST', route('admin.my_work.visits.problem', $visitA, false), ['reason' => 'Other', 'note' => '']);
    $check('Can\'t finish with "Other" and no note -> refused', data_get($additional($visitA), 'txn.problem') === null);
    $call('POST', route('admin.my_work.visits.problem', $visitA, false), ['reason' => 'Made up reason']);
    $check('... a reason not in the list -> refused', data_get($additional($visitA), 'txn.problem') === null);
    $call('POST', route('admin.my_work.visits.problem', $visitA, false), ['reason' => 'Customer not home', 'note' => 'Knocked and called twice.']);
    $problem = data_get($additional($visitA), 'txn.problem');
    $last = $chatOf($workerA->id)->last();
    $check('Can\'t finish -> stored on the visit, not done any more, posted in the worker\'s chat with the visit', ($problem['reason'] ?? null) === 'Customer not home' && ($problem['note'] ?? null) === 'Knocked and called twice.'
        && (int) DB::table('activities')->where('id', $visitA)->value('is_done') === 0 && $last->kind === 'problem' && (int) $last->activity_id === $visitA && str_contains($last->body, 'Portal Customer One'), json_encode($problem));
    $dayAgain = $call('GET', route('admin.my_work.index', ['date' => $day], false));
    $check('... the day shows it as "Couldn\'t finish"', str_contains($body($dayAgain), 'is-problem') && str_contains($body($dayAgain), 'Couldn&#039;t finish'));

    // Photos and files (LeadFiles): a real 1x1 PNG, a text file, an HTML file.
    $check('txn_lead_files table exists (migration ran)', Schema::hasTable('txn_lead_files'));
    $pngPath = tempnam(sys_get_temp_dir(), 'png');
    file_put_contents($pngPath, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
    $txtPath = tempnam(sys_get_temp_dir(), 'txt');
    file_put_contents($txtPath, 'measurements: 12 x 30 ft');
    $htmlPath = tempnam(sys_get_temp_dir(), 'htm');
    file_put_contents($htmlPath, '<html><script>alert(1)</script></html>');
    $sendFiles = function (string $url, array $files, array $params = []) use ($kernel) {
        $request = Request::create($url, 'POST', $params, [], ['files' => $files]);
        app()->instance('request', $request);

        return $kernel->handle($request);
    };
    $upload = fn (int $id, array $files) => $sendFiles(route('admin.my_work.visits.files', $id, false), $files);
    $png = fn () => new \Illuminate\Http\UploadedFile($pngPath, 'roof.png', 'image/png', null, true);
    $txt = fn () => new \Illuminate\Http\UploadedFile($txtPath, 'notes.txt', 'text/plain', null, true);
    $filesOf = fn (int $activityId) => DB::table('txn_lead_files')->where('activity_id', $activityId)->orderBy('id')->get();
    $upload($visitA, [$png(), $txt()]);
    $fileRows = $filesOf($visitA);
    $check('Worker uploads a photo and a text file (any type) -> saved on the private disk, with who added them', $fileRows->count() === 2 && $fileRows->every(fn ($row) => \Illuminate\Support\Facades\Storage::disk('local')->exists($row->path) && $row->uploaded_by === $workerA->name)
        && $fileRows->pluck('mime')->contains('image/png') && $fileRows->pluck('mime')->contains('text/plain'), $fileRows->pluck('mime')->implode(','));
    $upload($visitA, [$png(), $png()]);
    $check('... more than the limit (3) -> refused', $filesOf($visitA)->count() === 2);
    // On a failure: what came back instead of the file (Krayin error pages are HTTP 200).
    $fileHeaders = fn ($response) => 'HTTP '.$response->getStatusCode().', '.$response->headers->get('Content-Type').', '.$response->headers->get('Content-Disposition')
        .(preg_match('/<title>([^<]*)<\/title>/', (string) $response->getContent(), $m) ? ', page "'.trim($m[1]).'"' : '');
    $photoView = $call('GET', route('admin.my_work.files.show', $fileRows->first()->id, false));
    $check('Worker opens their photo -> the image, in the browser', $photoView->getStatusCode() === 200 && str_starts_with((string) $photoView->headers->get('Content-Type'), 'image/png')
        && str_starts_with((string) $photoView->headers->get('Content-Disposition'), 'inline'), $fileHeaders($photoView));
    $textView = $call('GET', route('admin.my_work.files.show', $fileRows->last()->id, false));
    $check('... a text file -> a download, never shown as a page', $textView->getStatusCode() === 200 && str_starts_with((string) $textView->headers->get('Content-Disposition'), 'attachment')
        && (string) $textView->headers->get('Content-Type') === 'application/octet-stream' && str_contains((string) $textView->headers->get('Content-Security-Policy'), 'sandbox'), $fileHeaders($textView));
    $otherFile = DB::table('txn_lead_files')->insertGetId(['activity_id' => $visitB, 'worker_id' => $workerB->id, 'uploaded_by' => 'Bob', 'path' => 'txn/lead-files/x.png', 'mime' => 'image/png', 'size' => 1, 'created_at' => now(), 'updated_at' => now()]);
    $otherView = $call('GET', route('admin.my_work.files.show', $otherFile, false));
    $check('... another worker\'s file -> 403', $isError($otherView, 403), $fileHeaders($otherView));
    $call('DELETE', route('admin.my_work.files.delete', $otherFile, false));
    $check('... and can\'t delete it', DB::table('txn_lead_files')->where('id', $otherFile)->exists());
    $visitPage = $body($call('GET', route('admin.my_work.visits.show', $visitA, false)));
    $check('Visit page lists the photo and the file, with "Delete something you added"', str_contains($visitPage, route('admin.my_work.files.show', $fileRows->first()->id, false)) && str_contains($visitPage, 'notes.txt') && str_contains($visitPage, 'Delete something you added'));
    $call('DELETE', route('admin.my_work.files.delete', $fileRows->last()->id, false), ['visit' => $visitA]);
    $check('Worker deletes their own file -> row and file gone', DB::table('txn_lead_files')->where('id', $fileRows->last()->id)->doesntExist() && ! \Illuminate\Support\Facades\Storage::disk('local')->exists($fileRows->last()->path));
    $check('Worker can\'t open the admin appointment page', $isError($call('GET', route('admin.appointments.show', $visitA, false)), 403));

    // A visit on a lead: the worker's files show on the lead page, the office's on the visit page.
    $pipelineId = DB::table('lead_pipelines')->value('id');
    $leadId = DB::table('leads')->insertGetId([
        'title' => 'Files check - Portal Customer One', 'lead_value' => 0, 'status' => 1, 'user_id' => $adminId, 'person_id' => $personA->id,
        'lead_pipeline_id' => $pipelineId, 'lead_pipeline_stage_id' => DB::table('lead_pipeline_stages')->where('lead_pipeline_id', $pipelineId)->value('id'),
        'lead_source_id' => DB::table('lead_sources')->value('id'), 'lead_type_id' => DB::table('lead_types')->value('id'), 'created_at' => now(), 'updated_at' => now(),
    ]);
    $visitL = $visit($workerA, $personA, "{$day} 15:00:00", "{$day} 16:00:00");
    DB::table('lead_activities')->insert(['lead_id' => $leadId, 'activity_id' => $visitL]);
    $upload($visitL, [$png()]);
    $leadFile = $filesOf($visitL)->first();
    $check('Worker uploads on a visit of a lead -> the file keeps the visit and the lead', $leadFile && (int) $leadFile->lead_id === $leadId);

    // Admin side.
    $as($admin);
    $before = $twilioTo()->count();
    $adminPage = $call('GET', route('admin.appointments.show', $visitA, false));
    $check('Appointment page shows the problem, the photos, a link to the worker\'s chat, Maps by coordinates (no chat on it)', $adminPage->getStatusCode() === 200 && str_contains($body($adminPage), "can't finish: Customer not home")
        && str_contains($body($adminPage), route('admin.appointments.files.show', $fileRows->first()->id, false)) && str_contains($body($adminPage), 'Open chat with Portal Check Alice')
        && str_contains($body($adminPage), 'geo:29.750000,-95.360000') && ! str_contains($body($adminPage), 'Running 10 minutes late.'), 'HTTP '.$adminPage->getStatusCode());
    $adminPhoto = $call('GET', route('admin.appointments.files.show', $fileRows->first()->id, false));
    $check('Admin opens a worker photo -> the image', $adminPhoto->getStatusCode() === 200 && str_starts_with((string) $adminPhoto->headers->get('Content-Type'), 'image/png'), $fileHeaders($adminPhoto));

    // The lead page: Files card with the worker's photo; the office adds any file and deletes.
    $leadPage = $call('GET', route('admin.leads.view', $leadId, false));
    $check('Lead page: "Files" card with the worker\'s photo from the visit and an "Add files" button', $leadPage->getStatusCode() === 200 && str_contains($body($leadPage), 'id="files"')
        && str_contains($body($leadPage), route('admin.leads.files.show', $leadFile->id, false)) && str_contains($body($leadPage), 'Add files'), 'HTTP '.$leadPage->getStatusCode());
    $sendFiles(route('admin.leads.files.store', $leadId, false), [new \Illuminate\Http\UploadedFile($htmlPath, 'estimate.html', 'text/html', null, true), $txt()]);
    $officeFiles = DB::table('txn_lead_files')->where('lead_id', $leadId)->whereNull('activity_id')->get();
    $check('Office adds an HTML and a text file on the lead -> saved on the lead, by the admin', $officeFiles->count() === 2 && $officeFiles->every(fn ($row) => $row->worker_id === null && $row->uploaded_by === $admin->name), json_encode($officeFiles->pluck('original_name')));
    $htmlFile = $officeFiles->firstWhere('original_name', 'estimate.html');
    $htmlView = $call('GET', route('admin.leads.files.show', $htmlFile->id, false));
    $check('... the HTML file is a download (never runs as a Krayin page)', str_starts_with((string) $htmlView->headers->get('Content-Disposition'), 'attachment') && (string) $htmlView->headers->get('Content-Type') === 'application/octet-stream', $fileHeaders($htmlView));
    if (Schema::hasTable('txn_events')) {
        $check('... events "files_added" on the lead (worker\'s and office\'s)', DB::table('txn_events')->where('event', 'files_added')->where('lead_id', $leadId)->count() >= 2);
    }
    $sendFiles(route('admin.leads.files.store', $leadId, false), [$png(), $png()]);
    $check('... more than the limit per lead (3, worker\'s included) -> refused', DB::table('txn_lead_files')->where('lead_id', $leadId)->count() === 3);
    $as($workerUser->fresh());
    $workerLeadPage = $body($call('GET', route('admin.my_work.visits.show', $visitL, false)));
    $workerHtml = $call('GET', route('admin.my_work.files.show', $htmlFile->id, false));
    $check('Worker sees the office\'s files on their visit of that lead, and can open them', str_contains($workerLeadPage, 'estimate.html') && $workerHtml->getStatusCode() === 200
        && str_starts_with((string) $workerHtml->headers->get('Content-Disposition'), 'attachment'), $fileHeaders($workerHtml));
    $call('DELETE', route('admin.my_work.files.delete', $htmlFile->id, false));
    $check('... but can\'t delete the office\'s file', DB::table('txn_lead_files')->where('id', $htmlFile->id)->exists());
    $as($admin);
    $call('DELETE', route('admin.leads.files.delete', $htmlFile->id, false));
    $check('Office deletes a file on the lead -> gone', DB::table('txn_lead_files')->where('id', $htmlFile->id)->doesntExist() && ! \Illuminate\Support\Facades\Storage::disk('local')->exists($htmlFile->path));
    $unread = json_decode($body($call('GET', route('admin.txn.unread', [], false))), true) ?: [];
    $check('Sidebar count: unread worker messages counted, with who wrote (before the admin opens the chat)', (data_get($unread, 'sections.workers_chat.count') ?? 0) >= 1 && data_get($unread, 'sections.workers_chat.latest.who') === 'Portal Check Alice'
        && array_key_exists('yelp', $unread['sections'] ?? []) && array_key_exists('sms', $unread['sections'] ?? []) && array_key_exists('mail', $unread['sections'] ?? []), json_encode($unread));
    $adminSchedule = $call('GET', route('admin.contacts.workers.schedule', ['worker' => $workerA->id, 'date' => $day], false));
    $check('Workers Schedules (admin) still the same: timetable, Book / Block time, visit opens the appointment page', $adminSchedule->getStatusCode() === 200 && str_contains($body($adminSchedule), 'ws-calendar') && str_contains($body($adminSchedule), 'Block time')
        && str_contains($body($adminSchedule), route('admin.appointments.show', $visitA, false)), 'HTTP '.$adminSchedule->getStatusCode());
    // Customize sidebar: each user's own order and hidden items. Start from the standard sidebar
    // (the copy of the live data may hold the admin's own saved sidebar; rolled back at the end).
    DB::table('txn_user_sidebar')->where('user_id', $admin->id)->delete();
    $menuBefore = config('menu.admin_standard', config('menu.admin'));
    config(['menu.admin' => $menuBefore]);
    $sample = [['key' => 'dashboard', 'sort' => 1], ['key' => 'leads', 'sort' => 2], ['key' => 'mail', 'sort' => 3], ['key' => 'mail.inbox', 'sort' => 1], ['key' => 'quotes', 'sort' => 4], ['key' => 'settings', 'sort' => 5], ['key' => 'brand_new', 'sort' => 2.5]];
    $applied = collect(\Webkul\Admin\Support\Portal\UserSidebar::apply($sample, ['order' => ['quotes', 'settings', 'dashboard', 'leads', 'mail'], 'hidden' => ['mail', 'settings']]));
    $sorted = $applied->filter(fn ($i) => ! str_contains($i['key'], '.'))->sortBy('sort')->pluck('key')->values()->all();
    $check('Sidebar order: the user\'s order, a new item keeps its standard slot, hidden items gone with their sub-items, Settings never hidden', $sorted === ['quotes', 'settings', 'brand_new', 'dashboard', 'leads'] && ! $applied->contains('key', 'mail.inbox'), json_encode($sorted));
    $sbPage = $call('GET', route('admin.sidebar.edit', [], false));
    $check('Customize sidebar page opens with the items and the Settings switch locked', $sbPage->getStatusCode() === 200 && str_contains($body($sbPage), 'data-key="workers_chat"') && str_contains($body($sbPage), 'Always shown'), 'HTTP '.$sbPage->getStatusCode());
    $allKeys = array_column(\Webkul\Admin\Support\Portal\UserSidebar::items(), 'key');
    $newOrder = array_values(array_unique(array_merge(['workers_chat'], $allKeys)));
    $call('PUT', route('admin.sidebar.update', [], false), ['order' => $newOrder, 'shown' => array_values(array_diff($allKeys, ['quotes', 'settings']))]);
    $prefs = \Webkul\Admin\Support\Portal\UserSidebar::prefs($admin->id);
    $check('Save: own order and hidden items stored; Settings stays shown even when switched off', ($prefs['order'][0] ?? null) === 'workers_chat' && in_array('quotes', $prefs['hidden'], true) && ! in_array('settings', $prefs['hidden'], true), json_encode($prefs));
    $call('GET', route('admin.workers_chat.index', [], false));
    $menuNow = collect(config('menu.admin'));
    $check('... applied to the menu on the next page: Workers chat first, Quotes gone', $menuNow->where('key', 'workers_chat')->first()['sort'] === 1 && ! $menuNow->contains('key', 'quotes'));
    $sbAgain = $body($call('GET', route('admin.sidebar.edit', [], false)));
    $check('... the hidden item is still on the Customize page (switched off), so it can be shown again', str_contains($sbAgain, 'data-key="quotes"') && str_contains($sbAgain, 'value="quotes"') && ! preg_match('/value="quotes"\s+checked/', $sbAgain));
    $check('... another user\'s sidebar is not touched', \Webkul\Admin\Support\Portal\UserSidebar::prefs($workerUser->id) === ['order' => [], 'hidden' => []]);
    $check('... a hidden page still opens', $call('GET', route('admin.quotes.index', [], false))->getStatusCode() === 200);
    $call('DELETE', route('admin.sidebar.reset', [], false));
    $check('Reset to standard -> nothing stored', \Webkul\Admin\Support\Portal\UserSidebar::prefs($admin->id) === ['order' => [], 'hidden' => []]);
    config(['menu.admin' => $menuBefore]);

    $check('Header: Workers Schedules, Workers Routes and Sync Cal.com buttons with their text', str_contains($body($adminSchedule), 'Workers Schedules') && str_contains($body($adminSchedule), 'Workers Routes') && str_contains($body($adminSchedule), 'Sync Cal.com'));
    $check('Sidebar: "Workers chat" item for admins', collect(config('menu.admin'))->contains(fn ($item) => $item['key'] === 'workers_chat') && bouncer()->hasPermission('workers_chat'));
    $wc = $call('GET', route('admin.workers_chat.index', ['worker' => $workerA->id], false));
    $check('Workers chat page: the worker in the list, their conversation with the problem and a link to the visit', $wc->getStatusCode() === 200 && str_contains($body($wc), 'Portal Check Alice')
        && str_contains($body($wc), 'Running 10 minutes late.') && str_contains($body($wc), 'Knocked and called twice.') && str_contains($body($wc), route('admin.appointments.show', $visitA, false)), 'HTTP '.$wc->getStatusCode());
    $check('... opening it marks the worker\'s messages read', $chatOf($workerA->id)->where('sender', 'worker')->whereNull('read_by_admin_at')->isEmpty());
    $check('... the chat fits the screen (typing box always visible)', str_contains($body($wc), 'wc-grid txn-fit') && str_contains($body($wc), 'txn-fit-grow'));
    $adminStream = $streamed($call('GET', route('admin.workers_chat.stream', [], false)));
    $check('... its live connection answers', str_contains($adminStream, 'event: ready') && str_contains($adminStream, 'event: bye'), substr($adminStream, 0, 200));
    $call('POST', route('admin.workers_chat.send', $workerA->id, false), ['body' => 'OK, try again at 3 PM.']);
    $check('Admin answers -> saved in the worker\'s chat, and the worker gets a text with the link', $chatOf($workerA->id)->last()->sender === 'admin' && $twilioTo()->count() === $before + 1 && $twilioTo()->last() === '+17135550199', $twilioTo()->implode(','));
    $call('POST', route('admin.appointments.problem.handled', $visitA, false), ['note' => 'Rescheduled with the customer.']);
    $check('Mark handled -> problem closed (kept in the history), noted in the worker\'s chat', data_get($additional($visitA), 'txn.problem') === null && count(data_get($additional($visitA), 'txn.problem_history', [])) === 1 && $chatOf($workerA->id)->last()->kind === 'resolved');
    $routesPage = $call('GET', route('admin.contacts.workers.routes', ['date' => $day], false));
    $check('Workers Routes: an Open in Maps button for the stop, by its coordinates', $routesPage->getStatusCode() === 200 && str_contains($body($routesPage), 'wr-stop-maps') && str_contains($body($routesPage), 'waze.com/ul?ll=29.750000,-95.360000'), 'HTTP '.$routesPage->getStatusCode());

    // Mark done closes an open problem.
    $as($workerUser);
    $workerUnread = json_decode($body($call('GET', route('admin.my_work.chat.unread', [], false))), true) ?: [];
    // Unread from the office: the answer + "Problem handled" (newest).
    $check('Worker\'s popup: the office\'s unread messages counted, the newest with who wrote and its text', ($workerUnread['count'] ?? 0) === 2
        && data_get($workerUnread, 'latest.who') === $admin->name && str_contains((string) data_get($workerUnread, 'latest.text'), 'Rescheduled with the customer'), json_encode($workerUnread));
    $call('POST', route('admin.my_work.visits.problem', $visitA, false), ['reason' => 'Customer not home']);
    $call('GET', route('admin.my_work.chat', [], false));
    $check('Worker opening the chat marks the office\'s answers read', $chatOf($workerA->id)->where('sender', 'admin')->whereNull('read_by_worker_at')->isEmpty());
    $call('POST', route('admin.my_work.visits.done', $visitA, false), ['done' => 1]);
    $check('Mark done after "Can\'t finish" -> done, problem closed', (int) DB::table('activities')->where('id', $visitA)->value('is_done') === 1 && data_get($additional($visitA), 'txn.problem') === null);

    // New / moved / cancelled visit -> text to the worker (email to the worker and admins is plain mail).
    $as($admin);
    $before = $twilioTo()->count();
    $activityA = Webkul\Activity\Models\Activity::find($visitA);
    $notifier = app(\Webkul\Admin\Support\Contact\WorkerVisitNotifier::class);
    $notifier->booked($activityA, $personA, [$workerA->id]);
    $check('New visit -> the worker gets a text', $twilioTo()->count() === $before + 1 && $twilioTo()->last() === '+17135550199');
    config(['automation.visits.worker_sms' => false]);
    $notifier->cancelled($activityA, $personA, [$workerA->id]);
    $check('... "Text the worker" off -> no text', $twilioTo()->count() === $before + 1);

    // The bell: notifications inside Krayin.
    $bellOf = fn (int $userId) => DB::table('txn_notifications')->where('user_id', $userId)->orderBy('id')->get();
    $workerBell = $bellOf($workerUser->id);
    $adminBell = $bellOf($admin->id);
    $check('Bell: the worker is told about their new and cancelled visit, and "problem handled"', $workerBell->where('kind', 'booked')->where('activity_id', $visitA)->isNotEmpty()
        && $workerBell->where('kind', 'cancelled')->where('activity_id', $visitA)->isNotEmpty() && $workerBell->where('kind', 'handled')->isNotEmpty(), $workerBell->pluck('kind')->implode(','));
    $check('... staff are told about every visit and the "Can\'t finish" report', $adminBell->where('kind', 'booked')->isNotEmpty() && $adminBell->where('kind', 'cancelled')->isNotEmpty()
        && $adminBell->where('kind', 'problem')->isNotEmpty() && $adminBell->where('kind', 'handled')->isEmpty(), $adminBell->pluck('kind')->implode(','));
    $check('... the worker does not get the staff copies (no "Can\'t finish" notice of their own report)', $workerBell->where('kind', 'problem')->isEmpty());
    $notifier->rescheduled($activityA, $personA, [$workerA->id], [$workerB->id], $activityA->schedule_from);
    $removed = $bellOf($workerUser->id)->where('kind', 'removed')->last();
    $check('Visit moved to another worker -> the old worker is told "removed", linking to their Day page', $removed && str_contains((string) $removed->link, '/my-work?date='), json_encode($removed));
    $check('Admin top bar shows the bell with the unread number', str_contains($body($call('GET', route('admin.workers_chat.index', [], false))), 'id="txn-bell-btn"'));
    $adminOpen = $call('GET', route('admin.notifications.open', $adminBell->where('kind', 'cancelled')->last()->id, false));
    $check('Staff open a notification -> the appointment page, marked read', str_contains((string) $adminOpen->headers->get('Location'), '/appointments/'.$visitA)
        && DB::table('txn_notifications')->where('id', $adminBell->where('kind', 'cancelled')->last()->id)->value('read_at') !== null, (string) $adminOpen->headers->get('Location'));
    $check('Bell drop-down lists them', str_contains($body($call('GET', route('admin.notifications.list', [], false))), 'Visit cancelled'));
    $check('... a worker\'s notification can\'t be opened by someone else (404)', $isError($call('GET', route('admin.notifications.open', $workerBell->first()->id, false)), 404));
    $as($workerUser->fresh());
    $workerPage = $call('GET', route('admin.notifications.index', [], false));
    $check('Worker: My work bell page with their notifications', $workerPage->getStatusCode() === 200 && str_contains($body($workerPage), 'Visit cancelled') && str_contains($body($workerPage), 'mw-bar-bell'), 'HTTP '.$workerPage->getStatusCode());
    $cancelledOpen = $call('GET', route('admin.notifications.open', $workerBell->where('kind', 'cancelled')->last()->id, false));
    $check('... a cancelled visit opens their visit page (it shows Cancelled)', str_contains((string) $cancelledOpen->headers->get('Location'), '/my-work/visits/'.$visitA), (string) $cancelledOpen->headers->get('Location'));
    $removedOpen = $call('GET', route('admin.notifications.open', $removed->id, false));
    $check('... "removed from your schedule" opens their Day page, not the visit', str_contains((string) $removedOpen->headers->get('Location'), '/my-work?date='), (string) $removedOpen->headers->get('Location'));
    $call('POST', route('admin.notifications.read_all', [], false));
    $check('... Mark all read', DB::table('txn_notifications')->where('user_id', $workerUser->id)->whereNull('read_at')->doesntExist());
    config(['automation.visits.in_app' => false]);
    $countBefore = DB::table('txn_notifications')->count();
    $notifier->booked($activityA, $personA, [$workerA->id]);
    $check('"Notifications in Krayin" off -> none created', DB::table('txn_notifications')->count() === $countBefore);
    config(['automation.visits.in_app' => true]);
    @unlink($pngPath);
    @unlink($txtPath);

    // A login whose worker link is removed.
    $as($admin);
    $call('DELETE', route('admin.contacts.workers.login.unlink', $workerA->id, false));
    $as($workerUser->fresh());
    $unlinked = $call('GET', route('admin.my_work.index', [], false));
    $check('Unlinked login -> friendly "ask the office" page', $unlinked->getStatusCode() === 200 && str_contains($body($unlinked), 'linked to a worker yet'));
    $unlinkedVisit = $call('GET', route('admin.my_work.visits.show', $visitA, false));
    $check('Unlinked login cannot open the old visit', ! str_contains($body($unlinkedVisit), '(713) 555-0111'));
} catch (Throwable $exception) {
    $check('Check script crashed', false, get_class($exception).': '.$exception->getMessage().' @ '.basename($exception->getFile()).':'.$exception->getLine());
} finally {
    DB::rollBack();
}

$failed = 0;
echo "\n== My work (worker portal)\n";
foreach ($results as $result) {
    $failed += $result['ok'] ? 0 : 1;
    echo ($result['ok'] ? '  PASS  ' : '  FAIL  ').$result['name'].($result['detail'] !== '' && ! $result['ok'] ? "  [{$result['detail']}]" : '')."\n";
}
echo "\n".count($results).' checks, '.(count($results) - $failed)." passed, {$failed} failed. Database rolled back.\n";

exit(min($failed, 255));
