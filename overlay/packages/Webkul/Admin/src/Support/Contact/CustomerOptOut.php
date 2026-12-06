<?php

namespace Webkul\Admin\Support\Contact;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;
use Webkul\Admin\Support\Automation\MessageScheduler;
use Webkul\Admin\Support\BulkEmail\Unsubscribes;
use Webkul\Contact\Models\Person;
use Webkul\Lead\Models\Lead;

/**
 * A customer wrote STOP (Bulk emails > STOP words, same "don't stop" rule as
 * Unsubscribes::isStopReply) in the Yelp chat, by text or in an email reply,
 * at any point. Called by YelpMessageController, SmsInbox and
 * EmailReplyImporter before the AI reply engine; true = handled (no AI answer).
 *
 *  1. every pending follow-up and scheduled message of the contact stops
 *     (visit reminders of a booked visit too: they asked us to stop);
 *  2. every email address of the contact goes on the unsubscribed list
 *     (no bulk / monthly email);
 *  3. the contact's open leads are marked Lost (Follow-ups > STOP reply >
 *     Lost reason), except a lead with a booked visit: staff decide (note +
 *     staff notification);
 *  4. optional confirmation in the same channel (Yelp chat or text; off by
 *     default; nothing by email, they asked for no more email);
 *  5. event "customer_opted_out", a note on each lead, staff notification.
 *
 * Switch: Settings > TXN Settings > Follow-ups > STOP replies (on by default).
 * Staff undo it by taking the address off Bulk emails > Unsubscribed and
 * moving the lead back by hand.
 */
final class CustomerOptOut
{
    public static function on(): bool
    {
        return (bool) config('follow_ups.opt_out_enabled', true);
    }

    /**
     * @param  string  $channel  yelp | sms | email
     * @param  array  $ref  yelp: source_lead_id; sms: number; email: from
     */
    public static function handle(string $channel, ?int $personId, ?int $leadId, string $text, array $ref = [], string $subject = ''): bool
    {
        if (! self::on() || ! (Unsubscribes::isStopReply($text) || self::stopSubject($subject))) {
            return false;
        }

        try {
            $person = $personId ? Person::query()->find($personId) : null;

            if (! $person && $leadId) {
                $person = Lead::query()->find($leadId)?->person;
            }

            if (! $person) {
                return false;
            }

            return (new self)->optOut($channel, $person, $leadId, $text, $ref);
        } catch (Throwable $exception) {
            Log::error('A STOP reply could not be handled.', ['channel' => $channel, 'person_id' => $personId, 'error' => $exception->getMessage()]);

            return false;
        }
    }

    private function optOut(string $channel, Person $person, ?int $leadId, string $text, array $ref): bool
    {
        $where = ['yelp' => 'Yelp chat', 'sms' => 'text message', 'email' => 'email reply'][$channel] ?? $channel;
        $quote = mb_strimwidth(trim($text), 0, 200, '…');
        $name = PipelineEvents::name($person);
        $reason = "Customer replied STOP ({$where})";

        // 1. Follow-ups and everything waiting on the schedule.
        $stoppedFollowUps = 0;

        if (Schema::hasTable('txn_follow_ups')) {
            $stoppedFollowUps = DB::table('txn_follow_ups')->where('person_id', $person->id)->whereNull('stopped_at')
                ->update(['stopped_at' => now(), 'stop_reason' => $reason, 'updated_at' => now()]);
        }

        $cancelled = MessageScheduler::ready()
            ? app(MessageScheduler::class)->cancelWhere(fn ($q) => $q->where('person_id', $person->id), $reason)
            : 0;

        // 2. No more bulk / monthly email to any of the contact's addresses.
        $addresses = array_values(array_unique(array_filter(array_map(
            fn ($a) => strtolower(trim((string) $a)),
            array_merge(BookingLinkGuard::personEmails($person), [$ref['from'] ?? ''])
        ))));

        if (Unsubscribes::ready()) {
            foreach ($addresses as $address) {
                Unsubscribes::suppress($address, 'stop_reply', ucfirst($where).': '.$quote, false);
            }
        }

        // 3. Open leads → Lost; a lead with a booked visit is left to staff.
        $stages = app(LeadStageService::class);
        $lostReason = (string) config('follow_ups.opt_out_lost_reason', 'Customer replied STOP');
        $lost = [];
        $kept = [];

        foreach (Lead::query()->with('stage')->where('person_id', $person->id)->get() as $lead) {
            if (in_array($lead->stage?->code, ['won', 'lost'], true)) {
                continue;
            }

            if ($stages->roleOf($lead) === LeadStageService::APPOINTMENT_SET) {
                $kept[] = $lead;
                $this->note($lead, 'Customer replied STOP', "The customer wrote \"{$quote}\" ({$where}). Follow-ups, reminders and bulk emails are stopped. This lead has a booked visit, so it was left as it is: please check with the customer whether the visit is still on.");

                continue;
            }

            if ($stages->optedOut($lead, $lostReason)) {
                $lost[] = $lead;
                PipelineEvents::record('marked_lost', 'Marked '.($lead->title ?: "lead {$lead->id}")." Lost: {$reason}", ['reason' => $lostReason], $lead, $person);
                $this->note($lead, 'Customer replied STOP', "The customer wrote \"{$quote}\" ({$where}), so the lead was marked Lost. Follow-ups, reminders and bulk emails are stopped. To contact them again, take their address off Leads > Bulk emails > Unsubscribed and move the lead back.");
            }
        }

        // 4. Optional confirmation, same channel.
        $confirm = $this->confirm($channel, $person, $leadId, $ref);

        // 5. Event and staff.
        $summary = collect([
            $stoppedFollowUps || $cancelled ? 'follow-ups stopped'.($cancelled ? " ({$cancelled} scheduled message(s) cancelled)" : '') : 'no follow-ups were running',
            $addresses ? count($addresses).' address(es) unsubscribed' : 'no email address to unsubscribe',
            $lost ? count($lost).' lead(s) marked Lost' : null,
            $kept ? count($kept).' lead(s) with a booked visit left for staff' : null,
            $confirm,
        ])->filter()->implode('; ');

        $mainLead = $leadId ?: ($lost[0]->id ?? $kept[0]->id ?? null);

        PipelineEvents::record('customer_opted_out', "{$name} replied STOP ({$where}): {$summary}", [
            'channel' => $channel, 'text' => $quote, 'leads_lost' => array_map(fn ($l) => $l->id, $lost), 'leads_kept' => array_map(fn ($l) => $l->id, $kept),
        ], $mainLead, $person);

        try {
            app(\Webkul\Admin\Support\Automation\StaffNotifier::class)->notify('marked_lost', "Customer replied STOP: {$name}", "{$name} wrote \"{$quote}\" ({$where}). {$summary}.", $mainLead ? Lead::query()->find($mainLead) : null, $person);
        } catch (Throwable $exception) {
            Log::warning('STOP reply: staff notification failed.', ['error' => $exception->getMessage()]);
        }

        return true;
    }

    /** The confirmation message (Follow-ups > STOP replies), or null when off / not possible. */
    private function confirm(string $channel, Person $person, ?int $leadId, array $ref): ?string
    {
        $text = trim((string) config('follow_ups.opt_out_confirm_text', ''));

        if (! config('follow_ups.opt_out_confirm', false) || $text === '') {
            return null;
        }

        $first = strtok(trim((string) $person->name), ' ') ?: 'there';
        $text = strtr($text, ['{first_name}' => $first, '{company}' => (string) (config('lead_messages.company') ?? ''), '{signature}' => (string) config('sms.signature')]);

        try {
            if ($channel === 'yelp' && ! empty($ref['source_lead_id'])) {
                $status = app(YelpReplySender::class)->sendAutomatic((string) $ref['source_lead_id'], $text)['status'] ?? 'failed';

                return $status === 'sent' ? 'confirmation sent in the Yelp chat' : "confirmation not sent (Yelp chat: {$status})";
            }

            if ($channel === 'sms') {
                $lead = $leadId ? Lead::query()->find($leadId) : null;
                $sms = app(SmsSender::class)->send($person, $text, $lead, $ref['number'] ?? null);

                return ($sms['status'] ?? '') === 'sent' ? 'confirmation texted' : 'confirmation text not sent ('.($sms['status'] ?? 'failed').')';
            }
        } catch (Throwable $exception) {
            return 'confirmation failed: '.$exception->getMessage();
        }

        return null;
    }

    /** An email subject that is only a stop word ("Unsubscribe", "Re: STOP"). */
    private static function stopSubject(string $subject): bool
    {
        $subject = preg_replace('/^\s*((re|fw|fwd|aw)\s*:\s*)+/i', '', $subject);
        $subject = trim(preg_replace('/\s+/u', ' ', preg_replace("/[^\p{L}\p{N}' ]+/u", ' ', mb_strtolower($subject))));

        return $subject !== '' && in_array($subject, Unsubscribes::stopWords(), true);
    }

    private function note($lead, string $title, string $comment): void
    {
        try {
            $activity = \Webkul\Activity\Models\ActivityProxy::modelClass()::create([
                'type' => 'note',
                'title' => $title,
                'comment' => $comment,
                'is_done' => 1,
                'user_id' => auth()->id() ?: config('calcom.activity_user_id', 1),
            ]);

            $lead->activities()->syncWithoutDetaching([$activity->id]);
            $lead->person?->activities()->syncWithoutDetaching([$activity->id]);
        } catch (Throwable $exception) {
            Log::warning('STOP reply: note not saved.', ['lead_id' => $lead->id ?? null, 'error' => $exception->getMessage()]);
        }
    }
}
