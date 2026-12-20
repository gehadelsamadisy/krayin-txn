<?php

/*
 * Leads > Find & export check (Support\Search\LeadFinder, LeadFinderController).
 *
 * Run inside the Krayin container, after the migrations:
 *   php tests/lead-finder-check.php
 *
 * One database transaction, rolled back at the end. Its own test leads carry
 * a unique marker in the title, and every search includes it, so the live
 * leads never change the counts. Nothing is sent. Exit code = failed checks.
 */

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Admin\Support\Search\LeadFinder;
use Webkul\Contact\Repositories\PersonRepository;
use Webkul\Lead\Repositories\LeadRepository;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
$app->instance('request', Request::create('/admin'));
config(['mail.default' => 'array', 'queue.default' => 'sync', 'cache.default' => 'array']);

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

DB::beginTransaction();

try {
    $adminId = DB::table('users')->join('roles', 'roles.id', '=', 'users.role_id')
        ->where('roles.permission_type', 'all')->where('users.status', 1)->value('users.id');
    auth()->guard('user')->setUser(Webkul\User\Models\User::find($adminId));

    $finder = new LeadFinder;
    $marker = 'LFCHECK'.random_int(100000, 999999);
    $zipKey = $finder->fieldByCode('pa', '/postal|zip/');
    $cityKey = $finder->fieldByCode('pa', '/city/');
    $zipCode = $zipKey ? $finder->fields()[$zipKey]['code'] : 'csv_postal_code';
    $cityCode = $cityKey ? $finder->fields()[$cityKey]['code'] : 'csv_city';

    // =====================================================================
    $section = 'Fields';
    // =====================================================================
    $fields = $finder->fields();
    $check('The contact ZIP field is found among the custom fields', (bool) $zipKey, (string) $zipKey);
    $check('... with the ZIP instructions', $zipKey && $fields[$zipKey]['help'] === 'ZIP codes: paste as many as you like, separated by commas or new lines. A prefix like 770* matches every ZIP starting with 770.');
    $check('Every lead and contact custom field is offered', collect(DB::table('attributes')->whereIn('entity_type', ['leads', 'persons'])->where('is_user_defined', 1)->whereIn('type', ['text', 'textarea', 'email', 'phone', 'address', 'price', 'boolean', 'select', 'multiselect', 'checkbox', 'date', 'datetime'])->get())
        ->every(fn ($a) => isset($fields[($a->entity_type === 'leads' ? 'la.' : 'pa.').$a->id])));
    $check('Core fields: stage (with the pipeline names), marketplace, email, phone', isset($fields['lead.stage'], $fields['lead.marketplace'], $fields['person.email'], $fields['person.phone'])
        && str_contains((string) collect($fields['lead.stage']['options'])->first(), ' › '));
    $check('Every field has its own instructions', collect($fields)->every(fn ($f) => trim($f['help']) !== ''));
    $check('Default columns: name, email, phone, ZIP, …', array_slice($finder->defaultColumns(), 0, 4) === array_values(array_filter(['person.name', 'person.email', 'person.phone', $zipKey])));

    // ---- Test leads ----
    $n = 0;
    $makePerson = function (?string $email, string $zip, string $city, string $phone) use ($adminId, &$n, $zipCode, $cityCode, $marker) {
        $n++;

        return app(PersonRepository::class)->create([
            'entity_type' => 'persons', 'name' => "Finder {$marker} {$n}",
            'emails' => $email ? [['label' => 'work', 'value' => $email]] : [],
            'contact_numbers' => [['label' => 'work', 'value' => $phone]],
            'user_id' => $adminId,
            $zipCode => $zip, $cityCode => $city,
        ]);
    };
    $settings = config('lead_triage.import');
    $defaultId = (int) DB::table('lead_pipelines')->where('is_default', 1)->value('id');
    $newStage = (int) DB::table('lead_pipeline_stages')->where('lead_pipeline_id', $defaultId)->where('code', 'new')->value('id');
    $makeLead = fn ($person, string $title) => app(LeadRepository::class)->create([
        'entity_type' => 'leads', 'title' => "{$title} - {$marker}", 'lead_value' => 0, 'status' => 1,
        'lead_source_id' => $settings['source_id'], 'lead_type_id' => $settings['type_id'], 'user_id' => $settings['owner_id'],
        'lead_pipeline_id' => $defaultId, 'lead_pipeline_stage_id' => $newStage, 'person' => ['id' => $person->id],
    ]);

    $a = $makePerson('anna.lf@txn-check.example', '77002', 'Houston', '(713) 555-0101');
    $b = $makePerson('bob.lf@txn-check.example', '77002-1234', 'Houston', '713.555.0102');
    $c = $makePerson('cara.lf@txn-check.example', '77005', 'Bellaire', '+1 713 555 0103');
    $d = $makePerson('dan.lf@txn-check.example', '77450', 'Katy', '281-555-0104');
    $e = $makePerson(null, '77002', 'Houston', '713-555-0105');
    $g = $makePerson('gina.lf@txn-check.example', '77003', 'Houston', '713-555-0106');
    $h = $makePerson('henry.lf@txn-check.example', '', '', '713-555-0107');

    $la1 = $makeLead($a, 'Gutter cleaning [TXN-YELP-lfcheck1]');
    $la2 = $makeLead($a, 'Roof repair');
    $lb = $makeLead($b, 'Gutter repair [TXN-ANGI-lfcheck2]');
    $lc = $makeLead($c, 'Siding');
    $ld = $makeLead($d, 'Fascia');
    $le = $makeLead($e, 'Gutter cleaning');
    $lg = $makeLead($g, 'Gutter cleaning');
    $lh = $makeLead($h, 'Roof repair');
    DB::table('txn_email_suppressions')->insertOrIgnore(['email' => 'gina.lf@txn-check.example', 'reason' => 'manual', 'source' => 'lead-finder-check', 'created_at' => now()]);

    $mark = ['field' => 'lead.title', 'op' => 'contains', 'v' => $marker];
    $find = function (array $conditions, array $extra = []) use ($finder, $mark) {
        $criteria = $finder->criteria(['f' => array_merge([$mark], $conditions)] + $extra);

        return $finder->query($criteria)->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    };
    $ids = fn (...$leads) => collect($leads)->map(fn ($lead) => (int) $lead->id)->sort()->values()->all();
    $zip = fn (string $op, string $v) => ['field' => $zipKey, 'op' => $op, 'v' => $v];

    // =====================================================================
    $section = 'Searching';
    // =====================================================================
    $check('Only the marker: all 8 test leads', $find([]) === $ids($la1, $la2, $lb, $lc, $ld, $le, $lg, $lh), json_encode($find([])));
    $check('ZIP is any of "77002, 77005" -> 77002, its ZIP+4 and 77005 (not Katy)', $find([$zip('any_of', '77002, 77005')]) === $ids($la1, $la2, $lb, $lc, $le), json_encode($find([$zip('any_of', '77002, 77005')])));
    $check('ZIPs on separate lines work the same', $find([$zip('any_of', "77002\n77005")]) === $ids($la1, $la2, $lb, $lc, $le));
    $check('Prefix 774* -> every ZIP starting with 774 (Katy)', $find([$zip('any_of', '774*')]) === $ids($ld));
    $check('Prefix and exact mixed: "770*; 77450"', $find([$zip('any_of', '770*; 77450')]) === $ids($la1, $la2, $lb, $lc, $ld, $le, $lg));
    $check('ZIP is empty -> the contact without a ZIP', $find([$zip('empty', '')]) === $ids($lh));
    $check('City any of "katy, BELLAIRE" (capitals don\'t matter)', $cityKey && $find([['field' => $cityKey, 'op' => 'any_of', 'v' => 'katy, BELLAIRE']]) === $ids($lc, $ld));
    $check('City does not contain "hou" -> others (an empty city is kept)', $cityKey && $find([['field' => $cityKey, 'op' => 'not_contains', 'v' => 'hou']]) === $ids($lc, $ld, $lh));
    $check('Email contains "@TXN-check" -> everyone with an email', $find([['field' => 'person.email', 'op' => 'contains', 'v' => '@TXN-check']]) === $ids($la1, $la2, $lb, $lc, $ld, $lg, $lh));
    $check('Email is exactly one address', $find([['field' => 'person.email', 'op' => 'is', 'v' => 'Dan.LF@txn-check.example']]) === $ids($ld));
    $check('Email is empty -> the contact without an email', $find([['field' => 'person.email', 'op' => 'empty']]) === $ids($le));
    $check('Phone "7135550102" finds "713.555.0102"; "(281) 555" finds 281-555-…', $find([['field' => 'person.phone', 'op' => 'contains', 'v' => '7135550102']]) === $ids($lb)
        && $find([['field' => 'person.phone', 'op' => 'contains', 'v' => '(281) 555']]) === $ids($ld));
    $check('Marketplace Yelp / Angi / Other', $find([['field' => 'lead.marketplace', 'op' => 'in', 'vs' => ['yelp']]]) === $ids($la1)
        && $find([['field' => 'lead.marketplace', 'op' => 'in', 'vs' => ['yelp', 'angi']]]) === $ids($la1, $lb)
        && count($find([['field' => 'lead.marketplace', 'op' => 'in', 'vs' => ['other']]])) === 6);
    $check('Stage is any of New -> all; none of New -> none', count($find([['field' => 'lead.stage', 'op' => 'in', 'vs' => [(string) $newStage]]])) === 8
        && $find([['field' => 'lead.stage', 'op' => 'not_in', 'vs' => [(string) $newStage]]]) === []);
    $check('Received in the last 1 day -> all', count($find([['field' => 'lead.received', 'op' => 'last_days', 'v' => '1']])) === 8);
    $check('Two conditions, all: Houston ZIP 77002* and title "Gutter"', $find([$zip('any_of', '77002*'), ['field' => 'lead.title', 'op' => 'contains', 'v' => 'gutter']]) === $ids($la1, $lb, $le));
    $anyIds = $finder->query($finder->criteria(['f' => [$zip('any_of', '77450'), ['field' => 'lead.title', 'op' => 'contains', 'v' => 'Siding']], 'match' => 'any', 'q' => $marker, 'in' => ['lead.title']]))->pluck('id')->map(fn ($id) => (int) $id)->sort()->values()->all();
    $check('Match any: Katy ZIP or "Siding" (with the marker as free text)', $anyIds === $ids($lc, $ld), json_encode($anyIds));
    $check('Free text in chosen fields only: "Katy" in the contact name -> nothing', $find([], ['q' => 'Katy', 'in' => ['person.name']]) === []);
    $check('Free text in every field: "555-0104" finds Dan by phone', $find([], ['q' => '555-0104']) === $ids($ld));
    $crit = $finder->criteria(['f' => [['field' => $zipKey, 'op' => 'any_of', 'v' => ''], ['field' => 'nope', 'op' => 'is', 'v' => 'x']]]);
    $check('An empty condition is dropped quietly; an unknown field is reported', $crit['conditions'] === [] && $crit['ignored'] === ['unknown field "nope"'], json_encode($crit['ignored']));

    // =====================================================================
    $section = 'Columns and emails';
    // =====================================================================
    $cols = ['person.name', 'person.first_name', 'person.email', $zipKey, 'lead.marketplace', 'person.unsubscribed'];
    $rows = collect($finder->present($finder->query($finder->criteria(['f' => [$mark, $zip('any_of', '77002-1234, 77003')]]))->get(), $cols))->keyBy('id');
    $check('Columns filled: name, first name, email, ZIP, marketplace, unsubscribed', ($rows[$lb->id]['values'][$zipKey] ?? null) === '77002-1234'
        && $rows[$lb->id]['values']['lead.marketplace'] === 'Angi' && $rows[$lb->id]['values']['person.first_name'] === 'Finder'
        && $rows[$lg->id]['values']['person.unsubscribed'] === 'Yes' && $rows[$lb->id]['values']['person.unsubscribed'] === 'No', json_encode($rows->pluck('values')));

    $all = $finder->emails($finder->query($finder->criteria(['f' => [$mark]])));
    $check('Emails: 8 leads, Anna once (two leads), Gina left out (unsubscribed), one lead without email', $all['leads'] === 8
        && count($all['rows']) === 5 && $all['unsubscribed'] === ['gina.lf@txn-check.example'] && $all['no_email'] === 1
        && count(array_unique(array_column($all['rows'], 'email'))) === 5, json_encode($all));

    // =====================================================================
    $section = 'Page and actions';
    // =====================================================================
    $query = http_build_query(['f' => [$mark, $zip('any_of', '77002, 77005')], 'cols' => $cols]);
    $page = $call('GET', route('admin.leads.find', [], false).'?'.$query);
    $html = (string) $page->getContent();
    $check('Page opens with the results and the instructions', $page->getStatusCode() === 200 && str_contains($html, 'Find & export') &&str_contains($html, '5 leads found')
        && str_contains($html, 'A prefix like 770* matches every ZIP starting with 770.'), 'HTTP '.$page->getStatusCode());
    $check('... customer text inside v-pre (never read as a Vue template)', str_contains($html, 'v-pre'));
    $saved = json_decode((string) DB::table('core_config')->where('code', 'txn.leads.find.columns.'.$adminId)->value('value'), true);
    $check('Chosen columns remembered for the user', $saved === $cols, json_encode($saved));
    $leadsPage = $call('GET', route('admin.leads.index', [], false));
    $check('Leads page has the "Find & export" tab', str_contains((string) $leadsPage->getContent(), route('admin.leads.find')));

    $read = function ($response) {
        ob_start();
        $response->sendContent();

        return (string) ob_get_clean();
    };
    $csv = $read($call('POST', route('admin.leads.find.export', [], false), ['query' => $query, 'mode' => 'all', 'rows' => 'lead', 'cols' => ['person.email', $zipKey]]));
    $lines = array_values(array_filter(explode("\n", str_replace("\r", '', preg_replace('/^\xEF\xBB\xBF/', '', $csv)))));
    $check('Export, every match, one row per lead: header + 5 rows, only the chosen columns', count($lines) === 6 && str_getcsv($lines[0], ',', '"', '') === ['Email', $fields[$zipKey]['label']], json_encode($lines));
    $csv = $read($call('POST', route('admin.leads.find.export', [], false), ['query' => $query, 'mode' => 'all', 'rows' => 'email', 'cols' => ['person.email']]));
    $lines = array_values(array_filter(explode("\n", str_replace("\r", '', preg_replace('/^\xEF\xBB\xBF/', '', $csv)))));
    $check('Export one row per email: Anna once, the lead without email left out', count($lines) === 4, json_encode($lines));
    $csv = $read($call('POST', route('admin.leads.find.export', [], false), ['query' => $query, 'mode' => 'selected', 'ids' => [$lc->id], 'cols' => ['person.name']]));
    $check('Export only the selected lead', count(array_filter(explode("\n", trim($csv)))) === 2 && str_contains($csv, $c->name));
    $check('Export logged in the Event log', DB::table('txn_events')->where('event', 'leads_exported')->exists());

    $json = json_decode((string) $call('POST', route('admin.leads.find.emails', [], false), ['query' => $query, 'mode' => 'all'])->getContent(), true);
    $check('Copy emails: the 3 different addresses, the lead without email counted', ($json['emails'] ?? null) !== null && count($json['emails']) === 3 && $json['no_email'] === 1 && $json['leads'] === 5, json_encode($json));

    $call('POST', route('admin.leads.find.add_to_list', [], false), ['query' => http_build_query(['f' => [$mark]]), 'mode' => 'all', 'new_name' => "Finder list {$marker}"]);
    $list = DB::table('txn_bulk_lists')->where('name', "Finder list {$marker}")->first();
    $members = $list ? DB::table('txn_bulk_list_members')->where('list_id', $list->id)->pluck('first_name', 'email')->all() : [];
    $check('Add to a new list: list created (imported kind), 5 addresses with first names, unsubscribed left out', $list && $list->source === 'import' && count($members) === 5
        && ! isset($members['gina.lf@txn-check.example']) && ($members['anna.lf@txn-check.example'] ?? null) === 'Finder', json_encode($members));
    $call('POST', route('admin.leads.find.add_to_list', [], false), ['query' => http_build_query(['f' => [$mark]]), 'mode' => 'selected', 'ids' => [$la1->id, $ld->id], 'list_id' => $list->id ?? 0]);
    $check('Add again to the same list: nothing doubled', $list && DB::table('txn_bulk_list_members')->where('list_id', $list->id)->count() === 5);
    $check('List additions logged', DB::table('txn_events')->where('event', 'leads_added_to_list')->count() >= 2);
    $monthly = \Webkul\Admin\Support\BulkEmail\BulkLists::monthlyList();
    if ($monthly) {
        $before = DB::table('txn_bulk_list_members')->where('list_id', $monthly->id)->count();
        $call('POST', route('admin.leads.find.add_to_list', [], false), ['query' => http_build_query(['f' => [$mark]]), 'mode' => 'all', 'list_id' => $monthly->id]);
        $check('The Monthly Emails list (made from a stage) can\'t take addresses', DB::table('txn_bulk_list_members')->where('list_id', $monthly->id)->count() === $before);
    }
    $check('Permissions defined: leads.find and leads.find.export', collect(config('acl'))->pluck('key')->intersect(['leads.find', 'leads.find.export'])->count() === 2);
    $check('Nothing was sent', collect(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages())->isEmpty());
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
