<?php

namespace Webkul\Admin\Support\Ai;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;
use Webkul\Admin\Jobs\HandleCustomerReply;
use Webkul\Admin\Models\Worker;
use Webkul\Admin\Support\Automation\Automation;
use Webkul\Admin\Support\Automation\StaffNotifier;
use Webkul\Admin\Support\Contact\BookingEmail;
use Webkul\Admin\Support\Contact\BookingLinkGuard;
use Webkul\Admin\Support\Contact\CalcomApiException;
use Webkul\Admin\Support\Contact\CalcomBookingLinkService;
use Webkul\Admin\Support\Contact\CalcomBookingSyncService;
use Webkul\Admin\Support\Contact\ContactDataNormalizer;
use Webkul\Admin\Support\Contact\FollowUpService;
use Webkul\Admin\Support\Contact\LeadStageService;
use Webkul\Admin\Support\Contact\LinkRenewer;
use Webkul\Admin\Support\Contact\PipelineEvents;
use Webkul\Admin\Support\Contact\SlotSuggestionService;
use Webkul\Admin\Support\Contact\WorkerAvailability;
use Webkul\Contact\Models\Person;
use Webkul\Lead\Models\Lead;

/**
 * AI replies. A customer writes on Yelp, by email or by text; the AI sends
 * times and books the time the customer picks, with no person in between:
 *
 *   wrote, never offered times   -> times + a booking link (offerFirstTimes)
 *   asks for times, any wording  -> a NEW link with fresh times, the older
 *   ("when are you free?",          link shut off (LinkRenewer), sent on the
 *    "none of these work",          same channel; the follow-up cycle starts
 *    "sorry I was busy")            again from the new link
 *   picks an offered time        -> details the booking page needs? asked for
 *                                   first (ask_details); then "please confirm"
 *                                   with the time and details (confirm_booking)
 *   only the details asked for   -> the same, for the time chosen earlier
 *   says yes to "please confirm" -> booked in Cal.com, confirmation on the same
 *                                   channel (confirmed); a change instead of yes
 *                                   sends "please confirm" again, a plain no goes
 *                                   to a person
 *   anything else                -> a person (Leads > AI reviews), with the
 *   (question, move, cancel,        AI's reading
 *    unsure, ...)
 *
 * AI guard (txn.guard_ai_booking, "AI guard"): while on, the AI sends and books
 * nothing except for the test contacts (calcom.test_person_ids); every message
 * goes to AI reviews with what the AI would have done (a chosen time: Approve).
 *
 * The AI (ReplyClassifier) only classifies; what is sent is always a template
 * (automation.ai.templates) and every channel guard applies. Runs on the queue
 * (HandleCustomerReply) only while the master switch and automation.ai.enabled are on.
 */
final class ReplyBookingEngine
{
    public const CHANNELS = ['yelp' => 'Yelp', 'email' => 'Email', 'sms' => 'Text'];

    /** Pseudo question for the attendee email when the contact has none. */
    public const EMAIL_KEY = 'email';

    public function __construct(
        private ReplyClassifier $classifier,
        private ReplyResponder $responder,
        private CalcomBookingLinkService $links,
        private SlotSuggestionService $slots,
        private StaffNotifier $staff
    ) {}

    /**
     * Called by the three intake paths after a customer message was saved.
     * Never throws: intake must not fail because of this.
     */
    public static function queue(string $channel, ?int $leadId, ?int $personId, string $text, array $ref): void
    {
        try {
            if (! Automation::on('ai') || (! $leadId && ! $personId) || trim($text) === '') {
                return;
            }

            HandleCustomerReply::dispatch(compact('channel', 'leadId', 'personId', 'text', 'ref'))
                ->onConnection('database')
                ->onQueue('default');
        } catch (Throwable $exception) {
            Log::warning('Customer reply not handed to the AI.', ['channel' => $channel, 'error' => $exception->getMessage()]);
        }
    }

    public static function ready(): bool
    {
        try {
            return Schema::hasTable('txn_ai_reviews');
        } catch (Throwable) {
            return false;
        }
    }

    /** One customer message (from HandleCustomerReply). */
    public function handle(array $reply): void
    {
        if (! Automation::on('ai') || ! self::ready()) {
            return;
        }

        $lead = $reply['leadId'] ? Lead::query()->with('person')->find($reply['leadId']) : null;
        $person = $lead?->person ?? ($reply['personId'] ? Person::query()->find($reply['personId']) : null);

        if (! $person) {
            return;
        }

        $link = $this->openLink($lead, $person);

        // No open booking link: the customer wasn't offered times yet (or already
        // booked). Offer times right away, or hand it to an admin.
        if (! $link) {
            if (config('automation.ai.offer_times', true)) {
                PipelineEvents::as('AI reply booking', 'automation', fn () => $this->offerFirstTimes($reply, $lead, $person));
            }

            return;
        }

        $lead ??= $link->lead_id ? Lead::query()->find($link->lead_id) : null;
        $lock = Cache::lock("txn-ai-link-{$link->id}", 120);

        try {
            $lock->block(60);
        } catch (Throwable) {
            $this->review('problem', 'Another reply for this customer was being handled; read this one by hand.', $reply, $link, $lead, $person);

            return;
        }

        try {
            PipelineEvents::as('AI reply booking', 'automation', fn () => $this->process($reply, $this->fresh($link->id), $lead, $person));
        } catch (Throwable $exception) {
            Log::error('AI reply booking failed.', ['link_id' => $link->id, 'error' => $exception->getMessage()]);
            $this->review('problem', 'Unexpected error: '.mb_substr($exception->getMessage(), 0, 200), $reply, $link, $lead, $person);
        } finally {
            $lock->release();
        }
    }

    private function process(array $reply, object $link, ?Lead $lead, Person $person): void
    {
        if ($link->ai_booked_at || $this->isBooked($link)) {
            return;
        }

        $limit = (int) config('automation.ai.daily_limit_per_lead', 5);
        $readToday = DB::table('txn_events')->where('event', 'ai_reply_read')->where('person_id', $person->id)->where('occurred_at', '>=', now()->startOfDay())->count();

        if ($readToday >= $limit) {
            $this->review('problem', "Daily AI limit reached ({$limit} messages today); read by hand.", $reply, $link, $lead, $person);

            return;
        }

        $times = $this->openTimes($link);
        // Waiting for a yes: the customer may also correct any detail, not only the missing ones.
        $pending = $link->ai_confirm_sent_at && $link->ai_pending_slot ? $link->ai_pending_slot : null;
        $needed = $pending ? $this->allDetails($link, $person) : $this->neededDetails($link, $person);
        $numbered = [];

        foreach ($times as $i => $slot) {
            $numbered[$i + 1] = PipelineEvents::slotLabel($slot, $link->timezone);
        }

        $summary = $pending ? 'Time: '.PipelineEvents::slotLabel($pending, $link->timezone)."\n".implode("\n", $this->confirmLines($link, $person)) : null;
        $result = $this->classifier->classify($reply['text'], $numbered, $needed, $summary);
        $chosen = $result['choice'] ? $times[$result['choice'] - 1] : null;

        PipelineEvents::record('ai_reply_read', 'AI read the '.self::CHANNELS[$reply['channel']].' reply from '.PipelineEvents::name($person).': '.$this->describe($result, $link), [
            'channel' => $reply['channel'], 'text' => mb_substr($reply['text'], 0, 500), 'result' => $result, 'chosen' => $chosen, 'link_id' => $link->id,
        ], $lead, $person);

        if ($result['intent'] === 'error') {
            $this->review('problem', 'The AI could not read the message: '.mb_substr((string) ($result['error'] ?? ''), 0, 200), $reply, $link, $lead, $person, $result);

            return;
        }

        // Details given in the reply are kept even when the rest goes to an admin.
        $this->saveAnswers($link, $result['fields']);
        $confident = $result['confidence'] >= (float) config('automation.ai.min_confidence', 0.8);

        if (! $confident) {
            $this->review('problem', "The AI is not sure what the customer means (confidence {$result['confidence']}).", $reply, $link, $lead, $person, $result, $chosen);

            return;
        }

        // The AI sends times and books a chosen time. Everything else is for a person.
        // A yes, or the same time named again with no detail changed ("yes, 11 works").
        if ($pending && ($result['intent'] === 'confirm' || ($result['intent'] === 'pick' && $chosen === $pending && ! $result['fields']))) {
            $this->confirmed($pending, $reply, $this->fresh($link->id), $lead, $person, $result);

            return;
        }

        if ($result['intent'] === 'wants_times') {
            $this->sendFreshTimes($reply, $link, $lead, $person, $result);

            return;
        }

        if ($result['intent'] === 'pick' && $chosen !== null) {
            $this->chose($chosen, $reply, $this->fresh($link->id), $lead, $person, $result);

            return;
        }

        // Only details (asked for, or a correction): go on with the time chosen earlier.
        if ($result['intent'] === 'details' && $link->ai_pending_slot) {
            $this->chose($link->ai_pending_slot, $reply, $this->fresh($link->id), $lead, $person, $result);

            return;
        }

        $this->review('problem', match ($result['intent']) {
            'question' => 'The customer asked a question.',
            'reschedule' => 'The customer wants to reschedule.',
            'cancel' => 'The customer wants to cancel.',
            'details' => 'The customer sent details.',
            default => 'The message needs a person.',
        }, $reply, $link, $lead, $person, $result, $link->ai_pending_slot ?: null);
    }

    /** While the AI guard is on, the AI acts only for the test contacts. */
    public static function aiMayAct(Person $person): bool
    {
        return ! config('txn.guard_ai_booking', true)
            || in_array((int) $person->id, array_map('intval', (array) config('calcom.test_person_ids', [])), true);
    }

    /**
     * The customer asked for times: a new link with fresh times (the older one
     * shut off), sent on the same channel, and the follow-up cycle starts
     * again from the new link. With the AI guard on (not a test contact):
     * nothing is sent; an admin gets it in AI reviews.
     */
    private function sendFreshTimes(array $reply, ?object $link, ?Lead $lead, Person $person, array $result): void
    {
        if (! self::aiMayAct($person)) {
            $this->review('problem', 'The customer asked for times. The AI guard is on, so nothing was sent: the AI would have sent 3 fresh times and a new booking link.', $reply, $link, $lead, $person, $result);

            return;
        }

        $lead ??= $link && $link->lead_id ? Lead::query()->find($link->lead_id) : $person->leads()->orderByDesc('leads.id')->first();

        if (! BookingLinkGuard::allows($person)) {
            $this->review('problem', 'The customer asked for times, but the Cal.com guard is on and this is not a test contact, so no link could be made.', $reply, $link, $lead, $person, $result);

            return;
        }

        $renewed = app(LinkRenewer::class)->renew($person, $lead, 'the customer asked for times');

        if ($renewed['status'] !== 'ok') {
            $this->review('problem', 'The customer asked for times, but no new times could be offered: '.($renewed['reason'] ?? $renewed['status']).'.', $reply, $link, $lead, $person, $result);

            return;
        }

        $newLink = $this->fresh((int) $renewed['link_id']);
        $list = self::numberedList(array_map(fn ($slot) => PipelineEvents::slotLabel($slot, $newLink->timezone), array_keys($renewed['times'])));
        $sent = $this->responder->send($reply['channel'], $reply['ref'], $this->template('new_times', $person, $newLink, ['times' => $list, 'link' => $renewed['url']]), $person, $lead);

        PipelineEvents::record('ai_new_times', 'Sent '.PipelineEvents::name($person).' new times after they asked: '.PipelineEvents::slotsText($renewed['times'], $newLink->timezone)." ({$sent['status']})", [
            'times' => $renewed['times'], 'send' => $sent, 'url' => $renewed['url'], 'link_id' => $newLink->id,
        ], $lead, $person);

        if (($sent['status'] ?? null) !== 'sent') {
            return;
        }

        try {
            app(LeadStageService::class)->linkSent($person, $lead);
        } catch (Throwable $exception) {
            Log::error('New times sent, but the lead could not be moved to Contacted.', ['person_id' => $person->id, 'error' => $exception->getMessage()]);
        }

        // The follow-up cycle starts again from the new link (reminder, final, ...).
        // Like any link, only when the contact has an email address the follow-ups may use.
        $email = BookingLinkGuard::recipientFor($person);

        if ($email) {
            try {
                app(FollowUpService::class)->start($person, $lead, $email, $renewed['url']);
            } catch (Throwable $exception) {
                Log::error('New times sent, but the follow-ups could not be restarted.', ['person_id' => $person->id, 'error' => $exception->getMessage()]);
            }
        }
    }

    /**
     * The customer chose $slot: the AI books it, with no person in between.
     * Details the booking page needs are asked for first (template ask_details,
     * at most max_detail_asks times); then the customer is asked to confirm the
     * time and details (template confirm_booking) and it is booked when they
     * say yes (confirmed). Setting automation.ai.confirm_before_booking off:
     * booked at once. A time taken since it was offered gets fresh times in a
     * new link. With the AI guard on (not a test contact): nothing is sent or
     * booked; an admin approves it in AI reviews.
     */
    private function chose(string $slot, array $reply, object $link, ?Lead $lead, Person $person, array $result): void
    {
        if (! self::aiMayAct($person)) {
            DB::table('calcom_booking_links')->where('id', $link->id)->update(['ai_pending_slot' => $slot, 'updated_at' => now()]);
            $this->review('booking', 'The customer chose '.PipelineEvents::slotLabel($slot, $link->timezone).'. The AI guard is on, so nothing was booked or sent: approve to book it.', $reply, $link, $lead, $person, $result, $slot);

            return;
        }

        if (! $this->slotFree($link, $slot)) {
            // Taken since it was offered: fresh times in a new link.
            $this->sendFreshTimes($reply, $link, $lead, $person, $result);

            return;
        }

        $missing = array_diff_key($this->neededDetails($link, $person), $this->answers($link));

        if ($missing) {
            if ((int) $link->ai_detail_asks >= (int) config('automation.ai.max_detail_asks', 2)) {
                $this->review('problem', 'Details are still missing after asking '.$link->ai_detail_asks.' times: '.implode(', ', $missing).'.', $reply, $link, $lead, $person, $result, $slot);

                return;
            }

            DB::table('calcom_booking_links')->where('id', $link->id)->update(['ai_pending_slot' => $slot, 'ai_confirm_sent_at' => null, 'ai_detail_asks' => (int) $link->ai_detail_asks + 1, 'updated_at' => now()]);

            $text = $this->template('ask_details', $person, $link, ['time' => PipelineEvents::slotLabel($slot, $link->timezone), 'fields' => self::joinWords(array_values($missing))]);
            $sent = $this->responder->send($reply['channel'], $reply['ref'], $text, $person, $lead);

            PipelineEvents::record('ai_details_asked', 'Asked '.PipelineEvents::name($person).' for '.self::joinWords(array_values($missing)).' before booking '.PipelineEvents::slotLabel($slot, $link->timezone)." ({$sent['status']})", [
                'slot' => $slot, 'missing' => array_keys($missing), 'send' => $sent,
            ], $lead, $person);

            return;
        }

        if (config('automation.ai.confirm_before_booking', true)) {
            $this->askConfirm($slot, $reply, $link, $lead, $person);

            return;
        }

        $booked = $this->book($link, $slot, $person, $lead, $reply['channel'], $reply['ref']);

        if (! $booked['ok']) {
            $this->review('problem', $booked['reason'], $reply, $link, $lead, $person, $result, $slot);
        }
    }

    /** "Please confirm": the chosen time and the details the booking will use; booked only on a yes. */
    private function askConfirm(string $slot, array $reply, object $link, ?Lead $lead, Person $person): void
    {
        DB::table('calcom_booking_links')->where('id', $link->id)->update(['ai_pending_slot' => $slot, 'ai_confirm_sent_at' => now(), 'updated_at' => now()]);

        $label = PipelineEvents::slotLabel($slot, $link->timezone);
        $lines = $this->confirmLines($link, $person);
        $details = $lines ? implode('; ', $lines).'.' : '';
        $sent = $this->responder->send($reply['channel'], $reply['ref'], $this->template('confirm_booking', $person, $link, ['time' => $label, 'details' => $details]), $person, $lead);

        PipelineEvents::record('ai_confirm_asked', 'Asked '.PipelineEvents::name($person)." to confirm {$label}".($details !== '' ? " ({$details})" : '')." before booking ({$sent['status']})", [
            'slot' => $slot, 'details' => $lines, 'send' => $sent,
        ], $lead, $person);
    }

    /** The customer said yes to "please confirm": book $slot (if still free), confirmation on the same channel. */
    private function confirmed(string $slot, array $reply, object $link, ?Lead $lead, Person $person, array $result): void
    {
        if (! self::aiMayAct($person)) {
            $this->review('booking', 'The customer confirmed '.PipelineEvents::slotLabel($slot, $link->timezone).'. The AI guard is on, so nothing was booked: approve to book it.', $reply, $link, $lead, $person, $result, $slot);

            return;
        }

        if (! $this->slotFree($link, $slot)) {
            // Taken between "please confirm" and the yes: fresh times in a new link.
            $this->sendFreshTimes($reply, $link, $lead, $person, $result);

            return;
        }

        $booked = $this->book($link, $slot, $person, $lead, $reply['channel'], $reply['ref']);

        if (! $booked['ok']) {
            $this->review('problem', $booked['reason'], $reply, $link, $lead, $person, $result, $slot);
        }
    }

    /**
     * Books $slot in Cal.com for the customer, syncs it into Krayin at once
     * (the webhook later finds it unchanged), closes the other times on the
     * link and sends the confirmation. Used for auto-booking and for an
     * admin's Approve.
     *
     * @return array{ok: bool, reason: string}
     */
    public function book(object $link, string $slot, Person $person, ?Lead $lead, string $channel, array $ref): array
    {
        $link = $this->fresh($link->id);

        if ($link->ai_booked_at || $this->isBooked($link)) {
            return ['ok' => false, 'reason' => 'This link is already booked.'];
        }

        if (! BookingLinkGuard::allows($person)) {
            return ['ok' => false, 'reason' => 'The Cal.com guard is on and this is not a test contact.'];
        }

        if (! $this->slotFree($link, $slot)) {
            return ['ok' => false, 'reason' => PipelineEvents::slotLabel($slot, $link->timezone).' is no longer free.'];
        }

        $answers = $this->answers($link);
        $email = BookingLinkGuard::recipientFor($person) ?? (BookingLinkGuard::on() ? null : ($answers[self::EMAIL_KEY] ?? null));

        if (! $email) {
            return ['ok' => false, 'reason' => BookingLinkGuard::on() ? 'The Cal.com guard is on and the contact has no test recipient address.' : 'The contact has no email address for the booking.'];
        }

        $missing = array_diff_key($this->neededDetails($link, $person), $answers);

        if ($missing) {
            return ['ok' => false, 'reason' => 'Details still missing: '.implode(', ', $missing).'.'];
        }

        try {
            $questions = $this->questions($link);
        } catch (Throwable $exception) {
            return ['ok' => false, 'reason' => 'Could not read the booking page questions from Cal.com: '.mb_substr($exception->getMessage(), 0, 200)];
        }

        $calcomAnswers = array_intersect_key($answers, $questions);
        $calcomAnswers += $this->storedAnswers($link, $person, $calcomAnswers);

        try {
            $uid = $this->links->createBooking($link, $slot, trim((string) $person->name) ?: 'Customer', $email, $calcomAnswers);
        } catch (CalcomApiException $exception) {
            return ['ok' => false, 'reason' => 'Cal.com refused the booking: '.mb_substr($exception->getMessage(), 0, 200)];
        }

        DB::table('calcom_booking_links')->where('id', $link->id)->update(['ai_booked_at' => now(), 'ai_pending_slot' => $slot, 'updated_at' => now()]);
        $workers = json_decode((string) $link->slot_workers, true) ?: [];

        // The customer can't book a second visit from the link they still have.
        try {
            $this->links->updateSlots((int) $link->id, [$slot => (int) ($workers[$slot] ?? 0)], $link->timezone);
        } catch (Throwable $exception) {
            Log::warning('Booked from a reply, but the other times stay open on the link.', ['link_id' => $link->id, 'error' => $exception->getMessage()]);
        }

        try {
            $sync = app(CalcomBookingSyncService::class);
            $sync->upsert($sync->fetchBooking($uid));
        } catch (Throwable $exception) {
            Log::warning('Booked from a reply; the booking syncs with the next Cal.com sync.', ['uid' => $uid, 'error' => $exception->getMessage()]);
        }

        $label = PipelineEvents::slotLabel($slot, $link->timezone);
        $sent = $this->responder->send($channel, $ref, $this->template('confirmed', $person, $link, ['time' => $label]), $person, $lead);

        PipelineEvents::record('ai_booked', 'Booked '.PipelineEvents::name($person)." for {$label} from their reply ({$channel}); confirmation {$sent['status']}", [
            'uid' => $uid, 'slot' => $slot, 'worker_id' => $workers[$slot] ?? null, 'send' => $sent,
        ], $lead, $person);

        return ['ok' => true, 'reason' => "Booked {$label}"];
    }

    /**
     * NOT USED since 2026-12-02: new times now always come in a new link
     * (sendFreshTimes / LinkRenewer). Kept for reference.
     * New set of times on the same link (counted as a round unless the chosen time was taken).
     */
    private function newRound(array $reply, object $link, ?Lead $lead, Person $person, bool $counts, array $result, string $prefix = ''): void
    {
        $max = (int) config('automation.ai.max_rounds', 3);

        if ($counts && (int) $link->ai_round >= $max) {
            $this->review('problem', "None of the times work, and all {$max} sets of times were offered.", $reply, $link, $lead, $person, $result);

            return;
        }

        $offered = array_values(array_unique(array_merge(json_decode((string) ($link->ai_offered ?? '[]'), true) ?: [], array_keys(json_decode((string) $link->slot_workers, true) ?: []))));
        $want = (int) config('slot_finder.slots_to_offer', 3);
        $before = config('slot_finder.slots_to_offer');

        try {
            // Ask for enough times to still have $want after leaving out the ones offered before.
            config(['slot_finder.slots_to_offer' => $want + count($offered)]);
            $suggested = $this->slots->suggestForPerson($person, null, CarbonImmutable::now($link->timezone));
        } catch (Throwable $exception) {
            $suggested = ['status' => 'ERROR', 'error' => $exception->getMessage()];
        } finally {
            config(['slot_finder.slots_to_offer' => $before]);
        }

        $new = collect($suggested['options'] ?? [])
            ->reject(fn ($option) => in_array($option['value'], $offered, true))
            ->take($want)
            ->mapWithKeys(fn ($option) => [$option['value'] => (int) $option['worker_id']])
            ->all();

        // Numbered in date order: a reply "2" is read against openTimes(), which is in date order.
        ksort($new);

        if (($suggested['status'] ?? null) !== SlotSuggestionService::OK || ! $new) {
            $this->review('problem', 'The customer needs other times, but no new free times were found ('.($suggested['status'] ?? 'error').').', $reply, $link, $lead, $person, $result);

            return;
        }

        try {
            $this->links->updateSlots((int) $link->id, $new, $link->timezone);
        } catch (Throwable $exception) {
            $this->review('problem', 'Could not put the new times on the booking link: '.mb_substr($exception->getMessage(), 0, 200), $reply, $link, $lead, $person, $result);

            return;
        }

        $round = (int) $link->ai_round + ($counts ? 1 : 0);
        DB::table('calcom_booking_links')->where('id', $link->id)->update([
            'ai_offered' => json_encode(array_values(array_unique(array_merge($offered, array_keys($new))))),
            'ai_round' => $round,
            'ai_pending_slot' => null,
            'updated_at' => now(),
        ]);

        $list = self::numberedList(array_map(fn ($slot) => PipelineEvents::slotLabel($slot, $link->timezone), array_keys($new)));
        $sent = $this->responder->send($reply['channel'], $reply['ref'], $prefix.$this->template('new_times', $person, $this->fresh($link->id), ['times' => $list]), $person, $lead);

        PipelineEvents::record('ai_new_times', 'Offered '.PipelineEvents::name($person).' new times'.($counts ? " (set {$round} of {$max})" : ' (the chosen time was taken)').': '.PipelineEvents::slotsText($new, $link->timezone)." ({$sent['status']})", [
            'times' => $new, 'round' => $round, 'send' => $sent,
        ], $lead, $person);
    }

    // =========================================================================
    // Human review (sidebar: Human Review Needed; table txn_ai_reviews)
    // =========================================================================

    public function review(string $kind, string $reason, array $reply, ?object $link, ?Lead $lead, Person $person, array $result = [], ?string $slot = null): int
    {
        $workers = $link ? (json_decode((string) $link->slot_workers, true) ?: []) : [];

        $id = (int) DB::table('txn_ai_reviews')->insertGetId([
            'lead_id' => $lead?->id,
            'person_id' => $person->id,
            'link_id' => $link?->id,
            'channel' => $reply['channel'],
            'channel_ref' => json_encode($reply['ref'] ?? []),
            'customer_text' => mb_substr((string) $reply['text'], 0, 5000),
            'ai_result' => $result ? json_encode($result) : null,
            'proposed_slot' => $slot,
            'proposed_worker_id' => $slot ? ($workers[$slot] ?? null) : null,
            'proposed_fields' => $link ? json_encode($this->answers($link)) : null,
            'kind' => $kind,
            'reason' => mb_substr($reason, 0, 300),
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        PipelineEvents::record('ai_review_created', 'Sent to Human Review Needed: '.PipelineEvents::name($person).' — '.$reason, ['review_id' => $id, 'kind' => $kind, 'slot' => $slot], $lead, $person);

        $this->staff->notify('ai_review_needed', 'Lead to review: '.PipelineEvents::name($person),
            "A lead needs to be reviewed by a person (Human Review Needed).\n\nReason: {$reason}\nMessage: ".mb_strimwidth((string) $reply['text'], 0, 500, '…')
            ."\n\nOpen: ".route('admin.leads.ai_reviews'), $lead, $person);

        return $id;
    }

    /**
     * Admin decision on a review. Approve books $slot (the proposed one, or
     * another time of the link chosen by the admin) with $fields (details the
     * admin checked or typed) and sends the confirmation.
     *
     * @return array{ok: bool, message: string}
     */
    public function decide(int $reviewId, string $decision, ?int $userId, ?string $slot = null, array $fields = []): array
    {
        $review = DB::table('txn_ai_reviews')->find($reviewId);

        if (! $review || $review->status !== 'pending') {
            return ['ok' => false, 'message' => 'This review was already handled.'];
        }

        $person = Person::query()->find($review->person_id);
        $lead = $review->lead_id ? Lead::query()->find($review->lead_id) : null;
        $close = function (string $status, string $result) use ($reviewId, $userId, $lead, $person) {
            DB::table('txn_ai_reviews')->where('id', $reviewId)->update(['status' => $status, 'decided_by' => $userId, 'decided_at' => now(), 'result' => mb_substr($result, 0, 300), 'updated_at' => now()]);
            PipelineEvents::record('ai_review_decided', "Human review {$status}: {$result}", ['review_id' => $reviewId], $lead, $person);
        };

        if ($decision === 'reject') {
            $close('rejected', 'Handled by staff, nothing booked.');

            return ['ok' => true, 'message' => 'Marked as handled. Nothing was booked.'];
        }

        if (! $person || ! $review->link_id || ! ($link = $this->fresh((int) $review->link_id))) {
            return ['ok' => false, 'message' => 'The contact or booking link no longer exists.'];
        }

        $slot = $slot ?: $review->proposed_slot ?: $link->ai_pending_slot;

        if (! $slot || ! array_key_exists($slot, json_decode((string) $link->slot_workers, true) ?: [])) {
            return ['ok' => false, 'message' => 'Choose one of the times on the booking link.'];
        }

        if ($fields) {
            $this->saveAnswers($link, $fields);
        }

        $lock = Cache::lock("txn-ai-link-{$link->id}", 120);

        if (! $lock->get()) {
            return ['ok' => false, 'message' => 'A reply for this customer is being handled right now. Try again in a minute.'];
        }

        try {
            $booked = $this->book($link, $slot, $person, $lead, $review->channel, json_decode((string) $review->channel_ref, true) ?: []);
        } finally {
            $lock->release();
        }

        if (! $booked['ok']) {
            return ['ok' => false, 'message' => $booked['reason']];
        }

        $close('approved', $booked['reason']);

        return ['ok' => true, 'message' => $booked['reason'].'. The customer got the confirmation.'];
    }

    // =========================================================================
    // Link state
    // =========================================================================

    /** The newest booking link for the lead (or the contact), if it is not booked yet. */
    /**
     * A customer wrote before being offered times: offer some now on the same
     * channel (template first_times), with a booking link they can use too.
     * Not for a booked visit (staff read it in the inbox), a closed lead, or roof
     * replacement (the roof report comes first). If no times can be offered,
     * an admin reads it (Leads > AI reviews).
     */
    private function offerFirstTimes(array $reply, ?Lead $lead, Person $person): void
    {
        $lead ??= $person->leads()->orderByDesc('leads.id')->first();

        // A booked visit: the message is about it ("thanks", move, cancel). Staff
        // read it in the inbox as before (it shows there as unread); no new times.
        if ($this->hasUpcomingVisit($person)) {
            return;
        }

        $stage = $lead ? DB::table('lead_pipeline_stages')->where('id', $lead->lead_pipeline_stage_id)->value('code') : null;

        if (in_array($stage, ['won', 'lost'], true)) {
            return;
        }

        $category = $lead ? app(BookingEmail::class)->serviceCategory($lead) : null;
        $flow = collect((array) config('lead_triage.services', []))->first(fn ($rule) => mb_strtolower((string) ($rule['category'] ?? '')) === mb_strtolower((string) $category))['flow'] ?? 'standard';

        if ($flow === 'roof_report') {
            $this->review('problem', 'Roof replacement: the roof report comes before times are offered. Read it by hand.', $reply, null, $lead, $person);

            return;
        }

        if (! self::aiMayAct($person)) {
            $this->review('problem', 'The customer wrote before being offered times. The AI guard is on, so nothing was sent: the AI would have sent times and a booking link.', $reply, null, $lead, $person);

            return;
        }

        if (! BookingLinkGuard::allows($person)) {
            PipelineEvents::record('automation_blocked', 'No times offered to '.PipelineEvents::name($person).' after their message: the Cal.com guard is on and this is not a test contact', ['channel' => $reply['channel']], $lead, $person);

            return;
        }

        $offer = app(\Webkul\Admin\Support\Contact\BookingLinkSender::class)->offerTimes($person, $lead);

        if ($offer['status'] !== 'ok') {
            $this->review('problem', 'The customer wrote before being offered times, and no times could be offered: '.$offer['reason'].'.', $reply, null, $lead, $person);

            return;
        }

        $link = $this->fresh((int) $offer['link_id']);
        DB::table('calcom_booking_links')->where('id', $link->id)->update(['ai_offered' => json_encode(array_keys($offer['times'])), 'updated_at' => now()]);

        $list = self::numberedList(array_map(fn ($slot) => PipelineEvents::slotLabel($slot, $link->timezone), array_keys($offer['times'])));
        $sent = $this->responder->send($reply['channel'], $reply['ref'], $this->template('first_times', $person, $link, ['times' => $list, 'link' => $offer['url']]), $person, $lead);

        PipelineEvents::record('ai_new_times', 'Offered '.PipelineEvents::name($person).' times after their first message: '.PipelineEvents::slotsText($offer['times'], $link->timezone)." ({$sent['status']})", [
            'times' => $offer['times'], 'round' => 0, 'send' => $sent, 'url' => $offer['url'],
        ], $lead, $person);

        if (($sent['status'] ?? null) === 'sent') {
            try {
                app(\Webkul\Admin\Support\Contact\LeadStageService::class)->linkSent($person, $lead);
            } catch (Throwable $exception) {
                Log::error('Times offered, but the lead could not be moved to Contacted.', ['person_id' => $person->id, 'error' => $exception->getMessage()]);
            }
        }
    }

    /** A visit of this contact still ahead and not cancelled or done. */
    private function hasUpcomingVisit(Person $person): bool
    {
        return DB::table('activities')
            ->join('person_activities', 'person_activities.activity_id', '=', 'activities.id')
            ->where('person_activities.person_id', $person->id)
            ->where('activities.type', 'meeting')
            ->where('activities.is_done', 0)
            ->where('activities.schedule_from', '>=', CarbonImmutable::now(config('slot_finder.timezone'))->format('Y-m-d H:i:s'))
            ->exists();
    }

    public function openLink(?Lead $lead, Person $person): ?object
    {
        $link = DB::table('calcom_booking_links')
            ->where(fn ($q) => $lead ? $q->where('lead_id', $lead->id)->orWhere(fn ($q) => $q->whereNull('lead_id')->where('person_id', $person->id)) : $q->where('person_id', $person->id))
            ->orderByDesc('id')
            ->first();

        return $link && ! $link->ai_booked_at && ! $this->isBooked($link) ? $link : null;
    }

    private function fresh(int $id): object
    {
        return DB::table('calcom_booking_links')->find($id);
    }

    /** A booking of this link already synced into Krayin (not cancelled). */
    private function isBooked(object $link): bool
    {
        return DB::table('activities')
            ->where('type', 'meeting')
            ->where('is_done', 0)
            ->where('additional->calcom->event_type_id', (int) $link->event_type_id)
            ->exists();
    }

    /** The link's times that are still ahead (minimum notice), sorted. */
    public function openTimes(object $link): array
    {
        $earliest = CarbonImmutable::now()->addMinutes((int) config('slot_finder.min_notice_minutes', 0));

        return collect(array_keys(json_decode((string) $link->slot_workers, true) ?: []))
            ->filter(fn ($slot) => CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $slot, $link->timezone)->greaterThan($earliest))
            ->sort()
            ->values()
            ->all();
    }

    /** Free for its worker in Krayin (active worker, no open visit at that hour) and still ahead. */
    private function slotFree(object $link, string $slot): bool
    {
        if (! in_array($slot, $this->openTimes($link), true)) {
            return false;
        }

        $workerId = (int) ((json_decode((string) $link->slot_workers, true) ?: [])[$slot] ?? 0);

        return app(WorkerAvailability::class)->slotFree($workerId, CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $slot, $link->timezone));
    }

    /** Cal.com booking questions of the link (slug => label), cached for a day. */
    private function questions(object $link): array
    {
        return Cache::remember("txn-ai-questions-{$link->id}", now()->addDay(), fn () => $this->links->bookingQuestions($link));
    }

    /**
     * Details still to collect: the link's questions with no usable stored
     * value, plus an email when the contact has none. key => label.
     */
    public function neededDetails(object $link, Person $person): array
    {
        try {
            $questions = $this->questions($link);
        } catch (Throwable) {
            $questions = [];
        }

        $needed = array_diff_key($questions, $this->storedAnswers($link, $person, []));

        if (! BookingLinkGuard::personEmails($person)) {
            $needed[self::EMAIL_KEY] = 'email address';
        }

        return array_map(fn ($label) => mb_strtolower($label), $needed);
    }

    /** Every detail the booking will send (key => label), so a customer can correct any of them. */
    private function allDetails(object $link, Person $person): array
    {
        try {
            $questions = $this->questions($link);
        } catch (Throwable) {
            $questions = [];
        }

        if (! BookingLinkGuard::personEmails($person) || isset($this->answers($link)[self::EMAIL_KEY])) {
            $questions[self::EMAIL_KEY] = 'email address';
        }

        return array_map(fn ($label) => mb_strtolower($label), $questions);
    }

    /** "Label: value" for each detail the booking will send (the customer's answers win over stored ones). */
    private function confirmLines(object $link, Person $person): array
    {
        try {
            $questions = $this->questions($link);
        } catch (Throwable) {
            $questions = [];
        }

        $answers = $this->answers($link);
        $values = array_intersect_key($answers, $questions) + $this->storedAnswers($link, $person, []);
        $lines = [];

        foreach ($questions as $key => $label) {
            if (($value = trim((string) ($values[$key] ?? ''))) !== '') {
                $lines[] = $label.': '.(str_ends_with($key, '_phone') ? self::phoneText($value) : $value);
            }
        }

        if (! empty($answers[self::EMAIL_KEY])) {
            $lines[] = 'Email: '.$answers[self::EMAIL_KEY];
        }

        return $lines;
    }

    /** "+17135550122" -> "(713) 555-0122"; anything else as it is. */
    public static function phoneText(string $phone): string
    {
        return preg_match('/^\+1(\d{3})(\d{3})(\d{4})$/', $phone, $m) ? "({$m[1]}) {$m[2]}-{$m[3]}" : $phone;
    }

    /**
     * Answers taken from the contact itself for questions whose stored value
     * is usable now (e.g. staff fixed the address after the link was made).
     */
    private function storedAnswers(object $link, Person $person, array $except): array
    {
        try {
            $questions = $this->questions($link);
        } catch (Throwable) {
            return [];
        }

        $plan = $this->links->addressPlan($person);
        $attributes = collect(\Webkul\Admin\Support\Contact\PersonGridColumnPreferences::customAttributes())->keyBy(fn ($attribute) => (int) $attribute->id);
        $stored = [];

        foreach (array_keys(array_diff_key($questions, $except)) as $slug) {
            if (str_ends_with($slug, '_phone')) {
                $phone = $plan['ask_phone'] ? null : ContactDataNormalizer::phone(data_get($person->contact_numbers, '0.value'));
                $phone && $stored[$slug] = $phone;

                continue;
            }

            if (preg_match('/_field_(\d+)$/', $slug, $match) && ($attribute = $attributes[(int) $match[1]] ?? null)) {
                $value = trim((string) $person->getCustomAttributeValue($attribute));
                $isAddress = in_array($attribute->code, ['csv_address', 'csv_city', 'csv_state_province', 'csv_postal_code'], true);

                if ($value !== '' && (! $isAddress || $plan['has_street'])) {
                    $stored[$slug] = $value;
                }
            }
        }

        return $stored;
    }

    private function answers(object $link): array
    {
        return json_decode((string) ($this->fresh($link->id)->ai_answers ?? '[]'), true) ?: [];
    }

    /** Keeps valid details from a reply on the link (phone as +1..., email checked). */
    private function saveAnswers(object $link, array $fields): array
    {
        $answers = $this->answers($link);

        foreach ($fields as $key => $value) {
            $value = match (true) {
                str_ends_with($key, '_phone') => ContactDataNormalizer::phone($value),
                $key === self::EMAIL_KEY => ContactDataNormalizer::email($value),
                default => trim((string) $value) ?: null,
            };

            if ($value !== null) {
                $answers[$key] = $value;
            }
        }

        DB::table('calcom_booking_links')->where('id', $link->id)->update(['ai_answers' => json_encode($answers, JSON_UNESCAPED_UNICODE), 'updated_at' => now()]);

        return $answers;
    }

    // =========================================================================
    // Texts
    // =========================================================================

    /**
     * A customer message from automation.ai.templates.{$name}, or the lead's
     * service-specific wording when there is one (ServiceTemplates::ai).
     */
    private function template(string $name, Person $person, object $link, array $vars): string
    {
        $first = trim(strtok(trim((string) $person->name), ' ') ?: '');
        $lead = ! empty($link->lead_id) ? Lead::query()->find($link->lead_id) : null;
        $category = $lead ? app(BookingEmail::class)->serviceCategory($lead) : null;

        return trim((string) preg_replace('/ {2,}/', ' ', BookingEmail::fill(\Webkul\Admin\Support\Contact\ServiceTemplates::ai($name, $category), $vars + [
            'first_name' => $first !== '' ? ucfirst(mb_strtolower($first)) : 'there',
            'time' => '',
            'times' => '',
            'fields' => '',
            'details' => '',
            'link' => (string) DB::table('txn_follow_ups')->where('booking_link_id', $link->id)->orderByDesc('id')->value('booking_url'),
            'company' => (string) config('lead_messages.company'),
            'rep_name' => (string) config('lead_messages.rep_name'),
            'rep_cell' => (string) config('lead_messages.rep_cell'),
        ])));
    }

    /** ["Tue 9 AM", "Wed 1 PM"] -> "1) Tue 9 AM, 2) Wed 1 PM". */
    public static function numberedList(array $labels): string
    {
        return collect(array_values($labels))->map(fn ($label, $i) => ($i + 1).") {$label}")->implode(', ');
    }

    /** ["address", "phone", "email"] -> "address, phone and email". */
    public static function joinWords(array $words): string
    {
        $last = array_pop($words);

        return $words ? implode(', ', $words)." and {$last}" : (string) $last;
    }

    private function describe(array $result, object $link): string
    {
        return match ($result['intent']) {
            'error' => 'could not read it',
            'pick' => 'chose time '.$result['choice']." (confidence {$result['confidence']})",
            'confirm' => "confirmed the booking (confidence {$result['confidence']})",
            default => "{$result['intent']} (confidence {$result['confidence']})",
        }.($result['fields'] ? '; gave '.implode(', ', array_keys($result['fields'])) : '');
    }
}
