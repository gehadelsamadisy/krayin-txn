{{-- My work > one visit (MyWorkController::show): customer, Call / Maps, Mark done or Can't finish,
     photos & files, notes, a link to the chat. Data: $worker, $card, $files, $reasons, $filesLeft, $maxMb. --}}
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
                @include('admin::partials.maps-button', ['maps' => $card['maps'], 'class' => 'mw-btn'])
            </div>
        @endif

        <dl class="mw-facts">
            <div><dt>Address</dt><dd>{{ $card['address'] ?: 'No address saved. Ask the office in the chat.' }}</dd></div>
            @if ($card['customer'] && $card['title'] && ! str_contains($card['title'], $card['customer']))
                <div><dt>Booking</dt><dd>{{ $card['title'] }}</dd></div>
            @endif
            @if ($card['request'])
                <div><dt>What the customer wrote</dt><dd>{{ $card['request'] }}</dd></div>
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

    {{-- Photos and files (Support\Portal\LeadFiles): this visit's, and the job's from the office --}}
    <section class="mw-panel mw-section" id="files">
        <h2>Photos &amp; files</h2>

        @php
            $pictures = $files->filter(fn ($file) => \Webkul\Admin\Support\Portal\LeadFiles::isImage($file));
            $documents = $files->reject(fn ($file) => \Webkul\Admin\Support\Portal\LeadFiles::isImage($file));
            $workerId = $worker->id;
        @endphp

        @if ($pictures->isNotEmpty())
            <div class="mw-photos">
                @foreach ($pictures as $file)
                    <a href="{{ route('admin.my_work.files.show', $file->id) }}" target="_blank" rel="noopener" title="{{ $file->uploaded_by }}, {{ $at($file->created_at) }}"><img src="{{ route('admin.my_work.files.show', $file->id) }}" alt="Photo {{ $loop->iteration }}{{ (int) $file->worker_id === $workerId ? '' : ', from '.$file->uploaded_by }}" loading="lazy"></a>
                @endforeach
            </div>
        @endif

        @if ($documents->isNotEmpty())
            <ul class="mw-files">
                @foreach ($documents as $file)
                    <li>
                        <a href="{{ route('admin.my_work.files.show', $file->id) }}" target="_blank" rel="noopener">
                            <span class="mw-file-kind">{{ mb_substr(\Webkul\Admin\Support\Portal\LeadFiles::kind($file), 0, 4) }}</span>
                            <span class="mw-file-name">{{ \Webkul\Admin\Support\Portal\LeadFiles::name($file) }}</span>
                        </a>
                        <small>{{ (int) $file->worker_id === $workerId ? 'You' : $file->uploaded_by }}, {{ $at($file->created_at) }} · {{ \Webkul\Admin\Support\Portal\LeadFiles::size($file) }}</small>
                    </li>
                @endforeach
            </ul>
        @endif

        @if ($files->isEmpty())
            <p class="mw-sub" style="margin: 0;">No photos or files yet.</p>
        @endif

        @error('files') <p class="mw-error" role="alert">{{ $message }}</p> @enderror
        @error('files.*') <p class="mw-error" role="alert">{{ $message }}</p> @enderror

        @if ($canUpdate && $status !== 'cancelled')
            @if ($filesLeft > 0)
                <form method="POST" action="{{ route('admin.my_work.visits.files', $card['id']) }}" enctype="multipart/form-data" class="mw-upload" data-max-mb="{{ $maxMb }}" data-left="{{ $filesLeft }}">
                    @csrf
                    <label class="mw-btn is-primary">
                        <input type="file" name="files[]" multiple
                            onchange="const f = this.form, max = +f.dataset.maxMb * 1048576, big = [...this.files].filter(x => x.size > max); if (! this.files.length) return; if (this.files.length > +f.dataset.left) { alert('You can add ' + f.dataset.left + ' more.'); this.value = ''; return; } if (big.length) { alert(big.map(x => x.name).join(', ') + ': larger than ' + f.dataset.maxMb + ' MB.'); this.value = ''; return; } f.querySelector('[data-busy]').hidden = false; f.submit();">
                        Add photos or files
                    </label>
                    <p class="mw-sub" data-busy hidden style="margin: 8px 0 0;">Uploading…</p>
                    <noscript><button type="submit" class="mw-btn" style="margin-top: 8px;">Upload</button></noscript>
                </form>
                <p class="mw-sub" style="margin: 0; font-size: 14px;">Photos, PDFs, any file. Up to {{ $maxMb }} MB each. Only the office and the workers on this job can see them.</p>
            @else
                <p class="mw-sub" style="margin: 0;">This job has the most files allowed. Ask the office to make room.</p>
            @endif
        @endif

        {{-- Delete what you added yourself (a wrong photo) --}}
        @php $mine = $files->filter(fn ($file) => (int) $file->worker_id === $workerId); @endphp
        @if ($canUpdate && $mine->isNotEmpty())
            <details class="mw-mine">
                <summary>Delete something you added</summary>
                <ul>
                    @foreach ($mine as $file)
                        <li>
                            <span>{{ \Webkul\Admin\Support\Portal\LeadFiles::name($file) }}</span>
                            <form method="POST" action="{{ route('admin.my_work.files.delete', $file->id) }}" onsubmit="return confirm({{ json_encode('Delete '.\Webkul\Admin\Support\Portal\LeadFiles::name($file).'?') }})">
                                @csrf
                                @method('DELETE')
                                <input type="hidden" name="visit" value="{{ $card['id'] }}">
                                <button type="submit" class="mw-btn is-link">Delete</button>
                            </form>
                        </li>
                    @endforeach
                </ul>
            </details>
        @endif
    </section>

    {{-- Questions go to the one chat with the office (top bar) --}}
    <a class="mw-btn" href="{{ route('admin.my_work.chat') }}">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15a2 2 0 0 1-2 2H7l-4 4V5a2 2 0 0 1 2-2h14a2 2 0 0 1 2 2z"/></svg>
        Message the office
    </a>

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
