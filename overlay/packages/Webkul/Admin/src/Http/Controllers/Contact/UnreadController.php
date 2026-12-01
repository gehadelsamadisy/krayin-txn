<?php

namespace Webkul\Admin\Http\Controllers\Contact;

use Illuminate\Http\JsonResponse;
use Webkul\Admin\Http\Controllers\Controller;
use Webkul\Admin\Support\Portal\UnreadCounts;

/**
 * Unread messages for the sidebar badges and the new-message popup on every
 * admin page (layouts/index asks every few seconds while the tab is in front).
 * Only the sections the user's role may open (UnreadCounts::forAdmin).
 */
class UnreadController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json([
            'sections' => UnreadCounts::forAdmin(),
            // The bell in the top bar.
            'notifications' => \Webkul\Admin\Support\Portal\Notifications::unreadCount((int) auth()->guard('user')->id()),
        ])->header('Cache-Control', 'no-store');
    }
}
