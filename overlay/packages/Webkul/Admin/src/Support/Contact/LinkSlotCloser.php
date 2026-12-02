<?php

namespace Webkul\Admin\Support\Contact;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use Webkul\Admin\Models\Worker;
use Webkul\Admin\Support\Automation\StaffNotifier;

/**
 * A worker was booked (Cal.com booking, a visit booked or moved in Krayin):
 *
 *  1. Safety net (Cal.com bookings): a booking made on a link that was shut
 *     off, or for a worker who already has a visit then, is flagged to staff
 *     (event booking_conflict + staff email) instead of passing silently.
 *  2. That worker's hour is taken out of every other open booking link that
 *     still offers it, so two customers can't book the same worker-hour.
 *
 * Called from AppServiceProvider (txn.booking.changed) and from
 * AppointmentService (a Krayin-only visit moved). Never throws.
 */
final class LinkSlotCloser
{
    /** How far back to look for links that may still offer a time. */
    private const LINK_AGE_DAYS = 45;

    public function __construct(
        private CalcomBookingLinkService $links,
        private WorkerAvailability $availability,
        private StaffNotifier $staff
    ) {}

    public function forActivity($activity, string $event = 'booked'): void
    {
        try {
            if (! in_array($event, ['booked', 'rescheduled'], true) || ! $activity || $activity->type !== 'meeting' || $activity->is_done || ! $activity->schedule_from) {
                return;
            }

            $timezone = (string) config('slot_finder.timezone');
            $from = CarbonImmutable::parse((string) $activity->schedule_from, $timezone);
            $to = $activity->schedule_to ? CarbonImmutable::parse((string) $activity->schedule_to, $timezone) : $from->addMinutes((int) config('slot_finder.visit_minutes', 60));
            $workerIds = DB::table('activity_workers')->where('activity_id', $activity->id)->pluck('worker_id')->map(fn ($id) => (int) $id)->all();
            $eventTypeId = (int) data_get($this->additional($activity), 'calcom.event_type_id', 0);

            if ($eventTypeId) {
                $this->safetyNet($activity, $eventTypeId, $workerIds, $from);
            }

            if ($workerIds) {
                $this->close($workerIds, $from, $to, $eventTypeId, $activity);
            }
        } catch (Throwable $exception) {
            Log::warning('Could not close a booked hour on the other booking links.', ['activity_id' => $activity->id ?? null, 'error' => $exception->getMessage()]);
        }
    }

    private function safetyNet($activity, int $eventTypeId, array $workerIds, CarbonImmutable $from): void
    {
        $problems = [];
        $link = DB::table('calcom_booking_links')->where('event_type_id', $eventTypeId)->first();

        if ($link && ! empty($link->expired_at)) {
            $problems[] = 'it was made on an old booking link (#'.$link->id.') that had been replaced';
        }

        foreach ($workerIds as $workerId) {
            if (! $this->availability->slotFree($workerId, $from, (int) $activity->id)) {
                $problems[] = (Worker::query()->whereKey($workerId)->value('name') ?: "worker {$workerId}").' is not free then (another visit, or not active)';
            }
        }

        if (! $problems) {
            return;
        }

        $person = DB::table('person_activities')->where('activity_id', $activity->id)->value('person_id');
        $lead = DB::table('lead_activities')->where('activity_id', $activity->id)->value('lead_id');
        $when = $from->format('D M j, g:i A');
        $text = "The booking for {$when} needs a check: ".implode('; ', $problems).'.';

        PipelineEvents::record('booking_conflict', $text, ['activity_id' => $activity->id, 'problems' => $problems, 'link_id' => $link->id ?? null], $lead, $person);
        $this->staff->notify('booking_conflict', 'Booking needs a check: '.$when,
            $text."\n\nOpen the appointment and move or cancel it if needed.", $lead ? \Webkul\Lead\Models\Lead::find($lead) : null);
    }

    /** Takes the booked hour out of every other open link that offers it with one of these workers. */
    private function close(array $workerIds, CarbonImmutable $from, CarbonImmutable $to, int $ownEventTypeId, $activity): void
    {
        $visit = (int) config('slot_finder.visit_minutes', 60);
        $days = collect([$from, $to->subMinute()])->map(fn ($time) => $time->format('Y-m-d'))->unique();

        $candidates = DB::table('calcom_booking_links')
            ->whereNull('expired_at')
            ->whereNull('ai_booked_at')
            ->where('created_at', '>=', now()->subDays(self::LINK_AGE_DAYS))
            ->when($ownEventTypeId, fn ($q) => $q->where('event_type_id', '!=', $ownEventTypeId))
            ->where(fn ($q) => $days->each(fn ($day) => $q->orWhere('slot_workers', 'like', '%"'.$day.'T%')))
            ->get();

        foreach ($candidates as $link) {
            $slots = json_decode((string) $link->slot_workers, true) ?: [];
            $tz = $link->timezone ?: (string) config('slot_finder.timezone');
            $taken = [];

            foreach ($slots as $slot => $workerId) {
                $start = CarbonImmutable::createFromFormat('!Y-m-d\TH:i', $slot, $tz)->setTimezone($from->getTimezone());

                if (in_array((int) $workerId, $workerIds, true) && $start->lessThan($to) && $start->addMinutes($visit)->greaterThan($from)) {
                    $taken[] = $slot;
                }
            }

            if (! $taken || LinkRenewer::isBooked($link)) {
                continue;
            }

            try {
                $this->links->updateSlots((int) $link->id, array_diff_key($slots, array_flip($taken)), $tz);
                PipelineEvents::record('slot_closed', 'Took '.PipelineEvents::slotsText(array_intersect_key($slots, array_flip($taken)), $tz).' off booking link #'.$link->id.': the worker was booked then', [
                    'link_id' => $link->id, 'times' => $taken, 'activity_id' => $activity->id,
                ], $link->lead_id, $link->person_id);
            } catch (Throwable $exception) {
                Log::warning('A booked hour could not be taken off a booking link.', ['link_id' => $link->id, 'error' => $exception->getMessage()]);
            }
        }
    }

    private function additional($activity): array
    {
        $additional = $activity->additional;

        return is_array($additional) ? $additional : (json_decode((string) $additional, true) ?: []);
    }
}
