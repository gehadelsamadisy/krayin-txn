<?php

namespace Webkul\Admin\Support\Automation;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;
use Webkul\Admin\Support\Contact\BookingEmail;
use Webkul\Admin\Support\Contact\BookingLinkGuard;
use Webkul\Admin\Support\Contact\PipelineEvents;
use Webkul\Admin\Support\Contact\SmsSender;
use Webkul\Admin\Support\Contact\YelpReplySender;
use Webkul\Contact\Models\Person;
use Webkul\Lead\Models\Lead;

/**
 * "We're coming" reminder: a message to the customer a set time before the
 * visit (default 24 h), only for a visit booked well ahead (default more than
 * 48 h before it starts), so a visit booked for tomorrow doesn't get a
 * reminder right after its confirmation.
 *
 * Planned as an entry in txn_scheduled_messages (kind visit_reminder, with
 * activity_id; Scheduled Follow Ups) and sent by the same queue job as the
 * follow-ups (MessageScheduler::run). Booked → planned; moved → re-planned
 * for the new time; cancelled → cancelled. Before sending it checks again
 * that the visit is still open and still ahead.
 *
 * Channels like the booking confirmation: Yelp chat for Yelp leads (when
 * automatic Yelp replies are on), otherwise email; plus a text when the SMS
 * engine's "Visit reminder text" is on. The guards apply. Wording on
 * Settings > TXN Settings > Emails ("Visit reminder").
 *
 * When the visit was booked: Cal.com's createdAt (additional.calcom.created_at),
 * or additional.txn.booked_at for a Krayin-only booking, else when Krayin
 * saved the visit (activities.created_at).
 */
final class VisitReminder
{
    public const KIND = 'visit_reminder';

    /** Only upcoming visits this close are looked at when the settings change. */
    private const SYNC_DAYS = 90;

    public function __construct(private MessageScheduler $scheduler) {}

    /** Switched on: the email or the text rule (each needs its engine on). */
    public static function enabled(): bool
    {
        return Automation::rule('email.visit_reminder') || Automation::rule('sms.visit_reminder');
    }

    public static function ready(): bool
    {
        static $ready = null;

        return $ready ??= MessageScheduler::ready() && Schema::hasColumn('txn_scheduled_messages', 'activity_id');
    }

    /** txn.booking.changed (Cal.com sync, Krayin booking) and Krayin-only moves and cancellations. Never throws. */
    public function bookingChanged(string $event, $activity): void
    {
        try {
            if (! self::ready() || ! $activity) {
                return;
            }

            match ($event) {
                'booked', 'rescheduled' => $this->plan($activity, $event === 'rescheduled'),
                'cancelled' => $this->cancelFor((int) $activity->id, 'The visit was cancelled'),
                default => null,
            };
        } catch (Throwable $exception) {
            Log::error('Visit reminder could not be planned.', ['activity_id' => $activity->id ?? null, 'error' => $exception->getMessage()]);
        }
    }

    /** (Re)plans the reminder for this visit. Returns the new entry's id, or null when none is due. */
    public function plan($activity, bool $moved = false, bool $logSkip = true): ?int
    {
        $activity = DB::table('activities')->find((int) $activity->id);

        if (! $activity) {
            return null;
        }

        $this->cancelFor((int) $activity->id, $moved ? 'The visit was moved; planned again for the new time' : 'Planned again');

        if (! self::enabled() || $activity->type !== 'meeting' || $activity->is_done || ! $activity->schedule_from) {
            return null;
        }

        [$person, $lead] = $this->customerOf((int) $activity->id);

        if (! $person) {
            return null;
        }

        $start = $this->start($activity);
        $bookedAt = $this->bookedAt($activity);
        $minLead = (int) config('follow_ups.visit_reminder_min_lead_hours', 48);
        $before = (int) config('follow_ups.visit_reminder_before_hours', 24);
        $when = $start->format('D M j, g:i A');

        if ($bookedAt->diffInMinutes($start, false) <= $minLead * 60) {
            $logSkip && PipelineEvents::record('visit_reminder_skipped', "No visit reminder for {$when}: booked less than {$minLead} hours before the visit", ['activity_id' => $activity->id], $lead, $person);

            return null;
        }

        $due = $start->subHours($before)->utc();

        if ($due->isPast()) {
            $logSkip && PipelineEvents::record('visit_reminder_skipped', "No visit reminder for {$when}: its time ({$before} hours before) has already passed", ['activity_id' => $activity->id], $lead, $person);

            return null;
        }

        $id = (int) DB::table('txn_scheduled_messages')->insertGetId([
            'kind' => self::KIND,
            'follow_up_id' => null,
            'person_id' => $person->id,
            'lead_id' => $lead?->id,
            'activity_id' => $activity->id,
            'due_at' => $due->toDateTimeString(),
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $row = DB::table('txn_scheduled_messages')->find($id);
        $this->scheduler->queue($row);

        PipelineEvents::record('visit_reminder_scheduled', 'Scheduled the visit reminder to '.PipelineEvents::name($person)." for {$this->scheduler->when($row->due_at)} (visit {$when})", [
            'scheduled_id' => $id, 'activity_id' => $activity->id, 'due_at' => $row->due_at,
        ], $lead, $person);

        return $id;
    }

    public function cancelFor(int $activityId, string $reason): int
    {
        return self::ready() ? $this->scheduler->cancelWhere(fn ($q) => $q->where('kind', self::KIND)->where('activity_id', $activityId), $reason) : 0;
    }

    /**
     * After the settings are saved: switched off → pending reminders
     * cancelled; on → upcoming open visits get theirs, and pending ones are
     * re-timed to the current hours.
     */
    public function sync(): void
    {
        if (! self::ready()) {
            return;
        }

        if (! self::enabled()) {
            $this->scheduler->cancelWhere(fn ($q) => $q->where('kind', self::KIND), 'Visit reminder switched off (Settings > TXN Settings > Automation)');

            return;
        }

        $timezone = (string) config('slot_finder.timezone');
        $now = CarbonImmutable::now($timezone);

        $visits = DB::table('activities')
            ->where('type', 'meeting')
            ->where('is_done', 0)
            ->whereBetween('schedule_from', [$now->format('Y-m-d H:i:s'), $now->addDays(self::SYNC_DAYS)->format('Y-m-d H:i:s')])
            ->get(['id']);

        foreach ($visits as $visit) {
            $pending = DB::table('txn_scheduled_messages')->where('kind', self::KIND)->where('activity_id', $visit->id)->where('status', 'pending')->first();
            $done = DB::table('txn_scheduled_messages')->where('kind', self::KIND)->where('activity_id', $visit->id)->whereIn('status', ['sending', 'sent'])->exists();

            if ($done) {
                continue;
            }

            if (! $pending) {
                $this->plan($visit, false, false);

                continue;
            }

            $activity = DB::table('activities')->find($visit->id);
            $due = $this->start($activity)->subHours((int) config('follow_ups.visit_reminder_before_hours', 24))->utc();

            if ($due->toDateTimeString() !== $pending->due_at) {
                $this->plan($visit, false, false);
            }
        }
    }

    /**
     * The entry's work at its time (or "Send now"): checks the visit again,
     * then sends. $manual: staff pressed Send now (the switch doesn't stop it).
     *
     * @return array{status: string, reason: string}
     */
    public function send(object $row, bool $manual = false): array
    {
        $activity = $row->activity_id ? DB::table('activities')->find($row->activity_id) : null;

        if (! $activity || $activity->type !== 'meeting' || $activity->is_done) {
            return ['status' => 'cancelled', 'reason' => 'the visit was cancelled or is done'];
        }

        $start = $this->start($activity);

        if ($start->isPast()) {
            return ['status' => 'cancelled', 'reason' => 'the visit has already started'];
        }

        if (! $manual && ! self::enabled()) {
            return ['status' => 'cancelled', 'reason' => 'the visit reminder is switched off'];
        }

        $person = Person::find($row->person_id);
        $lead = $row->lead_id ? Lead::find($row->lead_id) : null;

        if (! $person) {
            return ['status' => 'cancelled', 'reason' => 'the customer no longer exists'];
        }

        $mail = app(BookingEmail::class);
        $message = $mail->appointmentChange(self::KIND, $person, $lead, ['starts_at' => $start, 'property_address' => (string) ($activity->location ?? '')]);
        $results = [];
        $delivered = false;

        // Message: Yelp chat for a Yelp lead, otherwise (or if the chat failed) email.
        if ($manual || Automation::rule('email.visit_reminder')) {
            $chat = Automation::yelpChatFor($lead);
            $chatStatus = null;

            if ($chat) {
                try {
                    $chatStatus = (string) (app(YelpReplySender::class)->sendAutomatic($chat, $message['sms'])['status'] ?? 'failed');
                } catch (Throwable) {
                    $chatStatus = 'failed';
                }
            }

            if ($chatStatus === 'sent') {
                $results[] = 'in the Yelp chat';
                $delivered = true;
            } else {
                $to = BookingLinkGuard::personEmails($person)[0] ?? null;
                $prefix = $chatStatus ? "Yelp chat: {$chatStatus}, so " : '';

                if (! $to) {
                    $results[] = $prefix.'no email address';
                } elseif (config('txn.guard_email', true) && ! in_array(strtolower($to), array_map('strtolower', (array) config('mail_guard.allowed_recipients', [])), true)) {
                    $results[] = $prefix.'email blocked by the guard';
                } else {
                    try {
                        $mail->send(self::KIND, $to, $message['data'], $person, $lead);
                        $results[] = $prefix."by email ({$to})";
                        $delivered = true;
                    } catch (Throwable $exception) {
                        $results[] = $prefix.'email failed: '.$exception->getMessage();
                    }
                }
            }
        }

        // Text (SMS engine, "Visit reminder text").
        if (Automation::rule('sms.visit_reminder')) {
            $sms = app(SmsSender::class)->send($person, $message['sms'], $lead);
            $results[] = match ($sms['status'] ?? 'failed') {
                'sent' => 'SMS ('.($sms['to'] ?? '').')',
                'blocked' => 'SMS blocked by the guard',
                'skipped' => 'no SMS (no usable phone number)',
                default => 'SMS failed',
            };
            $delivered = $delivered || ($sms['status'] ?? null) === 'sent';
        }

        $result = $results ? implode('; ', $results) : 'nothing switched on to send';
        $when = $start->format('D M j, g:i A');

        PipelineEvents::record('visit_reminder_sent', 'Visit reminder to '.PipelineEvents::name($person)." (visit {$when}): {$result}", [
            'activity_id' => $activity->id, 'result' => $result, 'scheduled_id' => $row->id,
        ], $lead, $person);

        return ['status' => $delivered ? 'sent' : 'failed', 'reason' => $result];
    }

    /** The visit start, as stored (wall-clock time in the company time zone). */
    private function start(object $activity): CarbonImmutable
    {
        return CarbonImmutable::parse((string) $activity->schedule_from, (string) config('slot_finder.timezone'));
    }

    /** When the customer booked: Cal.com's createdAt, Krayin's own booking time, or when the visit was saved. */
    private function bookedAt(object $activity): CarbonImmutable
    {
        $additional = json_decode((string) $activity->additional, true) ?: [];
        $value = data_get($additional, 'calcom.created_at') ?: data_get($additional, 'txn.booked_at');

        try {
            return $value ? CarbonImmutable::parse((string) $value) : CarbonImmutable::parse((string) $activity->created_at, (string) config('app.timezone', 'UTC'));
        } catch (Throwable) {
            return CarbonImmutable::parse((string) $activity->created_at, (string) config('app.timezone', 'UTC'));
        }
    }

    /** [Person, ?Lead] of a visit: its first linked contact and newest lead. */
    private function customerOf(int $activityId): array
    {
        $personId = DB::table('person_activities')->where('activity_id', $activityId)->value('person_id');
        $leadId = DB::table('lead_activities')->where('activity_id', $activityId)->orderByDesc('lead_id')->value('lead_id');

        return [$personId ? Person::find($personId) : null, $leadId ? Lead::find($leadId) : null];
    }
}
