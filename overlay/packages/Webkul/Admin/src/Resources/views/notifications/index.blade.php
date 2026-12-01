{{-- Notifications > See all (admins and office staff; workers get portal/notifications). NotificationController::index. --}}
<x-admin::layouts>
    <x-slot:title>
        Notifications
    </x-slot>

    @include('admin::settings.txn.partials.tc-styles')

    <div class="tc nt-page" v-pre>
        <div class="tc-top">
            <span class="tc-top-icon">@include('admin::settings.txn.partials.icon', ['name' => 'bell', 'size' => 22])</span>
            <div class="tc-top-text">
                <span class="tc-crumb">Your account</span>
                <h1>Notifications</h1>
                <p>Visits booked, moved and cancelled, and "Can't finish" reports from workers. Click one to open the visit.</p>
            </div>
            @if ($unread)
                <form method="POST" action="{{ route('admin.notifications.read_all') }}">
                    @csrf
                    <button type="submit" class="secondary-button">Mark all read ({{ $unread }})</button>
                </form>
            @endif
        </div>

        <section class="tc-card is-plain nt-list">
            @forelse ($items as $n)
                @include('admin::notifications.item', ['n' => $n])
            @empty
                <p class="txn-bell-empty">No notifications yet.</p>
            @endforelse
        </section>

        <div class="nt-pages">
            @if ($page > 1)
                <a class="secondary-button" href="{{ route('admin.notifications.index', ['page' => $page - 1]) }}">Newer</a>
            @endif
            @if ($more)
                <a class="secondary-button" href="{{ route('admin.notifications.index', ['page' => $page + 1]) }}">Older</a>
            @endif
        </div>
    </div>

    @pushOnce('styles')
        <style>
            .tc.nt-page { display: flex; flex-direction: column; gap: 16px; max-width: 820px; }
            .tc .nt-list { padding: 0; overflow: hidden; }
            .tc .nt-pages { display: flex; gap: 8px; }
        </style>
    @endPushOnce
</x-admin::layouts>
