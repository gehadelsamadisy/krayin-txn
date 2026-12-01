{{-- My work page frame: no Krayin admin menus, just the company, the worker and Log out.
     Pages: @extends('admin::portal.layout'), @section('title'), @section('content'); extra assets via @push('styles') / @push('scripts'). --}}
@php
    $company = (string) config('lead_messages.company', 'TXN Home Services');
    $accent = preg_match('/^#[0-9a-fA-F]{6}$/', (string) config('lead_messages.accent')) ? config('lead_messages.accent') : '#0B84C6';
    $user = auth()->guard('user')->user();
    $chatWorker = $user ? \Webkul\Admin\Models\Worker::forUser($user) : null;
    $chatUnread = $chatWorker ? \Webkul\Admin\Support\Portal\WorkerChat::unreadForWorker($chatWorker->id) : 0;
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

    {{-- New message from the office: the Chat button's count pulses and a popup shows who wrote, with "Open chat".
         One small request every N seconds while the page is in front (MyWorkController::chatUnread).
         Not on the chat page itself (new messages appear there live). Settings > Automation > Field visits. --}}
    @if ($chatWorker && config('automation.visits.message_popups', true))
        <style>
            .mw-bar-count.is-new { animation: mw-count-pulse 1s ease-out 3; }
            @keyframes mw-count-pulse { 0% { box-shadow: 0 0 0 0 rgba(255, 255, 255, .8); } 100% { box-shadow: 0 0 0 10px rgba(255, 255, 255, 0); } }
            .mw-toast { position: fixed; left: 12px; right: 12px; top: calc(64px + env(safe-area-inset-top)); z-index: 50; max-width: 480px; margin: 0 auto; display: flex; gap: 12px; align-items: center; padding: 14px; border-radius: 14px; background: #fff; color: var(--ink); border-left: 5px solid var(--accent); box-shadow: 0 12px 32px rgba(0, 0, 0, .22); animation: mw-toast-in .25s ease-out; }
            .mw-toast-main { flex: 1; min-width: 0; }
            .mw-toast-main strong { display: block; font-size: 16px; }
            .mw-toast-main span { display: block; color: var(--muted); font-size: 15px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .mw-toast-close { border: 0; background: none; color: var(--muted); font-size: 24px; line-height: 1; padding: 4px; }
            @keyframes mw-toast-in { from { opacity: 0; transform: translateY(-8px); } to { opacity: 1; transform: none; } }
            @media (prefers-reduced-motion: reduce) { .mw-toast, .mw-bar-count.is-new { animation: none; } }
        </style>
        <script>
            (() => {
                const URL_UNREAD = @json(route('admin.my_work.chat.unread'));
                const URL_CHAT = @json(route('admin.my_work.chat'));
                const EVERY = Math.max(5, Number(@json((int) config('automation.visits.popup_check_seconds', 10))) || 10) * 1000;
                const SEEN_KEY = 'mw-chat-seen-{{ $chatWorker->id }}';
                const onChat = @json(request()->routeIs('admin.my_work.chat'));

                const toast = (latest) => {
                    document.querySelector('.mw-toast')?.remove();
                    const item = document.createElement('div');
                    item.className = 'mw-toast';
                    item.setAttribute('role', 'status');
                    const main = document.createElement('div');
                    main.className = 'mw-toast-main';
                    const title = document.createElement('strong');
                    title.textContent = 'New message from ' + (latest.who || 'the office');
                    const text = document.createElement('span');
                    text.textContent = latest.text || '';
                    main.append(title, text);
                    const open = document.createElement('a');
                    open.className = 'mw-btn is-primary';
                    open.href = URL_CHAT;
                    open.textContent = 'Open chat';
                    const close = document.createElement('button');
                    close.type = 'button';
                    close.className = 'mw-toast-close';
                    close.setAttribute('aria-label', 'Close');
                    close.textContent = '×';
                    close.addEventListener('click', () => item.remove());
                    item.append(main, open, close);
                    document.body.appendChild(item);
                    setTimeout(() => item.remove(), 20000);
                    if (navigator.vibrate) navigator.vibrate(200);
                };

                const check = async () => {
                    try {
                        const response = await fetch(URL_UNREAD, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', cache: 'no-store' });
                        if (! response.ok) return;
                        const data = await response.json();
                        const badge = document.getElementById('mw-chat-count');
                        const latest = data.latest;
                        const isNew = !! latest && data.count > 0 && localStorage.getItem(SEEN_KEY) !== latest.id;

                        if (badge && ! onChat) {
                            badge.textContent = data.count > 99 ? '99+' : String(data.count);
                            badge.hidden = ! data.count;
                            if (isNew) { badge.classList.remove('is-new'); void badge.offsetWidth; badge.classList.add('is-new'); }
                        }
                        if (isNew && ! onChat) toast(latest);
                        if (latest) localStorage.setItem(SEEN_KEY, latest.id);
                    } catch (error) {
                        // No signal for a moment: the next check catches up.
                    }
                };

                let timer = null;
                const schedule = () => { clearTimeout(timer); if (! document.hidden) timer = setTimeout(async () => { await check(); schedule(); }, EVERY); };
                document.addEventListener('visibilitychange', () => { if (! document.hidden) check(); schedule(); });
                check();
                schedule();
            })();
        </script>
    @endif
</body>
</html>
