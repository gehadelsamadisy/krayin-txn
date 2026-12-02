<?php

namespace Webkul\Admin\Support\Portal;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;
use Webkul\Admin\Support\Contact\YelpMessageStore;

/**
 * Unread messages for the sidebar badges and the "new message" popup
 * (layouts/index: one small request every few seconds, UnreadController).
 *
 * One entry per section the user may open (permission): Workers chat, Yelp
 * messages, SMS messages, Mail inbox. Each: count, latest (id, who, text) of
 * the newest unread message - the page shows a popup when that id changes.
 * A section that fails (e.g. the Yelp database is down) shows 0, never an error.
 */
final class UnreadCounts
{
    /** @return array<string, array{count: int, latest: ?array}> */
    public static function forAdmin(): array
    {
        $sections = [];

        if (bouncer()->hasPermission('workers_chat')) {
            $sections['workers_chat'] = self::safe(function () {
                $latest = DB::table('txn_worker_messages')->where('sender', 'worker')->whereNull('read_by_admin_at')->orderByDesc('id')->first(['id', 'sender_name', 'body']);

                return [WorkerChat::unreadForAdmins(), $latest ? ['id' => $latest->id, 'who' => $latest->sender_name, 'text' => $latest->body] : null];
            });
        }

        if (bouncer()->hasPermission('yelp_messages')) {
            $sections['yelp'] = self::safe(function () {
                $store = app(YelpMessageStore::class);
                $latest = $store->latestUnread();

                return [$store->unreadCount(), $latest ? ['id' => $latest->id, 'who' => $latest->user_name ?: 'A Yelp customer', 'text' => (string) $latest->text] : null];
            });
        }

        if (bouncer()->hasPermission('sms_messages')) {
            $sections['sms'] = self::safe(function () {
                $unread = DB::table('txn_sms_messages')->where('direction', 'in')->whereNull('read_at');
                $latest = (clone $unread)->orderByDesc('id')->first(['id', 'customer_number', 'person_id', 'body']);
                $who = $latest ? (($latest->person_id ? DB::table('persons')->where('id', $latest->person_id)->value('name') : null) ?: $latest->customer_number) : null;

                return [(clone $unread)->count(), $latest ? ['id' => $latest->id, 'who' => $who, 'text' => (string) $latest->body] : null];
            });
        }

        if (bouncer()->hasPermission('mail.inbox') || bouncer()->hasPermission('mail')) {
            $sections['mail'] = self::safe(function () {
                $unread = DB::table('emails')->whereNull('parent_id')->where('is_read', 0)->where('folders', 'like', '%"inbox"%');
                $latest = (clone $unread)->orderByDesc('updated_at')->orderByDesc('id')->first(['id', 'name', 'subject', 'updated_at']);

                // The thread's id plus its last change: a new reply in the same thread counts as new.
                return [(clone $unread)->count(), $latest ? ['id' => $latest->id.'-'.$latest->updated_at, 'who' => $latest->name, 'text' => (string) $latest->subject] : null];
            });
        }

        // Human Review Needed: replies and new leads waiting for a person (count only, no popup).
        if (bouncer()->hasPermission('ai_reviews')) {
            $sections['reviews'] = self::safe(fn () => [\Webkul\Admin\Support\Contact\HumanReview::count(), null]);
        }

        return $sections;
    }

    /** The worker's unread office messages (My work > Chat button). */
    public static function forWorker(int $workerId): array
    {
        return self::safe(function () use ($workerId) {
            $latest = DB::table('txn_worker_messages')->where('worker_id', $workerId)->where('sender', 'admin')->whereNull('read_by_worker_at')->orderByDesc('id')->first(['id', 'sender_name', 'body']);

            return [WorkerChat::unreadForWorker($workerId), $latest ? ['id' => $latest->id, 'who' => $latest->sender_name ?: 'The office', 'text' => $latest->body] : null];
        });
    }

    private static function safe(\Closure $read): array
    {
        try {
            [$count, $latest] = $read();
        } catch (Throwable) {
            return ['count' => 0, 'latest' => null];
        }

        if ($latest) {
            $latest['id'] = (string) $latest['id'];
            $latest['text'] = Str::limit(trim(preg_replace('/\s+/', ' ', strip_tags((string) $latest['text']))), 90);
        }

        return ['count' => (int) $count, 'latest' => $latest];
    }
}
