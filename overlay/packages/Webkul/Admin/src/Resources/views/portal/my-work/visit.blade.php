{{-- My work > one visit (MyWorkController::show): customer, Call / Maps, Mark done or Can't finish,
     photos, chat with the office, notes. Data: $card, $messages, $photos, $reasons, $maxPhotos, $maxMb. --}}
@extends('admin::portal.layout')

@section('title', 'Visit: '.($card['customer'] ?: $card['title']))

@section('content')
    @php
        $time = fn ($value) => $value ? $value->format('g:i A') : '';
        $statusLabels = ['upcoming' => 'Upcoming', 'now' => 'Now', 'past' => 'Not marked done', 'done' => 'Done', 'problem' => "Couldn't finish", 'cancelled' => 'Cancelled'];
        $status = $card['status'];
        $canUpdate = bouncer()->hasPermission('my_work.visits.update');
        $timezone = config('slot_finder.timezone');
        $at = fn ($value) => $value ? \Carbon\Carbon::parse($value)->setTimezone($timezone)->format('M j, g:i A') : '';
        $dayUrl = route('admin.my_work.index', $card['start'] ? ['date' => $card['start']->toDateString()] : []);
        $problem = $card['problem'];
        $showProblemForm = $errors->has('reason') || $errors->has('note');
        $photosLeft = max(0, $maxPhotos - $photos->count());
    @endphp

    <a class="mw-back" href="{{ $dayUrl }}#visit-{{ $card['id'] }}">&lsaquo; {{ $card['start'] ? $card['start']->format('l M j') : 'My day' }}</a>

    {{-- Who, when, where --}}
    <section class="mw-panel mw-hero">
        <div class="mw-card-top">
            <span class="mw-hero-time">{{ $card['start'] ? $card['start']->format('D M j') : '' }}, {{ $time($card['start']) }} – {{ $time($card['end']) }}</span>
            <span class="mw-chip is-{{ $status }}">{{ $statusLabels[$status] }}</span>
        </div>
        <h1 class="mw-name">{{ $card['customer'] ?: $card['title'] }}</h1>
        @if ($card['service'])
            <div class="mw-meta"><span class="mw-chip">{{ $card['service'] }}</span></div>
        @endif

        @if ($status === 'cancelled')
            <p class="mw-notice">This visit was cancelled. Nothing to do here.</p>
        @else
            <div class="mw-actions">
                @foreach ($card['phones'] as $phone)
                    <a class="mw-btn" href="tel:{{ preg_replace('/[^\d+]/', '', $phone) }}">Call {{ $phone }}</a>
                @endforeach
                @if ($card['maps_url'])
                    <a class="mw-btn" href="{{ $card['maps_url'] }}" target="_blank" rel="noopener">Open in Maps</a>
                @endif
            </div>
        @endif

        <dl class="mw-facts">
            <div><dt>Address</dt><dd>{{ $card['address'] ?: 'No address saved. Ask the office in the chat below.' }}</dd></div>
            @if ($card['customer'] && $card['title'] && ! str_contains($card['title'], $card['customer']))
                <div><dt>Booking</dt><dd>{{ $card['title'] }}</dd></div>
            @endif
            @if ($card['request'])
                <div><dt>What the customer asked for</dt><dd>{{ $card['request'] }}</dd></div>
            @endif
            @if ($card['booking_notes'])
                <div><dt>Booking answers</dt><dd>{{ $card['booking_notes'] }}</dd></div>
            @endif
        </dl>
    </section>

    {{-- Done, or Can't finish --}}
    @if ($status !== 'cancelled' && $canUpdate)
        <section class="mw-panel mw-section" id="finish">
            @if ($status === 'done')
                <div class="mw-done-line">
                    <span>&#10003; Done{{ $card['done_at'] ? ', '.$at($card['done_at']) : '' }}</span>
                    <form method="POST" action="{{ route('admin.my_work.visits.done', $card['id']) }}">
                        @csrf
                        <input type="hidden" name="done" value="0">
                        <button type="submit" class="mw-btn is-link">Undo</button>
                    </form>
                </div>
            @else
                @if ($problem)
                    <div class="mw-problem-box" role="status">
                        <strong>You reported: {{ $problem['reason'] }}</strong>
                        @if (! empty($problem['note']))
                            <p>{{ $problem['note'] }}</p>
                        @endif
                        <p class="mw-sub" style="margin-top: 6px;">The office has been told. If you finish the job after all, tap Mark done.</p>
                    </div>
                @endif

                <div class="mw-decide">
                    <form method="POST" action="{{ route('admin.my_work.visits.done', $card['id']) }}">
                        @csrf
                        <input type="hidden" name="done" value="1">
                        <button type="submit" class="mw-btn is-ok">&#10003; Mark done</button>
                    </form>
                    <button type="button" class="mw-btn is-warn" aria-expanded="{{ $showProblemForm ? 'true' : 'false' }}" aria-controls="problem-form"
                        onclick="const f = document.getElementById('problem-form'); f.hidden = ! f.hidden; this.setAttribute('aria-expanded', String(! f.hidden)); if (! f.hidden) f.querySelector('input').focus();">
                        Can't finish
                    </button>
                </div>

                <form method="POST" action="{{ route('admin.my_work.visits.problem', $card['id']) }}" id="problem-form" class="mw-problem-form" @if (! $showProblemForm) hidden @endif>
                    @csrf
                    <fieldset class="mw-reasons">
                        <legend>What happened?</legend>
                        @foreach ($reasons as $reason)
                            <label><input type="radio" name="reason" value="{{ $reason }}" @checked(old('reason') === $reason) required> {{ $reason }}</label>
                        @endforeach
                    </fieldset>
                    @error('reason') <p class="mw-error" role="alert">{{ $message }}</p> @enderror
                    <label for="problem-note" class="sr-only">Details</label>
                    <textarea id="problem-note" name="note" maxlength="2000" class="mw-textarea" placeholder="Details for the office, e.g. gate locked, called the customer twice, no answer.">{{ old('note') }}</textarea>
                    @error('note') <p class="mw-error" role="alert">{{ $message }}</p> @enderror
                    <button type="submit" class="mw-btn is-warn">Tell the office</button>
                </form>
            @endif
        </section>
    @endif

    {{-- Photos --}}
    <section class="mw-panel mw-section" id="photos">
        <h2>Photos</h2>

        @if ($photos->isNotEmpty())
            <div class="mw-photos">
                @foreach ($photos as $photo)
                    @php $url = route('admin.my_work.photos.show', $photo->id); @endphp
                    @if (in_array($photo->mime, \Webkul\Admin\Support\Portal\VisitThread::INLINE_MIMES, true))
                        <a href="{{ $url }}" target="_blank" rel="noopener"><img src="{{ $url }}" alt="Photo {{ $loop->iteration }} from the visit" loading="lazy"></a>
                    @else
                        <a href="{{ $url }}" class="is-file">{{ strtoupper(pathinfo($photo->path, PATHINFO_EXTENSION)) }} photo {{ $loop->iteration }}</a>
                    @endif
                @endforeach
            </div>
        @else
            <p class="mw-sub" style="margin: 0;">No photos yet.</p>
        @endif

        @error('photos') <p class="mw-error" role="alert">{{ $message }}</p> @enderror
        @error('photos.*') <p class="mw-error" role="alert">{{ $message }}</p> @enderror

        @if ($canUpdate && $status !== 'cancelled')
            @if ($photosLeft > 0)
                <form method="POST" action="{{ route('admin.my_work.visits.photos', $card['id']) }}" enctype="multipart/form-data" class="mw-upload">
                    @csrf
                    <label class="mw-btn is-primary">
                        <input type="file" name="photos[]" accept="image/*" multiple onchange="if (this.files.length) { this.form.querySelector('[data-busy]').hidden = false; this.form.submit(); }">
                        Add photos
                    </label>
                    <p class="mw-sub" data-busy hidden style="margin: 8px 0 0;">Uploading…</p>
                    <noscript><button type="submit" class="mw-btn" style="margin-top: 8px;">Upload</button></noscript>
                </form>
                <p class="mw-sub" style="margin: 0; font-size: 14px;">Up to {{ $photosLeft }} more, {{ $maxMb }} MB each. Only the office and you can see them.</p>
            @else
                <p class="mw-sub" style="margin: 0;">This visit has the most photos allowed ({{ $maxPhotos }}).</p>
            @endif
        @endif
    </section>

    {{-- Chat with the office --}}
    <section class="mw-panel mw-section" id="chat">
        <h2>Chat with the office</h2>

        @if ($messages->isNotEmpty())
            <div class="mw-chat">
                @foreach ($messages as $msg)
                    @php $mine = $msg->sender === 'worker'; @endphp
                    <div @class(['mw-msg', 'is-me' => $mine, 'is-office' => ! $mine, 'is-problem' => $msg->kind === 'problem', 'is-resolved' => $msg->kind === 'resolved'])>
                        <small>{{ $mine ? 'You' : $msg->sender_name }}, {{ $at($msg->created_at) }}</small>{{ $msg->body }}
                    </div>
                @endforeach
            </div>
        @else
            <p class="mw-sub" style="margin: 0;">Running late, a problem at the house, a question? Write to the office here. They get it by email right away.</p>
        @endif

        @if ($canUpdate)
            <form method="POST" action="{{ route('admin.my_work.visits.messages', $card['id']) }}" style="display: flex; flex-direction: column; gap: 10px;">
                @csrf
                <label for="chat-body" class="sr-only">Message to the office</label>
                <textarea id="chat-body" name="body" maxlength="2000" required class="mw-textarea" style="min-height: 72px;" placeholder="Message to the office">{{ old('body') }}</textarea>
                @error('body') <p class="mw-error" role="alert">{{ $message }}</p> @enderror
                <button type="submit" class="mw-btn is-primary">Send</button>
            </form>
        @endif
    </section>

    {{-- Notes for the record --}}
    <section class="mw-panel mw-section" id="notes">
        <h2>Notes for the record</h2>

        @forelse ($card['worker_notes'] as $note)
            <div class="mw-note">
                <small>{{ $at($note['at'] ?? null) }}{{ ! empty($note['by']) ? ', '.$note['by'] : '' }}</small>
                <p>{{ $note['text'] ?? '' }}</p>
            </div>
        @empty
            <p class="mw-sub" style="margin: 0;">What you found or did, for the estimate. e.g. Roof measured, 2 skylights, customer wants a quote by Friday.</p>
        @endforelse

        @if ($canUpdate)
            <form method="POST" action="{{ route('admin.my_work.visits.notes', $card['id']) }}" style="display: flex; flex-direction: column; gap: 10px;">
                @csrf
                <label for="note" class="sr-only">New note</label>
                <textarea id="note" name="note" maxlength="2000" required class="mw-textarea" placeholder="New note">{{ old('note') }}</textarea>
                @error('note') <p class="mw-error" role="alert">{{ $message }}</p> @enderror
                <button type="submit" class="mw-btn">Save note</button>
            </form>
        @endif
    </section>
@endsection
