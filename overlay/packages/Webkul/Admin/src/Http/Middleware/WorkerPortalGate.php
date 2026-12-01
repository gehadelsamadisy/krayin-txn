<?php

namespace Webkul\Admin\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Webkul\Admin\Support\Portal\WorkerPortal;

/**
 * Keeps a worker (a user whose role grants only My work, see
 * WorkerPortal::isPortalOnly) inside the portal:
 *
 * - the dashboard (Krayin's landing page after login, and the logo link)
 *   sends them to My work instead of "unauthorized";
 * - other admin pages are closed to them, including Krayin pages that are
 *   not behind any permission (searches, look-ups), so they never see
 *   customers outside their own visits.
 *
 * Everyone else (admins, office staff) is not affected. Added to the "web"
 * group in AppServiceProvider.
 */
class WorkerPortalGate
{
    /** Admin routes a worker may still open (login, logout, own account, password reset). */
    private const OPEN = [
        'admin.my_work.*',
        'admin.notifications.*',
        'admin.session.*',
        'admin.user.account.*',
        'admin.forgot_password.*',
        'admin.reset_password.*',
    ];

    public function handle(Request $request, Closure $next)
    {
        $route = $request->route();
        $name = $route ? (string) $route->getName() : '';

        if (! str_starts_with($name, 'admin.')) {
            return $next($request);
        }

        $user = auth()->guard('user')->user();

        if (! $user || ! WorkerPortal::isPortalOnly($user)) {
            return $next($request);
        }

        if ($name === 'admin.dashboard.index') {
            return redirect()->route('admin.my_work.index');
        }

        if (! $request->routeIs(...self::OPEN)) {
            abort(403, 'Workers only have My work.');
        }

        return $next($request);
    }
}
