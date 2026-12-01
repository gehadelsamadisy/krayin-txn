<?php

namespace Webkul\Admin\Support\Portal;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;
use Webkul\Admin\Models\Worker;
use Webkul\Admin\Support\Contact\PipelineEvents;
use Webkul\Admin\Support\Contact\ServiceHealth;
use Webkul\Admin\Support\Contact\SmsSender;

/**
 * Everything on one field visit (an activity) besides the booking itself:
 *
 *   problem   "Can't finish": a reason + note from the worker. Kept on the
 *             activity (additional.txn.problem) until the visit is marked done
 *             or an admin marks it handled; also posted in the worker's chat
 *             (WorkerChat, which emails the admins).
 *   photos    files on the local disk (txn/visit-photos/{activity}), served
 *             only through Krayin routes that check who is asking.
 *
 * Switches and limits: config/automation.php "visits" (Settings > TXN
 * Settings > Automation > Field visits). Mail and SMS guards still apply.
 */
final class VisitThread
{
    public const PHOTO_DIR = 'txn/visit-photos';

    public const PHOTO_EXTENSIONS = ['jpg', 'jpeg', 'png', 'webp', 'heic', 'heif'];

    /** Browsers can show these inline; HEIC is offered as a download. */
    public const INLINE_MIMES = ['image/jpeg', 'image/png', 'image/webp'];

    public static function photos(int $activityId): Collection
    {
        return DB::table('txn_visit_photos')->where('activity_id', $activityId)->orderBy('id')->get();
    }

    /** The "Can't finish" reasons from Settings, plus "Other". */
    public static function problemReasons(): array
    {
        $lines = preg_split('/\R/', (string) config('automation.visits.problem_reasons', '')) ?: [];
        $reasons = array_values(array_unique(array_filter(array_map('trim', $lines))));

        return [...array_values(array_diff($reasons, ['Other'])), 'Other'];
    }

    /** The open problem on a visit, or null. */
    public static function problem($activity): ?array
    {
        $problem = data_get(WorkerPortal::additional($activity), 'txn.problem');

        return is_array($problem) && ! empty($problem['reason']) ? $problem : null;
    }

    /** "Can't finish": stored on the visit and posted in the chat (emails the admins). */
    public static function reportProblem($activity, Worker $worker, string $reason, string $note, $user): void
    {
        $additional = WorkerPortal::additional($activity);
        unset($additional['txn']['done_at'], $additional['txn']['done_by'], $additional['txn']['done_by_name']);
        $activity->is_done = 0;
        $additional['txn']['problem'] = [
            'reason' => $reason,
            'note' => $note,
            'at' => now()->toIso8601String(),
            'by' => $worker->name,
        ];
        self::saveAdditional($activity, $additional);

        $what = self::visitLine(WorkerPortal::visitCards(collect([$activity]))->first());
        WorkerChat::post($worker, 'worker', trim("Can't finish ({$what}): {$reason}.".($note !== '' ? "\n{$note}" : '')), 'problem', (int) $activity->id, $user);

        // The bell for staff (the reporting worker's own login excluded).
        Notifications::send(array_diff(Notifications::staffUserIds(), [(int) ($user->id ?? 0)]), 'problem', "Can't finish: {$reason}", "{$worker->name} · {$what}", (int) $activity->id);
    }

    /** An admin closes the problem; the worker sees it in their chat. Returns whether there was one. */
    public static function problemHandled($activity, $user, string $note = ''): bool
    {
        if (! self::clearProblem($activity)) {
            return false;
        }

        $what = self::visitLine(WorkerPortal::visitCards(collect([$activity]))->first());

        foreach (self::assignedWorkers($activity) as $worker) {
            WorkerChat::post($worker, 'admin', trim("Problem handled ({$what}).".($note !== '' ? "\n".mb_substr($note, 0, 1000) : '')), 'resolved', (int) $activity->id, $user);
        }

        Notifications::send(Notifications::workerUserIds(self::assignedWorkers($activity)->pluck('id')), 'handled', 'Problem handled', $what.($note !== '' ? ' · '.mb_substr($note, 0, 200) : ''), (int) $activity->id);

        return true;
    }

    /** Clears an open problem (visit marked done, or an admin handled it). Returns whether there was one. */
    public static function clearProblem($activity): bool
    {
        $additional = WorkerPortal::additional($activity);

        if (empty($additional['txn']['problem'])) {
            return false;
        }

        $additional['txn']['problem_history'][] = $additional['txn']['problem'] + ['cleared_at' => now()->toIso8601String()];
        unset($additional['txn']['problem']);
        self::saveAdditional($activity, $additional);

        return true;
    }

    /**
     * Saves one uploaded photo for the visit. Validation (type, size, count)
     * is done by the controller. Returns the new row id.
     */
    public static function storePhoto($activity, UploadedFile $file, ?Worker $worker, $user): int
    {
        $extension = strtolower($file->getClientOriginalExtension() ?: $file->guessExtension() ?: 'jpg');
        $path = $file->storeAs(self::PHOTO_DIR.'/'.$activity->id, Str::uuid()->toString().'.'.$extension, 'local');

        return (int) DB::table('txn_visit_photos')->insertGetId([
            'activity_id' => $activity->id,
            'worker_id' => $worker?->id,
            'user_id' => $user->id ?? null,
            'uploaded_by' => mb_substr($worker?->name ?? (string) ($user->name ?? 'Office'), 0, 120),
            'path' => $path,
            'original_name' => mb_substr((string) $file->getClientOriginalName(), 0, 255),
            'mime' => (string) ($file->getMimeType() ?: 'application/octet-stream'),
            'size' => (int) $file->getSize(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /** The file response for a photo row (inline for JPG/PNG/WebP, download otherwise). */
    public static function photoResponse(object $photo)
    {
        $disk = Storage::disk('local');

        abort_unless($disk->exists($photo->path), 404, 'The photo file is missing.');

        $name = $photo->original_name ?: basename($photo->path);
        $inline = in_array($photo->mime, self::INLINE_MIMES, true);

        return $disk->response($photo->path, $name, [
            'Content-Type' => $photo->mime,
            'Cache-Control' => 'private, max-age=86400',
            'X-Content-Type-Options' => 'nosniff',
        ], $inline ? 'inline' : 'attachment');
    }

    /** Active Krayin users whose role has every permission ("All"). */
    public static function adminEmails(): array
    {
        return DB::table('users')
            ->join('roles', 'roles.id', '=', 'users.role_id')
            ->where('roles.permission_type', 'all')
            ->where('users.status', 1)
            ->pluck('users.email')
            ->filter(fn ($email) => filter_var($email, FILTER_VALIDATE_EMAIL))
            ->unique()
            ->values()
            ->all();
    }

    /** One email to every admin (mail guard applies). Never throws. */
    public static function emailAdmins(string $subject, string $body): void
    {
        $to = self::adminEmails();

        if (! $to) {
            return;
        }

        if (! ServiceHealth::hasKey('mail')) {
            Log::warning('Krayin could not email the admins about a visit: '.ServiceHealth::noKey('mail'));

            return;
        }

        foreach ($to as $email) {
            try {
                Mail::raw($body, fn ($message) => $message->to($email)->subject($subject));
            } catch (Throwable $exception) {
                Log::error('Krayin could not email an admin about a visit.', ['subject' => $subject, 'error' => $exception->getMessage()]);
            }
        }
    }

    public static function assignedWorkers($activity): Collection
    {
        $ids = DB::table('activity_workers')->where('activity_id', $activity->id)->pluck('worker_id')->all();

        if (! empty($activity->worker_id)) {
            $ids[] = $activity->worker_id;
        }

        return Worker::query()->whereIn('id', array_unique(array_map('intval', $ids)))->get();
    }

    /** "Jane Doe, Tue Dec 2 9:00 AM" */
    public static function visitLine(?array $card): string
    {
        if (! $card) {
            return 'a visit';
        }

        return trim(($card['customer'] ?: $card['title']).($card['start'] ? ', '.$card['start']->format('D M j g:i A') : ''));
    }

    /** [lead id, person id] of a visit, for the event log. */
    public static function links(int $activityId): array
    {
        $lead = DB::table('lead_activities')->where('activity_id', $activityId)->value('lead_id');
        $person = DB::table('person_activities')->where('activity_id', $activityId)->value('person_id');

        return [$lead ? (int) $lead : null, $person ? (int) $person : null];
    }

    /** Straight to the row: no activity.update.* event, so Krayin workflows never email participants. */
    private static function saveAdditional($activity, array $additional): void
    {
        $activity->additional = json_encode($additional, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $activity->save();
    }
}
