<?php

/*
 * AI replies check (Support\Ai: ReplyClassifier, ReplyBookingEngine,
 * ReplyResponder; Leads > AI reviews; the AI guard). The AI sends times (first
 * times, and a new link when a customer asks for times) and books the time a
 * customer picks (missing details asked first, then "please confirm", booked on
 * the yes); everything else goes to
 * AI reviews. AI guard on: only the test contacts get anything from the AI.
 *
 * Run inside the Krayin container, after the migrations:
 *   docker cp tests/ai-reply-check.php krayin:/var/www/laravel-crm/tests/
 *   docker exec -u www-data -e HOME=/tmp krayin php tests/ai-reply-check.php
 *
 * One database transaction, rolled back at the end. The AI provider, Cal.com
 * and Geocodio are faked (nothing leaves this machine, no AI is billed);
 * mail goes to the array mailer; only test addresses. Exit code = failed checks.
 */

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Webkul\Admin\Models\Worker;
use Webkul\Admin\Support\Ai\ReplyBookingEngine;
use Webkul\Admin\Support\Ai\ReplyClassifier;
use Webkul\Admin\Support\Contact\TxnSettings;
use Webkul\Contact\Repositories\PersonRepository;
use Webkul\Lead\Repositories\LeadRepository;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Http\Kernel::class)->bootstrap();
$app->instance('request', Request::create('/admin'));

$results = [];
$section = '';
$check = function (string $name, bool $ok, string $detail = '') use (&$results, &$section) {
    $results[] = compact('section', 'name', 'ok', 'detail');
};

// ---------------------------------------------------------------------------
// Fakes. $ai: the next answers of the AI (one per call). $questions: the
// booking page questions per event type id. Bookings made are kept in $made.
// ---------------------------------------------------------------------------
$ai = [];
$questions = [];
$slugs = [];
$made = [];
Http::fake(function ($request) use (&$ai, &$questions, &$slugs, &$made) {
    $url = $request->url();

    if (str_contains($url, 'api.openai.com')) {
        $next = array_shift($ai);

        return $next === 'error'
            ? Http::response(['error' => ['message' => 'check failure']], 500)
            : Http::response(['model' => 'gpt-check', 'choices' => [['message' => ['content' => json_encode($next)]]], 'usage' => ['total_tokens' => 42]]);
    }

    if (preg_match('#/v2/event-types/(\d+)$#', $url, $m)) {
        return Http::response(['data' => ['id' => (int) $m[1], 'bookingFields' => $questions[(int) $m[1]] ?? []]]);
    }

    if (preg_match('#/v2/bookings$#', $url) && $request->method() === 'POST') {
        $uid = 'check-uid-'.(count($made) + 1);
        $start = CarbonImmutable::parse($request['start']);
        $made[$uid] = [
            'uid' => $uid, 'id' => count($made) + 1, 'status' => 'accepted', 'eventTypeId' => $request['eventTypeId'],
            'eventType' => ['slug' => $slugs[(int) $request['eventTypeId']] ?? ''], 'start' => $start->toIso8601ZuluString(), 'end' => $start->addHour()->toIso8601ZuluString(),
            'attendees' => [['name' => $request['attendee']['name']]], 'bookingFieldsResponses' => $request['bookingFieldsResponses'] ?? [],
            'createdAt' => now()->toIso8601ZuluString(), 'updatedAt' => now()->toIso8601ZuluString(), 'request' => $request->data(),
        ];

        return Http::response(['data' => ['uid' => $uid]], 201);
    }

    if (preg_match('#/v2/bookings/([^/?]+)#', $url, $m)) {
        return Http::response(['data' => $made[$m[1]] ?? null]);
    }

    // A new booking link (offered when a customer writes first).
    if (preg_match('#/v2/schedules$#', $url) && $request->method() === 'POST') {
        return Http::response(['data' => ['id' => 870001]], 201);
    }

    if (preg_match('#/v2/event-types$#', $url) && $request->method() === 'POST') {
        $id = 960000 + count($slugs) + 1;
        $slugs[$id] = (string) $request['slug'];

        return Http::response(['data' => ['id' => $id, 'locations' => [['type' => 'address']]]], 201);
    }

    if (preg_match('#/v2/event-types/(\d+)/private-links$#', $url)) {
        return Http::response(['data' => ['bookingUrl' => 'https://cal.com/d/aicheck/first-times']], 201);
    }

    return match (true) {
        str_contains($url, '/v2/schedules/') => Http::response(['data' => ['id' => 1]]),
        str_contains($url, 'api.geocod.io') => Http::response(['results' => [['location' => ['lat' => 29.7604, 'lng' => -95.3698], 'accuracy_type' => 'rooftop']]]),
        default => Http::response([], 500),
    };
});

$test = 'ai.check@txn-check.example';
$mails = fn () => collect(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages())->map(fn ($sent) => $sent->getOriginalMessage());

DB::beginTransaction();

try {
    DB::table('txn_settings')->delete();
    TxnSettings::apply();

    config([
        'mail.default' => 'array', 'queue.default' => 'sync', 'cache.default' => 'array',
        'calcom.api_key' => 'check-key', 'slot_finder.geocodio_api_key' => 'check-key',
        'txn.guard_email' => true, 'mail_guard.allowed_recipients' => [$test],
        'txn.guard_calcom' => true, 'calcom.allow_customer_email' => true, 'calcom.test_recipient_emails' => [$test],
        'txn.guard_ai_booking' => true,
        'automation.enabled' => true, 'automation.ai.enabled' => true, 'automation.staff.enabled' => false,
        'automation.ai.provider' => 'openai', 'automation.ai.openai_key' => 'sk-check-0123456789abcdefghij',
        'automation.ai.min_confidence' => 0.8, 'automation.ai.daily_limit_per_lead' => 5, 'automation.ai.max_rounds' => 3, 'automation.ai.max_detail_asks' => 2,
        'slot_finder.min_notice_minutes' => 0,
        // Straight-line drive estimates: no routing server is called when times are suggested.
        'slot_finder.ranking.road_times' => false,
    ]);

    $adminId = DB::table('users')->join('roles', 'roles.id', '=', 'users.role_id')->where('roles.permission_type', 'all')->where('users.status', 1)->value('users.id');
    $worker = Worker::query()->create([
        'name' => 'AI Check Worker', 'is_active' => true, 'start_address' => '1 Check St, Houston, TX',
        'home_latitude' => 29.76, 'home_longitude' => -95.37, 'work_hours' => [], 'priority' => 1, 'services' => [],
    ]);

    $tz = config('slot_finder.timezone');
    $day = CarbonImmutable::now($tz)->addDays(3)->format('Y-m-d');
    $times = ["{$day}T09:00", "{$day}T11:00", "{$day}T13:00"];
    $settings = config('lead_triage.import');
    $pipeline = (int) DB::table('lead_pipelines')->where('is_default', 1)->value('id');
    $stage = (int) DB::table('lead_pipeline_stages')->where('lead_pipeline_id', $pipeline)->where('code', 'new')->value('id');
    $n = 0;

    // A customer with a lead and an open booking link offering $times.
    // $phone null = the booking page asks for the phone. Every customer after
    // the first gets their own worker, so earlier bookings don't take their times.
    $customer = function (?string $phone) use (&$n, &$questions, &$slugs, $adminId, $settings, $pipeline, $stage, $worker, $times, $tz, $test) {
        $n++;
        $person = app(PersonRepository::class)->create([
            'entity_type' => 'persons', 'name' => "AI Check {$n}", 'emails' => [['label' => 'work', 'value' => $test]],
            'contact_numbers' => $phone ? [['label' => 'mobile', 'value' => $phone]] : [], 'user_id' => $adminId,
        ]);
        $lead = app(LeadRepository::class)->create([
            'entity_type' => 'leads', 'title' => "Gutter - AI Check {$n}", 'lead_value' => 0, 'status' => 1,
            'lead_source_id' => $settings['source_id'], 'lead_type_id' => $settings['type_id'], 'user_id' => $settings['owner_id'],
            'lead_pipeline_id' => $pipeline, 'lead_pipeline_stage_id' => $stage, 'person' => ['id' => $person->id],
        ]);
        config(['calcom.test_person_ids' => array_merge((array) config('calcom.test_person_ids'), [$person->id])]);
        $slotWorker = $n === 1 ? $worker : Worker::query()->create([
            'name' => "AI Check Worker {$n}", 'is_active' => true, 'start_address' => '1 Check St, Houston, TX',
            'home_latitude' => 29.76, 'home_longitude' => -95.37, 'work_hours' => [], 'priority' => 1, 'services' => [],
        ]);
        $eventTypeId = 900000 + $n;
        $slugs[$eventTypeId] = "txn-home-visit-{$person->id}-aicheck{$n}";
        $questions[$eventTypeId] = $phone ? [] : [['slug' => "txn_person_{$person->id}_phone", 'label' => 'Phone number', 'type' => 'phone', 'required' => true]];
        $linkId = DB::table('calcom_booking_links')->insertGetId([
            'person_id' => $person->id, 'lead_id' => $lead->id, 'event_type_slug' => $slugs[$eventTypeId], 'event_type_id' => $eventTypeId,
            'schedule_id' => 800000 + $n, 'timezone' => $tz, 'slot_workers' => json_encode(array_fill_keys($times, $slotWorker->id)),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return [$person, $lead, $linkId];
    };
    $reply = fn ($lead, $person, string $text) => app(ReplyBookingEngine::class)->handle([
        'channel' => 'email', 'leadId' => $lead->id, 'personId' => $person->id, 'text' => $text,
        'ref' => ['from' => $test, 'subject' => 'Your times', 'message_id' => 'check-thread@txn-check.example'],
    ]);
    $link = fn (int $id) => DB::table('calcom_booking_links')->find($id);
    $reviews = fn ($lead) => DB::table('txn_ai_reviews')->where('lead_id', $lead->id)->orderBy('id')->get();
    $pick = fn (int $choice, float $confidence = 0.95, array $fields = []) => ['intent' => 'pick', 'choice' => $choice, 'confidence' => $confidence, 'fields' => $fields];

    // -----------------------------------------------------------------
    $section = 'Classifier';
    $clean = ReplyClassifier::clean(['intent' => 'pick', 'choice' => 9, 'confidence' => 0.99, 'fields' => [['key' => 'hack', 'value' => 'x']]], [1 => 'a', 2 => 'b'], ['p' => 'phone']);
    $check('A time that was not offered is never chosen', $clean['choice'] === 0 && $clean['intent'] === 'other');
    $check('Only the requested details are kept', $clean['fields'] === []);
    $check('"confirm" only counts while a confirmation is waiting', ReplyClassifier::clean(['intent' => 'confirm', 'choice' => 0, 'confidence' => 0.99, 'fields' => []], [1 => 'a'], [])['intent'] === 'other'
        && ReplyClassifier::clean(['intent' => 'confirm', 'choice' => 0, 'confidence' => 0.99, 'fields' => []], [1 => 'a'], [], true)['intent'] === 'confirm');
    $check('Quoted history is cut from email replies', ReplyClassifier::emailText('<p>The 11am one</p><p>On Mon, Dec 1 TXN wrote:</p><blockquote>1) 9 AM 2) 11 AM</blockquote>') === 'The 11am one');

    // -----------------------------------------------------------------
    $section = 'Engine off';
    [$person, $lead, $linkId] = $customer('+17135550111');
    config(['automation.ai.enabled' => false]);
    $reply($lead, $person, '2 please');
    $check('Nothing happens while AI reply booking is off', ! DB::table('txn_events')->where('event', 'ai_reply_read')->where('lead_id', $lead->id)->exists());
    config(['automation.ai.enabled' => true]);

    // -----------------------------------------------------------------
    $section = 'Guard on, not a test contact: admin review, then Approve';
    $testIds = (array) config('calcom.test_person_ids');
    config(['calcom.test_person_ids' => array_values(array_diff($testIds, [$person->id]))]);
    $mailCount = $mails()->count();
    $ai = [$pick(2)];
    $reply($lead, $person, 'The second one works');
    $rows = $reviews($lead);
    $check('A clear choice waits for an admin', $rows->count() === 1 && $rows[0]->kind === 'booking' && $rows[0]->proposed_slot === $times[1] && str_contains((string) $rows[0]->reason, 'AI guard is on'), json_encode($rows));
    $check('Nothing booked in Cal.com yet, nothing sent', $made === [] && $mails()->count() === $mailCount);

    // Approve still needs the Cal.com guard to allow the contact (a test contact again).
    config(['calcom.test_person_ids' => $testIds]);

    $result = app(ReplyBookingEngine::class)->decide((int) $rows[0]->id, 'approve', $adminId);
    $check('Approve books the time', $result['ok'] && count($made) === 1 && CarbonImmutable::parse(reset($made)['start'])->setTimezone($tz)->format('Y-m-d\TH:i') === $times[1], $result['message']);
    $check('Booked with the test recipient (Cal.com guard)', (reset($made)['request']['attendee']['email'] ?? null) === $test);
    $check('Link marked booked, other times closed', $link($linkId)->ai_booked_at !== null && array_keys(json_decode($link($linkId)->slot_workers, true)) === [$times[1]]);
    $check('Visit synced into Krayin with the worker', DB::table('activities as a')->join('activity_workers as w', 'w.activity_id', '=', 'a.id')->where('a.additional->calcom->uid', array_key_first($made))->where('w.worker_id', $worker->id)->exists());
    $confirmation = $mails()->last();
    $check('Confirmation emailed in the same thread', $confirmation && str_contains($confirmation->getTextBody(), 'booked') && str_contains((string) $confirmation->getHeaders()->get('In-Reply-To')?->getBodyAsString(), 'check-thread'));
    $check('Review closed as approved', DB::table('txn_ai_reviews')->find($rows[0]->id)->status === 'approved');
    $reply($lead, $person, 'thanks!');
    $check('A reply after booking is ignored (link booked)', $reviews($lead)->count() === 1);

    // -----------------------------------------------------------------
    $section = 'Guard off: details, then "please confirm", then booked on the yes';
    config(['txn.guard_ai_booking' => false]);
    $confirm = fn (float $confidence = 0.95) => ['intent' => 'confirm', 'choice' => 0, 'confidence' => $confidence, 'fields' => []];
    $phoneKey = fn ($person) => "txn_person_{$person->id}_phone";
    [$person, $lead, $linkId] = $customer(null);
    $ai = [$pick(1)];
    $before = count($made);
    $mailCount = $mails()->count();
    $reply($lead, $person, '9 am works');
    $asked = $mails()->slice($mailCount)->last();
    $check('Phone missing: the AI asks for it first, nothing booked yet', count($made) === $before && ! $link($linkId)->ai_booked_at
        && $asked && str_contains((string) $asked->getTextBody(), 'phone number') && $link($linkId)->ai_pending_slot === $times[0], $asked ? mb_substr((string) $asked->getTextBody(), 0, 200) : 'no mail');
    $check('... no admin review', $reviews($lead)->count() === 0);

    $ai = [['intent' => 'details', 'choice' => 0, 'confidence' => 0.9, 'fields' => [['key' => $phoneKey($person), 'value' => '(713) 555-0122']]]];
    $mailCount = $mails()->count();
    $reply($lead, $person, 'my cell is 713 555 0122');
    $ask = (string) $mails()->slice($mailCount)->last()?->getTextBody();
    $check('Details sent: "please confirm" with the time and the phone, nothing booked', count($made) === $before && ! $link($linkId)->ai_booked_at
        && str_contains($ask, 'Reply YES') && str_contains($ask, '(713) 555-0122') && $link($linkId)->ai_confirm_sent_at !== null, mb_substr($ask, 0, 300));
    $check('... logged (asked to confirm)', DB::table('txn_events')->where('event', 'ai_confirm_asked')->where('lead_id', $lead->id)->exists());

    // A correction instead of yes: "please confirm" again with the new phone.
    $ai = [['intent' => 'details', 'choice' => 0, 'confidence' => 0.9, 'fields' => [['key' => $phoneKey($person), 'value' => '713 555 0199']]]];
    $mailCount = $mails()->count();
    $reply($lead, $person, 'sorry, the number is 713 555 0199');
    $ask = (string) $mails()->slice($mailCount)->last()?->getTextBody();
    $check('A correction: asked to confirm again with the new phone, still not booked', count($made) === $before && str_contains($ask, '(713) 555-0199') && str_contains($ask, 'Reply YES'), mb_substr($ask, 0, 300));

    $ai = [$confirm()];
    $reply($lead, $person, 'yes');
    $last = end($made);
    $check('Yes: booked the time chosen earlier, no person', count($made) === $before + 1 && $link($linkId)->ai_booked_at
        && CarbonImmutable::parse($last['start'])->setTimezone($tz)->format('Y-m-d\TH:i') === $times[0] && $reviews($lead)->count() === 0);
    $check('... with the corrected phone on the booking', str_contains(preg_replace('/\D/', '', json_encode($last['request']['bookingFieldsResponses'] ?? [])), '7135550199'), json_encode($last['request']['bookingFieldsResponses'] ?? []));
    $check('... confirmation sent in the same thread', str_contains((string) $mails()->last()?->getTextBody(), 'booked'));

    // Every detail known: "please confirm" straight away; the same time named again counts as yes.
    [$person, $lead, $linkId] = $customer('+17135550144');
    $ai = [$pick(3)];
    $before = count($made);
    $mailCount = $mails()->count();
    $reply($lead, $person, 'The 1pm one please');
    $check('Every detail known: "please confirm" at once, not booked yet', count($made) === $before && str_contains((string) $mails()->slice($mailCount)->last()?->getTextBody(), 'Reply YES'));
    $ai = [$pick(3)];
    $reply($lead, $person, 'yes 1pm works');
    $check('... the same time named again: booked', count($made) === $before + 1 && $link($linkId)->ai_booked_at
        && DB::table('txn_events')->where('event', 'ai_booked')->where('lead_id', $lead->id)->exists());

    // Another offered time while asked to confirm: "please confirm" for that one.
    [$person, $lead, $linkId] = $customer('+17135550166');
    $ai = [$pick(1)];
    $reply($lead, $person, '9 please');
    $ai = [$pick(2)];
    $mailCount = $mails()->count();
    $before = count($made);
    $reply($lead, $person, 'actually make it 11');
    $check('Another time instead of yes: asked to confirm the new time', count($made) === $before && $link($linkId)->ai_pending_slot === $times[1]
        && str_contains((string) $mails()->slice($mailCount)->last()?->getTextBody(), 'Reply YES'));

    // A plain no: a person.
    $ai = [['intent' => 'other', 'choice' => 0, 'confidence' => 0.9, 'fields' => []]];
    $reply($lead, $person, 'no');
    $check('A plain no: Human Review Needed, not booked', count($made) === $before && ! $link($linkId)->ai_booked_at && $reviews($lead)->count() === 1);

    // A "yes" with nothing to confirm is not a booking.
    [$person, $lead, $linkId] = $customer('+17135550177');
    $ai = [['intent' => 'confirm', 'choice' => 0, 'confidence' => 0.95, 'fields' => []]];
    $before = count($made);
    $reply($lead, $person, 'yes');
    $check('"Yes" when nothing was asked: not booked, a person reads it', count($made) === $before && $reviews($lead)->count() === 1);

    // Setting off: booked as soon as the time and details are known.
    config(['automation.ai.confirm_before_booking' => false]);
    [$person, $lead, $linkId] = $customer('+17135550188');
    $ai = [$pick(2)];
    $before = count($made);
    $reply($lead, $person, 'second one');
    $check('"Ask to confirm" off: booked at once', count($made) === $before + 1 && $link($linkId)->ai_booked_at);
    config(['automation.ai.confirm_before_booking' => true, 'txn.guard_ai_booking' => true]);

    // -----------------------------------------------------------------
    $section = 'Guard on, test contact: the AI books after the yes';
    [$person, $lead, $linkId] = $customer('+17135550155');
    $ai = [$pick(2), $confirm()];
    $before = count($made);
    $reply($lead, $person, 'second one');
    $reply($lead, $person, 'yes');
    $check('A test contact is booked by the AI even with the guard on', count($made) === $before + 1 && $link($linkId)->ai_booked_at && $reviews($lead)->count() === 0);

    // -----------------------------------------------------------------
    $section = 'Problems always go to an admin';
    [$person, $lead, $linkId] = $customer('+17135550133');
    $ai = [$pick(3, 0.5)];
    $reply($lead, $person, 'maybe wednesday?');
    $check('Low confidence: review, nothing booked', str_contains((string) $reviews($lead)->last()?->reason, 'not sure') && ! $link($linkId)->ai_booked_at);

    $ai = ['error'];
    $reply($lead, $person, '3');
    $check('AI provider fails: review', str_contains((string) $reviews($lead)->last()?->reason, 'could not read'));

    $ai = [['intent' => 'question', 'choice' => 0, 'confidence' => 0.95, 'fields' => []]];
    $reply($lead, $person, 'how much does it cost?');
    $check('A question: review', str_contains((string) $reviews($lead)->last()?->reason, 'question'));

    config(['automation.ai.daily_limit_per_lead' => 3]);
    $calls = Http::recorded()->filter(fn ($pair) => str_contains($pair[0]->url(), 'openai'))->count();
    $reply($lead, $person, 'hello?');
    $check('Daily limit: review without calling the AI', str_contains((string) $reviews($lead)->last()?->reason, 'Daily AI limit') && Http::recorded()->filter(fn ($pair) => str_contains($pair[0]->url(), 'openai'))->count() === $calls);

    $review = $reviews($lead)->last();
    app(ReplyBookingEngine::class)->decide((int) $review->id, 'reject', $adminId);
    $check('Mark handled closes it without booking', DB::table('txn_ai_reviews')->find($review->id)->status === 'rejected' && ! $link($linkId)->ai_booked_at);

    // -----------------------------------------------------------------
    $section = 'Customer writes first: times offered at once';
    $firstContact = function (string $name) use (&$n, $adminId, $settings, $pipeline, $stage, $test) {
        $n++;
        $person = app(PersonRepository::class)->create([
            'entity_type' => 'persons', 'name' => "{$name} {$n}", 'emails' => [['label' => 'work', 'value' => $test]],
            'contact_numbers' => [['label' => 'mobile', 'value' => '+1713555'.str_pad((string) (7000 + $n), 4, '0', STR_PAD_LEFT)]], 'user_id' => $adminId,
            'csv_address' => "{$n}00 Main St", 'csv_city' => 'Houston', 'csv_state_province' => 'TX', 'csv_postal_code' => '77002',
        ]);
        $lead = app(LeadRepository::class)->create([
            'entity_type' => 'leads', 'title' => "Gutter - {$name} {$n}", 'lead_value' => 0, 'status' => 1,
            'lead_source_id' => $settings['source_id'], 'lead_type_id' => $settings['type_id'], 'user_id' => $settings['owner_id'],
            'lead_pipeline_id' => $pipeline, 'lead_pipeline_stage_id' => $stage, 'person' => ['id' => $person->id],
        ]);
        config(['calcom.test_person_ids' => array_merge((array) config('calcom.test_person_ids'), [$person->id])]);

        return [$person, $lead];
    };

    [$firstPerson, $firstLead] = $firstContact('First Contact');
    $mailCount = $mails()->count();
    $reply($firstLead, $firstPerson, 'Hi, can someone look at my gutters this week?');
    $firstLink = DB::table('calcom_booking_links')->where('lead_id', $firstLead->id)->orderByDesc('id')->first();
    $offered = $firstLink ? array_keys(json_decode((string) $firstLink->slot_workers, true) ?: []) : [];
    $check('No times offered yet, customer writes -> a booking link with times is made for their lead', $firstLink && $offered !== [],
        DB::table('txn_ai_reviews')->where('lead_id', $firstLead->id)->value('reason') ?? 'no link, no review');
    $check('... in date order (the order a reply "2" is read in)', $offered === collect($offered)->sort()->values()->all());
    $answer = $mails()->slice($mailCount)->last();
    $answerText = $answer ? (string) $answer->getTextBody() : '';
    $check('... the numbered times and the link go back on the same channel', str_contains($answerText, '1)') && str_contains($answerText, 'https://cal.com/d/aicheck/first-times'), mb_substr($answerText, 0, 200));
    $check('... logged, and the lead moves to Contacted', DB::table('txn_events')->where('event', 'ai_new_times')->where('lead_id', $firstLead->id)->exists()
        && DB::table('lead_pipeline_stages')->where('id', DB::table('leads')->where('id', $firstLead->id)->value('lead_pipeline_stage_id'))->value('code') === 'contacted');

    // -----------------------------------------------------------------
    $section = 'Customer asks for times: a new link, the old one shut off';
    $oldLink = $firstLink;
    $mailCount = $mails()->count();
    $ai = [['intent' => 'wants_times', 'choice' => 0, 'confidence' => 0.95, 'fields' => []]];
    $reply($firstLead, $firstPerson, 'Sorry I was busy, when are you available?');
    $newLink = DB::table('calcom_booking_links')->where('lead_id', $firstLead->id)->orderByDesc('id')->first();
    $check('A new booking link is made', $newLink && $oldLink && $newLink->id > $oldLink->id,
        DB::table('txn_ai_reviews')->where('lead_id', $firstLead->id)->orderByDesc('id')->value('reason') ?? 'no new link, no review');
    $old = $oldLink ? $link((int) $oldLink->id) : null;
    $check('... the old link is shut off (expired, replaced by the new one)', $old && $old->expired_at !== null && (int) $old->replaced_by === (int) ($newLink->id ?? 0));
    $check('... its Cal.com event type was deleted', Http::recorded()->contains(fn ($pair) => $pair[0]->method() === 'DELETE' && str_contains($pair[0]->url(), '/v2/event-types/'.($oldLink->event_type_id ?? 'x'))));
    $answer = $mails()->slice($mailCount)->last();
    $check('... the new times and link go back to the customer', $answer && str_contains((string) $answer->getTextBody(), '1)') && str_contains((string) $answer->getTextBody(), 'https://cal.com/d/aicheck/first-times'));
    $check('... logged (link renewed)', DB::table('txn_events')->where('event', 'link_renewed')->where('lead_id', $firstLead->id)->exists());
    $check('... the follow-ups start again from the new link', DB::table('txn_follow_ups')->where('lead_id', $firstLead->id)->whereNull('stopped_at')->where('booking_url', 'https://cal.com/d/aicheck/first-times')->exists());
    $check('... no admin review', ! DB::table('txn_ai_reviews')->where('lead_id', $firstLead->id)->exists());

    // AI guard on, not a test contact: nothing is sent, an admin gets it.
    [$guardPerson, $guardLead] = $firstContact('Guarded');
    config(['calcom.test_person_ids' => array_values(array_diff((array) config('calcom.test_person_ids'), [$guardPerson->id]))]);
    $mailCount = $mails()->count();
    $reply($guardLead, $guardPerson, 'Hi, when can you come?');
    $check('AI guard on, not a test contact -> nothing sent, no link, an admin review', $mails()->count() === $mailCount
        && ! DB::table('calcom_booking_links')->where('lead_id', $guardLead->id)->exists()
        && str_contains((string) DB::table('txn_ai_reviews')->where('lead_id', $guardLead->id)->value('reason'), 'AI guard is on'));

    [$visitPerson, $visitLead] = $firstContact('Has Visit');
    $visitId = DB::table('activities')->insertGetId([
        'title' => 'Home visit - check', 'type' => 'meeting', 'is_done' => 0, 'user_id' => $adminId,
        'schedule_from' => CarbonImmutable::now($tz)->addDays(2)->format('Y-m-d 10:00:00'), 'schedule_to' => CarbonImmutable::now($tz)->addDays(2)->format('Y-m-d 11:00:00'),
        'created_at' => now(), 'updated_at' => now(),
    ]);
    DB::table('person_activities')->insert(['person_id' => $visitPerson->id, 'activity_id' => $visitId]);
    $reply($visitLead, $visitPerson, 'Can we change the time?');
    $check('A customer with a booked visit writes -> no new times and no admin review (staff read it in the inbox)', ! DB::table('calcom_booking_links')->where('lead_id', $visitLead->id)->exists()
        && ! DB::table('txn_ai_reviews')->where('lead_id', $visitLead->id)->exists());

    config(['automation.ai.offer_times' => false]);
    [$offPerson, $offLead] = $firstContact('Offer Off');
    $reply($offLead, $offPerson, 'Hello?');
    $check('"Offer times to a customer who writes first" off -> nothing is offered', ! DB::table('calcom_booking_links')->where('lead_id', $offLead->id)->exists());
    config(['automation.ai.offer_times' => true]);

    // A Yelp-chat message while "Send automatic replies in the Yelp chat" is off:
    // the answer goes by email to the contact (for Yelp that is the relay address).
    config(['automation.yelp.enabled' => true, 'automation.yelp.auto_replies' => false]);
    [$yelpPerson, $yelpLead] = $firstContact('Yelp Chat');
    $mailCount = $mails()->count();
    app(ReplyBookingEngine::class)->handle([
        'channel' => 'yelp', 'leadId' => $yelpLead->id, 'personId' => $yelpPerson->id, 'text' => 'Hi, are you free this week?', 'ref' => ['source_lead_id' => 'aicheck-yelp-1'],
    ]);
    $yelpAnswer = $mails()->slice($mailCount)->last();
    $check('Yelp message, automatic Yelp replies off -> the times go by email, nothing in the Yelp chat',
        $yelpAnswer && str_contains((string) $yelpAnswer->getTextBody(), '1)')
        && ! DB::table('txn_events')->where('lead_id', $yelpLead->id)->where('event', 'like', 'yelp_reply%')->exists(),
        DB::table('txn_events')->where('lead_id', $yelpLead->id)->pluck('summary')->implode(' | '));
    config(['automation.yelp.enabled' => false]);

    // -----------------------------------------------------------------
    $section = 'Safety';
    $unexpected = Http::recorded()->map(fn ($pair) => $pair[0]->url())->reject(fn ($url) => preg_match('/openai\.com|cal\.com|geocod\.io/', $url))->values();
    $check('No call left this machine (all faked)', $unexpected->isEmpty(), $unexpected->take(3)->implode(' | '));
    $check('Every email went to the test address', $mails()->every(fn ($m) => collect($m->getTo())->every(fn ($a) => $a->getAddress() === $test)));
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
