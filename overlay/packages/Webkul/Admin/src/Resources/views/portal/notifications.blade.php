{{-- My work > Notifications (the bell in the top bar): the worker's own visits booked, moved, removed and
     cancelled, and "problem handled" answers. NotificationController::index. --}}
@extends('admin::portal.layout')

@section('title', 'Notifications')

@push('styles')
    @include('admin::notifications.styles')
    <style>
        .mw-notes-list { padding: 0; overflow: hidden; }
        .mw-notes-list .txn-note { padding: 14px 16px; }
        .mw-notes-list .txn-note-title { font-size: 16px; }
        .mw-notes-list .txn-note-body { font-size: 15px; }
        .mw-notes-list .txn-note-meta { font-size: 13px; }
    </style>
@endpush

@section('content')
    <div class="mw-page">
        <div class="mw-head">
            <div class="mw-head-text">
                <h1 class="mw-title">Notifications</h1>
                <p class="mw-summary">New, moved and cancelled visits. Tap one to open it.</p>
            </div>
            @if ($unread)
                <form method="POST" action="{{ route('admin.notifications.read_all') }}">
                    @csrf
                    <button type="submit" class="mw-btn">Mark all read ({{ $unread }})</button>
                </form>
            @endif
        </div>

        <section class="mw-panel mw-notes-list">
            @forelse ($items as $n)
                @include('admin::notifications.item', ['n' => $n])
            @empty
                <p class="mw-sub" style="margin: 0; padding: 18px;">No notifications yet.</p>
            @endforelse
        </section>

        <div style="display: flex; gap: 8px;">
            @if ($page > 1)
                <a class="mw-btn" href="{{ route('admin.notifications.index', ['page' => $page - 1]) }}">Newer</a>
            @endif
            @if ($more)
                <a class="mw-btn" href="{{ route('admin.notifications.index', ['page' => $page + 1]) }}">Older</a>
            @endif
        </div>
    </div>
@endsection
