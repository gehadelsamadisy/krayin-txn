<?php

namespace Webkul\Admin\Support\Contact;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;
use Webkul\Admin\Models\Worker;
use Webkul\Admin\Support\Portal\Notifications;
use Webkul\Admin\Support\Portal\VisitThread;
use Webkul\Contact\Models\Person;

/**
 * Tells the people doing the work about customer visits (CRM spec,
 * Notifications): booked -> the assigned worker; rescheduled -> the old and
 * the new worker; cancelled -> the assigned worker. And one email per change
 * to every admin.
 *
 *   Worker  email (always) + a text (automation.visits.worker_sms). Both link
 *           to the visit in My work, the only page a worker can open.
 *   Admins  email (automation.visits.admin_email), linking to the appointment.
 *
 * Mail and SMS guards apply. A failed message is logged and never stops the
 * booking or the Cal.com sync.
 */
final class WorkerVisitNotifier
{
    public function __construct(private SmsSender $sms) {}

    public function booked($activity, Person $person, array $workerIds): void
    {
        foreach ($this->workers($workerIds) as $worker) {
            $this->tell($worker, 'New visit: '.$this->when($activity->schedule_from), 'A customer booked a home visit with you.', $activity, $person,
                'New visit '.$this->when($activity->schedule_from).": {$person->name}".$this->addressPart($activity));
            $this->bell($worker, 'booked', 'New visit: '.$this->when($activity->schedule_from), $activity, $person, true);
        }

        $this->admins('New visit: '.$this->when($activity->schedule_from), 'A visit was booked.', $activity, $person, $workerIds, [], 'booked');
    }

    /**
     * $oldFrom: the visit's start before the reschedule. A worker who had
     * the visit and no longer does is told it was taken off their schedule.
     */
    public function rescheduled($activity, Person $person, array $oldWorkerIds, array $newWorkerIds, $oldFrom): void
    {
        $previously = 'Previously: '.$this->when($oldFrom);

        foreach ($this->workers(array_unique([...$oldWorkerIds, ...$newWorkerIds])) as $worker) {
            $keeps = in_array($worker->id, $newWorkerIds);
            $had = in_array($worker->id, $oldWorkerIds);

            if ($keeps && $had) {
                $subject = 'Visit moved: '.$this->when($activity->schedule_from);
                $intro = "The customer moved their visit to a new time.\n{$previously}";
                $text = "Visit moved to {$this->when($activity->schedule_from)}: {$person->name} (was {$this->when($oldFrom)})";
                $kind = 'moved';
                $bellTitle = "Visit moved to {$this->when($activity->schedule_from)} (was {$this->when($oldFrom)})";
            } elseif ($keeps) {
                $subject = 'New visit: '.$this->when($activity->schedule_from);
                $intro = 'A customer rescheduled their visit to a time with you.';
                $text = "New visit {$this->when($activity->schedule_from)}: {$person->name}".$this->addressPart($activity);
                $kind = 'booked';
                $bellTitle = $subject;
            } else {
                $subject = 'Visit removed from your schedule: '.$this->when($oldFrom);
                $intro = "The customer rescheduled to a time with another worker; this visit is no longer yours.\n{$previously}";
                $text = "Visit removed from your schedule: {$person->name}, {$this->when($oldFrom)} (moved to another worker)";
                $kind = 'removed';
                $bellTitle = "Removed from your schedule: {$this->when($oldFrom)} (moved to another worker)";
            }

            $this->tell($worker, $subject, $intro, $activity, $person, $text, $keeps);
            $this->bell($worker, $kind, $bellTitle, $activity, $person, $keeps, $oldFrom);
        }

        $this->admins("Visit moved to {$this->when($activity->schedule_from)} (was {$this->when($oldFrom)})", "A visit was moved.\n{$previously}", $activity, $person, $newWorkerIds, $oldWorkerIds, 'moved');
    }

    public function cancelled($activity, Person $person, array $workerIds): void
    {
        foreach ($this->workers($workerIds) as $worker) {
            $this->tell($worker, 'Visit cancelled: '.$this->when($activity->schedule_from), 'The customer cancelled this visit. It is off your schedule.', $activity, $person,
                "Visit cancelled: {$person->name}, {$this->when($activity->schedule_from)}. It is off your schedule.", false);
            // Still opens: the visit page shows it as Cancelled.
            $this->bell($worker, 'cancelled', 'Visit cancelled: '.$this->when($activity->schedule_from), $activity, $person, true);
        }

        $this->admins('Visit cancelled: '.$this->when($activity->schedule_from), 'A visit was cancelled.', $activity, $person, $workerIds, [], 'cancelled');
    }

    private function workers(array $ids)
    {
        return Worker::query()->whereIn('id', array_filter(array_map('intval', $ids)))->get();
    }

    /** Email (if the worker has an address) and text (if on and they have a phone). */
    private function tell(Worker $worker, string $subject, string $intro, $activity, Person $person, string $text, bool $stillTheirs = true): void
    {
        if (filter_var($worker->email, FILTER_VALIDATE_EMAIL)) {
            $this->send($worker, $subject, $this->body($worker, $intro, $activity, $person, $stillTheirs));
        }

        if (config('automation.visits.worker_sms', true) && filled($worker->phone)) {
            try {
                $this->sms->sendToStaff($worker->phone, $text.($stillTheirs ? ' Details: '.route('admin.my_work.visits.show', $activity->id) : ''));
            } catch (Throwable $exception) {
                Log::error('Krayin could not text a worker about a visit.', ['worker_id' => $worker->id, 'error' => $exception->getMessage()]);
            }
        }
    }

    /** The bell in Krayin for a worker's own login (none when the worker has no login). */
    private function bell(Worker $worker, string $kind, string $title, $activity, Person $person, bool $stillTheirs, $dayOf = null): void
    {
        if (! $worker->user_id) {
            return;
        }

        // A visit moved to someone else isn't theirs to open: their Day page for the old date instead.
        $link = $stillTheirs ? null : route('admin.my_work.index', ['date' => \Carbon\Carbon::parse($dayOf ?? $activity->schedule_from)->format('Y-m-d')], false);

        Notifications::send([$worker->user_id], $kind, $title, $person->name.$this->addressPart($activity), (int) $activity->id, $link);
    }

    /** The bell for staff (every visit) and one email to every admin about this change. */
    private function admins(string $subject, string $intro, $activity, Person $person, array $workerIds, array $oldWorkerIds = [], string $kind = 'booked'): void
    {
        $names = fn (array $ids) => Worker::query()->whereIn('id', array_filter(array_map('intval', $ids)))->pluck('name')->implode(', ');
        $worker = $names($workerIds) ?: 'not assigned';
        $before = $oldWorkerIds && $names($oldWorkerIds) !== $names($workerIds) ? ' (was '.($names($oldWorkerIds) ?: 'not assigned').')' : '';

        // Staff who are also the visit's worker already got their own notification.
        $alreadyTold = Notifications::workerUserIds([...$workerIds, ...$oldWorkerIds]);
        Notifications::send(array_diff(Notifications::staffUserIds(), $alreadyTold), $kind, $subject, "{$person->name} · {$worker}{$before}", (int) $activity->id);

        if (! config('automation.visits.admin_email', true)) {
            return;
        }

        VisitThread::emailAdmins($subject.' ('.$person->name.')', implode("\n", [
            $intro,
            '',
            "Customer: {$person->name}",
            'When: '.$this->when($activity->schedule_from),
            'Address: '.($activity->location ?: 'not known yet'),
            "Worker: {$worker}{$before}",
            '',
            'Open in Krayin: '.route('admin.appointments.show', $activity->id),
        ]));
    }

    private function body(Worker $worker, string $intro, $activity, Person $person, bool $showTime = true): string
    {
        $phones = collect($person->contact_numbers ?? [])->pluck('value')->filter()->implode(', ');
        $lines = [
            "Hello {$worker->name},",
            '',
            $intro,
            '',
            "Customer: {$person->name}",
        ];

        if ($showTime) {
            $lines[] = 'When: '.$this->when($activity->schedule_from).' - '
                .CarbonImmutable::parse($activity->schedule_to)->format('g:i A')
                .' ('.config('slot_finder.timezone').')';
        }

        $lines[] = 'Address: '.($activity->location ?: 'not known yet');

        if ($phones !== '') {
            $lines[] = "Phone: {$phones}";
        }

        if ($showTime) {
            $lines[] = '';
            $lines[] = 'Open in My work: '.route('admin.my_work.visits.show', $activity->id);
        }

        return implode("\n", $lines);
    }

    private function addressPart($activity): string
    {
        return $activity->location ? ', '.$activity->location : '';
    }

    /** Activity times are stored as wall time in the company time zone (slot_finder.timezone). */
    private function when($time): string
    {
        return CarbonImmutable::parse($time)->format('D M j, g:i A');
    }

    private function send(Worker $worker, string $subject, string $body): void
    {
        if (! ServiceHealth::hasKey('mail')) {
            Log::warning('Krayin could not email a worker about a visit: '.ServiceHealth::noKey('mail'), ['worker_id' => $worker->id]);

            return;
        }

        try {
            Mail::raw($body, fn ($message) => $message->to($worker->email)->subject($subject));
        } catch (Throwable $exception) {
            Log::error('Krayin could not email a worker about a visit.', [
                'worker_id' => $worker->id,
                'subject' => $subject,
                'exception_class' => get_class($exception),
            ]);

            if ($exception instanceof \Symfony\Component\Mailer\Exception\TransportExceptionInterface) {
                ServiceHealth::failed('mail', $exception->getMessage());
            }
        }
    }
}
