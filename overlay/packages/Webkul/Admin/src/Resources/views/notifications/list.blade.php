{{-- The bell's drop-down in the admin top bar (NotificationController::list), loaded each time it opens. --}}
<div class="txn-bell-head">
    <strong>Notifications</strong>
    @if ($unread)
        <form method="POST" action="{{ route('admin.notifications.read_all') }}" data-bell-read-all>
            @csrf
            <button type="submit">Mark all read</button>
        </form>
    @endif
</div>

<div class="txn-bell-items">
    @forelse ($items as $n)
        @include('admin::notifications.item', ['n' => $n])
    @empty
        <p class="txn-bell-empty">No notifications yet. New, moved and cancelled visits show up here.</p>
    @endforelse
</div>

<a class="txn-bell-all" href="{{ route('admin.notifications.index') }}">See all</a>
