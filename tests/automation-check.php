<?php

/*
 * Automation check (Settings > TXN Settings > Automation, Support\Automation,
 * BookingLinkSender, PipelineEvents, Cal.com webhook, follow-up gates).
 *
 * Run inside the Krayin container, after the migrations:
 *   php tests/automation-check.php
 *
 * One database transaction, rolled back at the end. Cal.com, Geocodio and
 * Twilio are faked (nothing leaves this machine); mail goes to the array
 * mailer; only test addresses are used. Exit code = number of failed checks.
 */

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Webkul\Admin\Models\Worker;
use Webkul\Admin\Support\Automation\Automation;
use Webkul\Admin\Support\Automation\MessageScheduler;
use Webkul\Admin\Support\Contact\BookingLinkSender;
use Webkul\Admin\Support\Contact\FollowUpService;
use Webkul\Admin\Support\Contact\LeadTriageService;
use Webkul\Admin\Support\Contact\TxnSettings;
use Webkul\Contact\Repositories\PersonRepository;
use Webkul\Lead\Models\Lead;
use Webkul\Lead\Repositories\LeadRepository;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
$app->instance('request', Request::create('/admin'));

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

// ---------------------------------------------------------------------------
// Fakes: Geocodio (Houston), Cal.com (link + bookings), Twilio.
// ---------------------------------------------------------------------------
$booking = null; // what GET /v2/bookings/{uid} answers
$linkNo = 0;
Http::fake(function ($request) use (&$booking, &$linkNo) {
    $url = $request->url();

    return match (true) {
        str_contains($url, 'api.geocod.io') => Http::response(['results' => [['location' => ['lat' => 29.7604, 'lng' => -95.3698], 'accuracy_type' => 'rooftop']]]),
        (bool) preg_match('#/v2/schedules$#', $url) => Http::response(['data' => ['id' => 11]]),
        (bool) preg_match('#/v2/event-types/\d+/private-links#', $url) => Http::response(['data' => ['bookingUrl' => 'https://cal.com/d/auto-check-'.(++$linkNo).'/home-visit']]),
        (bool) preg_match('#/v2/event-types$#', $url) => Http::response(['data' => ['id' => 22, 'locations' => []]]),
        str_contains($url, '/v2/bookings/') => Http::response(['data' => $booking]),
        str_contains($url, '/v2/bookings') => Http::response(['data' => []]),
        str_contains($url, 'api.twilio.com') => Http::response(['sid' => 'SMcheck'], 201),
        str_contains($url, 'hooks.zapier.test') => Http::response(['status' => 'success']),
        default => Http::response([], 500),
    };
});

$calcomCalls = fn () => Http::recorded()->filter(fn ($pair) => str_contains($pair[0]->url(), '/v2/event-types') && $pair[0]->method() === 'POST')->count();
$twilioCalls = fn () => Http::recorded()->filter(fn ($pair) => str_contains($pair[0]->url(), 'api.twilio.com'))->count();
$mails = function () {
    return collect(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages())
        ->map(fn ($sent) => collect($sent->getOriginalMessage()->getTo())->map(fn ($address) => $address->getAddress())->implode(','));
};
$events = fn (string $event, $lead = null) => DB::table('txn_events')->where('event', $event)->when($lead, fn ($q) => $q->where('lead_id', $lead->id))->get();
$test = 'auto.check@txn-check.example';

DB::beginTransaction();

try {
    // Values saved on TXN Settings (e.g. the live allowed test emails) would
    // come back over this script's config before every job (TxnSettings::apply
    // on JobProcessing). Set aside for the run; the rollback restores them.
    DB::table('txn_settings')->delete();
    TxnSettings::apply();
    // Shipped defaults, read before the checks change any config.
    $defaultVisitEmail = config('automation.email.visit_reminder');
    $defaultVisitSms = config('automation.sms.visit_reminder');
    $defaultReviewEmail = config('automation.email.review_request');

    config([
        'mail.default' => 'array', 'queue.default' => 'sync', 'cache.default' => 'array',
        // The reminder's new link (LinkRenewer) is checked in ai-reply-check.php; here the reminder reuses the sent link.
        'follow_ups.new_link_each_follow_up' => false,
        'slot_finder.geocodio_api_key' => 'check-key',
        'calcom.api_key' => 'check-key',
        'sms.account_sid' => 'AC'.str_repeat('a', 32), 'sms.auth_token' => 'check-token', 'sms.messaging_service_sid' => 'MG'.str_repeat('b', 32),
        'txn.guard_email' => true, 'mail_guard.allowed_recipients' => [$test],
        'txn.guard_sms' => true, 'sms.allowed_recipients' => ['+17135550199'],
        'txn.guard_calcom' => true, 'calcom.allow_customer_email' => true, 'calcom.test_recipient_emails' => [$test], 'calcom.single_test_attempt' => false,
        'automation.enabled' => false, 'automation.email.enabled' => false, 'automation.sms.enabled' => false, 'automation.staff.enabled' => false, 'automation.webhook.enabled' => false,
        'automation.email.send_link' => true, 'automation.email.flows' => ['standard'],
    ]);

    $adminId = DB::table('users')->join('roles', 'roles.id', '=', 'users.role_id')
        ->where('roles.permission_type', 'all')->where('users.status', 1)->value('users.id');
    auth()->guard('user')->setUser(Webkul\User\Models\User::find($adminId));

    Worker::query()->create([
        'name' => 'Automation Check Worker', 'is_active' => true, 'start_address' => '1 Check St, Houston, TX',
        'home_latitude' => 29.76, 'home_longitude' => -95.37, 'work_hours' => [], 'priority' => 1, 'services' => [],
    ]);

    $n = 0;
    $makePerson = function (string $email, string $phone) use ($adminId, &$n) {
        $n++;

        return app(PersonRepository::class)->create([
            'entity_type' => 'persons', 'name' => "Auto Check {$n}",
            'emails' => [['label' => 'work', 'value' => $email]],
            'contact_numbers' => [['label' => 'work', 'value' => $phone]],
            'user_id' => $adminId,
            'csv_address' => "{$n}00 Main St", 'csv_city' => 'Houston', 'csv_state_province' => 'TX', 'csv_postal_code' => '77002',
        ]);
    };
    $settings = config('lead_triage.import');
    $defaultId = (int) DB::table('lead_pipelines')->where('is_default', 1)->value('id');
    $newStage = (int) DB::table('lead_pipeline_stages')->where('lead_pipeline_id', $defaultId)->where('code', 'new')->value('id');
    $makeLead = fn (string $service, $person) => app(LeadRepository::class)->create([
        'entity_type' => 'leads', 'title' => "{$service} - {$person->name}", 'lead_value' => 0, 'status' => 1,
        'lead_source_id' => $settings['source_id'], 'lead_type_id' => $settings['type_id'], 'user_id' => $settings['owner_id'],
        'lead_pipeline_id' => $defaultId, 'lead_pipeline_stage_id' => $newStage, 'person' => ['id' => $person->id],
    ]);
    $stageCode = fn ($lead) => DB::table('lead_pipeline_stages')->where('id', DB::table('leads')->where('id', $lead->id)->value('lead_pipeline_stage_id'))->value('code');
    $links = fn ($lead) => DB::table('calcom_booking_links')->where('lead_id', $lead->id)->count();
    $triage = app(LeadTriageService::class);

    $person = $makePerson($test, '713-555-0199');
    config(['calcom.test_person_ids' => [$person->id]]);

    // =====================================================================
    $section = 'Everything off (as shipped)';
    // =====================================================================
    $check('Defaults: master switch and every engine off', ! config('automation.enabled') && ! Automation::on('email') && ! Automation::on('sms') && ! Automation::on('staff') && ! Automation::webhookOn() && ! Automation::anyFollowUps());

    $lead = $makeLead('Gutter repair', $person);
    $before = $calcomCalls();
    $triage->check($lead, true);
    $check('A new ready lead gets no link', $links($lead) === 0 && $calcomCalls() === $before && $stageCode($lead) === 'new');
    $check('... the log says why ("Email engine is off")', $events('automation_skipped', $lead)->contains(fn ($e) => str_contains($e->summary, 'Email engine is off')));
    $check('... and records the check itself', $events('lead_checked', $lead)->isNotEmpty());

    // =====================================================================
    $section = 'Email engine on';
    // =====================================================================
    config(['automation.enabled' => true, 'automation.email.enabled' => true]);
    $lead2 = $makeLead('Gutter repair', $person);
    $triage->check($lead2, true);
    $check('New ready lead -> link created for that lead', $links($lead2) === 1, (string) $links($lead2));
    $check('... emailed to the test address only', $mails()->contains($test) && $mails()->every(fn ($to) => $to === $test), $mails()->implode(' | '));
    $sentCopy = DB::table('emails')->where('lead_id', $lead2->id)->where('folders', 'like', '%"sent"%')->first();
    $check('... and a copy is in Krayin Mail > Sent, on the contact and the lead', $sentCopy && (int) $sentCopy->person_id === (int) $person->id && str_contains((string) $sentCopy->reply_to, $test) && $sentCopy->subject !== '' && ! str_contains((string) $sentCopy->reply, '<html'), json_encode($sentCopy));
    $mailPage = $sentCopy ? $kernel->handle(Request::create(route('admin.mail.view', ['route' => 'sent', 'id' => $sentCopy->id], false), 'GET')) : null;
    $check('... its Mail page links the person (name, avatar, arrow, lead card) to their page, not the edit form',
        $mailPage && $mailPage->getStatusCode() === 200
        && substr_count($mailPage->getContent(), "contacts/persons/view/:id'") >= 4
        && ! str_contains($mailPage->getContent(), "contacts/persons/edit/:id'"), $mailPage ? 'HTTP '.$mailPage->getStatusCode() : 'no copy');
    // The list's own AJAX call, filtered on the "To" column by the contact's name.
    $sentList = null;
    $listStatus = null;
    if ($sentCopy) {
        $listRequest = Request::create(route('admin.mail.index', ['route' => 'sent'], false), 'GET', ['filters' => ['name' => [$person->name]]]);
        $listRequest->headers->set('X-Requested-With', 'XMLHttpRequest');
        $listResponse = $kernel->handle($listRequest);
        $listStatus = $listResponse->getStatusCode();
        $sentList = json_decode($listResponse->getContent(), true);
    }
    $sentRow = collect($sentList['records'] ?? [])->firstWhere('id', $sentCopy?->id);
    $check('... Mail > Sent lists it under "To" with the contact\'s name (not ours as "From"), searchable by that name',
        (collect($sentList['columns'] ?? [])->firstWhere('index', 'name')['label'] ?? null) === 'To' && $sentRow && $sentRow['name'] === $person->name,
        json_encode(['http' => $listStatus, 'row' => $sentRow, 'columns' => collect($sentList['columns'] ?? [])->pluck('label', 'index')]));
    $check('... lead moved to Contacted', $stageCode($lead2) === 'contacted', (string) $stageCode($lead2));
    $check('... follow-ups started', DB::table('txn_follow_ups')->where('lead_id', $lead2->id)->exists());
    $check('... no text (SMS engine off)', $twilioCalls() === 0);
    $sent = $events('link_sent', $lead2)->first();
    $check('Event log: times suggested, link created (with times), link sent, by "Automation"',
        $events('times_suggested', $lead2)->isNotEmpty() && $events('link_created', $lead2)->contains(fn ($e) => str_contains($e->summary, 'with '))
        && $sent && $sent->actor === 'Automation' && str_contains($sent->summary, 'by email'), json_encode($sent));

    $triage->check($lead2->fresh());
    $outcome = app(BookingLinkSender::class)->sendAutomatic(Lead::find($lead2->id), false);
    $check('Never twice: re-check and a second automatic send do nothing', $links($lead2) === 1 && $outcome['status'] === 'skipped', json_encode($outcome));

    $check('Staff edits never send: an existing Raw Lead re-checked (not new) gets no link', (function () use ($triage, $makeLead, $person, $links) {
        $old = $makeLead('Gutter repair', $person);
        config(['automation.enabled' => false]);
        $triage->check($old, true);          // arrives while off
        config(['automation.enabled' => true]);
        $triage->check($old->fresh());       // later edit / re-check

        return $links($old) === 0;
    })());

    config(['automation.email.flows' => []]);
    $lead3 = $makeLead('Gutter repair', $person);
    $triage->check($lead3, true);
    $check('Flow not chosen -> skipped, logged', $links($lead3) === 0 && $events('automation_skipped', $lead3)->contains(fn ($e) => str_contains($e->summary, 'flow')));
    config(['automation.email.flows' => ['standard']]);

    $roof = $makeLead('Roof replacement', $person);
    $triage->check($roof, true);
    $check('Roof lead -> waits for the roof report, no link', $links($roof) === 0 && $stageCode($roof) === 'waiting-roof-report', (string) $stageCode($roof));

    // =====================================================================
    $section = 'Guards';
    // =====================================================================
    $stranger = $makePerson('someone@txn-check.example', '713-555-0177');
    $lead4 = $makeLead('Gutter repair', $stranger);
    $before = $calcomCalls();
    $triage->check($lead4, true);
    $check('Cal.com guard on, not a test contact -> blocked, no Cal.com call', $links($lead4) === 0 && $calcomCalls() === $before && $events('automation_blocked', $lead4)->isNotEmpty());

    $threw = false;
    try {
        app(Webkul\Admin\Support\Contact\CalcomBookingLinkService::class)->createBookingLink($stranger, ['2030-01-07T09:00' => 1], 'America/Chicago', []);
    } catch (Webkul\Admin\Support\Contact\CalcomApiException) {
        $threw = true;
    }
    $check('The link service itself refuses (BookingLinkGuard), whatever the caller', $threw);

    // =====================================================================
    $section = 'SMS engine';
    // =====================================================================
    config(['automation.sms.enabled' => true, 'automation.sms.booking_link' => true]);
    $lead5 = $makeLead('Gutter repair', $person);
    $triage->check($lead5, true);
    $check('SMS engine on -> the link is texted to the allowed test number', $twilioCalls() === 1 && $events('link_sent', $lead5)->contains(fn ($e) => str_contains($e->summary, 'by SMS')), (string) $twilioCalls());
    config(['sms.allowed_recipients' => []]);
    $lead6 = $makeLead('Gutter repair', $person);
    $triage->check($lead6, true);
    $check('SMS guard still applies (number not allowed -> no text, logged as blocked)', $twilioCalls() === 1 && $events('link_sent', $lead6)->contains(fn ($e) => str_contains($e->summary, 'SMS blocked')));

    // =====================================================================
    $section = 'Auto reply in the Yelp chat';
    // =====================================================================
    $makeYelpLead = fn (string $service, $person, string $yelpId) => app(LeadRepository::class)->create([
        'entity_type' => 'leads', 'title' => "{$service} - {$person->name} [TXN-YELP-{$yelpId}]", 'lead_value' => 0, 'status' => 1,
        'lead_source_id' => $settings['source_id'], 'lead_type_id' => $settings['type_id'], 'user_id' => $settings['owner_id'],
        'lead_pipeline_id' => $defaultId, 'lead_pipeline_stage_id' => $newStage, 'person' => ['id' => $person->id],
    ]);
    $yelpEvents = fn ($lead) => DB::table('txn_events')->where('lead_id', $lead->id)->where(fn ($q) => $q->where('event', 'like', 'yelp_reply%')->orWhere(fn ($w) => $w->where('event', 'automation_skipped')->where('summary', 'like', '%Yelp chat%')))->get();
    config(['automation.yelp.enabled' => true, 'automation.yelp.auto_replies' => true, 'automation.yelp.reply_enabled' => false]);
    $yelpLead = $makeYelpLead('Gutter repair', $person, 'autochk-1');
    $triage->check($yelpLead, true);
    $check('Yelp lead, Yelp replies off -> link still sent, and the log says why it is not in the Yelp chat', $links($yelpLead) === 1
        && $yelpEvents($yelpLead)->contains(fn ($e) => str_contains($e->summary, 'replies from Krayin are off')), $yelpEvents($yelpLead)->pluck('summary')->implode(' | '));
    config(['automation.yelp.reply_enabled' => true, 'automation.yelp.reply_hook' => 'https://hooks.zapier.com/hooks/catch/check/autochk', 'txn.guard_yelp' => true, 'automation.yelp.test_lead_ids' => []]);
    $yelpLead2 = $makeYelpLead('Gutter repair', $person, 'autochk-2');
    $triage->check($yelpLead2, true);
    $check('Yelp reply guard on, chat not a test chat -> blocked and logged, nothing posted to Zapier', $yelpEvents($yelpLead2)->contains(fn ($e) => $e->event === 'yelp_reply_blocked'), $yelpEvents($yelpLead2)->pluck('event')->implode(','));
    $plainLead = $makeLead('Gutter repair', $person);
    $triage->check($plainLead, true);
    $check('A lead not from Yelp -> no Yelp chat attempt', $yelpEvents($plainLead)->isEmpty());
    config(['automation.yelp.auto_replies' => false]);
    $yelpLead3 = $makeYelpLead('Gutter repair', $person, 'autochk-3');
    $triage->check($yelpLead3, true);
    $check('"Send automatic replies in the Yelp chat" off -> no Yelp chat attempt, the email still goes', $links($yelpLead3) === 1 && $yelpEvents($yelpLead3)->isEmpty());
    config(['automation.yelp.enabled' => false, 'automation.yelp.reply_enabled' => false, 'automation.yelp.auto_replies' => true]);

    // =====================================================================
    $section = 'Yelp customers: Yelp chat instead of email (Angi: email)';
    // =====================================================================
    $shipped = require base_path('config/automation.php');
    $check('Shipped default: "Send automatic replies in the Yelp chat" on', ($shipped['yelp']['auto_replies'] ?? null) === true);

    // Yelp messages database = Krayin's own, with a temporary yelp_message
    // table on that connection only (as in yelp-message-check.php); the reply
    // Zap is faked (hooks.zapier.test). Nothing leaves this machine.
    $savedTriage = config('lead_triage');
    $main = config('database.connections.'.config('database.default'));
    config([
        'lead_triage.lead_db.host' => $main['host'], 'lead_triage.lead_db.port' => (string) $main['port'], 'lead_triage.lead_db.database' => $main['database'],
        'lead_triage.lead_db.username' => '', 'lead_triage.lead_db.password' => '',
        'lead_triage.msg_db.username' => $main['username'], 'lead_triage.msg_db.password' => $main['password'],
    ]);
    config(['database.connections.msg_db' => Webkul\Admin\Support\Contact\YelpMessageStore::connectionConfig()]);
    DB::purge('msg_db');
    DB::connection('msg_db')->statement('DROP TEMPORARY TABLE IF EXISTS yelp_message');
    DB::connection('msg_db')->statement(<<<'SQL'
        CREATE TEMPORARY TABLE yelp_message (
          id BIGINT AUTO_INCREMENT PRIMARY KEY,
          source_lead_id VARCHAR(255) NOT NULL,
          event_id VARCHAR(255) NOT NULL UNIQUE,
          user_type VARCHAR(32), user_name VARCHAR(255), text TEXT,
          attachment_url VARCHAR(1024), attachment_text TEXT,
          sent_at DATETIME, read_at DATETIME NULL,
          raw_payload JSON NOT NULL,
          received_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
          KEY (source_lead_id)
        )
        SQL);
    $hook = 'https://hooks.zapier.test/hooks/catch/check/autochk';
    config([
        'automation.yelp.enabled' => true, 'automation.yelp.auto_replies' => true, 'automation.yelp.reply_enabled' => true,
        'automation.yelp.reply_hook' => $hook, 'txn.guard_yelp' => true, 'automation.yelp.test_lead_ids' => ['autochk-chat-1'],
    ]);
    $chatPosts = fn (string $chat) => Http::recorded()->filter(fn ($pair) => $pair[0]->url() === $hook && ($pair[0]->data()['lead_id'] ?? '') === $chat)->map(fn ($pair) => (string) ($pair[0]->data()['text'] ?? ''))->values();

    $mailsBefore = $mails()->count();
    $chatLead = $makeYelpLead('Gutter repair', $person, 'autochk-chat-1');
    $triage->check($chatLead, true);
    $chatSent = $events('link_sent', $chatLead)->first();
    $chatUrl = DB::table('txn_follow_ups')->where('lead_id', $chatLead->id)->value('booking_url');
    $check('Yelp lead -> booking link in the Yelp chat (with the link), NOT emailed',
        $chatPosts('autochk-chat-1')->count() === 1 && $chatUrl && str_contains($chatPosts('autochk-chat-1')[0], (string) $chatUrl) && $mails()->count() === $mailsBefore,
        json_encode(['posts' => $chatPosts('autochk-chat-1'), 'mails' => $mails()->count() - $mailsBefore]));
    $check('... the log says "in the Yelp chat", and the text was tried too (SMS engine)', $chatSent && str_contains($chatSent->summary, 'in the Yelp chat') && str_contains($chatSent->summary, 'SMS') && ! str_contains($chatSent->summary, 'by email'), json_encode($chatSent));
    $check('... lead moved to Contacted, follow-ups started', $stageCode($chatLead) === 'contacted' && DB::table('txn_follow_ups')->where('lead_id', $chatLead->id)->whereNull('stopped_at')->exists(), (string) $stageCode($chatLead));

    $sched = app(MessageScheduler::class);
    $chatRow = fn (string $kind) => DB::table('txn_scheduled_messages')->where('lead_id', $chatLead->id)->where('kind', $kind)->where('status', 'pending')->value('id');
    $mailsBefore = $mails()->count();
    $reminderId = $chatRow('reminder');
    $res = $reminderId ? $sched->sendNow((int) $reminderId, 'check') : ['status' => 'no reminder row'];
    $check('Reminder (Yelp lead) -> in the Yelp chat, not emailed', $res['status'] === 'sent' && $chatPosts('autochk-chat-1')->count() === 2 && $mails()->count() === $mailsBefore
        && $events('reminder_sent', $chatLead)->contains(fn ($e) => str_contains($e->summary, 'in the Yelp chat')), json_encode($res));
    $finalId = $chatRow('final');
    $res = $finalId ? $sched->sendNow((int) $finalId, 'check') : ['status' => 'no final row'];
    $check('Final message (Yelp lead) -> in the Yelp chat, not emailed', $res['status'] === 'sent' && $chatPosts('autochk-chat-1')->count() === 3 && $mails()->count() === $mailsBefore
        && $events('final_sent', $chatLead)->contains(fn ($e) => str_contains($e->summary, 'in the Yelp chat')), json_encode($res));

    $visit = (object) ['id' => 0, 'schedule_from' => '2030-01-07 09:00:00', 'location' => '100 Main St, Houston, TX'];
    app(Webkul\Admin\Support\Automation\EmailEngine::class)->bookingChanged('booked', $visit, $person, Lead::find($chatLead->id), '');
    $check('Booking confirmation (Yelp lead) -> in the Yelp chat with the date and time, not emailed',
        $chatPosts('autochk-chat-1')->count() === 4 && str_contains($chatPosts('autochk-chat-1')[3], 'Jan 7') && str_contains($chatPosts('autochk-chat-1')[3], '9:00 AM') && $mails()->count() === $mailsBefore,
        $chatPosts('autochk-chat-1')->implode(' | '));
    $notice = app(Webkul\Admin\Support\Contact\AppointmentNotifier::class)->notify('rescheduled', $visit, $person, Lead::find($chatLead->id), false);
    $check('Visit moved (Yelp lead) -> in the Yelp chat, not emailed', $chatPosts('autochk-chat-1')->count() === 5 && in_array('in the Yelp chat', $notice, true) && $mails()->count() === $mailsBefore, implode(' | ', $notice));

    $mailsBefore = $mails()->count();
    $blockedLead = $makeYelpLead('Gutter repair', $person, 'autochk-chat-2'); // not an allowed test chat
    $triage->check($blockedLead, true);
    $check('Chat message can\'t go (Yelp reply guard) -> emailed instead, and the log says so',
        $mails()->count() === $mailsBefore + 1 && $events('link_sent', $blockedLead)->contains(fn ($e) => str_contains($e->summary, 'Yelp chat: blocked, so by email')),
        $events('link_sent', $blockedLead)->pluck('summary')->implode(' | '));

    $mailsBefore = $mails()->count();
    $angiLead = $makeLead('Gutter repair', $person);
    $triage->check($angiLead, true);
    $check('Angi (non-Yelp) lead -> emailed, nothing in any Yelp chat', $mails()->count() === $mailsBefore + 1
        && Http::recorded()->filter(fn ($pair) => $pair[0]->url() === $hook)->count() === 5, (string) ($mails()->count() - $mailsBefore));

    config(['automation.yelp.auto_replies' => false]);
    $mailsBefore = $mails()->count();
    $offLead = $makeYelpLead('Gutter repair', $person, 'autochk-chat-1b');
    config(['automation.yelp.test_lead_ids' => ['autochk-chat-1', 'autochk-chat-1b']]);
    $triage->check($offLead, true);
    $check('Switch off -> Yelp lead emailed, nothing in the chat', $mails()->count() === $mailsBefore + 1 && $chatPosts('autochk-chat-1b')->isEmpty());

    config(['lead_triage' => $savedTriage, 'automation.yelp.enabled' => false, 'automation.yelp.reply_enabled' => false, 'automation.yelp.auto_replies' => true, 'automation.yelp.test_lead_ids' => []]);

    // =====================================================================
    $section = 'Staff notifications';
    // =====================================================================
    config(['automation.staff.enabled' => true, 'automation.staff.recipients' => [$test]]);
    $count = $mails()->count();
    $odd = $makeLead('Pool cleaning', $person);
    $triage->check($odd, true);
    $check('A new lead needing review -> staff emailed, logged', $mails()->count() === $count + 1 && $events('staff_notified', $odd)->isNotEmpty());
    config(['automation.staff.enabled' => false]);
    $odd2 = $makeLead('Pool cleaning', $person);
    $triage->check($odd2, true);
    $check('Staff notifications off -> nothing', $events('staff_notified', $odd2)->isEmpty());
    $check('Staff notifications are not copied to Mail > Sent (customer emails only)', DB::table('emails')->whereIn('lead_id', [$odd->id, $odd2->id])->doesntExist());

    // =====================================================================
    $section = 'Follow-up schedule (exact times)';
    // =====================================================================
    $sched = app(MessageScheduler::class);
    $rowsOf = fn ($lead, ?string $status = null) => DB::table('txn_scheduled_messages')->where('lead_id', $lead->id)->when($status, fn ($q) => $q->where('status', $status))->orderBy('id')->get();
    $rowOf = fn ($lead, string $kind, string $status = 'pending') => DB::table('txn_scheduled_messages')->where('lead_id', $lead->id)->where('kind', $kind)->where('status', $status)->orderByDesc('id')->first();
    $fu = DB::table('txn_follow_ups')->where('lead_id', $lead2->id)->whereNull('stopped_at')->first();
    $expect = fn (int $hours) => CarbonImmutable::parse($fu->link_sent_at)->addHours($hours)->utc()->toDateTimeString();

    $r2 = $rowsOf($lead2, 'pending');
    $check('Link sent with the Email engine on -> reminder, final and the move to Monthly emails scheduled at link time + their hours',
        $r2->pluck('kind')->all() === ['reminder', 'final', 'monthly']
        && $r2[0]->due_at === $expect((int) config('follow_ups.reminder_after_hours'))
        && $r2[1]->due_at === $expect((int) config('follow_ups.final_after_hours'))
        && $r2[2]->due_at === $expect((int) config('follow_ups.monthly_after_hours')), $r2->map(fn ($r) => "{$r->kind}@{$r->due_at}")->implode(', '));
    $check('... each has a job waiting for its exact time (database queue)', DB::table('jobs')->where('queue', MessageScheduler::QUEUE)->count() >= 3);
    $check('... and "scheduled" is in the event log', $events('message_scheduled', $lead2)->count() === 3);

    $reminder = $rowOf($lead2, 'reminder');
    $sched->fire($reminder->id, '2000-01-01 00:00:00');
    $check('A job made for another time does nothing', $rowOf($lead2, 'reminder')?->id === $reminder->id);

    $sched->changeTime($reminder->id, CarbonImmutable::now()->addHours(2), 'Check');
    $moved = DB::table('txn_scheduled_messages')->find($reminder->id);
    $check('Change time -> moved, logged', $moved->due_at !== $reminder->due_at && $events('message_rescheduled', $lead2)->isNotEmpty());
    $sched->fire($reminder->id, $reminder->due_at);
    $check('... the old job then does nothing', DB::table('txn_scheduled_messages')->find($reminder->id)->status === 'pending');

    $sched->fire($moved->id, $moved->due_at);
    $check('At its time: sent (reminder email), entry marked sent, logged', DB::table('txn_scheduled_messages')->find($moved->id)->status === 'sent'
        && DB::table('txn_follow_ups')->where('id', $fu->id)->value('reminder_sent_at') !== null && $events('reminder_sent', $lead2)->count() === 1);
    $sched->fire($moved->id, $moved->due_at);
    $check('... never twice', $events('reminder_sent', $lead2)->count() === 1);

    config(['automation.email.final' => false]);
    $sched->syncWithSettings();
    $cancelledFinal = $rowOf($lead2, 'final', 'cancelled');
    $check('Final email switched off -> its entry cancelled, with the reason', $cancelledFinal && str_contains((string) $cancelledFinal->reason, 'switched off') && ! $rowOf($lead2, 'final'));
    config(['automation.email.final' => true]);
    $sched->syncWithSettings();
    $check('Switched back on -> scheduled again', (bool) $rowOf($lead2, 'final'));

    config(['follow_ups.monthly_after_hours' => 120]);
    $sched->syncWithSettings();
    $check('New hand-over hours -> the pending Monthly emails entry is re-timed', $rowOf($lead2, 'monthly')?->due_at === $expect(120), (string) $rowOf($lead2, 'monthly')?->due_at);
    config(['follow_ups.monthly_after_hours' => 96]);
    $sched->syncWithSettings();

    $lostRow = $rowOf($lead2, 'monthly');
    $sched->cancelOne($lostRow->id, 'Check Staff');
    $check('Staff cancel -> cancelled, with who did it', ($c = DB::table('txn_scheduled_messages')->find($lostRow->id))->status === 'cancelled' && $c->done_by === 'Check Staff');

    $prospect = (int) DB::table('lead_pipeline_stages')->where('lead_pipeline_id', $defaultId)->where('code', 'prospect')->value('id');
    $pendingBefore = $rowsOf($lead5, 'pending')->count();
    // Like staff dragging the card on the board: the lead record's stage changes.
    Lead::find($lead5->id)->update(['lead_pipeline_stage_id' => $prospect]);
    // (Some of lead 5's entries were already cancelled earlier, e.g. by "Final email switched off".)
    $check('Lead moved out of Contacted (Visit Done) -> its entries cancelled', $pendingBefore > 0 && $rowsOf($lead5, 'pending')->isEmpty()
        && $rowsOf($lead5, 'cancelled')->filter(fn ($r) => str_contains((string) $r->reason, 'moved to Visit Done'))->count() === $pendingBefore,
        "{$pendingBefore} before, ".$rowsOf($lead5, 'pending')->count().' still pending, reasons: '.$rowsOf($lead5, 'cancelled')->pluck('reason')->implode(' | '));

    $oldRows = $rowsOf($lead6, 'pending')->pluck('id');
    app(FollowUpService::class)->start(Webkul\Contact\Models\Person::find($person->id), Lead::find($lead6->id), $test, 'https://cal.com/d/auto-check-newer/home-visit');
    $check('Newer link sent -> the old entries cancelled, new ones scheduled', $oldRows->isNotEmpty()
        && DB::table('txn_scheduled_messages')->whereIn('id', $oldRows)->where('status', 'cancelled')->count() === $oldRows->count()
        && $rowsOf($lead6, 'pending')->count() === 3);

    $page = fn (string $uri) => $kernel->handle(Request::create($uri, 'GET'));
    $sp = $page(route('admin.leads.scheduled', [], false));
    $check('Scheduled Follow Ups page opens and lists them', $sp->getStatusCode() === 200 && str_contains($sp->getContent(), 'Scheduled Follow Ups') && str_contains($sp->getContent(), 'Change time'), 'HTTP '.$sp->getStatusCode());
    $rem6 = $rowOf($lead6, 'reminder');
    $kernel->handle(Request::create(route('admin.leads.scheduled.send_now', $rem6->id, false), 'POST'));
    $check('Staff "Send now" -> sent at once', DB::table('txn_scheduled_messages')->find($rem6->id)->status === 'sent');
    $fin6 = $rowOf($lead6, 'final');
    $kernel->handle(Request::create(route('admin.leads.scheduled.retime', $fin6->id, false), 'POST', ['when' => CarbonImmutable::now(config('slot_finder.timezone'))->addDays(3)->format('Y-m-d\TH:i')]));
    $check('Staff "Change time" from the page -> moved', DB::table('txn_scheduled_messages')->find($fin6->id)->due_at !== $fin6->due_at);

    $mailsBefore = $mails()->count();
    $monthly6 = $rowOf($lead6, 'monthly');
    $sched->sendNow($monthly6->id, 'Check Staff');
    $fu6 = DB::table('txn_follow_ups')->where('lead_id', $lead6->id)->orderByDesc('id')->first();
    $check('Hand-over step -> lead moved to Monthly emails (not Lost), nothing sent to the customer', $stageCode($lead6) === 'monthly-emails'
        && $events('moved_to_monthly', $lead6)->isNotEmpty() && $events('marked_lost', $lead6)->isEmpty() && $mails()->count() === $mailsBefore
        && $fu6->monthly_at !== null && $fu6->stopped_at !== null, (string) $stageCode($lead6));
    $check('... the step shows as sent', DB::table('txn_scheduled_messages')->find($monthly6->id)->status === 'sent');

    // A lead in Monthly emails that gets new times (it asked for them) is back in Contacted.
    app(\Webkul\Admin\Support\Contact\LeadStageService::class)->linkSent(Webkul\Contact\Models\Person::find($person->id), Lead::find($lead6->id));
    $check('New times for a lead in Monthly emails -> back in Contacted', $stageCode($lead6) === 'contacted', (string) $stageCode($lead6));
    app(FollowUpService::class)->start(Webkul\Contact\Models\Person::find($person->id), Lead::find($lead6->id), $test, 'https://cal.com/d/auto-check-again/home-visit');
    $check('... and its follow-ups start again (reminder, final, Monthly emails)', $rowsOf($lead6, 'pending')->pluck('kind')->all() === ['reminder', 'final', 'monthly'], $rowsOf($lead6, 'pending')->pluck('kind')->implode(', '));

    $check('Final text and reminder text are on by default (requirements A7/A8), still only with the SMS engine on',
        config('automation.sms.reminder') === true && config('automation.sms.final') === true && in_array('marked_lost', (array) config('automation.staff.events'), true));
    $check('Staff email for a lead to review is ticked by default', in_array('ai_review_needed', (array) config('automation.staff.events'), true));

    // =====================================================================
    $section = 'Cal.com webhook';
    // =====================================================================
    $hook = function (array $payload, ?string $secret) use ($kernel) {
        $body = json_encode($payload);
        $request = Request::create('/txn/calcom-webhook', 'POST', [], [], [], array_filter([
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_CAL_SIGNATURE_256' => $secret ? hash_hmac('sha256', $body, $secret) : null,
        ]), $body);
        app()->instance('request', $request);
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response); // runs the after-response work

        return $response->getStatusCode();
    };
    $link = DB::table('calcom_booking_links')->where('lead_id', $lead2->id)->first();
    $slot = array_key_first(json_decode($link->slot_workers, true));
    $start = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $slot, config('slot_finder.timezone'))->utc();
    $booking = [
        'uid' => 'auto-check-1', 'id' => 991, 'status' => 'accepted', 'eventTypeId' => 22,
        'eventType' => ['slug' => $link->event_type_slug],
        'start' => $start->toIso8601ZuluString(), 'end' => $start->addHour()->toIso8601ZuluString(),
        'createdAt' => now()->toIso8601ZuluString(), 'updatedAt' => now()->toIso8601ZuluString(),
        'attendees' => [['name' => 'Auto Check', 'email' => $test]],
    ];
    $payload = ['triggerEvent' => 'BOOKING_CREATED', 'payload' => ['uid' => 'auto-check-1']];

    $check('Webhook off -> 404', $hook($payload, 'check-secret-0123456789') === 404);
    config(['automation.webhook.enabled' => true, 'automation.webhook.secret' => 'check-secret-0123456789']);
    $check('Bad signature -> 401', $hook($payload, 'wrong-secret-9876543210') === 401);
    $check('No signature -> 401', $hook($payload, null) === 401);
    $check('Ping / other events -> accepted, nothing done', $hook(['triggerEvent' => 'PING', 'payload' => []], 'check-secret-0123456789') === 200);
    $status = $hook($payload, 'check-secret-0123456789');
    $received = $events('booking_received', $lead2)->first();
    $check('Signed booking -> 202, saved like the Sync button, lead -> Appointment Scheduled', $status === 202 && $stageCode($lead2) === 'appointment-set', "HTTP {$status}, stage ".$stageCode($lead2));
    $check('... logged "booked … with …" by "Cal.com webhook"', $received && $received->actor === 'Cal.com webhook' && str_contains($received->summary, 'booked'), json_encode($received));
    $check('Booked -> no follow-up left on the schedule for that lead', $rowsOf($lead2, 'pending')->isEmpty());
    $confirmed = $events('confirmation_sent', $lead2)->first();
    $bookedDay = $start->setTimezone(config('slot_finder.timezone'))->format('l, M j');
    $bookedTime = $start->setTimezone(config('slot_finder.timezone'))->format('g:i A');
    $confirmMail = collect(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages())
        ->map(fn ($sent) => $sent->getOriginalMessage())
        ->last(fn ($m) => str_contains((string) $m->getSubject(), 'is booked for'));
    $check('Booked -> confirmation email with the date and time written in it', $confirmed && str_contains($confirmed->summary, 'by email')
        && $confirmMail && str_contains((string) $confirmMail->getSubject(), $bookedDay)
        && str_contains((string) $confirmMail->getTextBody(), "{$bookedDay} at {$bookedTime}"), $confirmed->summary ?? 'not logged');

    // The customer cancels: a cancellation email (test address) and no follow-ups.
    $booking = array_merge($booking, ['status' => 'cancelled', 'updatedAt' => now()->addMinute()->toIso8601ZuluString()]);
    $status = $hook(['triggerEvent' => 'BOOKING_CANCELLED', 'payload' => ['uid' => 'auto-check-1']], 'check-secret-0123456789');
    $notice = $events('cancel_notice_sent', $lead2)->first();
    $check('Customer cancels -> lead Canceled, cancellation email sent, logged', $status === 202 && $stageCode($lead2) === 'appointment-canceled'
        && $notice && str_contains($notice->summary, 'by email'), json_encode($notice));
    $check('... and nothing new on the schedule', $rowsOf($lead2, 'pending')->isEmpty());

    // =====================================================================
    $section = 'Visit reminder ("we\'re coming")';
    // =====================================================================
    config(['automation.enabled' => true, 'automation.email.enabled' => true, 'automation.email.visit_reminder' => true, 'automation.sms.visit_reminder' => false]);
    $check('Visit reminder is off by default (email and text)', $defaultVisitEmail === false && $defaultVisitSms === false);
    $appts = app(\Webkul\Admin\Support\Contact\AppointmentService::class);
    $vrWorker = Worker::query()->where('name', 'Automation Check Worker')->first();
    $vrPerson = $makePerson($test, '713-555-0188'); // own number: email + phone must be unique
    $vrLead = $makeLead('Gutter cleaning', $vrPerson);
    $tz = (string) config('slot_finder.timezone');
    $vrRow = fn (int $activityId, string $status = 'pending') => DB::table('txn_scheduled_messages')->where('kind', 'visit_reminder')->where('activity_id', $activityId)->where('status', $status)->orderByDesc('id')->first();
    $dueFor = fn (CarbonImmutable $start) => $start->subHours((int) config('follow_ups.visit_reminder_before_hours'))->utc()->toDateTimeString();

    $far = CarbonImmutable::now($tz)->addDays(4)->setTime(11, 0);
    $visit = $appts->book($vrPerson, Lead::find($vrLead->id), $vrWorker, $far, false, null, true);
    $check('Visit booked 4 days ahead -> reminder scheduled 24 hours before it', ($r = $vrRow($visit->id)) && $r->due_at === $dueFor($far) && $r->follow_up_id === null,
        (string) ($vrRow($visit->id)->due_at ?? 'none').' expected '.$dueFor($far));
    $check('... logged, and on the Scheduled Follow Ups list', $events('visit_reminder_scheduled', $vrLead)->isNotEmpty()
        && str_contains($kernel->handle(Request::create(route('admin.leads.scheduled', [], false), 'GET'))->getContent(), 'visit reminder'));

    $soon = $appts->book($vrPerson, Lead::find($vrLead->id), $vrWorker, CarbonImmutable::now($tz)->addDay()->setTime(15, 0), false, null, true);
    $check('Visit booked for tomorrow -> no reminder (booked less than 48 hours ahead), logged', ! $vrRow($soon->id) && $events('visit_reminder_skipped', $vrLead)->isNotEmpty());

    $moved = $far->addDay();
    $appts->reschedule(\Webkul\Activity\Models\Activity::find($visit->id), $vrWorker, $moved, 'Check move', true);
    $check('Visit moved -> the reminder follows the new time', $vrRow($visit->id)?->due_at === $dueFor($moved) && (bool) $vrRow($visit->id, 'cancelled'),
        (string) ($vrRow($visit->id)->due_at ?? 'none'));

    $mailsBefore = $mails()->count();
    $sched->sendNow($vrRow($visit->id)->id, 'Check Staff');
    $vrSent = $vrRow($visit->id, 'sent');
    $vrMail = collect(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages())->last()?->getOriginalMessage();
    $check('Send now -> "we\'re coming" email to the test address with the visit day, logged', $vrSent && $mails()->count() === $mailsBefore + 1
        && str_contains((string) $vrMail?->getTextBody(), $moved->format('l, M j')) && $events('visit_reminder_sent', $vrLead)->isNotEmpty(), (string) ($vrSent->reason ?? 'not sent'));

    $third = $appts->book($vrPerson, Lead::find($vrLead->id), $vrWorker, $far->addDays(3)->setTime(9, 0), false, null, true);
    $appts->cancel(\Webkul\Activity\Models\Activity::find($third->id), 'Check cancel');
    $check('Visit cancelled -> its reminder cancelled', (bool) $vrRow($third->id, 'cancelled') && ! $vrRow($third->id));

    $fourth = $appts->book($vrPerson, Lead::find($vrLead->id), $vrWorker, $far->addDays(5)->setTime(13, 0), false, null, true);
    $hadOne = (bool) $vrRow($fourth->id);
    config(['automation.email.visit_reminder' => false]);
    $sched->syncWithSettings();
    $check('Visit reminder switched off -> pending reminders cancelled', $hadOne && ! $vrRow($fourth->id)
        && str_contains((string) ($vrRow($fourth->id, 'cancelled')->reason ?? ''), 'switched off'));
    config(['automation.email.visit_reminder' => true]);
    $sched->syncWithSettings();
    $check('Switched back on -> scheduled again for the upcoming visit', (bool) $vrRow($fourth->id));
    config(['automation.email.visit_reminder' => false]);

    // =====================================================================
    $section = 'Google review email (after the visit)';
    // =====================================================================
    $check('Google review email is off by default', $defaultReviewEmail === false);
    $rrTest = 'review.check@txn-check.example';
    config([
        'automation.enabled' => true, 'automation.email.enabled' => true, 'automation.email.review_request' => true,
        'follow_ups.review_request_after_hours' => 2, 'lead_messages.google_review_url' => '',
        'mail_guard.allowed_recipients' => [$test, $rrTest],
    ]);
    $reviews = app(\Webkul\Admin\Support\Automation\ReviewRequest::class);
    $rrRow = fn (int $activityId, string $status = 'pending') => DB::table('txn_scheduled_messages')->where('kind', 'review_request')->where('activity_id', $activityId)->where('status', $status)->orderByDesc('id')->first();
    // What MyWorkController::done stores, then its call to ReviewRequest.
    $markDone = function (int $activityId, bool $done = true) use ($reviews) {
        $additional = json_decode((string) DB::table('activities')->where('id', $activityId)->value('additional'), true) ?: [];
        if ($done) {
            $additional['txn']['done_at'] = now()->toIso8601String();
        } else {
            unset($additional['txn']['done_at']);
        }
        DB::table('activities')->where('id', $activityId)->update(['is_done' => $done ? 1 : 0, 'additional' => json_encode($additional)]);
        $reviews->visitDone($activityId, $done);
    };
    $rrPerson = $makePerson($rrTest, '713-555-0177');
    $rrLead = $makeLead('Gutter cleaning', $rrPerson);
    $rrVisit = $appts->book($rrPerson, Lead::find($rrLead->id), $vrWorker, $far->addDays(10)->setTime(9, 0), false, null, true);

    $markDone($rrVisit->id);
    $check('No Google review link set -> nothing scheduled, logged', ! $rrRow($rrVisit->id) && $events('review_request_skipped', $rrLead)->isNotEmpty());

    config(['lead_messages.google_review_url' => 'https://g.page/r/txn-check/review']);
    $markDone($rrVisit->id, false);
    $markDone($rrVisit->id);
    $rr = $rrRow($rrVisit->id);
    $minutes = $rr ? CarbonImmutable::now('UTC')->diffInMinutes(CarbonImmutable::parse($rr->due_at, 'UTC'), false) : null;
    $check('Visit marked done -> review email scheduled 2 hours later, logged', $rr && $minutes >= 118 && $minutes <= 121 && (int) $rr->person_id === $rrPerson->id
        && $events('review_request_scheduled', $rrLead)->isNotEmpty(), (string) ($rr->due_at ?? 'none').", {$minutes} min");

    app(\Webkul\Admin\Support\Contact\LeadStageService::class)->visitDone(Lead::find($rrLead->id));
    $sched->cancelForLead($rrLead->id, 'Check stage move');
    $check('The lead moving stage (Visit done) does not cancel it', (bool) $rrRow($rrVisit->id));

    $markDone($rrVisit->id, false);
    $check('Visit marked not done -> the review email is cancelled', ! $rrRow($rrVisit->id) && (bool) $rrRow($rrVisit->id, 'cancelled'));
    $markDone($rrVisit->id);
    $check('Marked done again -> scheduled again', (bool) $rrRow($rrVisit->id));

    $mailsBefore = $mails()->count();
    $sched->sendNow($rrRow($rrVisit->id)->id, 'Check Staff');
    $rrSent = $rrRow($rrVisit->id, 'sent');
    $rrMail = collect(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages())->last()?->getOriginalMessage();
    $check('Send now -> "Thank you for choosing" email to the customer with the Google button and link, logged', $rrSent && $mails()->count() === $mailsBefore + 1
        && $mails()->last() === $rrTest
        && str_contains((string) $rrMail?->getSubject(), 'Thank you for choosing')
        && str_contains((string) $rrMail?->getHtmlBody(), 'href="https://g.page/r/txn-check/review"')
        && str_contains((string) $rrMail?->getHtmlBody(), 'Rate us on Google')
        && str_contains((string) $rrMail?->getTextBody(), 'Rate us on Google: https://g.page/r/txn-check/review')
        && $events('review_request_sent', $rrLead)->isNotEmpty(), (string) ($rrSent->reason ?? 'not sent'));

    $rrSecond = $appts->book($rrPerson, Lead::find($rrLead->id), $vrWorker, $far->addDays(12)->setTime(9, 0), false, null, true);
    $markDone($rrSecond->id);
    $check('Same customer, a later visit done -> not asked again (once per customer)', ! $rrRow($rrSecond->id)
        && str_contains((string) $events('review_request_skipped', $rrLead)->last()?->summary, 'already'));

    $rrCancelled = $appts->book($rrPerson, Lead::find($rrLead->id), $vrWorker, $far->addDays(13)->setTime(9, 0), false, null, true);
    $appts->cancel(\Webkul\Activity\Models\Activity::find($rrCancelled->id), 'Check cancel');
    $reviews->visitDone($rrCancelled->id, true);
    $check('A cancelled visit (stored as done, but never marked done) -> nothing scheduled', ! $rrRow($rrCancelled->id));

    $rrPerson2 = $makePerson('review.two@txn-check.example', '713-555-0166');
    $rrLead2 = $makeLead('Roof repair', $rrPerson2);
    $rrVisit2 = $appts->book($rrPerson2, Lead::find($rrLead2->id), $vrWorker, $far->addDays(14)->setTime(9, 0), false, null, true);
    $markDone($rrVisit2->id);
    $hadReview = (bool) $rrRow($rrVisit2->id);
    config(['follow_ups.review_request_after_hours' => 5]);
    $sched->syncWithSettings();
    $retimed = $rrRow($rrVisit2->id);
    $retimedMinutes = $retimed ? CarbonImmutable::now('UTC')->diffInMinutes(CarbonImmutable::parse($retimed->due_at, 'UTC'), false) : null;
    $check('Hours changed -> the waiting email moves to the new time', $hadReview && $retimedMinutes >= 298 && $retimedMinutes <= 301, "{$retimedMinutes} min");
    config(['automation.email.review_request' => false]);
    $sched->syncWithSettings();
    $check('Switched off -> waiting review emails cancelled', ! $rrRow($rrVisit2->id)
        && str_contains((string) ($rrRow($rrVisit2->id, 'cancelled')->reason ?? ''), 'switched off'));
    config(['automation.email.review_request' => false, 'follow_ups.review_request_after_hours' => 2, 'lead_messages.google_review_url' => '', 'mail_guard.allowed_recipients' => [$test]]);

    // =====================================================================
    $section = 'Screens';
    // =====================================================================
    $page = fn (string $uri) => $kernel->handle(Request::create($uri, 'GET'));
    $auto = $page(route('admin.settings.txn.automation', [], false));
    $check('Automation screen opens', $auto->getStatusCode() === 200 && str_contains($auto->getContent(), 'Email engine') && str_contains($auto->getContent(), 'Cal.com webhook'), 'HTTP '.$auto->getStatusCode());
    $html = $auto->getContent();
    $check('Each switch shows its own title (not a leftover list label)',
        str_contains($html, 'Reminder email') && str_contains($html, 'Final email') && str_contains($html, 'Move unbooked leads to Monthly emails')
        && str_contains($html, 'Text the booking link') && str_contains($html, 'Reminder text')
        && substr_count($html, 'Roof report first') <= 3, substr_count($html, 'Roof report first').' x "Roof report first"');
    $log = $page(route('admin.leads.event_log', ['from' => '2020-01-01'], false));
    $check('Event log opens and lists the events', $log->getStatusCode() === 200 && str_contains($log->getContent(), 'Booking received'), 'HTTP '.$log->getStatusCode());
    $csv = $page(route('admin.leads.event_log.export', ['from' => '2020-01-01'], false));
    $check('Event log CSV export', $csv->getStatusCode() === 200);
    $leadPage = $page(route('admin.leads.view', $lead2->id, false));
    $check('Lead page shows its Events card', $leadPage->getStatusCode() === 200 && str_contains($leadPage->getContent(), 'Events'), 'HTTP '.$leadPage->getStatusCode());

    // Waiting for booking: a contacted test lead with its link and next follow-up.
    $waitingLead = $makeLead('Gutter repair', $person);
    $triage->check($waitingLead, true);
    $wait = $page(route('admin.leads.waiting', [], false));
    $check('Waiting for booking opens and lists a contacted lead with its next follow-up', $wait->getStatusCode() === 200
        && str_contains($wait->getContent(), 'Waiting for booking') && str_contains($wait->getContent(), e($waitingLead->title)) && str_contains($wait->getContent(), 'Next:'), 'HTTP '.$wait->getStatusCode());
    $waitFu = DB::table('txn_follow_ups')->where('lead_id', $waitingLead->id)->whereNull('stopped_at')->first();
    $kernel->handle(Request::create(route('admin.leads.waiting.stop', $waitFu->id, false), 'POST'));
    $check('"Stop follow-ups" -> stopped, pending entries cancelled', DB::table('txn_follow_ups')->find($waitFu->id)->stopped_at !== null && $rowsOf($waitingLead, 'pending')->isEmpty());

    $saveUrl = route('admin.settings.txn.automation.update', [], false);
    $kernel->handle(Request::create($saveUrl, 'PUT', ['automation__enabled' => '1', 'automation__email__enabled' => '0']));
    $check('Switching an engine on the screen is saved and logged', TxnSettings::isSaved('automation.enabled') && $events('engine_switched')->isNotEmpty());
    $kernel->handle(Request::create($saveUrl, 'PUT', ['reset' => 'all']));
    $check('"Reset (all off)" -> everything back off', ! TxnSettings::isSaved('automation.enabled') && ! config('automation.enabled'));

    // Every request was answered by the fake above (Geocodio, Cal.com, Twilio, the
    // faked reply Zap, and the routing server's road times, which the fake answers with 500).
    $osrmHost = preg_quote((string) parse_url((string) config('slot_finder.routing.osrm_url'), PHP_URL_HOST), '/');
    $unexpected = Http::recorded()->map(fn ($pair) => $pair[0]->url())
        ->reject(fn ($url) => preg_match('/geocod\.io|cal\.com|twilio\.com|hooks\.zapier\.test'.($osrmHost !== '' ? "|{$osrmHost}" : '').'/', $url))
        ->values();
    $check('No call left this machine (all faked)', $unexpected->isEmpty(), $unexpected->take(3)->implode(' | '));
} catch (Throwable $exception) {
    $check('Check script crashed', false, get_class($exception).': '.$exception->getMessage().' @ '.basename($exception->getFile()).':'.$exception->getLine());
} finally {
    DB::rollBack();
}

$failed = 0;
$current = null;

foreach ($results as $result) {
    if ($result['section'] !== $current) {
        $current = $result['section'];
        echo "\n== {$current}\n";
    }

    $failed += $result['ok'] ? 0 : 1;
    echo ($result['ok'] ? '  PASS  ' : '  FAIL  ').$result['name'].($result['detail'] !== '' && ! $result['ok'] ? "  [{$result['detail']}]" : '')."\n";
}

echo "\n".count($results).' checks, '.(count($results) - $failed)." passed, {$failed} failed. Database rolled back.\n";

exit(min($failed, 255));
