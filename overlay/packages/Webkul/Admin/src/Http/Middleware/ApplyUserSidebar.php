<?php

namespace Webkul\Admin\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Webkul\Admin\Support\Portal\UserSidebar;
use Webkul\Admin\Support\Portal\WorkerPortal;

/**
 * Applies the logged-in user's own sidebar (order + hidden items, Customize
 * sidebar page) to config('menu.admin') before Krayin draws the sidebar.
 * Admin pages only; workers (My work only) are left alone. Added to the
 * "web" group in AppServiceProvider.
 */
class ApplyUserSidebar
{
    public function handle(Request $request, Closure $next)
    {
        $name = (string) ($request->route()?->getName() ?? '');
        $user = str_starts_with($name, 'admin.') ? auth()->guard('user')->user() : null;

        if ($user && ! WorkerPortal::isPortalOnly($user)) {
            $prefs = UserSidebar::prefs((int) $user->id);

            if ($prefs['order'] || $prefs['hidden']) {
                config(['menu.admin' => UserSidebar::apply((array) config('menu.admin', []), $prefs)]);
            }
        }

        return $next($request);
    }
}
