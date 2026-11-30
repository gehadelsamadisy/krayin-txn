{{-- My work > one visit: customer details, Mark done, notes (MyWorkController::show). --}}
<x-admin::layouts>
    <x-slot:title>
        Visit: {{ $card['customer'] ?: $card['title'] }}
    </x-slot>

    @include('admin::portal.my-work.partials.styles')

    @php
        $time = fn ($value) => $value ? $value->format('g:i A') : '';
        $statusLabels = ['upcoming' => 'Upcoming', 'now' => 'Now', 'past' => 'Not marked done', 'done' => 'Done', 'cancelled' => 'Cancelled'];
        $status = $card['status'];
        $canUpdate = bouncer()->hasPermission('my_work.visits.update');
        $timezone = config('slot_finder.timezone');
        $noteTime = fn ($value) => $value ? \Carbon\Carbon::parse($value)->setTimezone($timezone)->format('M j, g:i A') : '';
        $dayUrl = route('admin.my_work.index', $card['start'] ? ['date' => $card['start']->toDateString()] : []);
    @endphp

    <div class="mw" v-pre>
        <a class="mw-back" href="{{ $dayUrl }}#visit-{{ $card['id'] }}">&lsaquo; Back to {{ $card['start'] ? $card['start']->format('l M j') : 'my day' }}</a>

        <article @class(['mw-panel', 'mw-card', 'is-'.$status])>
            <div class="mw-card-top">
                <span class="mw-time">{{ $card['start'] ? $card['start']->format('D M j') : '' }} · {{ $time($card['start']) }} – {{ $time($card['end']) }}</span>
                <span class="mw-chip is-{{ $status }}">{{ $statusLabels[$status] }}</span>
            </div>

            <h1 class="mw-name" style="font-size: 22px;">{{ $card['customer'] ?: $card['title'] }}</h1>

            @if ($status === 'cancelled')
                <p class="mw-notice" style="margin: 0;">This visit was cancelled. Nothing to do here.</p>
            @endif

            <dl class="mw-facts">
                @if ($card['service'])
                    <div><dt>Service</dt><dd>{{ $card['service'] }}</dd></div>
                @endif
                @if ($card['customer'] && $card['title'] && ! str_contains($card['title'], $card['customer']))
                    <div><dt>Booking</dt><dd>{{ $card['title'] }}</dd></div>
                @endif
                <div><dt>Address</dt><dd>{{ $card['address'] ?: 'No address saved. Call the office.' }}</dd></div>
                @if ($card['phones'])
                    <div><dt>Phone</dt><dd>{{ implode(', ', $card['phones']) }}</dd></div>
                @endif
                @if ($card['request'])
                    <div><dt>Customer request</dt><dd>{{ $card['request'] }}</dd></div>
                @endif
                @if ($card['booking_notes'])
                    <div><dt>Booking answers</dt><dd>{{ $card['booking_notes'] }}</dd></div>
                @endif
            </dl>

            @if ($status !== 'cancelled')
                <div class="mw-actions">
                    @foreach ($card['phones'] as $phone)
                        <a class="mw-btn" href="tel:{{ preg_replace('/[^\d+]/', '', $phone) }}">Call {{ $phone }}</a>
                    @endforeach
                    @if ($card['maps_url'])
                        <a class="mw-btn" href="{{ $card['maps_url'] }}" target="_blank" rel="noopener">Open in Maps</a>
                    @endif
                </div>

                @if ($canUpdate)
                    @if ($status === 'done')
                        <div class="mw-done-line">
                            <span>&#10003; Done{{ $card['done_at'] ? ' '.$noteTime($card['done_at']) : '' }}{{ $card['done_by'] ? ' by '.$card['done_by'] : '' }}</span>
                            <form method="POST" action="{{ route('admin.my_work.visits.done', $card['id']) }}">
                                @csrf
                                <input type="hidden" name="done" value="0">
                                <button type="submit" class="mw-btn is-link">Undo</button>
                            </form>
                        </div>
                    @else
                        <form method="POST" action="{{ route('admin.my_work.visits.done', $card['id']) }}">
                            @csrf
                            <input type="hidden" name="done" value="1">
                            <button type="submit" class="mw-btn is-ok">&#10003; Mark done</button>
                        </form>
                    @endif
                @endif
            @endif
        </article>

        <section class="mw-panel mw-section" id="notes">
            <h2>Notes from the visit</h2>

            @forelse ($card['worker_notes'] as $note)
                <div class="mw-note">
                    <small>{{ $noteTime($note['at'] ?? null) }}{{ ! empty($note['by']) ? ' · '.$note['by'] : '' }}</small>
                    <p>{{ $note['text'] ?? '' }}</p>
                </div>
            @empty
                <p class="mw-sub" style="margin: 0;">No notes yet.</p>
            @endforelse

            @if ($canUpdate)
                <form method="POST" action="{{ route('admin.my_work.visits.notes', $card['id']) }}" style="display: flex; flex-direction: column; gap: 10px;">
                    @csrf
                    <label for="note" class="sr-only">New note</label>
                    <textarea id="note" name="note" maxlength="2000" required class="mw-textarea" placeholder="What did you find or do? e.g. Roof measured, 2 skylights, customer wants a quote by Friday.">{{ old('note') }}</textarea>
                    @if ($errors->has('note'))
                        <p class="mw-error" role="alert">{{ $errors->first('note') }}</p>
                    @endif
                    <button type="submit" class="mw-btn is-primary">Save note</button>
                </form>
            @endif
        </section>
    </div>
</x-admin::layouts>
