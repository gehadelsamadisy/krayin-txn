<?php

namespace Webkul\Admin\Support\Portal;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Notifications inside Krayin: the bell in the admin top bar and in My work
 * (NotificationController). One row per person (table txn_notifications).
 *
 * Who gets what (WorkerVisitNotifier, VisitThread):
 *   - staff (every active user who isn't a worker-only login): every visit booked,
 *     moved or cancelled, and every "Can't finish" report;
 *   - a worker (their linked login): their own visits booked / moved / removed /
 *     cancelled, and "problem handled" answers.
 * Opening one shows the visit (also a cancelled one: the page says Cancelled); a
 * visit moved to another worker opens the old worker's Day page instead.
 * Switch: Settings > Automation > Field visits > "Notifications in Krayin". Never throws.
 */
final class Notifications
{
    public static function enabled(): bool
    {
        return (bool) config('automation.visits.in_app', true);
    }

    /** One notification for each of these users. */
    public static function send(iterable $userIds, string $kind, string $title, ?string $body = null, ?int $activityId = null, ?string $link = null): void
    {
        if (! self::enabled()) {
            return;
        }

        $ids = collect($userIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();

        if ($ids->isEmpty()) {
            return;
        }

        try {
            $now = now();
            DB::table('txn_notifications')->insert($ids->map(fn ($id) => [
                'user_id' => $id,
                'kind' => mb_substr($kind, 0, 20),
                'title' => mb_substr($title, 0, 200),
                'body' => $body !== null ? mb_substr($body, 0, 500) : null,
                'activity_id' => $activityId,
                'link' => $link,
                'created_at' => $now,
                'updated_at' => $now,
            ])->all());
        } catch (Throwable $exception) {
            Log::error('Krayin could not save a notification.', ['kind' => $kind, 'error' => $exception->getMessage()]);
        }
    }

    /** Every active user who is not a worker-only login (admins and office staff). */
    public static function staffUserIds(): array
    {
        try {
            return DB::table('users')
                ->join('roles', 'roles.id', '=', 'users.role_id')
                ->where('users.status', 1)
                ->get(['users.id', 'roles.permission_type', 'roles.permissions'])
                ->reject(fn ($row) => self::workerOnly($row->permission_type, $row->permissions))
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        } catch (Throwable) {
            return [];
        }
    }

    /** The logins linked to these workers (workers.user_id). */
    public static function workerUserIds(iterable $workerIds): array
    {
        $ids = collect($workerIds)->map(fn ($id) => (int) $id)->filter()->unique()->all();

        if (! $ids) {
            return [];
        }

        try {
            return DB::table('workers')->whereIn('id', $ids)->whereNotNull('user_id')->pluck('user_id')->map(fn ($id) => (int) $id)->all();
        } catch (Throwable) {
            return [];
        }
    }

    public static function unreadCount(int $userId): int
    {
        try {
            return DB::table('txn_notifications')->where('user_id', $userId)->whereNull('read_at')->count();
        } catch (Throwable) {
            return 0; // table not migrated yet
        }
    }

    public static function latest(int $userId, int $limit = 15, int $offset = 0): Collection
    {
        try {
            return DB::table('txn_notifications')->where('user_id', $userId)->orderByDesc('id')->offset($offset)->limit($limit)->get();
        } catch (Throwable) {
            return collect();
        }
    }

    public static function find(int $userId, int $id): ?object
    {
        return DB::table('txn_notifications')->where('user_id', $userId)->where('id', $id)->first();
    }

    public static function markRead(int $userId, int $id): void
    {
        DB::table('txn_notifications')->where('user_id', $userId)->where('id', $id)->whereNull('read_at')->update(['read_at' => now()]);
    }

    public static function markAllRead(int $userId): void
    {
        DB::table('txn_notifications')->where('user_id', $userId)->whereNull('read_at')->update(['read_at' => now()]);
    }

    private static function workerOnly(?string $type, $permissions): bool
    {
        if ($type !== 'custom') {
            return false;
        }

        $list = is_array($permissions) ? $permissions : (json_decode((string) $permissions, true) ?: []);

        if (! $list) {
            return false;
        }

        foreach ($list as $permission) {
            if ($permission !== 'my_work' && ! str_starts_with((string) $permission, 'my_work.')) {
                return false;
            }
        }

        return true;
    }
}
