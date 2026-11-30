<?php

/*
 * Service-specific wording check (Support\Contact\ServiceTemplates; Settings >
 * TXN Settings > Emails > "Service-specific wording"): with no override the
 * default wording is used, an override wins (part by part), bad placeholders
 * are refused, unknown kinds are dropped, the cancel / reschedule renderer
 * fills the visit, and the Emails screen shows and saves the section.
 *
 * Run inside the Krayin container, after the migrations:
 *   php tests/service-templates-check.php
 *
 * One database transaction, rolled back at the end; mail faked (nothing is
 * sent), outgoing HTTP refused, cache in memory only. Exit code = number of
 * failed checks.
 */

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Webkul\Admin\Support\Contact\BookingEmail;
use Webkul\Admin\Support\Contact\ServiceTemplates;
use Webkul\Admin\Support\Contact\TxnSettings;
use Webkul\Contact\Models\Person;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$kernel->bootstrap();
$app->instance('request', Request::create('/admin'));

config(['mail.default' => 'array', 'queue.default' => 'sync', 'cache.default' => 'array']);
Mail::fake();
Http::fake(['*' => Http::response([], 500)]);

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
$section = '';
$check = function (string $name, bool $ok, string $detail = '') use (&$results, &$section) {
    $results[] = compact('section', 'name', 'ok', 'detail');
};

DB::beginTransaction();

try {
    $adminId = DB::table('users')->join('roles', 'roles.id', '=', 'users.role_id')
        ->where('roles.permission_type', 'all')->where('users.status', 1)->value('users.id');
    auth()->guard('user')->setUser(Webkul\User\Models\User::find($adminId));

    // Nothing saved: every check starts from the defaults.
    DB::table('txn_settings')->delete();
    TxnSettings::apply();

    config([
        'lead_messages.company' => 'TXN Home Services',
        'lead_messages.rep_name' => 'Sam Rep',
        'lead_messages.rep_cell' => '(713) 555-0100',
        'lead_messages.office_phone' => '(713) 555-0199',
        'sms.signature' => 'TXN Home Services',
    ]);

    $mail = app(BookingEmail::class);
    // An unsaved contact and a stand-in lead whose service category is $category.
    $person = new Person(['name' => 'Jane Check']);
    $leadOf = fn (?string $category) => new class($category) {
        public $id = null;

        public $title = 'Check lead';

        public function __construct(private ?string $category) {}

        public function getCustomAttributeValue($attribute)
        {
            return $this->category;
        }
    };
    $hasAttribute = DB::table('attributes')->where('entity_type', 'leads')->where('code', 'txn_service_category')->exists();
    $sample = function (string $kind, ?string $category) use ($mail) {
        $data = [
            'kind' => $kind, 'category' => $category, 'firstName' => 'Jane', 'service' => mb_strtolower($category ?? 'home'),
            'times' => ['Tuesday, Mar 2 at 9:00 AM'], 'timezoneLabel' => 'Central Time', 'url' => 'https://cal.com/example',
            'sender' => config('lead_messages'),
        ];

        return $mail->texts($kind, $data);
    };

    // =====================================================================
    $section = 'Fallback to the default wording';
    // =====================================================================
    $defaultLink = (array) config('lead_messages.templates.link');
    $check('No service -> the default email parts', ServiceTemplates::email('link', null) === array_intersect_key($defaultLink, ServiceTemplates::email('link', null)) && ServiceTemplates::email('link', null)['subject'] === $defaultLink['subject']);
    $check('A service without its own wording (Gutter) -> the default', ServiceTemplates::email('link', 'Gutter') === ServiceTemplates::email('link', null));
    $check('"Unknown" -> the default', ServiceTemplates::email('reminder', 'Unknown') === ServiceTemplates::email('reminder', null));
    $check('Default text message for Gutter', ServiceTemplates::sms('booking_link', 'Gutter') === config('sms.templates.booking_link'));
    $check('Default AI reply for Gutter', ServiceTemplates::ai('confirmed', 'Gutter') === config('automation.ai.templates.confirmed'));
    $check('Unknown kind -> nothing', ServiceTemplates::email('nope', 'Gutter') === [] && ServiceTemplates::sms('nope', null) === '' && ServiceTemplates::ai('nope', null) === '');
    $check('Every email kind has subject and intro', collect(ServiceTemplates::EMAIL_KINDS)->every(fn ($kind) => trim(ServiceTemplates::email($kind, null)['subject'] ?? '') !== '' && trim(ServiceTemplates::email($kind, null)['intro'] ?? '') !== ''));
    $check('Default cancellation and reschedule texts exist', trim(ServiceTemplates::sms('cancelled', null)) !== '' && trim(ServiceTemplates::sms('rescheduled', null)) !== '');

    // =====================================================================
    $section = 'Roof replacement defaults (requirements A4-A6)';
    // =====================================================================
    $roof = ServiceTemplates::email('link', 'Roof replacement');
    $check('Roof replacement link email asks for the address / report', str_contains($roof['intro'], 'ROOFR') && $roof['subject'] !== $defaultLink['subject']);
    $check('... a part it does not set uses the default (final subject)', ServiceTemplates::email('final', 'Roof replacement')['subject'] === config('lead_messages.templates.final.subject'));
    $check('... name matched ignoring case', ServiceTemplates::email('link', 'roof replacement') === $roof);
    $check('Roof replacement booking text has its own wording and the link', str_contains(ServiceTemplates::sms('booking_link', 'Roof replacement'), 'ROOFR') && str_contains(ServiceTemplates::sms('booking_link', 'Roof replacement'), '{link}'));
    $check('Roof replacement cancellation text = the default', ServiceTemplates::sms('cancelled', 'Roof replacement') === config('sms.templates.cancelled'));
    $check('Service lines: roof and siding wording', config('lead_messages.service_lines.Roof repair') === 'Please make sure someone is home so we can access the roof.' && str_contains((string) config('lead_messages.service_lines.Siding'), 'so we can put your quote together'));
    $check('Default by_service passes its own checks', ! TxnSettings::check('lead_messages.by_service', config('lead_messages.by_service'))[0] && ! TxnSettings::check('sms.by_service', config('sms.by_service'))[0]);

    // =====================================================================
    $section = 'Validation';
    // =====================================================================
    [$errors, $clean] = TxnSettings::check('sms.by_service', ['Gutter' => ['booking_link' => 'Hi {first_name}: {link}', 'bogus' => 'x']]);
    $check('Unknown kind dropped, the rest kept', ! $errors && $clean === ['Gutter' => ['booking_link' => 'Hi {first_name}: {link}']], json_encode([$errors, $clean]));
    [$errors] = TxnSettings::check('sms.by_service', ['Gutter' => ['booking_link' => 'Hi {customer}: {link}']]);
    $check('Unknown placeholder -> refused, named in the message', $errors && str_contains($errors[0], '{customer}') && str_contains($errors[0], 'Gutter'), json_encode($errors));
    [$errors] = TxnSettings::check('sms.by_service', ['Gutter' => ['booking_link' => 'Hi {first_name}, call us']]);
    $check('Booking text without {link} -> refused', (bool) $errors, json_encode($errors));
    [$errors] = TxnSettings::check('sms.by_service', ['Gutter' => ['final' => "Hi\nthere"]]);
    $check('Text on two lines -> refused', (bool) $errors);
    [$errors] = TxnSettings::check('automation.ai.by_service', ['Gutter' => ['confirmed' => 'Booked!']]);
    $check('AI "booked" reply without {time} -> refused', (bool) $errors);
    [$errors, $clean] = TxnSettings::check('lead_messages.by_service', ['Gutter' => ['link' => ['subject' => 'Times for {first_name}', 'nope' => 'x'], 'zzz' => ['subject' => 'x'], 'final' => ['intro' => '  ']]]);
    $check('Email: unknown kind/part and empty parts dropped', ! $errors && $clean === ['Gutter' => ['link' => ['subject' => 'Times for {first_name}']]], json_encode([$errors, $clean]));
    [$errors] = TxnSettings::check('lead_messages.by_service', ['Gutter' => ['link' => ['subject' => str_repeat('x', 301)]]]);
    $check('Email subject over 300 characters -> refused', (bool) $errors);
    [$errors] = TxnSettings::check('lead_messages.by_service', ['Gutter' => ['rescheduled' => ['intro' => 'Moved to {appointment_date} at {appointment_time}, {property_address}.']]]);
    $check('New placeholders allowed in emails', ! $errors, json_encode($errors));

    // =====================================================================
    $section = 'Override wins';
    // =====================================================================
    TxnSettings::save('emails', [
        'lead_messages.by_service' => ['Gutter' => ['link' => ['subject' => 'Gutter times for {first_name}']]],
        'sms.by_service' => ['Gutter' => ['final' => 'Hi {first_name}, gutter check-in. - {signature}']],
        'automation.ai.by_service' => ['Gutter' => ['confirmed' => 'Gutter visit booked for {time}.']],
    ], $adminId);
    $check('Email subject override used for Gutter', BookingEmail::plain($sample('link', 'Gutter')['subject']) === 'Gutter times for Jane', $sample('link', 'Gutter')['subject']);
    // Compared as templates: the filled-in text differs anyway ({service} is "gutter" vs "home").
    $check('... its intro still the default', ServiceTemplates::email('link', 'Gutter')['intro'] === ServiceTemplates::email('link', null)['intro']);
    $check('... other services keep the default subject', BookingEmail::plain($sample('link', 'Siding')['subject']) === BookingEmail::plain($sample('link', null)['subject']));
    $check('AI override used', ServiceTemplates::ai('confirmed', 'Gutter') === 'Gutter visit booked for {time}.');

    if ($hasAttribute) {
        $check('smsText picks the lead\'s service wording', $mail->smsText($person, $leadOf('Gutter'), '', 'final') === 'Hi Jane, gutter check-in. - TXN Home Services', $mail->smsText($person, $leadOf('Gutter'), '', 'final'));
        $check('... and the default for another service', $mail->smsText($person, $leadOf('Siding'), '', 'final') !== 'Hi Jane, gutter check-in. - TXN Home Services');
        $link = $mail->data($person, $leadOf('Gutter'), (string) config('slot_finder.timezone'), [], 'https://cal.com/example', 'link');
        $check('BookingEmail::data() carries the category and uses the override', $link['category'] === 'Gutter' && BookingEmail::plain($link['subject']) === 'Gutter times for Jane');
    } else {
        $check('Lead attribute txn_service_category exists (migrations run?)', false);
    }

    // =====================================================================
    $section = 'Cancel / reschedule renderer (sends nothing)';
    // =====================================================================
    $moved = $mail->appointmentChange('rescheduled', $person, $leadOf('Siding'), ['starts_at' => '2027-03-02 09:00:00', 'property_address' => '1 Main St, Houston, TX']);
    $check('Rescheduled: subject, html, text, sms and data returned', isset($moved['subject'], $moved['html'], $moved['text'], $moved['sms'], $moved['data']) && str_contains($moved['subject'], 'moved'));
    $check('Rescheduled email shows the new time and address', str_contains($moved['text'], 'Tuesday, Mar 2 at 9:00 AM at 1 Main St, Houston, TX') && str_contains($moved['html'], '<strong>Tuesday, Mar 2 at 9:00 AM</strong>'), mb_substr($moved['text'], 0, 300));
    $check('Rescheduled email closing shown', str_contains($moved['text'], 'If anything changes, just reply to this email'));
    $check('Rescheduled text = requirements wording', $moved['sms'] === 'Hi Jane, your appointment with TXN Home Services has been moved to Tuesday, Mar 2 at 9:00 AM at 1 Main St, Houston, TX. If anything changes, just reply here.', $moved['sms']);
    $cancelled = $mail->appointmentChange('cancelled', $person, null, ['appointment_date' => 'Tuesday, Mar 2', 'appointment_time' => '9:00 AM']);
    $check('Cancelled text = requirements wording + signature', $cancelled['sms'] === "Hi Jane, your appointment on Tuesday, Mar 2 at 9:00 AM has been canceled. If you'd like to reschedule your free, no-obligation estimate, just reply here and we'll find a time that works. - TXN Home Services", $cancelled['sms']);
    $check('Cancelled email names the visit', str_contains($cancelled['text'], 'Your appointment on Tuesday, Mar 2 at 9:00 AM has been canceled.'));
    $check('Old {appointment} still filled (saved custom wording keeps working)', BookingEmail::fill('{appointment}', $mail->vars($cancelled['data'])) === 'Tuesday, Mar 2 at 9:00 AM');
    try {
        $mail->appointmentChange('booked', $person, null);
        $check('Unknown change kind -> refused', false);
    } catch (InvalidArgumentException) {
        $check('Unknown change kind -> refused', true);
    }
    $check('Nothing was sent', $mailCount() === 0, $mailsCaught());

    // =====================================================================
    $section = 'Emails screen';
    // =====================================================================
    $page = $call('GET', route('admin.settings.txn.emails', [], false));
    $html = (string) $page->getContent();
    $check('Emails screen opens with the section', $page->getStatusCode() === 200 && str_contains($html, 'Service-specific wording') && str_contains($html, 'data-svc-tab'), 'HTTP '.$page->getStatusCode());
    $check('... one tab per service, Roof replacement among them', str_contains($html, 'Roof replacement') && substr_count($html, 'role="tab"') === count(ServiceTemplates::categories()));
    $check('... "Uses default" and "Customized" states shown', str_contains($html, 'data-svc-state>Uses default<') && str_contains($html, 'data-svc-state>Customized<'));
    $check('... Reschedule email in the default editor', str_contains($html, 'Reschedule email (appointment moved)'));

    $parts = [];
    foreach (TxnSettings::EMAIL_PARTS as $group => [, $groupParts]) {
        foreach (array_keys($groupParts) as $part) {
            $parts[$group][$part] = config("lead_messages.templates.{$group}.{$part}");
        }
    }
    $emailsUrl = route('admin.settings.txn.emails.update', [], false);
    $roofBefore = config('lead_messages.by_service.Roof replacement');

    $call('PUT', $emailsUrl, ['parts' => $parts, 'svc_sent' => '1', 'svc' => [
        ['category' => 'Gutter', 'email' => [
            'link' => ['subject' => 'Your gutter visit, {first_name}', 'intro' => config('lead_messages.templates.link.intro')],
            'bogus' => ['subject' => 'x'],
        ], 'sms' => ['final' => 'Hi {first_name}, still need gutters? - {signature}']],
    ]]);
    $check('Screen save: override stored, part equal to the default left out, unknown kind dropped',
        config('lead_messages.by_service.Gutter') === ['link' => ['subject' => 'Your gutter visit, {first_name}']], json_encode(config('lead_messages.by_service.Gutter')));
    $check('... text override stored, AI override of Gutter cleared (not sent)', config('sms.by_service.Gutter.final') === 'Hi {first_name}, still need gutters? - {signature}' && ! isset(config('automation.ai.by_service')['Gutter']));
    $check('... services not on the form keep their wording', config('lead_messages.by_service.Roof replacement') === $roofBefore);
    $check('... logged', DB::table('txn_settings_log')->where('area', 'settings:emails')->where('item', 'Service-specific emails')->exists());

    $call('PUT', $emailsUrl, ['parts' => $parts, 'svc_sent' => '1', 'svc' => [
        ['category' => 'Gutter', 'email' => ['link' => ['subject' => 'Hi {customer}']]],
    ]]);
    $check('Screen save with an unknown placeholder -> refused, nothing changed', config('lead_messages.by_service.Gutter') === ['link' => ['subject' => 'Your gutter visit, {first_name}']]);

    $call('PUT', $emailsUrl, ['parts' => $parts]);
    $check('A save without the section leaves the wording alone', config('lead_messages.by_service.Gutter') !== null);

    $page = $call('GET', route('admin.settings.txn.emails', [], false));
    $check('Screen shows the saved text prefilled', str_contains((string) $page->getContent(), 'Your gutter visit, {first_name}'));

    $call('PUT', $emailsUrl, ['parts' => $parts, 'svc_sent' => '1', 'svc' => [['category' => 'Gutter']]]);
    $check('"Back to default" for every message -> Gutter uses the defaults again', ServiceTemplates::customizedCount('Gutter') === 0 && ServiceTemplates::email('link', 'Gutter') === ServiceTemplates::email('link', null));

    $call('PUT', $emailsUrl, ['reset' => 'all']);
    $check('"Reset all emails" -> service wording back to the defaults', ! TxnSettings::isSaved('lead_messages.by_service') && ! TxnSettings::isSaved('sms.by_service') && config('lead_messages.by_service') == TxnSettings::default('lead_messages.by_service'),
        'email saved: '.var_export(TxnSettings::isSaved('lead_messages.by_service'), true).', sms saved: '.var_export(TxnSettings::isSaved('sms.by_service'), true).', back to the default map: '.var_export(config('lead_messages.by_service') == TxnSettings::default('lead_messages.by_service'), true));

    $check('No call left this machine', Http::recorded()->isEmpty(), Http::recorded()->count().' requests');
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
