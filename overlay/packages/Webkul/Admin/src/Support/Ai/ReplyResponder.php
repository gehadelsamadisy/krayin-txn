<?php

namespace Webkul\Admin\Support\Ai;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;
use Webkul\Admin\Support\Automation\Automation;
use Webkul\Admin\Support\Contact\BookingLinkGuard;
use Webkul\Admin\Support\Contact\PipelineEvents;
use Webkul\Admin\Support\Contact\ServiceHealth;
use Webkul\Admin\Support\Contact\SmsSender;
use Webkul\Admin\Support\Contact\YelpReplySender;
use Webkul\Email\Models\Email;

/**
 * Answers a customer on the channel their reply came in on, with a text made
 * from a template (never written by the AI). Every guard of that channel
 * applies: Yelp reply guard + reply switch (YelpReplySender), SMS guard
 * (SmsSender), email guard (the MessageSending listener). An email answer is
 * a reply in the customer's thread and is kept in Mail > Sent.
 *
 * A Yelp reply is answered by email while "Send automatic replies in the
 * Yelp chat" is off (the customer's address is Yelp's relay, so it lands in
 * their Yelp inbox).
 *
 * $ref: yelp  {source_lead_id}
 *       sms   {number}
 *       email {email_id, from, subject, message_id}
 *
 * @return array{status: string, detail: string}  status: sent | blocked | failed | off
 */
final class ReplyResponder
{
    public function __construct(private YelpReplySender $yelp, private SmsSender $sms) {}

    public function send(string $channel, array $ref, string $text, $person, $lead): array
    {
        $result = null;

        if ($channel === 'yelp' && ! Automation::rule('yelp.auto_replies')) {
            $to = $person instanceof \Webkul\Contact\Models\Person ? (BookingLinkGuard::personEmails($person)[0] ?? null) : null;

            if ($to) {
                $channel = 'email';
                $ref = ['from' => $to, 'subject' => 'Your appointment'];
            } else {
                $result = ['status' => 'failed', 'detail' => 'automatic replies in the Yelp chat are off and the contact has no email address'];
            }
        }

        $result ??= match ($channel) {
            'yelp' => $this->yelp($ref, $text),
            'sms' => $this->sms($ref, $text, $person, $lead),
            'email' => $this->email($ref, $text, $person, $lead),
            default => ['status' => 'failed', 'detail' => "unknown channel {$channel}"],
        };

        if ($result['status'] !== 'sent') {
            PipelineEvents::record($result['status'] === 'blocked' ? 'automation_blocked' : 'automation_failed',
                "AI answer to ".PipelineEvents::name($person)." not sent ({$channel}): {$result['detail']}",
                ['channel' => $channel, 'text' => $text], $lead, $person);
        }

        return $result;
    }

    private function yelp(array $ref, string $text): array
    {
        $result = $this->yelp->send((string) ($ref['source_lead_id'] ?? ''), $text, (object) ['id' => null, 'name' => 'Krayin AI']);

        return [
            'status' => match ($result['status']) {
                'sent' => 'sent',
                'blocked' => 'blocked',
                'off', 'no_hook' => 'off',
                default => 'failed',
            },
            'detail' => $result['message'] ?? $result['status'],
        ];
    }

    private function sms(array $ref, string $text, $person, $lead): array
    {
        if (! $person) {
            return ['status' => 'failed', 'detail' => 'no contact for this number'];
        }

        $result = $this->sms->send($person, $text, $lead, $ref['number'] ?? null);

        return [
            'status' => in_array($result['status'], ['sent', 'blocked'], true) ? $result['status'] : 'failed',
            'detail' => $result['error'] ?? ('to '.($result['to'] ?? '')),
        ];
    }

    private function email(array $ref, string $text, $person, $lead): array
    {
        $to = strtolower(trim((string) ($ref['from'] ?? '')));

        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['status' => 'failed', 'detail' => 'no address to answer'];
        }

        if (! ServiceHealth::hasKey('mail')) {
            return ['status' => 'failed', 'detail' => ServiceHealth::noKey('mail')];
        }

        if (config('txn.guard_email', true) && ! in_array($to, array_map('strtolower', (array) config('mail_guard.allowed_recipients', [])), true)) {
            return ['status' => 'blocked', 'detail' => 'the email guard is on and this address is not an allowed test address'];
        }

        $subject = trim((string) ($ref['subject'] ?? ''));
        $subject = $subject === '' ? 'Your appointment' : (preg_match('/^re:/i', $subject) ? $subject : "Re: {$subject}");
        $inReplyTo = trim((string) ($ref['message_id'] ?? ''));

        try {
            $sent = Mail::raw($text, function ($message) use ($to, $subject, $inReplyTo) {
                $message->to($to)->subject($subject);

                if ($inReplyTo !== '') {
                    $headers = $message->getSymfonyMessage()->getHeaders();
                    $headers->addIdHeader('In-Reply-To', $inReplyTo);
                    $headers->addIdHeader('References', $inReplyTo);
                }
            });
        } catch (Throwable $exception) {
            Log::error('AI answer email not sent.', ['to' => $to, 'error' => $exception->getMessage()]);

            return ['status' => 'failed', 'detail' => 'the email could not be sent'];
        }

        if (! $sent) {
            return ['status' => 'blocked', 'detail' => 'stopped by the email guard'];
        }

        try {
            $id = trim((string) $sent->getMessageId(), '<>') ?: uniqid('txn-ai-', true);
            $parent = ! empty($ref['email_id']) ? Email::query()->find($ref['email_id']) : null;
            $root = $parent && $parent->parent_id ? (Email::query()->find($parent->parent_id) ?? $parent) : $parent;

            Email::query()->create([
                'subject' => mb_substr($subject, 0, 250),
                'source' => 'web',
                'user_type' => 'admin',
                'name' => (string) config('mail.from.name'),
                'reply' => nl2br(e($text)),
                'is_read' => 1,
                'folders' => ['sent'],
                'from' => config('mail.from.address'),
                'reply_to' => [$to],
                'unique_id' => $id,
                'message_id' => $id,
                'reference_ids' => array_values(array_filter([$id, $inReplyTo])),
                'person_id' => is_object($person) ? $person->id : null,
                'lead_id' => is_object($lead) ? $lead->id : null,
                'parent_id' => $root?->id,
            ]);
        } catch (Throwable $exception) {
            Log::warning('AI answer emailed, but the copy for Mail > Sent could not be saved.', ['to' => $to, 'error' => $exception->getMessage()]);
        }

        return ['status' => 'sent', 'detail' => "to {$to}"];
    }
}
