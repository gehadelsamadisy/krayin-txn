<?php

namespace Webkul\Admin\Support\Portal;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;
use Webkul\Admin\Models\Worker;
use Webkul\Admin\Support\Contact\PipelineEvents;
use Webkul\Admin\Support\Contact\SmsSender;

/**
 * Workers chat: one conversation per worker with the office (txn_worker_messages).
 *
 *   Worker side  My work > Chat (button in the top bar).
 *   Admin side   sidebar "Workers chat" (Contact\WorkersChatController).
 *
 * A worker's message emails every admin (automation.visits.chat_admin_email);
 * an admin's answer texts the worker (automation.visits.chat_worker_sms).
 * A message can point at a visit (activity_id): "Can't finish" reports do.
 * Both pages update live through a marker in the cache (LiveStream).
 */
final class WorkerChat
{
    private const VERSION_KEY = 'txn.workers-chat.version';

    /** $sender: worker | admin. $kind: message | problem | resolved. Returns the new id. */
    public static function post(Worker $worker, string $sender, string $body, string $kind = 'message', ?int $activityId = null, $user = null): int
    {
        $name = $sender === 'worker' ? $worker->name : (trim((string) ($user->name ?? '')) ?: 'Office');

        $id = (int) DB::table('txn_worker_messages')->insertGetId([
            'worker_id' => $worker->id,
            'activity_id' => $activityId,
            'sender' => $sender,
            'user_id' => $user->id ?? null,
            'sender_name' => mb_substr($name, 0, 120),
            'kind' => $kind,
            'body' => $body,
            // Your own message counts as read on your side.
            'read_by_admin_at' => $sender === 'admin' ? now() : null,
            'read_by_worker_at' => $sender === 'worker' ? now() : null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        self::touch($worker->id);

        [$leadId, $personId] = $activityId ? VisitThread::links($activityId) : [null, null];
        $short = mb_strimwidth($body, 0, 200, '…');
        [$event, $summary] = match ($kind) {
            'problem' => ['visit_problem', "{$worker->name} can't finish a visit: {$short}"],
            'resolved' => ['visit_problem_handled', "{$name} marked {$worker->name}'s problem handled: {$short}"],
            default => ['worker_message', $sender === 'worker' ? "{$worker->name} wrote to the office: {$short}" : "{$name} wrote to {$worker->name}: {$short}"],
        };
        PipelineEvents::record($event, $summary, ['worker_id' => $worker->id, 'message_id' => $id, 'activity_id' => $activityId], $leadId, $personId);

        if ($sender === 'worker' && config('automation.visits.chat_admin_email', true)) {
            VisitThread::emailAdmins(
                $kind === 'problem' ? "Problem: {$worker->name} can't finish a visit" : "Message from {$worker->name}",
                implode("\n", [
                    $kind === 'problem' ? "{$worker->name} can't finish a visit:" : "{$worker->name} wrote:",
                    '',
                    $body,
                    '',
                    'Answer in Krayin: '.route('admin.workers_chat.index', ['worker' => $worker->id]),
                ])
            );
        }

        if ($sender === 'admin' && $kind === 'message' && config('automation.visits.chat_worker_sms', true) && filled($worker->phone)) {
            try {
                app(SmsSender::class)->sendToStaff($worker->phone, mb_strimwidth("Office ({$name}): {$body}", 0, 300, '…').' Reply: '.route('admin.my_work.chat'));
            } catch (Throwable) {
                // Logged by the sender; a failed text never stops the message.
            }
        }

        return $id;
    }

    /** The worker's conversation, oldest first (the latest $limit). */
    public static function thread(int $workerId, int $limit = 300): Collection
    {
        return DB::table('txn_worker_messages')
            ->where('worker_id', $workerId)
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->reverse()
            ->values();
    }

    /** $reader: worker | admin. Marks the other side's messages read. */
    public static function markRead(int $workerId, string $reader): void
    {
        $column = $reader === 'admin' ? 'read_by_admin_at' : 'read_by_worker_at';
        $changed = DB::table('txn_worker_messages')->where('worker_id', $workerId)->whereNull($column)->update([$column => now()]);

        if ($changed) {
            self::touch($workerId);
        }
    }

    /** Office messages the worker hasn't seen. */
    public static function unreadForWorker(int $workerId): int
    {
        try {
            return (int) DB::table('txn_worker_messages')->where('worker_id', $workerId)->where('sender', 'admin')->whereNull('read_by_worker_at')->count();
        } catch (Throwable) {
            return 0; // before the migration
        }
    }

    /** Worker messages no admin has seen (all workers). */
    public static function unreadForAdmins(): int
    {
        try {
            return (int) DB::table('txn_worker_messages')->where('sender', 'worker')->whereNull('read_by_admin_at')->count();
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * The admin list: every worker with a conversation (and every active
     * worker without one), unread first, then the newest message.
     *
     * @return Collection<int, array{worker: Worker, last: ?object, unread: int, problems: int}>
     */
    public static function conversations(): Collection
    {
        $last = DB::table('txn_worker_messages')
            ->selectRaw('worker_id, MAX(id) AS last_id, SUM(CASE WHEN sender = \'worker\' AND read_by_admin_at IS NULL THEN 1 ELSE 0 END) AS unread')
            ->groupBy('worker_id')
            ->get()
            ->keyBy('worker_id');
        $messages = DB::table('txn_worker_messages')->whereIn('id', $last->pluck('last_id')->all())->get()->keyBy('worker_id');
        $workers = Worker::query()->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $last->keys()->all()))->orderBy('name')->get();

        return $workers->map(fn (Worker $worker) => [
            'worker' => $worker,
            'last' => $messages[$worker->id] ?? null,
            'unread' => (int) ($last[$worker->id]->unread ?? 0),
            'problems' => self::openProblems($worker),
        ])->sortBy(fn ($row) => [
            $row['unread'] > 0 ? 0 : 1,
            $row['last'] ? -$row['last']->id : PHP_INT_MAX,
            $row['worker']->name,
        ])->values();
    }

    /** Visits of this worker with an open "Can't finish". */
    public static function openProblems(Worker $worker): int
    {
        return $worker->assignedActivities()->where('activities.additional', 'like', '%"problem":{%')->count();
    }

    /** Live-page markers: all chats (admins) and one worker's chat. */
    public static function version(?int $workerId = null): string
    {
        return (string) Cache::get(self::VERSION_KEY.($workerId ? ".{$workerId}" : ''), '0');
    }

    public static function touch(int $workerId): void
    {
        try {
            $mark = uniqid('', true);
            Cache::forever(self::VERSION_KEY, $mark);
            Cache::forever(self::VERSION_KEY.".{$workerId}", $mark);
        } catch (Throwable) {
            // A cache problem must never stop a message.
        }
    }
}
