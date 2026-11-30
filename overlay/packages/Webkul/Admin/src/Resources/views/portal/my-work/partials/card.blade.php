{{-- One visit on the day list. Data: $card (WorkerPortal::visitCards). --}}
@php
    $time = fn ($value) => $value ? $value->format('g:i A') : '';
    $statusLabels = ['upcoming' => 'Upcoming', 'now' => 'Now', 'past' => 'Not marked done', 'done' => 'Done', 'cancelled' => 'Cancelled'];
    $status = $card['status'];
    $canUpdate = bouncer()->hasPermission('my_work.visits.update');
    $detailUrl = route('admin.my_work.visits.show', $card['id']);
    $notes = collect([$card['request'], $card['booking_notes']])->filter()->implode("\n");
@endphp

<article id="visit-{{ $card['id'] }}" @class(['mw-panel', 'mw-card', 'is-'.$status, 'is-task' => $card['is_task'] && $status !== 'done' && $status !== 'cancelled'])>
    <div class="mw-card-top">
        <span class="mw-time">{{ $time($card['start']) }} – {{ $time($card['end']) }}</span>
        <span class="mw-chip is-{{ $status }}">{{ $statusLabels[$status] }}</span>
    </div>

    <div>
        <h2 class="mw-name"><a href="{{ $detailUrl }}">{{ $card['customer'] ?: $card['title'] }}</a></h2>
        @if ($card['service'] || $card['is_task'])
            <div style="margin-top: 6px; display: flex; gap: 6px; flex-wrap: wrap;">
                @if ($card['service'])
                    <span class="mw-chip is-service">{{ $card['service'] }}</span>
                @endif
                @if ($card['is_task'])
                    <span class="mw-chip">Internal booking</span>
                @endif
            </div>
        @endif
    </div>

    @if ($card['address'])
        <div class="mw-sub">{{ $card['address'] }}</div>
    @endif

    @if ($notes !== '')
        <div class="mw-notes is-clipped">{{ $notes }}</div>
    @endif

    @if ($status !== 'cancelled')
        <div class="mw-actions">
            @foreach ($card['phones'] as $phone)
                <a class="mw-btn" href="tel:{{ preg_replace('/[^\d+]/', '', $phone) }}">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M22 16.9v3a2 2 0 0 1-2.2 2 19.8 19.8 0 0 1-8.6-3.1 19.5 19.5 0 0 1-6-6A19.8 19.8 0 0 1 2.1 4.2 2 2 0 0 1 4.1 2h3a2 2 0 0 1 2 1.7c.1 1 .4 1.9.7 2.8a2 2 0 0 1-.5 2.1L8 9.9a16 16 0 0 0 6 6l1.3-1.3a2 2 0 0 1 2.1-.4c.9.3 1.8.6 2.8.7a2 2 0 0 1 1.7 2z"/></svg>
                    Call {{ $phone }}
                </a>
            @endforeach
            @if ($card['maps_url'])
                <a class="mw-btn" href="{{ $card['maps_url'] }}" target="_blank" rel="noopener">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s-7-6.2-7-12a7 7 0 0 1 14 0c0 5.8-7 12-7 12z"/><circle cx="12" cy="10" r="2.5"/></svg>
                    Open in Maps
                </a>
            @endif
            <a class="mw-btn" href="{{ $detailUrl }}">Details &amp; notes</a>
        </div>

        @if ($canUpdate)
            @if ($status === 'done')
                <div class="mw-done-line">
                    <span>&#10003; Done{{ $card['done_at'] ? ' at '.\Carbon\Carbon::parse($card['done_at'])->setTimezone(config('slot_finder.timezone'))->format('g:i A') : '' }}</span>
                    <form method="POST" action="{{ route('admin.my_work.visits.done', $card['id']) }}">
                        @csrf
                        <input type="hidden" name="done" value="0">
                        <input type="hidden" name="from" value="day">
                        <button type="submit" class="mw-btn is-link">Undo</button>
                    </form>
                </div>
            @else
                <form method="POST" action="{{ route('admin.my_work.visits.done', $card['id']) }}">
                    @csrf
                    <input type="hidden" name="done" value="1">
                    <input type="hidden" name="from" value="day">
                    <button type="submit" class="mw-btn is-ok">&#10003; Mark done</button>
                </form>
            @endif
        @endif
    @endif
</article>
