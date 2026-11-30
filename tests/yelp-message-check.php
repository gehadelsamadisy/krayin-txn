<?php

/*
 * Yelp messages check (POST /txn/yelp-message, YelpMessageStore, Leads > Yelp
 * messages, the lead card, the Connections test, the Automation switch).
 *
 * Run inside the Krayin container, after the migrations:
 *   php tests/yelp-message-check.php
 *
 * The "msg_db" connection is pointed at Krayin's own database with a
 * TEMPORARY yelp_message table (same columns as docs/sql/yelp_message.sql),
 * so the real lead database is never touched. Everything else runs in one
 * transaction, rolled back at the end. Exit code = number of failed checks.
 */

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Webkul\Admin\Support\Contact\TxnConnectionTester;
use Webkul\Admin\Support\Contact\TxnSettings;
use Webkul\Admin\Support\Contact\YelpMessageStore;
use Webkul\Admin\Support\Contact\YelpReplySender;
use Webkul\Contact\Repositories\PersonRepository;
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

$token = 'yelp-check-token-'.bin2hex(random_bytes(6));

// POST /txn/yelp-message as Zapier sends it (JSON + X-TXN-Token). Returns [status, json].
$post = function (array $payload, ?string $withToken = null) use ($kernel, &$token) {
    $request = Request::create('/txn/yelp-message', 'POST', [], [], [], array_filter([
        'CONTENT_TYPE' => 'application/json',
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_TXN_TOKEN' => $withToken ?? $token,
    ]), json_encode($payload));
    app()->instance('request', $request);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);

    return [$response->getStatusCode(), json_decode((string) $response->getContent(), true)];
};
$page = function (string $route, array $params = []) use ($kernel) {
    $request = Request::create(route($route, $params, false), 'GET');
    app()->instance('request', $request);

    return (string) $kernel->handle($request)->getContent();
};
$msgs = fn () => DB::connection('msg_db')->table('yelp_message');
$events = fn (string $event) => DB::table('txn_events')->where('event', $event)->orderByDesc('id')->get();

// msg_db = Krayin's own database (same login), with a temporary table that
// exists only on that connection and disappears when the script ends. Set up
// after the test lead is created, so nothing run by that (queued listeners
// re-reading the settings) resets the connection and loses the table.
$main = config('database.connections.'.config('database.default'));
$useTestTable = function () use ($main) {
    config([
        'lead_triage.lead_db.host' => $main['host'], 'lead_triage.lead_db.port' => (string) $main['port'],
        'lead_triage.lead_db.database' => $main['database'],
        'lead_triage.lead_db.username' => '', 'lead_triage.lead_db.password' => '', // no lead database: no "Reply in Yelp" lookup
        'lead_triage.msg_db.username' => $main['username'], 'lead_triage.msg_db.password' => $main['password'],
    ]);
    config(['database.connections.msg_db' => YelpMessageStore::connectionConfig()]);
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
};

DB::beginTransaction();

try {
    // Values saved on TXN Settings (live) would come back over this script's
    // config before every job. Set aside for the run; the rollback restores them.
    DB::table('txn_settings')->delete();
    TxnSettings::apply();

    config(['queue.default' => 'sync', 'cache.default' => 'array', 'automation.yelp.enabled' => false, 'automation.yelp.token' => $token]);

    $adminId = DB::table('users')->join('roles', 'roles.id', '=', 'users.role_id')
        ->where('roles.permission_type', 'all')->where('users.status', 1)->value('users.id');
    auth()->guard('user')->setUser(Webkul\User\Models\User::find($adminId));

    $person = app(PersonRepository::class)->create([
        'entity_type' => 'persons', 'name' => 'Yelp Check Customer',
        'emails' => [['label' => 'work', 'value' => 'yelp.check@txn-check.example']],
        'contact_numbers' => [['label' => 'work', 'value' => '713-555-0198']],
        'user_id' => $adminId,
    ]);
    $import = config('lead_triage.import');
    $pipeline = (int) DB::table('lead_pipelines')->where('is_default', 1)->value('id');
    $lead = app(LeadRepository::class)->create([
        'entity_type' => 'leads', 'title' => 'Roof leak - Yelp Check Customer [TXN-YELP-ychk-1]', 'lead_value' => 0, 'status' => 1,
        'lead_source_id' => $import['source_id'], 'lead_type_id' => $import['type_id'], 'user_id' => $import['owner_id'],
        'lead_pipeline_id' => $pipeline,
        'lead_pipeline_stage_id' => (int) DB::table('lead_pipeline_stages')->where('lead_pipeline_id', $pipeline)->orderBy('sort_order')->value('id'),
        'person' => ['id' => $person->id],
    ]);
    // A second Yelp lead of the same customer, without any message yet (New chat / Yelp chat button).
    $quietLead = app(LeadRepository::class)->create([
        'entity_type' => 'leads', 'title' => 'Gutter cleaning - Yelp Check Customer [TXN-YELP-ychk-2]', 'lead_value' => 0, 'status' => 1,
        'lead_source_id' => $import['source_id'], 'lead_type_id' => $import['type_id'], 'user_id' => $import['owner_id'],
        'lead_pipeline_id' => $pipeline,
        'lead_pipeline_stage_id' => (int) DB::table('lead_pipeline_stages')->where('lead_pipeline_id', $pipeline)->orderBy('sort_order')->value('id'),
        'person' => ['id' => $person->id],
    ]);

    $useTestTable();

    $customer = [
        'lead_id' => 'ychk-1', 'event_id' => 'ev-1', 'user_type' => 'CONSUMER', 'user' => 'Jane C.',
        'text' => 'Hi, is Tuesday ok? <script>alert(1)</script> {{ 7*7 }}', 'time' => '2026-11-22T10:04:37+00:00',
        'attachment_url' => '', 'attachment_text' => '',
    ];

    // =====================================================================
    $section = 'Webhook: switch and token';
    // =====================================================================
    [$status] = $post($customer);
    $check('Switch off (as shipped) -> 404, nothing saved', $status === 404 && $msgs()->count() === 0, (string) $status);

    config(['automation.yelp.enabled' => true]);
    [$status] = $post($customer, 'wrong-token-wrong-token');
    $check('Wrong X-TXN-Token -> 401', $status === 401, (string) $status);
    config(['automation.yelp.token' => '']);
    [$status] = $post($customer, '');
    $check('No token set in Krayin -> every request refused (401)', $status === 401, (string) $status);
    config(['automation.yelp.token' => $token]);

    [$status, $body] = $post(['lead_id' => 'ychk-1', 'event_id' => 'ev-x']);
    $check('No text and no attachment -> 422', $status === 422 && isset($body['errors']['text']), json_encode($body));
    [$status, $body] = $post(['text' => 'hello']);
    $check('No lead id / event id -> 422 naming both', $status === 422 && isset($body['errors']['lead_id'], $body['errors']['event_id']), json_encode($body));

    // =====================================================================
    $section = 'Webhook: saving messages';
    // =====================================================================
    [$status, $body] = $post($customer);
    $row = $msgs()->where('event_id', 'ev-1')->first();
    $check('Customer message -> 200 "stored"', $status === 200 && ($body['message'] ?? '') === 'stored', json_encode($body));
    $check('... every field saved (lead id, sender, name, text, time in UTC, raw payload)', $row
        && $row->source_lead_id === 'ychk-1' && $row->user_type === 'CONSUMER' && $row->user_name === 'Jane C.'
        && str_starts_with($row->text, 'Hi, is Tuesday ok?') && $row->sent_at === '2026-11-22 10:04:37'
        && $row->attachment_url === null && $row->read_at === null && json_decode($row->raw_payload, true)['event_id'] === 'ev-1', json_encode($row));
    $event = $events('yelp_message_received')->first();
    $check('... "Yelp message received" in the event log, on the matching Krayin lead', $event && (int) $event->lead_id === (int) $lead->id, json_encode($event));

    [$status, $body] = $post($customer);
    $check('Same event_id again -> 200 "duplicate", still one row', $status === 200 && ($body['message'] ?? '') === 'duplicate' && $msgs()->where('event_id', 'ev-1')->count() === 1, json_encode($body));

    [$status] = $post(['lead_id' => 'ychk-1', 'event_id' => 'ev-2', 'user_type' => 'BIZ', 'user' => 'TXN Roofing', 'text' => 'Yes, Tuesday 11 AM works.', 'time' => '2026-11-22T10:10:00Z']);
    $check('Our own message (business user_type) -> saved, logged as "sent by us"', $status === 200
        && YelpMessageStore::fromBusiness($msgs()->where('event_id', 'ev-2')->value('user_type'))
        && $events('yelp_message_sent')->isNotEmpty());

    [$status] = $post(['lead_id' => 'ychk-1', 'event_id' => 'ev-3', 'user_type' => 'CONSUMER', 'time' => '1795342500',
        'attachement_url' => 'https://s3-media0.fl.yelpcdn.com/photo/roof.jpg', 'attachemetn_text' => 'roof.jpg']);
    $photo = $msgs()->where('event_id', 'ev-3')->first();
    $check('Photo only, misspelled attachement_* keys, unix time -> saved with the attachment', $status === 200 && $photo
        && $photo->attachment_url === 'https://s3-media0.fl.yelpcdn.com/photo/roof.jpg' && $photo->attachment_text === 'roof.jpg' && $photo->text === null && $photo->sent_at !== null, json_encode($photo));

    [$status] = $post(['lead_id' => 'ychk-unknown', 'event_id' => 'ev-4', 'user_type' => 'CONSUMER', 'user' => 'Mark S.', 'text' => 'Do you do gutters?']);
    $unknownEvent = $events('yelp_message_received')->first();
    $check('Message for a Yelp lead not in Krayin -> still saved, logged without a lead', $status === 200
        && $msgs()->where('source_lead_id', 'ychk-unknown')->exists() && $unknownEvent && $unknownEvent->lead_id === null);

    // =====================================================================
    $section = 'Reading';
    // =====================================================================
    $store = app(YelpMessageStore::class);
    $conversations = $store->conversations();
    $mine = $conversations->firstWhere('source_lead_id', 'ychk-1');
    $check('Conversations: one row per Yelp lead, newest first, with the unread customer messages', $conversations->count() === 2
        && $conversations->first()->source_lead_id === 'ychk-unknown' && $mine && (int) $mine->messages === 3 && $mine->unread === 2, json_encode($conversations));
    $check('Thread: oldest first', $store->thread('ychk-1')->pluck('event_id')->all() === ['ev-1', 'ev-2', 'ev-3'],
        implode(',', $store->thread('ychk-1')->pluck('event_id')->all()));
    $check('Unread count (badge) = customer messages not opened yet', $store->unreadCount() === 3, (string) $store->unreadCount());
    $check('Krayin lead found by the [TXN-YELP-…] tag', (int) (YelpMessageStore::leadsFor(['ychk-1', 'ychk-unknown'])['ychk-1']->id ?? 0) === (int) $lead->id
        && ! isset(YelpMessageStore::leadsFor(['ychk-unknown'])['ychk-unknown']));

    // =====================================================================
    $section = 'Screens';
    // =====================================================================
    $html = $page('admin.leads.yelp_messages', ['chat' => 'ychk-1']);
    $check('Leads > Yelp messages opens with both conversations', str_contains($html, 'Yelp Check Customer') && str_contains($html, 'Mark S.'));
    $check('... the chosen chat shows the customer\'s and our messages and the photo', str_contains($html, 'Hi, is Tuesday ok?') && str_contains($html, 'Yes, Tuesday 11 AM works.') && str_contains($html, 'roof.jpg'));
    $check('... customer text is escaped and inside v-pre (no HTML, no Vue template)', ! str_contains($html, '<script>alert(1)</script>') && str_contains($html, '&lt;script&gt;') && str_contains($html, 'v-pre'));
    $check('... a Yelp lead not in Krayin is marked', str_contains($html, 'No lead in Krayin'));
    $check('Opening the chat marks it read', $store->conversations()->firstWhere('source_lead_id', 'ychk-1')->unread === 0 && $store->unreadCount() === 1);

    // Live updates: the page keeps a connection to admin.leads.yelp_messages.stream (server-sent
    // events); Krayin sends "update" down it when a message is saved, read or a reply changes.
    $check('Live updates: the page has the live connection address and the parts it updates', str_contains($html, 'id="yc-page"') && str_contains($html, 'data-stream-url="http')
        && str_contains($html, 'id="yc-tabs"') && str_contains($html, 'id="yc-conversations"') && str_contains($html, 'id="yc-thread-wrap"') && str_contains($html, 'id="yc-live"'));
    $versionBefore = YelpMessageStore::version();
    $store->store(['source_lead_id' => 'ychk-1', 'event_id' => 'ev-live-check', 'user_type' => 'CONSUMER', 'user_name' => 'Yelp Check Customer', 'text' => 'Live update check', 'time' => now()->toIso8601String()], []);
    $versionAfterMessage = YelpMessageStore::version();
    $check('... a new message changes the marker the connection watches', $versionAfterMessage !== $versionBefore);
    $store->markRead('ychk-1');
    $versionAfterRead = YelpMessageStore::version();
    $check('... reading it changes the marker too (unread counts update)', $versionAfterRead !== $versionAfterMessage);
    $store->markRead('ychk-1');
    $check('... opening an already-read chat does not (no endless updates)', YelpMessageStore::version() === $versionAfterRead);
    $msgs()->where('event_id', 'ev-live-check')->delete();

    config(['automation.yelp.stream_seconds' => 0]);
    $streamRequest = Request::create(route('admin.leads.yelp_messages.stream', [], false), 'GET');
    app()->instance('request', $streamRequest);
    $streamResponse = $kernel->handle($streamRequest);
    ob_start();
    $streamResponse->sendContent();
    $streamText = (string) ob_get_clean();
    $check('... the live connection answers as an event stream', $streamResponse->getStatusCode() === 200
        && str_starts_with((string) $streamResponse->headers->get('Content-Type'), 'text/event-stream'), 'HTTP '.$streamResponse->getStatusCode().' '.$streamResponse->headers->get('Content-Type'));
    $check('... says "ready" with the marker, then "bye" so the browser reconnects', str_contains($streamText, 'event: ready') && str_contains($streamText, json_encode(['version' => YelpMessageStore::version()]))
        && str_contains($streamText, 'event: bye') && str_contains($streamText, 'retry: 2000'), mb_substr($streamText, 0, 200));
    config(['automation.yelp.live_updates' => false]);
    $check('... switched off: no live connection on the page', ! str_contains($page('admin.leads.yelp_messages', ['chat' => 'ychk-1']), 'data-stream-url="http'));
    config(['automation.yelp.live_updates' => true]);

    $leadHtml = $page('admin.leads.view', ['id' => $lead->id]);
    $check('Lead page: "Yelp messages" card with the chat', str_contains($leadHtml, 'Yelp messages') && str_contains($leadHtml, 'Yes, Tuesday 11 AM works.'));
    $check('Leads list: "Yelp messages" button with the unread badge', (bool) preg_match('~Yelp messages\s*<span[^>]*>\s*1\s*</span>~', $page('admin.leads.index')));
    $check('Sidebar: "Yelp messages" item linking to the inbox', str_contains($page('admin.dashboard.index'), route('admin.leads.yelp_messages', [], false)));
    $auto = $page('admin.settings.txn.automation');
    $check('Automation screen: Yelp messages card with the webhook address', str_contains($auto, 'Accept Yelp messages from Zapier') && str_contains($auto, '/txn/yelp-message'));
    $check('Connections screen: Yelp messages database card', str_contains($page('admin.settings.txn.connections'), 'Yelp messages database'));

    // =====================================================================
    $section = 'Starting a chat';
    // =====================================================================
    $inbox = $page('admin.leads.yelp_messages');
    $check('Yelp messages page has a "New chat" button', str_contains($inbox, 'New chat') && str_contains($inbox, route('admin.leads.yelp_messages', ['new' => 1], false)));
    $picked = $page('admin.leads.yelp_messages', ['new' => 1, 'find' => 'Yelp Check']);
    $check('New chat: search finds the customer\'s Yelp leads, also the one without messages', str_contains($picked, 'Gutter cleaning - Yelp Check Customer')
        && str_contains($picked, e(route('admin.leads.yelp_messages', ['chat' => 'ychk-2'], false))) && str_contains($picked, 'has messages'));
    $check('... a search that matches nothing says so', str_contains($page('admin.leads.yelp_messages', ['new' => 1, 'find' => 'zz-nobody-zz']), 'No Yelp lead matches'));
    $quietChat = $page('admin.leads.yelp_messages', ['chat' => 'ychk-2']);
    $check('A chat with no messages yet opens with the contact\'s name, "No messages" and the reply box', str_contains($quietChat, 'Yelp Check Customer')
        && str_contains($quietChat, 'No messages in this conversation yet') && str_contains($quietChat, 'Reply on Yelp'));
    $check('Lead page: "Yelp chat" button opening that lead\'s chat', str_contains($page('admin.leads.view', ['id' => $quietLead->id]), e(route('admin.leads.yelp_messages', ['chat' => 'ychk-2'], false))));
    $personHtml = $page('admin.contacts.persons.view', ['id' => $person->id]);
    $check('Contact page: one "Yelp chat" button per Yelp lead', str_contains($personHtml, e(route('admin.leads.yelp_messages', ['chat' => 'ychk-1'], false)))
        && str_contains($personHtml, e(route('admin.leads.yelp_messages', ['chat' => 'ychk-2'], false))) && str_contains($personHtml, 'Yelp chat: '));

    // =====================================================================
    $section = 'Replies from Krayin';
    // =====================================================================
    // Zapier's Catch Hook, faked: answers $hookStatus; nothing leaves this machine.
    $hookUrl = 'https://hooks.zapier.test/hooks/catch/123/yelp-check';
    $hookStatus = 200;
    Http::fake(function ($request) use (&$hookStatus, $hookUrl) {
        return $request->url() === $hookUrl
            ? Http::response($hookStatus === 200 ? ['status' => 'success'] : 'Zapier down', $hookStatus)
            : Http::response([], 500);
    });
    $hookCalls = fn () => Http::recorded()->filter(fn ($pair) => $pair[0]->url() === $hookUrl)->values();
    $krayinRows = fn () => $msgs()->where('event_id', 'like', 'krayin-%')->get();
    $sender = app(YelpReplySender::class);
    $admin = auth()->guard('user')->user();

    config(['automation.yelp.reply_enabled' => false, 'automation.yelp.reply_hook' => $hookUrl, 'txn.guard_yelp' => true, 'automation.yelp.test_lead_ids' => []]);
    $result = $sender->send('ychk-1', 'Hello', $admin);
    $check('Replies off (as shipped) -> not sent, nothing saved, Zapier not called', $result['status'] === 'off' && $hookCalls()->isEmpty() && $krayinRows()->isEmpty(), json_encode($result));

    config(['automation.yelp.reply_enabled' => true]);
    $result = $sender->send('ychk-1', 'Hello', $admin);
    $check('Yelp reply guard on, chat not allowed -> blocked, logged, Zapier not called', $result['status'] === 'blocked'
        && str_contains($result['message'], 'ychk-1') && $hookCalls()->isEmpty() && $krayinRows()->isEmpty() && $events('yelp_reply_blocked')->isNotEmpty(), json_encode($result));
    $blockedHtml = $page('admin.leads.yelp_messages', ['chat' => 'ychk-1']);
    $check('... the reply box says why and names the chat ID to allow', str_contains($blockedHtml, 'Reply on Yelp') && str_contains($blockedHtml, 'add <strong>ychk-1</strong>'));

    config(['automation.yelp.test_lead_ids' => ['ychk-1'], 'automation.yelp.reply_hook' => '']);
    $check('No reply Zap address -> not sent', $sender->send('ychk-1', 'Hello', $admin)['status'] === 'no_hook' && $hookCalls()->isEmpty());
    config(['automation.yelp.reply_hook' => $hookUrl]);

    // Through the page's form (route, permission, redirect back).
    $replyRequest = Request::create(route('admin.leads.yelp_messages.reply', ['chat' => 'ychk-1'], false), 'POST', ['text' => "We can come  Tuesday at 11 AM.\r\nSee you then!"]);
    app()->instance('request', $replyRequest);
    $replyStatus = $kernel->handle($replyRequest)->getStatusCode();
    $sentRow = $krayinRows()->first();
    $sentPart = $sentRow ? YelpMessageStore::reply($sentRow) : null;
    $call = $hookCalls()->first();
    $check('Allowed test chat: Send -> saved in the chat as ours, already read, status "handed"', $replyStatus === 302 && $sentRow
        && YelpMessageStore::fromBusiness($sentRow->user_type) && $sentRow->read_at !== null && $sentRow->source_lead_id === 'ychk-1'
        && ($sentPart['status'] ?? null) === 'handed' && ($sentPart['user_name'] ?? null) === $admin->name, json_encode([$replyStatus, $sentRow]));
    $check('... posted once to the reply Zap: lead_id, text, request_id, sent_by, sent_at', $hookCalls()->count() === 1 && $call
        && $call[0]['lead_id'] === 'ychk-1' && $call[0]['text'] === "We can come  Tuesday at 11 AM.\nSee you then!"
        && $call[0]['request_id'] === ($sentPart['request_id'] ?? '') && $call[0]['sent_by'] === $admin->name && ! empty($call[0]['sent_at']), json_encode($call ? $call[0]->data() : null));
    $replyEvent = $events('yelp_reply_sent')->first();
    $check('... "Yelp reply sent from Krayin" in the event log, by the user, on the lead', $replyEvent && (int) $replyEvent->lead_id === (int) $lead->id && (int) $replyEvent->user_id === (int) $admin->id, json_encode($replyEvent));
    $sentHtml = $page('admin.leads.yelp_messages', ['chat' => 'ychk-1']);
    $check('... the chat shows it at once, "waiting for Yelp", with the reply box', str_contains($sentHtml, 'See you then!') && str_contains($sentHtml, 'waiting for Yelp')
        && str_contains($sentHtml, route('admin.leads.yelp_messages.reply', ['chat' => 'ychk-1'], false)));
    $check('... the lead card has the reply box too', str_contains($page('admin.leads.view', ['id' => $lead->id]), 'Reply on Yelp'));

    // The New Message Zap brings Yelp's copy back (spacing may differ).
    [$status, $body] = $post(['lead_id' => 'ychk-1', 'event_id' => 'ev-echo', 'user_type' => 'BIZ', 'user' => 'TXN Roofing', 'text' => "We can come Tuesday at 11 AM. See you then!", 'time' => '2026-11-22T11:00:00Z']);
    $echoed = $msgs()->where('source_lead_id', 'ychk-1')->where('text', 'like', '%See you then!%')->get();
    $check('Yelp\'s copy comes back -> "matched": still one message, with Yelp\'s event id, "Seen in Yelp"', $status === 200 && ($body['message'] ?? '') === 'matched'
        && $echoed->count() === 1 && $echoed->first()->event_id === 'ev-echo' && (YelpMessageStore::reply($echoed->first())['status'] ?? null) === 'confirmed', json_encode([$body, $echoed]));
    $check('... the chat shows "Seen in Yelp"', str_contains($page('admin.leads.yelp_messages', ['chat' => 'ychk-1']), 'Seen in Yelp'));
    [$status, $body] = $post(['lead_id' => 'ychk-1', 'event_id' => 'ev-echo', 'user_type' => 'BIZ', 'text' => 'We can come Tuesday at 11 AM. See you then!']);
    $check('... the same copy again -> "duplicate"', ($body['message'] ?? '') === 'duplicate', json_encode($body));
    [$status, $body] = $post(['lead_id' => 'ychk-1', 'event_id' => 'ev-yelp-typed', 'user_type' => 'BIZ', 'text' => 'Typed in Yelp itself.']);
    $check('A message we typed in Yelp itself is still stored normally', ($body['message'] ?? '') === 'stored', json_encode($body));

    $hookStatus = 500;
    $result = $sender->send('ychk-1', 'This one fails.', $admin);
    $failedRow = $krayinRows()->first(fn ($row) => $row->text === 'This one fails.');
    $check('Zapier error -> "Not sent" with the error, kept in the chat, logged', $result['status'] === 'failed' && $failedRow
        && (YelpMessageStore::reply($failedRow)['status'] ?? null) === 'failed' && str_contains(YelpMessageStore::reply($failedRow)['error'] ?? '', 'HTTP 500')
        && $events('yelp_reply_failed')->isNotEmpty(), json_encode($result));
    $check('... the chat shows "Not sent: Zapier answered HTTP 500"', str_contains($page('admin.leads.yelp_messages', ['chat' => 'ychk-1']), 'Not sent: Zapier answered HTTP 500'));
    $hookStatus = 200;

    $check('Empty or too long text -> refused before anything is saved', $sender->send('ychk-1', '   ', $admin)['status'] === 'invalid'
        && $sender->send('ychk-1', str_repeat('x', YelpReplySender::MAX_LENGTH + 1), $admin)['status'] === 'invalid');
    config(['txn.guard_yelp' => false]);
    $check('Yelp reply guard off -> any chat may get a reply', YelpReplySender::allowed('ychk-unknown'));
    config(['txn.guard_yelp' => true]);
    $check('Safety screen: "Yelp replies" card with its guard and test list', str_contains($safety = $page('admin.settings.txn.safety'), 'Yelp replies') && str_contains($safety, 'Allowed test Yelp chats'));
    $check('Automation screen: reply switch and the reply Zap address', str_contains($auto2 = $page('admin.settings.txn.automation'), 'Send replies typed in Krayin to Yelp') && str_contains($auto2, 'Catch Hook'));
    $check('No call left this machine except the faked reply Zap', Http::recorded()->every(fn ($pair) => $pair[0]->url() === $hookUrl));

    // =====================================================================
    $section = 'Connections test and failures';
    // =====================================================================
    $values = ['lead_triage.lead_db.host' => $main['host'], 'lead_triage.lead_db.port' => (string) $main['port'], 'lead_triage.lead_db.database' => $main['database'],
        'lead_triage.msg_db.username' => $main['username'], 'lead_triage.msg_db.password' => $main['password']];
    $result = (new TxnConnectionTester($values))->run('msg_db');
    // The temporary table is on msg_db only; the Test opens its own connection, where the real table is missing here.
    $check('Test button connects with the message login (here: reports the missing table clearly)', ! $result['ok'] && str_contains($result['message'], 'yelp_message'), $result['message']);
    $result = (new TxnConnectionTester(array_merge($values, ['lead_triage.msg_db.username' => ''])))->run('msg_db');
    $check('Test without a login -> "Missing: Messages database login"', ! $result['ok'] && str_contains($result['message'], 'Messages database login'), $result['message']);

    config(['lead_triage.msg_db.password' => '']);
    [$status] = $post(['lead_id' => 'ychk-1', 'event_id' => 'ev-5', 'text' => 'no login']);
    $check('No messages-database login -> 503 (Zap run errors, can be resent) + amber alert', $status === 503
        && collect(\Webkul\Admin\Support\Contact\ServiceHealth::problems())->firstWhere('service', 'msg_db')['state'] === 'no_key', (string) $status);
    config(['lead_triage.msg_db.password' => $main['password']]);

    $saved = config('database.connections.msg_db');
    config(['database.connections.msg_db' => array_merge($saved, ['host' => '127.0.0.1', 'port' => 1])]);
    DB::purge('msg_db');
    [$status] = $post(['lead_id' => 'ychk-1', 'event_id' => 'ev-6', 'text' => 'database down']);
    $check('Messages database unreachable -> 503 + red alert', $status === 503
        && collect(\Webkul\Admin\Support\Contact\ServiceHealth::problems())->firstWhere('service', 'msg_db')['state'] === 'failed', (string) $status);
    config(['database.connections.msg_db' => $saved]);
    DB::purge('msg_db'); // (the temporary table went with the old connection; nothing more is read after this)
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
