{{-- My work page frame: no Krayin admin menus, just the company, the worker and Log out.
     Pages: @extends('admin::portal.layout'), @section('title'), @section('content'); extra assets via @push('styles') / @push('scripts'). --}}
@php
    $company = (string) config('lead_messages.company', 'TXN Home Services');
    $accent = preg_match('/^#[0-9a-fA-F]{6}$/', (string) config('lead_messages.accent')) ? config('lead_messages.accent') : '#0B84C6';
    $user = auth()->guard('user')->user();
    $chatWorker = $user ? \Webkul\Admin\Models\Worker::forUser($user) : null;
    $chatUnread = $chatWorker ? \Webkul\Admin\Support\Portal\WorkerChat::unreadForWorker($chatWorker->id) : 0;
    $bellUnread = $user ? \Webkul\Admin\Support\Portal\Notifications::unreadCount((int) $user->id) : 0;
@endphp
<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="{{ $accent }}">
    <meta name="robots" content="noindex">
    <title>@yield('title', 'My work') · {{ $company }}</title>
    @include('admin::portal.my-work.partials.styles', ['accent' => $accent])
    @stack('styles')
</head>
<body class="mw-body">
    <header class="mw-bar">
        <a class="mw-brand" href="{{ route('admin.my_work.index') }}">{{ $company }}</a>
        @if ($user)
            {{-- The bell: new, moved and cancelled visits (NotificationController). --}}
            <a href="{{ route('admin.notifications.index') }}" class="mw-bar-chat mw-bar-bell" aria-label="Notifications" title="Notifications" @if (request()->routeIs('admin.notifications.*')) aria-current="page" @endif>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/></svg>
                <span class="mw-bar-count" id="mw-bell-count" @if (! $bellUnread) hidden @endif>{{ $bellUnread > 99 ? '99+' : $bellUnread }}</span>
            </a>
        @endif
        @if ($chatWorker)
            <a href="{{ route('admin.my_work.chat') }}" class="mw-bar-chat" @if (request()->routeIs('admin.my_work.chat')) aria-current="page" @endif>
                <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
                Chat
                <span class="mw-bar-count" id="mw-chat-count" @if (! $chatUnread) hidden @endif>{{ $chatUnread }}</span>
            </a>
        @endif
        @if ($user)
            <span class="mw-bar-user">{{ $user->name }}</span>
            <form method="POST" action="{{ route('admin.session.destroy') }}">
                @csrf
                @method('DELETE')
                <button type="submit" class="mw-bar-out">Log out</button>
            </form>
        @endif
    </header>

    <main class="mw">
        @foreach (['success' => 'is-ok', 'warning' => 'is-warn', 'error' => 'is-bad'] as $key => $kind)
            @if (session($key))
                <p class="mw-flash {{ $kind }}" role="status">{{ session($key) }}</p>
            @endif
        @endforeach

        @yield('content')
    </main>

    @stack('scripts')

    {{-- The Chat button's count of unread office messages, kept up to date (no popups). One small request
         every N seconds while the page is in front (MyWorkController::chatUnread). Not on the chat page
         itself (it updates live and clears the count). Settings > Automation > Field visits. --}}
    @if ($chatWorker && config('automation.visits.message_popups', true) && ! request()->routeIs('admin.my_work.chat'))
        <script>
            (() => {
                const URL_UNREAD = @json(route('admin.my_work.chat.unread'));
                const EVERY = Math.max(5, Number(@json((int) config('automation.visits.popup_check_seconds', 10))) || 10) * 1000;

                const check = async () => {
                    try {
                        const response = await fetch(URL_UNREAD, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', cache: 'no-store' });
                        if (! response.ok) return;
                        const data = await response.json();
                        const badge = document.getElementById('mw-chat-count');
                        if (badge) {
                            badge.textContent = data.count > 99 ? '99+' : String(data.count);
                            badge.hidden = ! data.count;
                        }
                        const bell = document.getElementById('mw-bell-count');
                        if (bell && data.notifications !== undefined) {
                            bell.textContent = data.notifications > 99 ? '99+' : String(data.notifications);
                            bell.hidden = ! data.notifications;
                        }
                    } catch (error) {
                        // No signal for a moment: the next check catches up.
                    }
                };

                let timer = null;
                const schedule = () => { clearTimeout(timer); if (! document.hidden) timer = setTimeout(async () => { await check(); schedule(); }, EVERY); };
                document.addEventListener('visibilitychange', () => { if (! document.hidden) check(); schedule(); });
                schedule();
            })();
        </script>
    @endif
</body>
</html>
