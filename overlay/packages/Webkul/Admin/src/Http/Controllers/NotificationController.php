<?php

namespace Webkul\Admin\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Webkul\Admin\Support\Portal\Notifications;
use Webkul\Admin\Support\Portal\WorkerPortal;

/**
 * The bell: notifications inside Krayin (Support\Portal\Notifications), for every
 * user, admins and workers. Only the user's own notifications. Workers reach these
 * routes too (WorkerPortalGate lets admin.notifications.* through).
 */
class NotificationController extends Controller
{
    /** "See all": admins in the Krayin frame, workers in the My work frame. */
    public function index(Request $request): View
    {
        $page = max(1, (int) $request->query('page', 1));
        $items = Notifications::latest($this->userId(), 51, ($page - 1) * 50);

        return view($this->isWorker() ? 'admin::portal.notifications' : 'admin::notifications.index', [
            'items' => $items->take(50),
            'page' => $page,
            'more' => $items->count() > 50,
            'unread' => Notifications::unreadCount($this->userId()),
        ]);
    }

    /** The bell's drop-down (admin top bar): the latest few, loaded when it opens. */
    public function list(): View
    {
        return view('admin::notifications.list', [
            'items' => Notifications::latest($this->userId(), 12),
            'unread' => Notifications::unreadCount($this->userId()),
        ]);
    }

    /** Marks it read and opens what it is about. */
    public function open(int $id): RedirectResponse
    {
        $item = Notifications::find($this->userId(), $id);

        abort_unless($item, 404);
        Notifications::markRead($this->userId(), $id);

        return redirect()->to($this->target($item));
    }

    public function readAll(Request $request): RedirectResponse|JsonResponse
    {
        Notifications::markAllRead($this->userId());

        return $request->expectsJson()
            ? response()->json(['unread' => 0])
            : redirect()->back(fallback: route('admin.notifications.index'));
    }

    /**
     * A visit that moved to another worker -> the stored link (their Day page). A worker -> their
     * visit page in My work (a cancelled one shows as Cancelled). Staff -> the appointment page,
     * or the activity form without the Appointments permission.
     */
    private function target(object $item): string
    {
        if ($item->link) {
            return $item->link;
        }

        if (! $item->activity_id) {
            return route('admin.notifications.index');
        }

        if ($this->isWorker()) {
            return route('admin.my_work.visits.show', $item->activity_id);
        }

        return bouncer()->hasPermission('appointments')
            ? route('admin.appointments.show', $item->activity_id)
            : route('admin.activities.edit', $item->activity_id);
    }

    private function userId(): int
    {
        return (int) auth()->guard('user')->id();
    }

    private function isWorker(): bool
    {
        return WorkerPortal::isPortalOnly(auth()->guard('user')->user());
    }
}
