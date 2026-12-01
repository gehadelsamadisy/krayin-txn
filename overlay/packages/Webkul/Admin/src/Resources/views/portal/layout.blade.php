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
</body>
</html>
