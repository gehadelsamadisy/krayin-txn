<?php

namespace Webkul\Admin\Support\BulkEmail;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;
use Webkul\Admin\Jobs\SendBulkEmails;
use Webkul\Admin\Support\Automation\Automation;
use Webkul\Admin\Support\Contact\BookingEmail;
use Webkul\Admin\Support\Contact\PipelineEvents;
use Webkul\Admin\Support\Contact\ServiceHealth;

/**
 * Sends one template to one list (Leads > Bulk emails).
 *
 * start() makes the send: one item per address, already without duplicates,
 * bad addresses and unsubscribed people (those are "skipped" with the
 * reason). The krayin-queue worker then sends a batch a minute
 * (SendBulkEmails -> batch()), at most bulk_mail.per_minute, and no more
 * than bulk_mail.daily_cap a day over all sends. One email per person
 * (never Bcc), through the bulk mailer (bulk_mail.mailer), with an
 * Unsubscribe link and the List-Unsubscribe header. The email guard
 * (Safety) still applies: a blocked email counts as skipped, not sent.
 *
 * Bulk sending switched off (bulk_mail.enabled) pauses a running send; it
 * goes on with "Resume" once it is back on.
 */
final class BulkSender
{
    public const QUEUE = 'default';

    /** Placeholders in a bulk template (and its subject). */
    public const PLACEHOLDERS = [
        'first_name' => 'First name ("there" when unknown)',
        'company' => 'Company name',
        'rep_name' => 'Rep name',
        'rep_cell' => 'Rep cell',
        'office_phone' => 'Office phone',
    ];

    /** Why sending is not possible right now (empty = it is). */
    public static function problems(): array
    {
        $problems = [];

        if (! config('bulk_mail.enabled')) {
            $problems[] = 'Bulk email is switched off (Settings > TXN Settings > Bulk emails).';
        }

        if (trim((string) config('bulk_mail.postal_address')) === '') {
            $problems[] = 'The postal address is empty (Settings > TXN Settings > Bulk emails). The law requires it in every bulk email.';
        }

        if (! Unsubscribes::publicBase()) {
            $problems[] = 'The public address for the unsubscribe link is not set (Settings > TXN Settings > Bulk emails). It must be the https address customers can open from anywhere (e.g. https://txnhome.epro.co).';
        }

        if (self::mailerName() === config('mail.default') && ! ServiceHealth::hasKey('mail')) {
            $problems[] = ServiceHealth::noKey('mail');
        }

        return $problems;
    }

    /** The Laravel mailer bulk emails use. */
    public static function mailerName(): string
    {
        $name = (string) config('bulk_mail.mailer', 'default');

        return $name === 'default' || $name === '' || ! config()->has("mail.mailers.{$name}") ? (string) config('mail.default') : $name;
    }

    /** Mailers to choose from on the settings screen: "default" + the ones configured. */
    public static function mailerChoices(): array
    {
        $names = ['graph' => 'Microsoft 365', 'smtp' => 'SMTP (Brevo or other)', 'ses' => 'Amazon SES', 'mailgun' => 'Mailgun', 'postmark' => 'Postmark', 'sendmail' => 'Sendmail'];
        $choices = ['default' => 'Same as the booking emails'];

        foreach (array_keys((array) config('mail.mailers', [])) as $mailer) {
            if (isset($names[$mailer])) {
                $choices[$mailer] = $names[$mailer];
            }
        }

        return $choices;
    }

    public static function fromAddress(): string
    {
        return trim((string) config('bulk_mail.from_address')) ?: (string) config('mail.from.address');
    }

    public static function fromName(): string
    {
        return trim((string) config('bulk_mail.from_name')) ?: (string) config('mail.from.name');
    }

    public static function template(?int $id): ?object
    {
        return $id ? DB::table('txn_bulk_templates')->find($id) : null;
    }

    /** The monthly email's template: the one chosen in settings, else the first. */
    public static function monthlyTemplate(): ?object
    {
        return self::template((int) config('bulk_mail.monthly_template_id')) ?? DB::table('txn_bulk_templates')->orderBy('id')->first();
    }

    /**
     * Makes a send and queues its first batch.
     *
     * @return array{ok: bool, message: string, send_id?: int}
     */
    public function start(int $listId, int $templateId, string $kind = 'manual', ?string $by = null): array
    {
        if ($problems = self::problems()) {
            return ['ok' => false, 'message' => implode(' ', $problems)];
        }

        $list = BulkLists::find($listId);
        $template = self::template($templateId);

        if (! $list || ! $template) {
            return ['ok' => false, 'message' => 'Choose a list and a template.'];
        }

        $members = BulkLists::members($list);

        if ($members->isEmpty()) {
            return ['ok' => false, 'message' => "\"{$list->name}\" has nobody with an email address."];
        }

        $suppressed = Unsubscribes::set();
        $by = $by ?? (string) (auth()->guard('user')->user()?->name ?? 'Staff');

        $sendId = DB::transaction(function () use ($list, $template, $kind, $by, $members, $suppressed) {
            $sendId = DB::table('txn_bulk_sends')->insertGetId([
                'list_id' => $list->id,
                'template_id' => $template->id,
                'list_name' => mb_substr($list->name, 0, 150),
                'subject' => mb_substr($template->subject, 0, 250),
                'kind' => $kind,
                'status' => 'queued',
                'started_by' => mb_substr($by, 0, 120),
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            foreach ($members->chunk(500) as $chunk) {
                DB::table('txn_bulk_send_items')->insertOrIgnore($chunk->map(fn ($member) => [
                    'send_id' => $sendId,
                    'email' => $member['email'],
                    'first_name' => $member['first_name'],
                    'person_id' => $member['person_id'],
                    'lead_id' => $member['lead_id'],
                    'status' => isset($suppressed[$member['email']]) ? 'skipped' : 'pending',
                    'reason' => isset($suppressed[$member['email']]) ? 'Unsubscribed' : null,
                ])->values()->all());
            }

            return $sendId;
        });

        $this->recount($sendId);
        $send = DB::table('txn_bulk_sends')->find($sendId);

        PipelineEvents::record('bulk_send_started', "Bulk email \"{$template->subject}\" to \"{$list->name}\": {$send->total} address(es), ".($send->total - $send->skipped).' to send', [
            'send_id' => $sendId, 'kind' => $kind, 'list_id' => $list->id, 'template_id' => $template->id,
        ]);

        $this->queue($sendId);

        return ['ok' => true, 'message' => 'Sending started: '.($send->total - $send->skipped)." email(s), about {$this->perMinute()} a minute.".($send->skipped ? " {$send->skipped} skipped (unsubscribed)." : ''), 'send_id' => $sendId];
    }

    /** The monthly email to the leads in Monthly Emails (button, or automatic). */
    public function startMonthly(?string $by = null, string $kind = 'monthly'): array
    {
        $list = BulkLists::monthlyList();
        $template = self::monthlyTemplate();

        if (! $list || ! $template) {
            return ['ok' => false, 'message' => 'No Monthly Emails list or no template (Leads > Bulk emails).'];
        }

        return $this->start((int) $list->id, (int) $template->id, $kind, $by);
    }

    /** The newest monthly send this calendar month (company time zone), or null. */
    public static function monthlySentThisMonth(): ?object
    {
        $start = CarbonImmutable::now((string) config('slot_finder.timezone'))->startOfMonth()->setTimezone(config('app.timezone'));

        return DB::table('txn_bulk_sends')->where('kind', 'monthly')->where('created_at', '>=', $start)->whereNotIn('status', ['cancelled'])->orderByDesc('id')->first();
    }

    /** When the automatic monthly email goes out this month (company time zone). */
    public static function monthlyDueAt(): CarbonImmutable
    {
        $now = CarbonImmutable::now((string) config('slot_finder.timezone'));
        $day = min(max(1, (int) config('bulk_mail.monthly_day', 1)), $now->daysInMonth);
        [$hour, $minute] = array_map('intval', explode(':', preg_match('/^\d{1,2}:\d{2}$/', (string) config('bulk_mail.monthly_time')) ? (string) config('bulk_mail.monthly_time') : '10:00'));

        return $now->setDate($now->year, $now->month, $day)->setTime($hour, $minute);
    }

    /** Automatic monthly email: switched on, its time has come, and none went out this month. */
    public static function monthlyDue(): bool
    {
        try {
            return self::ready()
                && Automation::on('bulk')
                && config('bulk_mail.enabled')
                && CarbonImmutable::now((string) config('slot_finder.timezone'))->gte(self::monthlyDueAt())
                && ! self::monthlySentThisMonth();
        } catch (Throwable) {
            return false;
        }
    }

    /** One batch of a send (the queued job). Sends at most per_minute, then queues the next batch. */
    public function batch(int $sendId, ?string $token = null): void
    {
        $lock = Cache::lock("txn-bulk-send-{$sendId}", 300);

        if (! $lock->get()) {
            return; // another batch of this send is running; it queues the next one
        }

        try {
            $send = DB::table('txn_bulk_sends')->find($sendId);

            // A job from before Resume / repair (an older token) stops here: one chain per send.
            if (! $send || ! in_array($send->status, ['queued', 'sending'], true) || ($send->job_token && $send->job_token !== $token)) {
                return;
            }

            if ($problems = self::problems()) {
                DB::table('txn_bulk_sends')->where('id', $sendId)->update(['status' => 'paused', 'note' => mb_substr('Paused: '.implode(' ', $problems), 0, 500), 'updated_at' => now()]);
                PipelineEvents::record('bulk_send_stopped', "Bulk email \"{$send->subject}\" paused: ".implode(' ', $problems), ['send_id' => $sendId]);

                return;
            }

            if ($send->status === 'queued') {
                DB::table('txn_bulk_sends')->where('id', $sendId)->update(['status' => 'sending', 'started_at' => now(), 'note' => null, 'updated_at' => now()]);
            }

            $allowed = min($this->perMinute(), $this->leftToday());

            if ($allowed <= 0) {
                DB::table('txn_bulk_sends')->where('id', $sendId)->update(['note' => 'Daily limit reached; goes on tomorrow.', 'updated_at' => now()]);
                $this->queue($sendId, CarbonImmutable::now((string) config('slot_finder.timezone'))->addDay()->startOfDay()->addMinutes(5), $token);

                return;
            }

            $template = self::template((int) $send->template_id);

            if (! $template) {
                $this->finish($sendId, 'cancelled', 'The template was deleted.');

                return;
            }

            $items = DB::table('txn_bulk_send_items')->where('send_id', $sendId)->where('status', 'pending')->orderBy('id')->limit($allowed)->get();

            foreach ($items as $item) {
                [$status, $reason] = $this->sendItem($template, $item, (string) $send->kind);

                DB::table('txn_bulk_send_items')->where('id', $item->id)->update([
                    'status' => $status,
                    'reason' => $reason ? mb_substr($reason, 0, 300) : null,
                    'sent_at' => $status === 'sent' ? now() : null,
                ]);

                // The mail service refuses us (login, limits): stop here, try again next minute.
                if ($status === 'failed' && $reason && str_starts_with($reason, 'Mail service:')) {
                    break;
                }
            }

            $this->recount($sendId);

            if (DB::table('txn_bulk_send_items')->where('send_id', $sendId)->where('status', 'pending')->exists()) {
                $this->queue($sendId, now()->addMinute(), $token);
            } else {
                $this->finish($sendId, 'done');
            }
        } finally {
            $lock->release();
        }
    }

    /**
     * Sends one email; returns [status, reason]: sent | skipped (guard,
     * unsubscribed) | failed (with the error).
     */
    private function sendItem(object $template, object $item, string $kind = 'manual'): array
    {
        if (Unsubscribes::isSuppressed($item->email)) {
            return ['skipped', 'Unsubscribed'];
        }

        // Monthly email to a Yelp lead: Yelp chat, email or nothing (Bulk emails > Monthly email).
        if ($kind === 'monthly' && ($chat = self::yelpChatOf($item))) {
            $channel = (string) config('bulk_mail.monthly_yelp_channel', 'email');

            if ($channel === 'skip') {
                return ['skipped', 'Yelp lead: the monthly email is off for Yelp leads'];
            }

            if ($channel === 'yelp') {
                $result = app(\Webkul\Admin\Support\Contact\YelpReplySender::class)->sendAutomatic($chat, $this->yelpText($template, $item->first_name));

                return ($result['status'] ?? '') === 'sent'
                    ? ['sent', 'In the Yelp chat']
                    : ['failed', 'Yelp chat ('.($result['status'] ?? 'failed').'): '.($result['message'] ?? '')];
            }
        }

        try {
            $sent = $this->deliver($template, $item->email, $item->first_name);

            return $sent ? ['sent', null] : ['skipped', 'Email guard (Safety): not an allowed test address'];
        } catch (\Symfony\Component\Mailer\Exception\TransportExceptionInterface $exception) {
            if (self::mailerName() === config('mail.default')) {
                ServiceHealth::failed('mail', $exception->getMessage());
            }

            $message = $exception->getMessage();

            // A refused address (bad mailbox) fails only this item; anything else is the service.
            return ['failed', preg_match('/recipient|mailbox|address|5\.1\./i', $message) ? $message : 'Mail service: '.$message];
        } catch (Throwable $exception) {
            Log::warning('Bulk email: one email failed.', ['email' => $item->email, 'error' => $exception->getMessage()]);

            return ['failed', $exception->getMessage()];
        }
    }

    /**
     * One bulk email to $to. True = it left; false = the email guard stopped it.
     * Throws when the mail service fails.
     */
    public function deliver(object $template, string $to, ?string $firstName): bool
    {
        $unsubscribe = Unsubscribes::url($to);
        $view = $this->render($template, $firstName, $unsubscribe);

        $sent = Mail::mailer(self::mailerName())->send(
            ['html' => 'admin::emails.bulk', 'text' => 'admin::emails.bulk-text'],
            $view,
            function ($message) use ($to, $view, $unsubscribe) {
                $message->from(self::fromAddress(), self::fromName())->to($to)->subject($view['subject']);
                $headers = $message->getSymfonyMessage()->getHeaders();
                $headers->addTextHeader('List-Unsubscribe', "<{$unsubscribe}>");
                $headers->addTextHeader('List-Unsubscribe-Post', 'List-Unsubscribe=One-Click');
            }
        );

        return (bool) $sent;
    }

    /**
     * The view data of a bulk email: subject, body (HTML and text), the
     * optional button, footer and postal address. Also the preview.
     */
    public function render(object $template, ?string $firstName, string $unsubscribeUrl): array
    {
        $sender = (array) config('lead_messages');
        $vars = [
            'first_name' => trim((string) $firstName) ?: 'there',
            'company' => (string) ($sender['company'] ?? ''),
            'rep_name' => (string) ($sender['rep_name'] ?? ''),
            'rep_cell' => (string) ($sender['rep_cell'] ?? ''),
            'office_phone' => (string) ($sender['office_phone'] ?? ''),
        ];
        $fill = fn (?string $text) => BookingEmail::fill($text, $vars);
        $label = trim((string) config('bulk_mail.unsubscribe_label', 'Unsubscribe')) ?: 'Unsubscribe';
        $footer = $fill((string) config('bulk_mail.footer'));

        if (! str_contains($footer, '{unsubscribe}')) {
            $footer = rtrim($footer)."\n{unsubscribe}";
        }

        [$before, $after] = array_pad(explode('{unsubscribe}', $footer, 2), 2, '');
        $accent = (string) ($sender['accent'] ?? '#0B84C6');
        $buttonUrl = trim((string) $template->button_url);

        return [
            'subject' => BookingEmail::plain($fill($template->subject)),
            'bodyHtml' => BookingEmail::html($fill($template->body)),
            'bodyText' => BookingEmail::plain($fill($template->body)),
            'buttonLabel' => $buttonUrl !== '' ? BookingEmail::plain($fill((string) $template->button_label)) ?: 'Learn more' : null,
            'buttonUrl' => $buttonUrl !== '' ? $buttonUrl : null,
            'footerHtml' => BookingEmail::html($before).'<a href="'.e($unsubscribeUrl).'" style="color:'.e($accent).';">'.e($label).'</a>'.BookingEmail::html($after),
            'footerText' => BookingEmail::plain($before).$label.': '.$unsubscribeUrl.BookingEmail::plain($after),
            'postalAddress' => trim((string) config('bulk_mail.postal_address')),
            'accent' => $accent,
            'company' => $vars['company'],
        ];
    }

    /** The Yelp chat id of the item's lead, or null (not a Yelp lead, or no lead). */
    private static function yelpChatOf(object $item): ?string
    {
        if (empty($item->lead_id)) {
            return null;
        }

        $lead = \Webkul\Lead\Models\Lead::query()->find((int) $item->lead_id, ['id', 'title']);

        return $lead ? \Webkul\Admin\Support\Contact\YelpMessageStore::sourceLeadId($lead) : null;
    }

    /**
     * The monthly email as a Yelp chat message: plain text, the subject as
     * the first line, the body, the button's link, then the Yelp footer
     * (no unsubscribe link: STOP in the chat stops everything, CustomerOptOut).
     */
    public function yelpText(object $template, ?string $firstName): string
    {
        $view = $this->render($template, $firstName, '');
        $parts = [trim($view['subject']), trim($view['bodyText'])];

        if ($view['buttonUrl']) {
            $parts[] = trim(($view['buttonLabel'] ?: 'Learn more').': '.$view['buttonUrl']);
        }

        $footer = trim(BookingEmail::fill((string) config('bulk_mail.monthly_yelp_footer', ''), ['company' => $view['company']]));

        if ($footer !== '') {
            $parts[] = $footer;
        }

        return mb_substr(implode("\n\n", array_filter($parts, fn ($p) => $p !== '')), 0, \Webkul\Admin\Support\Contact\YelpReplySender::MAX_LENGTH);
    }

    /** A test email of $template to $to (the email guard applies as always). */
    public function test(int $templateId, string $to): array
    {
        $template = self::template($templateId);

        if (! $template) {
            return ['ok' => false, 'message' => 'Template not found.'];
        }

        if (trim((string) config('bulk_mail.postal_address')) === '') {
            return ['ok' => false, 'message' => 'Fill in the postal address first (Settings > TXN Settings > Bulk emails).'];
        }

        try {
            return $this->deliver($template, $to, 'Test')
                ? ['ok' => true, 'message' => "Test sent to {$to}."]
                : ['ok' => false, 'message' => "Not sent: {$to} is not an allowed test address (Safety > Allowed test emails)."];
        } catch (Throwable $exception) {
            return ['ok' => false, 'message' => 'Not sent: '.$exception->getMessage()];
        }
    }

    public function cancel(int $sendId, string $by): bool
    {
        $send = DB::table('txn_bulk_sends')->find($sendId);

        if (! $send || ! in_array($send->status, ['queued', 'sending', 'paused'], true)) {
            return false;
        }

        DB::table('txn_bulk_send_items')->where('send_id', $sendId)->where('status', 'pending')->update(['status' => 'skipped', 'reason' => "Send stopped by {$by}"]);
        $this->finish($sendId, 'cancelled', "Stopped by {$by}.");

        return true;
    }

    /** A paused send (or one whose job was lost) goes on. */
    public function resume(int $sendId): array
    {
        $send = DB::table('txn_bulk_sends')->find($sendId);

        if (! $send || ! in_array($send->status, ['paused', 'sending', 'queued'], true)) {
            return ['ok' => false, 'message' => 'This send is finished.'];
        }

        if ($problems = self::problems()) {
            return ['ok' => false, 'message' => implode(' ', $problems)];
        }

        DB::table('txn_bulk_sends')->where('id', $sendId)->update(['status' => $send->status === 'paused' ? 'sending' : $send->status, 'note' => null, 'updated_at' => now()]);
        $this->queue($sendId);

        return ['ok' => true, 'message' => 'Sending goes on.'];
    }

    /** Re-queues every unfinished send (after a deploy or restore; harmless twice). */
    public function repair(): int
    {
        if (! self::ready()) {
            return 0;
        }

        $ids = DB::table('txn_bulk_sends')->whereIn('status', ['queued', 'sending'])->pluck('id');

        foreach ($ids as $id) {
            $this->queue((int) $id);
        }

        return $ids->count();
    }

    public static function ready(): bool
    {
        try {
            return \Illuminate\Support\Facades\Schema::hasTable('txn_bulk_sends');
        } catch (Throwable) {
            return false;
        }
    }

    private function perMinute(): int
    {
        return max(1, min(60, (int) config('bulk_mail.per_minute', 15)));
    }

    /** How many more bulk emails may go out today (company day), over all sends. */
    private function leftToday(): int
    {
        $start = CarbonImmutable::now((string) config('slot_finder.timezone'))->startOfDay()->setTimezone(config('app.timezone'));
        $sent = DB::table('txn_bulk_send_items')->where('status', 'sent')->where('sent_at', '>=', $start)->count();

        return max(0, (int) config('bulk_mail.daily_cap', 2000) - $sent);
    }

    /**
     * Queues the next batch. $token = the running chain's token (its next
     * batch); none = a new chain (start, Resume, repair), which retires any
     * older job of this send.
     */
    private function queue(int $sendId, $at = null, ?string $token = null): void
    {
        try {
            if ($token === null) {
                $token = bin2hex(random_bytes(16));
                DB::table('txn_bulk_sends')->where('id', $sendId)->update(['job_token' => $token]);
            }

            $job = SendBulkEmails::dispatch($sendId, $token)->onConnection('database')->onQueue(self::QUEUE);

            if ($at) {
                $job->delay($at);
            }
        } catch (Throwable $exception) {
            Log::error('Bulk email: the job could not be queued (press Resume on the send).', ['send_id' => $sendId, 'error' => $exception->getMessage()]);
        }
    }

    private function recount(int $sendId): void
    {
        $counts = DB::table('txn_bulk_send_items')->where('send_id', $sendId)->selectRaw('status, COUNT(*) AS n')->groupBy('status')->pluck('n', 'status');

        DB::table('txn_bulk_sends')->where('id', $sendId)->update([
            'total' => (int) $counts->sum(),
            'sent' => (int) ($counts['sent'] ?? 0),
            'skipped' => (int) ($counts['skipped'] ?? 0),
            'failed' => (int) ($counts['failed'] ?? 0),
            'updated_at' => now(),
        ]);
    }

    private function finish(int $sendId, string $status, ?string $note = null): void
    {
        $this->recount($sendId);
        DB::table('txn_bulk_sends')->where('id', $sendId)->update(['status' => $status, 'note' => $note, 'finished_at' => now(), 'updated_at' => now()]);
        $send = DB::table('txn_bulk_sends')->find($sendId);

        PipelineEvents::record(
            $status === 'done' ? 'bulk_send_finished' : 'bulk_send_stopped',
            "Bulk email \"{$send->subject}\" to \"{$send->list_name}\" ".($status === 'done' ? 'finished' : 'stopped').": {$send->sent} sent, {$send->skipped} skipped, {$send->failed} failed".($note ? ". {$note}" : ''),
            ['send_id' => $sendId]
        );

        // Monthly email: one note per lead that got it.
        if ($status === 'done' && $send->kind === 'monthly') {
            $this->monthlyNotes($sendId, $send->subject);
        }
    }

    private function monthlyNotes(int $sendId, string $subject): void
    {
        try {
            $leadIds = DB::table('txn_bulk_send_items')->where('send_id', $sendId)->where('status', 'sent')->whereNotNull('lead_id')->pluck('lead_id');

            foreach ($leadIds->chunk(200) as $chunk) {
                foreach (\Webkul\Lead\Models\Lead::query()->whereIn('id', $chunk)->get() as $lead) {
                    $activity = \Webkul\Activity\Models\ActivityProxy::modelClass()::create([
                        'type' => 'note',
                        'title' => 'Monthly email sent',
                        'comment' => "Monthly email \"{$subject}\" sent to this customer (Leads > Bulk emails).",
                        'is_done' => 1,
                        'user_id' => config('calcom.activity_user_id', 1),
                    ]);
                    $lead->activities()->syncWithoutDetaching([$activity->id]);
                }
            }
        } catch (Throwable $exception) {
            Log::warning('Bulk email: monthly notes not saved.', ['send_id' => $sendId, 'error' => $exception->getMessage()]);
        }
    }
}
