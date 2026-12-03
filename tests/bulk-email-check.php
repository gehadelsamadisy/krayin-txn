<?php

/*
 * Bulk emails check (Leads > Bulk emails, Support\BulkEmail: BulkLists,
 * BulkSender, Unsubscribes; /txn/unsubscribe; STOP replies).
 *
 * Run inside the Krayin container (copy the file in first):
 *   docker cp tests/bulk-email-check.php krayin:/var/www/laravel-crm/tests/
 *   docker exec -u www-data -e HOME=/tmp krayin php tests/bulk-email-check.php
 *
 * Nothing is really sent: mail goes to Laravel's "array" mailer. Only
 * example.com addresses. The email guard is on with one allowed address.
 * Every row is written inside a transaction that is rolled back at the end.
 * Exit code = number of failed checks.
 */

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Webkul\Admin\Support\BulkEmail\BulkLists;
use Webkul\Admin\Support\BulkEmail\BulkSender;
use Webkul\Admin\Support\BulkEmail\Unsubscribes;
use Webkul\Admin\Support\Contact\StageRoles;
use Webkul\Admin\Support\Contact\TxnSettings;
use Webkul\Contact\Repositories\PersonRepository;
use Webkul\Lead\Repositories\LeadRepository;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$failures = 0;

function check(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo ($ok ? '  ok    ' : '  FAIL  ').$name.($ok || $detail === '' ? '' : " ({$detail})").PHP_EOL;
    $failures += $ok ? 0 : 1;
}

/** Emails the array mailer "sent", as [to => subject]. */
function sentMail(): array
{
    return collect(app('mail.manager')->mailer('array')->getSymfonyTransport()->messages())
        ->mapWithKeys(fn ($sent) => [$sent->getOriginalMessage()->getTo()[0]->getAddress() => $sent->getOriginalMessage()])
        ->all();
}

const ALLOWED = 'bulk-allowed@example.com';
const OTHER = 'bulk-other@example.com';

DB::beginTransaction();

try {
    DB::table('txn_settings')->delete();
    TxnSettings::apply();

    config([
        'cache.default' => 'array',
        'mail.default' => 'array',
        'bulk_mail.mailer' => 'default',
        'bulk_mail.enabled' => true,
        'bulk_mail.postal_address' => "Check Co\n1 Main St, Houston TX 77001",
        'bulk_mail.public_url' => 'https://public.example.org/',
        'bulk_mail.per_minute' => 15,
        'bulk_mail.daily_cap' => 2000,
        'txn.guard_email' => true,
        'mail_guard.allowed_recipients' => [ALLOWED],
        'lead_messages.company' => 'Check Co',
    ]);
    app('mail.manager')->forgetMailers();
    $sender = app(BulkSender::class);

    // 1. Parsing pasted / CSV lists.
    $parsed = BulkLists::parse("Email,First name\n".ALLOWED.",ann\n".OTHER.",Bob\nnot-an-email,X\n".ALLOWED.",Ann\n");
    check('parse: header, 2 rows, 1 invalid, 1 duplicate', count($parsed['rows']) === 2 && count($parsed['invalid']) === 1 && $parsed['duplicates'] === 1, json_encode($parsed));
    check('parse: first name capitalised', $parsed['rows'][0]['first_name'] === 'Ann');

    // 2. Sending off / no postal address: refused.
    config(['bulk_mail.enabled' => false]);
    check('switched off: problem listed', (bool) array_filter(BulkSender::problems(), fn ($p) => str_contains($p, 'switched off')));
    config(['bulk_mail.enabled' => true, 'bulk_mail.postal_address' => '']);
    check('no postal address: problem listed', (bool) array_filter(BulkSender::problems(), fn ($p) => str_contains($p, 'postal address')));
    config(['bulk_mail.postal_address' => "Check Co\n1 Main St, Houston TX 77001", 'bulk_mail.public_url' => '']);
    check('no public address: problem listed', (bool) array_filter(BulkSender::problems(), fn ($p) => str_contains($p, 'public address')));
    config(['bulk_mail.public_url' => 'http://192.168.1.5:8080']);
    check('office (http) address: still a problem', (bool) array_filter(BulkSender::problems(), fn ($p) => str_contains($p, 'public address')));
    config(['bulk_mail.public_url' => 'https://public.example.org/']);
    check('ready: no problems', BulkSender::problems() === [], implode(' ', BulkSender::problems()));

    // 3. A list and a template; send.
    $listId = DB::table('txn_bulk_lists')->insertGetId(['name' => 'Check event', 'source' => 'import', 'created_at' => now(), 'updated_at' => now()]);
    $added = BulkLists::add($listId, $parsed['rows']);
    check('list: 2 added', $added['added'] === 2);
    check('list: adding again adds nobody', BulkLists::add($listId, $parsed['rows'])['added'] === 0);
    $templateId = DB::table('txn_bulk_templates')->insertGetId([
        'name' => 'Check', 'subject' => 'Hello from {company}', 'body' => "Hi {first_name},\n**News** here.",
        'button_label' => 'See more', 'button_url' => 'https://example.com/offer', 'created_at' => now(), 'updated_at' => now(),
    ]);

    $result = $sender->start($listId, $templateId, 'manual', 'Check');
    check('start: ok', $result['ok'], $result['message']);
    $sendId = $result['send_id'];
    check('start: 2 pending items', DB::table('txn_bulk_send_items')->where('send_id', $sendId)->where('status', 'pending')->count() === 2);
    $token = DB::table('txn_bulk_sends')->where('id', $sendId)->value('job_token');
    check('start: job token set', is_string($token) && strlen($token) === 32);

    // An old chain's job does nothing.
    $sender->batch($sendId, 'old-token');
    check('old job token: nothing sent', DB::table('txn_bulk_send_items')->where('send_id', $sendId)->where('status', 'pending')->count() === 2);

    $sender->batch($sendId, $token);
    $items = DB::table('txn_bulk_send_items')->where('send_id', $sendId)->pluck('status', 'email');
    check('batch: allowed address sent', ($items[ALLOWED] ?? null) === 'sent', json_encode($items));
    check('batch: other address skipped by the guard', ($items[OTHER] ?? null) === 'skipped');
    check('batch: send done', DB::table('txn_bulk_sends')->where('id', $sendId)->value('status') === 'done');

    $mail = sentMail()[ALLOWED] ?? null;
    check('email: one email, to the allowed address only', $mail && count(sentMail()) === 1);
    check('email: subject filled', $mail && $mail->getSubject() === 'Hello from Check Co');
    $html = $mail ? (string) $mail->getHtmlBody() : '';
    check('email: name, bold, button, postal address in HTML', str_contains($html, 'Hi Ann') && str_contains($html, '<strong>News</strong>') && str_contains($html, 'https://example.com/offer') && str_contains($html, '1 Main St'));
    check('email: unsubscribe link in HTML and text, on the public address', str_contains($html, 'https://public.example.org/txn/unsubscribe/') && str_contains((string) $mail?->getTextBody(), 'https://public.example.org/txn/unsubscribe/'));
    check('email: List-Unsubscribe headers', $mail && $mail->getHeaders()->has('List-Unsubscribe') && $mail->getHeaders()->get('List-Unsubscribe-Post')?->getBodyAsString() === 'List-Unsubscribe=One-Click');
    check('email: from the booking emails\' sender', $mail && $mail->getFrom()[0]->getAddress() === config('mail.from.address'));

    // 4. Unsubscribe page.
    $kernel = app(Illuminate\Contracts\Http\Kernel::class);
    $url = '/txn/unsubscribe/'.Unsubscribes::token(ALLOWED);
    $page = $kernel->handle(Request::create($url, 'GET'));
    check('page: opens (200) asking, with Yes and Cancel', $page->getStatusCode() === 200 && str_contains($page->getContent(), 'Are you sure') && str_contains($page->getContent(), 'Yes, unsubscribe</button>') && str_contains($page->getContent(), 'Cancel</button>'));
    check('page: opening it does not unsubscribe', ! Unsubscribes::isSuppressed(ALLOWED));
    $kept = $kernel->handle(Request::create($url, 'POST', ['answer' => 'cancel']));
    check('page: Cancel -> still subscribed', $kept->getStatusCode() === 200 && str_contains($kept->getContent(), 'still subscribed') && ! Unsubscribes::isSuppressed(ALLOWED));
    $yes = $kernel->handle(Request::create($url, 'POST', ['answer' => 'yes']));
    check('page: Yes -> unsubscribed, sad to see you go', $yes->getStatusCode() === 200 && str_contains($yes->getContent(), 'sad to see you go') && Unsubscribes::isSuppressed(ALLOWED));
    Unsubscribes::remove(ALLOWED);
    check('page: bad token 404', $kernel->handle(Request::create('/txn/unsubscribe/'.Unsubscribes::token(ALLOWED).'x', 'GET'))->getStatusCode() === 404);
    $forged = rtrim(strtr(base64_encode(OTHER), '+/', '-_'), '=').'.'.explode('.', Unsubscribes::token(ALLOWED))[1];
    check('page: forged token 404', $kernel->handle(Request::create('/txn/unsubscribe/'.$forged, 'GET'))->getStatusCode() === 404);
    $done = $kernel->handle(Request::create($url, 'POST', ['List-Unsubscribe' => 'One-Click']));
    check('page: one-click POST unsubscribes', $done->getStatusCode() === 200 && Unsubscribes::isSuppressed(ALLOWED));

    // 5. A new send skips the unsubscribed address.
    $result = $sender->start($listId, $templateId, 'manual', 'Check');
    $items = DB::table('txn_bulk_send_items')->where('send_id', $result['send_id'])->pluck('reason', 'email');
    check('second send: unsubscribed address skipped up front', ($items[ALLOWED] ?? null) === 'Unsubscribed', json_encode($items));
    $sender->cancel($result['send_id'], 'Check');
    check('cancel: stopped', DB::table('txn_bulk_sends')->where('id', $result['send_id'])->value('status') === 'cancelled');

    // 6. Monthly Emails lead: listed, STOP reply -> unsubscribed + Lost.
    $adminId = DB::table('users')->join('roles', 'roles.id', '=', 'users.role_id')->where('roles.permission_type', 'all')->where('users.status', 1)->value('users.id');
    $defaultId = (int) DB::table('lead_pipelines')->where('is_default', 1)->value('id');
    $monthlyStage = app(StageRoles::class)->stageId($defaultId, StageRoles::MONTHLY_EMAILS);
    check('monthly: the default pipeline has a Monthly Emails stage', (bool) $monthlyStage);

    if ($monthlyStage) {
        $person = app(PersonRepository::class)->create([
            'entity_type' => 'persons', 'name' => 'Bulk Check Customer',
            'emails' => [['label' => 'work', 'value' => 'bulk-monthly@example.com']],
            'contact_numbers' => [['label' => 'mobile', 'value' => '(202) 555-0177']],
            'user_id' => $adminId,
        ]);
        $settings = config('lead_triage.import');
        $lead = app(LeadRepository::class)->create([
            'entity_type' => 'leads', 'title' => 'Gutters - Bulk Check', 'lead_value' => 0, 'status' => 1,
            'lead_source_id' => $settings['source_id'], 'lead_type_id' => $settings['type_id'], 'user_id' => $settings['owner_id'],
            'lead_pipeline_id' => $defaultId, 'lead_pipeline_stage_id' => $monthlyStage, 'person' => ['id' => $person->id],
        ]);

        $members = BulkLists::members(BulkLists::monthlyList());
        check('monthly list: has the lead, first name Bulk', (bool) $members->first(fn ($m) => $m['email'] === 'bulk-monthly@example.com' && $m['lead_id'] === $lead->id && $m['first_name'] === 'Bulk'));

        check('STOP reply: not for a stranger', ! Unsubscribes::handleReply('stranger@example.com', null, 'STOP'));
        check('Subject "Re: Stop by our booth" is not a STOP', ! Unsubscribes::handleReply('bulk-monthly@example.com', $person->id, 'Thanks!', 'Re: Stop by our booth'));
        check('Subject "Unsubscribe", empty body -> handled', Unsubscribes::handleReply('bulk-monthly@example.com', $person->id, '', 'Unsubscribe'));
        // Put it back for the STOP-reply checks below.
        Unsubscribes::remove('bulk-monthly@example.com');
        DB::table('leads')->where('id', $lead->id)->update(['lead_pipeline_stage_id' => $monthlyStage, 'lost_reason' => null, 'closed_at' => null]);
        check('STOP reply: "don\'t stop" ignored', ! Unsubscribes::handleReply('bulk-monthly@example.com', $person->id, "Please don't stop"));
        check('STOP reply: handled', Unsubscribes::handleReply('bulk-monthly@example.com', $person->id, 'Stop'));
        check('STOP reply: suppressed', DB::table('txn_email_suppressions')->where('email', 'bulk-monthly@example.com')->value('reason') === 'stop_reply');
        $lead->refresh()->load('stage');
        check('STOP reply: lead marked Lost', $lead->stage?->code === 'lost' && (string) $lead->lost_reason !== '', (string) $lead->stage?->code);
    }

    // 7. Staff block / unblock (leads untouched).
    check('block: added', Unsubscribes::suppress('bulk-blocked@example.com', 'manual', 'Check', false));
    check('block: twice = already there', ! Unsubscribes::suppress('bulk-blocked@example.com', 'manual', 'Check', false));
    check('unblock: removed', Unsubscribes::remove('bulk-blocked@example.com') && ! Unsubscribes::isSuppressed('bulk-blocked@example.com'));

    // 8. Paused when switched off mid-send.
    DB::table('txn_email_suppressions')->where('email', ALLOWED)->delete();
    $result = $sender->start($listId, $templateId, 'manual', 'Check');
    config(['bulk_mail.enabled' => false]);
    $sender->batch($result['send_id'], DB::table('txn_bulk_sends')->where('id', $result['send_id'])->value('job_token'));
    check('switched off mid-send: paused', DB::table('txn_bulk_sends')->where('id', $result['send_id'])->value('status') === 'paused');
    config(['bulk_mail.enabled' => true]);
    check('resume: goes on', $sender->resume($result['send_id'])['ok']);

    // 9. Monthly timing.
    config(['automation.enabled' => true, 'automation.bulk.enabled' => false]);
    check('monthly due: off while the engine is off', ! BulkSender::monthlyDue());
} catch (Throwable $exception) {
    check('no unexpected error', false, get_class($exception).': '.$exception->getMessage().' @ '.basename($exception->getFile()).':'.$exception->getLine());
} finally {
    DB::rollBack();
}

echo $failures === 0 ? 'All checks passed.'.PHP_EOL : "{$failures} check(s) failed.".PHP_EOL;
exit($failures);
