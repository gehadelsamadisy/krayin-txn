<?php

namespace Webkul\Admin\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Webkul\Admin\Support\Portal\UserSidebar;

/**
 * Customize sidebar: each user puts the main sidebar items in their own order
 * and hides the ones they don't use (Support\Portal\UserSidebar). Open to every
 * logged-in admin user (it only changes their own sidebar); workers never get
 * here (WorkerPortalGate).
 */
class SidebarController extends Controller
{
    public function edit(): View
    {
        $userId = (int) auth()->guard('user')->id();
        $items = UserSidebar::items();
        $prefs = UserSidebar::prefs($userId);

        // Show them in the user's current order.
        $current = UserSidebar::apply(array_map(fn ($item, $i) => ['key' => $item['key'], 'sort' => $i + 1], $items, array_keys($items)), ['order' => $prefs['order'], 'hidden' => []]);
        $rank = collect($current)->pluck('sort', 'key');
        usort($items, fn ($a, $b) => ($rank[$a['key']] ?? 0) <=> ($rank[$b['key']] ?? 0));

        return view('admin::sidebar.edit', [
            'items' => $items,
            'hidden' => $prefs['hidden'],
            'customized' => (bool) ($prefs['order'] || $prefs['hidden']),
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $keys = array_column(UserSidebar::items(), 'key');

        $data = $request->validate([
            'order' => ['required', 'array'],
            'order.*' => ['string', Rule::in($keys)],
            'shown' => ['array'],
            'shown.*' => ['string', Rule::in($keys)],
        ]);

        $shown = array_merge($data['shown'] ?? [], UserSidebar::ALWAYS_SHOWN);
        UserSidebar::save((int) auth()->guard('user')->id(), $data['order'], array_values(array_diff($keys, $shown)));

        return redirect()->route('admin.sidebar.edit')->with('success', 'Sidebar saved.');
    }

    public function reset(): RedirectResponse
    {
        UserSidebar::reset((int) auth()->guard('user')->id());

        return redirect()->route('admin.sidebar.edit')->with('success', 'Sidebar back to the standard order, everything shown.');
    }
}
