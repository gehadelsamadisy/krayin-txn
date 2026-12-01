{{-- One stop on the day timeline. Data: $card (WorkerPortal::visitCards). --}}
@php
    $time = fn ($value) => $value ? $value->format('g:i') : '';
    $ampm = fn ($value) => $value ? $value->format('A') : '';
    $statusLabels = ['upcoming' => 'Upcoming', 'now' => 'Now', 'past' => 'Not marked done', 'done' => 'Done', 'problem' => "Couldn't finish", 'cancelled' => 'Cancelled'];
    $status = $card['status'];
    $detailUrl = route('admin.my_work.visits.show', $card['id']);
    $notes = (string) ($card['request'] ?? '');
@endphp

<li @class(['mw-stopline', 'is-'.$status])>
    <div class="mw-stopline-time">{{ $time($card['start']) }}<small>{{ $ampm($card['start']) }}</small></div>
    <div class="mw-rail" aria-hidden="true"></div>

    <article id="visit-{{ $card['id'] }}" class="mw-panel mw-card">
        <div class="mw-card-top">
            <h2 class="mw-name"><a href="{{ $detailUrl }}">{{ $card['customer'] ?: $card['title'] }}</a></h2>
            <span class="mw-chip is-{{ $status }}">{{ $statusLabels[$status] }}</span>
        </div>

        <div class="mw-meta">
            <span class="mw-sub">{{ $card['start'] ? $card['start']->format('g:i A') : '' }} – {{ $card['end'] ? $card['end']->format('g:i A') : '' }}</span>
            @if ($card['service'])
                <span class="mw-chip">{{ $card['service'] }}</span>
            @endif
            @if ($card['is_task'])
                <span class="mw-chip">Internal booking</span>
            @endif
        </div>

        @if ($card['address'])
            <div class="mw-sub">{{ $card['address'] }}</div>
        @endif

        @if ($notes !== '' && $status !== 'cancelled')
            <div class="mw-notes"><span class="mw-notes-label">Customer wrote</span>{{ $notes }}</div>
        @endif

        @if ($status !== 'cancelled')
            <div class="mw-actions">
                @if ($card['phones'])
                    <a class="mw-btn" href="tel:{{ preg_replace('/[^\d+]/', '', $card['phones'][0]) }}">
                        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/></svg>
                        Call
                    </a>
                @endif
                @include('admin::partials.maps-button', ['maps' => $card['maps'], 'class' => 'mw-btn', 'text' => 'Maps'])
                <a class="mw-btn is-primary" href="{{ $detailUrl }}">Open visit</a>
            </div>
        @endif
    </article>
</li>
