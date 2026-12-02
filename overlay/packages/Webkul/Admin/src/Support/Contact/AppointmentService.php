<?php

namespace Webkul\Admin\Support\Contact;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Throwable;
use Webkul\Activity\Models\ActivityProxy;
use Webkul\Admin\Models\Worker;
use Webkul\Contact\Models\Person;

/**
 * Appointments made, moved and cancelled by staff in Krayin
 * (AppointmentController). Customer visits are Krayin "meeting" activities,
 * so they show on the worker's schedule, the routes map and the lead.
 *
 *   book()        In Cal.com too (default): a one-time hidden Cal.com event
 *                 with only that time, booked straight away, then copied in
 *                 by CalcomBookingSyncService::upsert (stage, worker email,
 *                 event log), exactly like a booking the customer made.
 *                 Krayin only: the activity is saved here directly.
 *   reschedule()  Cal.com bookings move in Cal.com (the event's schedule gets
 *                 the new time first); Krayin-only ones move here.
 *   cancel()      Cal.com bookings are cancelled in Cal.com; Krayin-only here.
 *
 * Every Cal.com change runs under the Cal.com sync lock, so the webhook that
 * Cal.com sends back finds the change already copied and does nothing.
 * Times are wall time in slot_finder.timezone. The customer is told about a
 * move or cancellation by AppointmentNotifier.
 */
final class AppointmentService
{
    public function __construct(
        private CalcomBookingLinkService $links,
        private CalcomBookingSyncService $sync,
        private LeadStageService $stages,
        private WorkerVisitNotifier $workerMail,
        private AppointmentNotifier $customer
    ) {}

    // =========================================================================
    // Checks
    // =========================================================================

    /**
     * Why the worker can't take [$start, $end), in plain words, or null.
     * $ignoreActivityId: the appointment being moved (it doesn't block itself).
     */
    public function problem(Worker $worker, CarbonImmutable $start, CarbonImmutable $end, ?int $ignoreActivityId = null): ?string
    {
        if (! $worker->is_active) {
            return "{$worker->name} is not available for new appointments (inactive)";
        }

        $worker->loadMissing('timeOffs');
        $problem = (new WorkerAvailability(config('slot_finder.timezone')))->problem($worker, $start, $end);

        if ($problem) {
            return $problem;
        }

        $clash = $worker->activitiesBetween($start, $end)
            ->where('activities.is_done', false)
            ->when($ignoreActivityId, fn ($query) => $query->where('activities.id', '!=', $ignoreActivityId))
            ->first();

        return $clash ? "Already booked: \"{$clash->title}\" at ".CarbonImmutable::parse($clash->schedule_from)->format('g:i A') : null;
    }

    // =========================================================================
    // Book
    // =========================================================================

    /**
     * Books a visit for $person with $worker at $start. Returns the activity.
     * Throws ValidationException (field "schedule") with a plain reason.
     */
    public function book(
        Person $person,
        $lead,
        Worker $worker,
        CarbonImmutable $start,
        bool $inCalcom,
        ?string $note = null,
        bool $force = false
    ) {
        $end = $start->addMinutes((int) config('slot_finder.visit_minutes'));

        if (! $force && ($problem = $this->problem($worker, $start, $end))) {
            throw ValidationException::withMessages(['schedule' => $problem]);
        }

        return $inCalcom
            ? $this->bookInCalcom($person, $lead, $worker, $start, $note)
            : $this->bookInKrayin($person, $lead, $worker, $start, $end, $note);
    }

    private function bookInCalcom(Person $person, $lead, Worker $worker, CarbonImmutable $start, ?string $note)
    {
        $email = BookingLinkGuard::personEmails($person)[0] ?? null;

        if (! $email) {
            throw ValidationException::withMessages([
                'schedule' => 'Cal.com needs the customer\'s email address. Add one to the contact, or untick "Also book in Cal.com".',
            ]);
        }

        $timezone = config('slot_finder.timezone');
        $slot = $start->format('Y-m-d\TH:i');

        return $this->underSyncLock(function () use ($person, $lead, $worker, $slot, $timezone, $email, $note) {
            try {
                $this->links->createBookingLink($person, [$slot => $worker->id], $timezone, [], $lead?->id);
                $link = DB::table('calcom_booking_links')->where('id', $this->links->lastLinkId)->first();
                $uid = $this->links->createBooking($link, $slot, (string) $person->name, $email, [], 'krayin-staff');
            } catch (CalcomApiException $exception) {
                throw ValidationException::withMessages(['schedule' => 'Cal.com: '.$exception->getMessage()]);
            }

            $this->sync->upsert($this->sync->fetchBooking($uid));
            $activity = $this->sync->findActivity($uid);

            if (! $activity) {
                throw ValidationException::withMessages(['schedule' => 'The booking was made in Cal.com but could not be copied into Krayin. Press Sync on the Workers page.']);
            }

            $this->stamp($activity, 'booked', $note);

            return $activity;
        });
    }

    private function bookInKrayin(Person $person, $lead, Worker $worker, CarbonImmutable $start, CarbonImmutable $end, ?string $note)
    {
        try {
            $place = app(SlotSuggestionService::class)->locatePerson($person);
        } catch (SlotSuggestionException) {
            $place = ['address' => null, 'lat' => null, 'lon' => null];
        }

        $activity = DB::transaction(function () use ($person, $lead, $worker, $start, $end, $note, $place) {
            $activity = ActivityProxy::modelClass()::query()->create([
                'title' => "Home visit - {$person->name}",
                'type' => 'meeting',
                'comment' => $note,
                'location' => $place['address'],
                'latitude' => $place['lat'],
                'longitude' => $place['lon'],
                'schedule_from' => $start->format('Y-m-d H:i:s'),
                'schedule_to' => $end->format('Y-m-d H:i:s'),
                'is_done' => false,
                'user_id' => auth()->guard('user')->id() ?: ($person->user_id ?: config('calcom.activity_user_id')),
                'worker_id' => $worker->id,
                // booked_at: when it was booked (the visit reminder only goes to visits booked well ahead).
                'additional' => json_encode(['txn' => ['kind' => 'manual_booking', 'booked_at' => now()->toIso8601String()]]),
            ]);

            $activity->workers()->sync([$worker->id]);
            // Linked as the customer, never as a participant (participants are emailed by Krayin's workflows).
            $activity->persons()->syncWithoutDetaching([$person->id]);
            $activity->leads()->syncWithoutDetaching($lead ? [$lead->id] : $person->leads()->pluck('leads.id')->all());

            $this->stages->booked($person, $lead);

            return $activity;
        });

        $this->stamp($activity, 'booked', $note);
        $this->workerMail->booked($activity, $person, [$worker->id]);
        $this->record('booking_received', PipelineEvents::name($person).' was booked by '.$this->staffName().' for '.$start->format('D M j, g:i A')." with {$worker->name} (Krayin only)", $activity, $person, $lead);

        // Automation as for a Cal.com booking (the customer's confirmation email).
        try {
            \Illuminate\Support\Facades\Event::dispatch('txn.booking.changed', ['booked', $activity, $person, $lead, 'Booked in Krayin', true]);
        } catch (\Throwable $exception) {
            \Illuminate\Support\Facades\Log::error('Automation after a Krayin booking failed.', ['activity_id' => $activity->id, 'error' => $exception->getMessage()]);
        }

        return $activity;
    }

    // =========================================================================
    // Reschedule
    // =========================================================================

    /**
     * Moves the appointment to $start with $worker. Returns the activity and
     * what the customer was told. Throws ValidationException.
     *
     * @return array{activity: mixed, notice: array}
     */
    public function reschedule($activity, Worker $worker, CarbonImmutable $start, string $reason, bool $force = false): array
    {
        $end = $start->addMinutes($this->lengthMinutes($activity));

        if ($activity->is_done) {
            throw ValidationException::withMessages(['schedule' => 'This appointment is done or cancelled, so it can\'t be moved. Book a new one instead.']);
        }

        if (! $force && ($problem = $this->problem($worker, $start, $end, $activity->id))) {
            throw ValidationException::withMessages(['schedule' => $problem]);
        }

        [$person, $lead] = $this->customerOf($activity);
        $oldFrom = CarbonImmutable::parse($activity->schedule_from);
        $uid = data_get($this->additional($activity), 'calcom.uid');

        if ($uid) {
            $activity = $this->underSyncLock(function () use ($activity, $worker, $start, $reason, $uid) {
                $slot = $start->format('Y-m-d\TH:i');
                $link = $this->linkOf($activity);

                if (! $link) {
                    throw ValidationException::withMessages(['schedule' => 'Krayin can\'t find the Cal.com event this booking was made on, so it can\'t move it. Move it in Cal.com.']);
                }

                // The new time must be open on the booking's own event, with this worker.
                $slotWorkers = (array) json_decode((string) $link->slot_workers, true);
                $slotWorkers[$slot] = $worker->id;

                // A worker picked by hand earlier would override the new time's worker.
                $this->forgetWorkerOverride($activity);

                try {
                    $this->links->updateSlots((int) $link->id, $slotWorkers, $link->timezone);
                    $newUid = $this->links->rescheduleBooking($uid, $start, $reason, $link->timezone);
                } catch (CalcomApiException $exception) {
                    throw ValidationException::withMessages(['schedule' => 'Cal.com: '.$exception->getMessage()]);
                }

                $this->sync->upsert($this->sync->fetchBooking($newUid));

                return $this->sync->findActivity($newUid) ?? $activity->fresh();
            });
        } else {
            $oldWorkerIds = $activity->workers()->pluck('workers.id')->map(fn ($id) => (int) $id)->all();

            $activity = DB::transaction(function () use ($activity, $worker, $start, $end, $person, $lead) {
                $activity->update([
                    'schedule_from' => $start->format('Y-m-d H:i:s'),
                    'schedule_to' => $end->format('Y-m-d H:i:s'),
                    'worker_id' => $worker->id,
                ]);
                $activity->workers()->sync([$worker->id]);

                if ($person) {
                    $this->stages->rescheduled($person, $lead);
                }

                return $activity;
            });

            if ($person) {
                $this->workerMail->rescheduled($activity, $person, $oldWorkerIds, [$worker->id], $oldFrom);
            }

            // The new hour comes off the other open booking links.
            app(LinkSlotCloser::class)->forActivity($activity->fresh(), 'rescheduled');
            // The visit reminder follows the new time (Cal.com moves do this through txn.booking.changed).
            app(\Webkul\Admin\Support\Automation\VisitReminder::class)->bookingChanged('rescheduled', $activity);

            $this->record('booking_rescheduled', ($person ? PipelineEvents::name($person) : 'Visit').' moved by '.$this->staffName().' from '.$oldFrom->format('D M j, g:i A').' to '.$start->format('D M j, g:i A')." with {$worker->name}", $activity, $person, $lead);
        }

        $this->stamp($activity, 'rescheduled', $reason);
        $notice = $person ? $this->customer->notify('rescheduled', $activity, $person, $lead, (bool) $uid) : [];

        return ['activity' => $activity, 'notice' => $notice];
    }

    // =========================================================================
    // Cancel
    // =========================================================================

    /** @return array{activity: mixed, notice: array} */
    public function cancel($activity, string $reason): array
    {
        if ($activity->is_done) {
            throw ValidationException::withMessages(['reason' => 'This appointment is already done or cancelled.']);
        }

        [$person, $lead] = $this->customerOf($activity);
        $uid = data_get($this->additional($activity), 'calcom.uid');

        if ($uid) {
            $this->underSyncLock(function () use ($uid, $reason) {
                try {
                    $this->links->cancelBooking($uid, $reason);
                } catch (CalcomApiException $exception) {
                    throw ValidationException::withMessages(['reason' => 'Cal.com: '.$exception->getMessage()]);
                }

                // Staff told the customer themselves (below); the automatic
                // cancellation notice must not send a second one.
                app()->instance('txn.customer_notified_by_staff', true);

                try {
                    $this->sync->upsert($this->sync->fetchBooking($uid));
                } finally {
                    app()->forgetInstance('txn.customer_notified_by_staff');
                }
            });

            $activity = $activity->fresh();
        } else {
            DB::transaction(function () use ($activity, $person, $lead) {
                $activity->update([
                    'is_done' => true,
                    'title' => str_starts_with((string) $activity->title, 'Cancelled: ') ? $activity->title : 'Cancelled: '.$activity->title,
                ]);

                if ($person) {
                    $this->stages->canceled($person, $lead);
                }
            });

            $workerIds = $activity->workers()->pluck('workers.id')->map(fn ($id) => (int) $id)->all();

            if ($person) {
                $this->workerMail->cancelled($activity, $person, $workerIds);
            }

            app(\Webkul\Admin\Support\Automation\VisitReminder::class)->bookingChanged('cancelled', $activity);

            $this->record('booking_cancelled', ($person ? PipelineEvents::name($person) : 'Visit').' on '.CarbonImmutable::parse($activity->schedule_from)->format('D M j, g:i A').' cancelled by '.$this->staffName(), $activity, $person, $lead);
        }

        $this->stamp($activity, 'cancelled', $reason);
        $notice = $person ? $this->customer->notify('cancelled', $activity, $person, $lead, (bool) $uid) : [];

        return ['activity' => $activity, 'notice' => $notice];
    }

    // =========================================================================
    // Helpers
    // =========================================================================

    /** The customer (first linked contact) and the lead of an appointment. */
    public function customerOf($activity): array
    {
        $person = $activity->persons()->first();
        $lead = $activity->leads()->orderByDesc('leads.id')->first();

        return [$person, $lead];
    }

    public function isCalcom($activity): bool
    {
        return filled(data_get($this->additional($activity), 'calcom.uid'));
    }

    /** Visit length of an existing appointment, or the configured visit length. */
    public function lengthMinutes($activity): int
    {
        if ($activity->schedule_from && $activity->schedule_to) {
            $minutes = (int) CarbonImmutable::parse($activity->schedule_from)->diffInMinutes(CarbonImmutable::parse($activity->schedule_to));

            if ($minutes > 0) {
                return $minutes;
            }
        }

        return (int) config('slot_finder.visit_minutes');
    }

    private function linkOf($activity): ?object
    {
        $eventTypeId = data_get($this->additional($activity), 'calcom.event_type_id');

        return $eventTypeId ? DB::table('calcom_booking_links')->where('event_type_id', (int) $eventTypeId)->first() : null;
    }

    private function forgetWorkerOverride($activity): void
    {
        $additional = $this->additional($activity);

        if (isset($additional['calcom']['worker_override_ids'])) {
            unset($additional['calcom']['worker_override_ids']);
            $activity->forceFill(['additional' => json_encode($additional)])->saveQuietly();
        }
    }

    /** Who did what last, kept on the activity: additional.txn.staff_actions. */
    private function stamp($activity, string $action, ?string $text): void
    {
        $activity = $activity->fresh() ?? $activity;
        $additional = $this->additional($activity);
        $additional['txn']['staff_actions'][] = array_filter([
            'action' => $action,
            'by' => $this->staffName(),
            'user_id' => auth()->guard('user')->id(),
            'at' => now()->toIso8601String(),
            'text' => filled($text) ? mb_substr(trim($text), 0, 1000) : null,
        ], fn ($value) => $value !== null);

        $activity->forceFill(['additional' => json_encode($additional)])->saveQuietly();
    }

    private function additional($activity): array
    {
        $value = $activity->additional;

        return is_array($value) ? $value : (json_decode((string) $value, true) ?: []);
    }

    private function record(string $type, string $summary, $activity, $person, $lead): void
    {
        try {
            PipelineEvents::record($type, $summary, ['activity_id' => $activity->id, 'by' => $this->staffName()], $lead, $person);
        } catch (Throwable $exception) {
            Log::warning('Could not log an appointment change.', ['error' => $exception->getMessage()]);
        }
    }

    private function staffName(): string
    {
        return (string) (auth()->guard('user')->user()?->name ?? 'staff');
    }

    private function underSyncLock(callable $work)
    {
        $lock = Cache::lock('calcom-booking-sync', 120);

        try {
            $lock->block(30);
        } catch (Throwable) {
            throw ValidationException::withMessages(['schedule' => 'Cal.com bookings are being synced right now. Try again in a minute.']);
        }

        try {
            return $work();
        } finally {
            $lock->release();
        }
    }
}
