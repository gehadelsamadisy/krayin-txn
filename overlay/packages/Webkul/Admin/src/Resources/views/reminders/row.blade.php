{{-- One reminder on the Reminders page. Data: $r (Reminders::present), $ring (ringing now), optional $series (Repeating tab). --}}
@php
    $series = $series ?? false;
    $time = $r['ringing'] ? \Illuminate\Support\Str::afterLast((string) $r['ring_label'], ', ') : ($r['next_label'] ? \Illuminate\Support\Str::afterLast($r['next_label'], ', ') : '');
@endphp
<article @class(['rm-item', 'is-ringing' => $ring, 'is-done' => $r['done']]) @if ($r['ringing']) data-rem-key="{{ $r['id'] }}|{{ $r['ring_label'] }}" @endif>
    <div class="rm-item-time">
        @if ($r['done'])
            <span class="rm-item-check" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.6" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg></span>
        @else
            <b>{{ \Illuminate\Support\Str::before($time, ' ') }}</b><small>{{ \Illuminate\Support\Str::after($time, ' ') }}</small>
        @endif
    </div>

    <div class="rm-item-main">
        <h4>{{ $r['title'] }}</h4>
        @if ($r['note'])
            <p class="rm-item-note">{{ $r['note'] }}</p>
        @endif
        <div class="rm-chips">
            @if ($r['ringing'])
                <span class="rm-chip is-ringing">Due {{ $r['ring_label'] }}</span>
            @endif
            @if ($r['done'])
                <span class="rm-chip">Done {{ $r['done_label'] }}</span>
            @elseif ($series && $r['next_label'])
                <span class="rm-chip">Next: {{ $r['next_label'] }}</span>
            @endif
            @if ($r['repeating'])
                <span class="rm-chip is-repeat">@include('admin::reminders.repeat-icon') {{ $r['summary'] }}</span>
            @endif
            @if ($r['snoozed'] && ! $r['ringing'])
                <span class="rm-chip">Snoozed until {{ $r['snoozed'] }}</span>
            @endif
            @if ($r['link'])
                <a href="{{ $r['link']['url'] }}" class="rm-chip is-link">{{ $r['link']['kind'] }}: {{ $r['link']['label'] }}</a>
            @endif
        </div>
    </div>

    <div class="rm-item-actions">
        @if ($ring)
            @include('admin::reminders.snooze', ['id' => $r['id']])
            <form method="POST" action="{{ route('admin.reminders.done', $r['id']) }}">@csrf<button type="submit" class="rm-btn is-solid">Done</button></form>
        @elseif (! $r['done'])
            <form method="POST" action="{{ route('admin.reminders.done', $r['id']) }}">@csrf
                <button type="submit" class="rm-btn" title="{{ $r['repeating'] ? 'Skip the next time; the series goes on' : 'Mark it done now' }}">{{ $r['repeating'] ? 'Skip next' : 'Done' }}</button>
            </form>
        @endif

        <details class="rm-more">
            <summary class="rm-btn is-icon" aria-label="More actions" title="More">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><circle cx="5" cy="12" r="2"/><circle cx="12" cy="12" r="2"/><circle cx="19" cy="12" r="2"/></svg>
            </summary>
            <div class="rm-menu">
                @unless ($r['done'])
                    <a href="{{ route('admin.reminders.index', ['edit' => $r['id']]) }}">Edit</a>
                    @if ($r['repeating'])
                        <form method="POST" action="{{ route('admin.reminders.stop', $r['id']) }}">@csrf
                            <button type="submit" data-rm-confirm="Stop repeating? It won't ring again.">Stop repeating</button>
                        </form>
                    @endif
                @endunless
                <form method="POST" action="{{ route('admin.reminders.delete', $r['id']) }}">@csrf @method('DELETE')
                    <button type="submit" class="is-danger" data-rm-confirm="Delete this reminder?">Delete</button>
                </form>
            </div>
        </details>
    </div>
</article>
