<?php

namespace Webkul\Admin\Support\Portal;

use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;
use Webkul\Admin\Support\Contact\SlotSuggestionService;
use Webkul\Contact\Models\Person;

/**
 * My work: the worker portal (Portal\MyWorkController). A worker logs in to
 * Krayin with the role "Worker" and sees only their own visits.
 *
 * - PERMISSIONS: the portal's ACL keys (acl.php). The Worker role has only
 *   these (migration 2026_11_30_000200_create_worker_role).
 * - A "portal-only" user (custom role holding nothing but these keys) is kept
 *   inside My work by Http\Middleware\WorkerPortalGate: Krayin pages that are
 *   not behind a permission (searches etc.) are closed to them.
 * - visitCards(): what a worker may know about their visits: customer name,
 *   phone, address, service and notes. Never another worker's visit.
 */
final class WorkerPortal
{
    public const ROLE_NAME = 'Worker';

    public const PERMISSIONS = ['my_work', 'my_work.visits', 'my_work.visits.update'];

    /** The "Worker" role's id, created (as in the migration) when missing. */
    public static function roleId(): int
    {
        $id = DB::table('roles')->where('name', self::ROLE_NAME)->value('id');

        if ($id) {
            return (int) $id;
        }

        return (int) DB::table('roles')->insertGetId([
            'name' => self::ROLE_NAME,
            'description' => 'Field staff: only My work (own visits, day route, mark done, notes).',
            'permission_type' => 'custom',
            'permissions' => json_encode(self::PERMISSIONS),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** True for a user whose role grants nothing but My work. */
    public static function isPortalOnly($user): bool
    {
        $role = $user?->role;

        if (! $role || $role->permission_type !== 'custom') {
            return false;
        }

        $permissions = is_array($role->permissions) ? $role->permissions : (json_decode((string) $role->permissions, true) ?: []);

        if (! $permissions) {
            return false;
        }

        foreach ($permissions as $permission) {
            if ($permission !== 'my_work' && ! str_starts_with((string) $permission, 'my_work.')) {
                return false;
            }
        }

        return true;
    }

    /** "Cancelled: ..." bookings are closed with is_done = 1 (Cal.com sync). */
    public static function isCancelled($activity): bool
    {
        return (bool) $activity->is_done && str_starts_with((string) $activity->title, 'Cancelled');
    }

    public static function additional($activity): array
    {
        $value = $activity->additional;

        return is_array($value) ? $value : (json_decode((string) $value, true) ?: []);
    }

    /** Stored wall time as an immutable date in the company time zone (as the schedule does). */
    public static function wall($value): ?CarbonImmutable
    {
        if (! $value) {
            return null;
        }

        return CarbonImmutable::createFromFormat('Y-m-d H:i:s', $value->format('Y-m-d H:i:s'), config('slot_finder.timezone'));
    }

    /**
     * One card per activity, in the given order.
     *
     * @return Collection<int, array>
     */
    public static function visitCards(Collection $activities, ?CarbonImmutable $now = null): Collection
    {
        if ($activities->isEmpty()) {
            return collect();
        }

        $now ??= CarbonImmutable::now(config('slot_finder.timezone'));
        $ids = $activities->pluck('id')->all();

        $persons = DB::table('person_activities')
            ->join('persons', 'persons.id', '=', 'person_activities.person_id')
            ->whereIn('person_activities.activity_id', $ids)
            ->orderBy('persons.name')
            ->get(['person_activities.activity_id', 'persons.id', 'persons.name', 'persons.contact_numbers'])
            ->groupBy('activity_id');

        $leads = DB::table('lead_activities')
            ->join('leads', 'leads.id', '=', 'lead_activities.lead_id')
            ->whereIn('lead_activities.activity_id', $ids)
            ->orderBy('leads.id')
            ->get(['lead_activities.activity_id', 'leads.id', 'leads.title', 'leads.description'])
            ->groupBy('activity_id');

        $leadIds = $leads->flatten(1)->pluck('id')->unique()->all();
        $services = $leadIds ? DB::table('attribute_values')
            ->join('attributes', 'attributes.id', '=', 'attribute_values.attribute_id')
            ->where('attributes.code', 'txn_service_category')
            ->where('attribute_values.entity_type', 'leads')
            ->whereIn('attribute_values.entity_id', $leadIds)
            ->pluck('attribute_values.text_value', 'attribute_values.entity_id') : collect();

        return $activities->map(function ($activity) use ($persons, $leads, $services, $now) {
            $start = self::wall($activity->schedule_from);
            $end = self::wall($activity->schedule_to);
            $end = $end && $start && $end->gt($start) ? $end : $start?->addHour();
            $additional = self::additional($activity);
            $people = $persons[$activity->id] ?? collect();
            $activityLeads = $leads[$activity->id] ?? collect();
            $cancelled = self::isCancelled($activity);
            $isTask = data_get($additional, 'txn.kind') === 'worker_task';
            $problem = data_get($additional, 'txn.problem');
            $problem = is_array($problem) && ! empty($problem['reason']) ? $problem : null;

            $phones = $people->flatMap(function ($person) {
                $numbers = json_decode((string) $person->contact_numbers, true) ?: [];

                return collect($numbers)->pluck('value')->filter()->map(fn ($number) => trim((string) $number));
            })->unique()->values()->all();

            $service = $activityLeads->map(fn ($lead) => $services[$lead->id] ?? null)->filter()->unique()->implode(', ');

            $address = $activity->location;

            if (! filled($address) && $people->isNotEmpty()) {
                try {
                    $person = Person::query()->find($people->first()->id);
                    $address = $person ? app(SlotSuggestionService::class)->storedAddress($person)['address'] : null;
                } catch (Throwable) {
                    $address = null;
                }
            }

            return [
                'activity' => $activity,
                'id' => $activity->id,
                'start' => $start,
                'end' => $end,
                'title' => self::cleanTitle((string) $activity->title),
                'customer' => $people->pluck('name')->filter()->implode(', '),
                'phones' => $phones,
                'address' => filled($address) ? $address : null,
                'maps' => \Webkul\Admin\Support\Contact\MapsLink::for($activity->latitude ?? null, $activity->longitude ?? null, filled($address) ? $address : null, $people->pluck('name')->filter()->implode(', ') ?: null),
                'service' => $service !== '' ? $service : null,
                // Only what the customer wrote; the import's bookkeeping lines are not for the worker.
                'request' => $activityLeads->pluck('description')->map(fn ($text) => self::customerMessage((string) $text))->filter()->unique()->implode("\n\n") ?: null,
                'booking_notes' => self::bookingNotes((string) $activity->comment),
                'worker_notes' => array_values(array_filter((array) data_get($additional, 'txn.worker_notes', []), 'is_array')),
                'done_at' => data_get($additional, 'txn.done_at'),
                'done_by' => data_get($additional, 'txn.done_by_name'),
                'is_task' => $isTask,
                'problem' => $problem,
                'status' => match (true) {
                    $cancelled => 'cancelled',
                    (bool) $activity->is_done => 'done',
                    $problem !== null => 'problem',
                    $end && $end->lt($now) => 'past',
                    $start && $start->lte($now) => 'now',
                    default => 'upcoming',
                },
            ];
        })->values();
    }

    /** "Home visit - Jane Doe" stays; "Cancelled: " is shown as a status instead. */
    private static function cleanTitle(string $title): string
    {
        return trim((string) preg_replace('/^Cancelled:\s*/i', '', $title));
    }

    /** The booking comment without the bookkeeping lines (who booked, Cal.com status). */
    /**
     * The customer's own words from a lead description. Imported leads keep
     * them after "Original lead message:"; the lines before it (lead source,
     * IDs, CSV record, received time, address parts) are bookkeeping.
     */
    public static function customerMessage(string $description): ?string
    {
        $description = trim(str_replace("\r\n", "\n", $description));

        if (preg_match('/Original lead message:\s*(.+)$/is', $description, $match)) {
            return trim($match[1]) ?: null;
        }

        // Typed by staff (no import layout): drop any bookkeeping lines, keep the rest.
        $bookkeeping = '/^(Lead source|Source lead ID|CSV record ID|Service requested|Email is proxied|Received at|Address|City|State\/province|Postal code)\s*:/i';
        $lines = array_filter(preg_split('/\n/', $description) ?: [], fn ($line) => ! preg_match($bookkeeping, trim($line)));

        return trim(implode("\n", $lines)) ?: null;
    }

    private static function bookingNotes(string $comment): ?string
    {
        $lines = array_filter(
            array_map('trim', preg_split('/\R/', $comment) ?: []),
            fn ($line) => $line !== '' && ! str_starts_with($line, 'Booked on Cal.com') && ! str_starts_with($line, 'Status:')
        );

        return $lines ? implode("\n", $lines) : null;
    }
}
