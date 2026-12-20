{{-- One notification (the bell's list and the "See all" pages). Data: $n (txn_notifications row). Plain HTML: used inside v-pre. --}}
@php
    $kinds = [
        'booked' => ['New visit', '#16a34a'],
        'moved' => ['Moved', '#d97706'],
        'removed' => ['Removed', '#6b7280'],
        'cancelled' => ['Cancelled', '#dc2626'],
        'problem' => ["Can't finish", '#dc2626'],
        'handled' => ['Handled', '#16a34a'],
        'reminder' => ['Reminder', '#0e90d9'],
    ];
    [$kindLabel, $kindColor] = $kinds[$n->kind] ?? ['Notice', '#0e90d9'];
@endphp
<a href="{{ route('admin.notifications.open', $n->id) }}" @class(['txn-note', 'is-unread' => ! $n->read_at])>
    <span class="txn-note-dot" style="background: {{ $kindColor }}" aria-hidden="true"></span>
    <span class="txn-note-main">
        <span class="txn-note-title">{{ $n->title }}</span>
        @if ($n->body)
            <span class="txn-note-body">{{ $n->body }}</span>
        @endif
        <span class="txn-note-meta">{{ $kindLabel }} · {{ \Carbon\Carbon::parse($n->created_at)->diffForHumans() }}@unless ($n->read_at) · <strong>New</strong>@endunless</span>
    </span>
</a>
