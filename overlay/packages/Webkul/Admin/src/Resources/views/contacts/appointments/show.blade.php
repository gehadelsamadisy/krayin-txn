{{-- One appointment (AppointmentController::show): details, history, and for admins Reschedule / Cancel.
     Styles: settings/txn/partials/tc-styles (.tc) + scoped .ap block below. --}}
<x-admin::layouts>
    <x-slot:title>
        Appointment
    </x-slot>

    @php
        $timezoneLabel = \Webkul\Admin\Support\Contact\TxnSettings::timezoneLabel(config('slot_finder.timezone'));
        $statusText = ['upcoming' => 'Upcoming', 'past' => 'Past', 'done' => 'Done', 'cancelled' => 'Cancelled'][$status];
        $statusKind = ['upcoming' => 'is-on', 'past' => 'is-off', 'done' => 'is-off', 'cancelled' => 'is-warn'][$status];
        $open = in_array($status, ['upcoming', 'past'], true);
        $actionLabels = ['booked' => 'Booked', 'rescheduled' => 'Moved', 'cancelled' => 'Cancelled'];
        $scheduleError = $errors->first('schedule');
        $reasonError = $errors->first('reason');
        $showReschedule = $scheduleError || $errors->has('worker_id') || $errors->has('date') || $errors->has('time') || (old('_form') === 'reschedule');
        $confirmError = $errors->first('confirm');
        $showCancel = old('_form') === 'cancel' && ($reasonError || $confirmError);
        $clock = fn (string $time) => \Carbon\CarbonImmutable::createFromFormat('H:i', $time)->format('g:i A');
    @endphp

    @include('admin::settings.txn.partials.tc-styles')

    <div class="mx-auto flex w-full max-w-4xl flex-col gap-4">
        <div class="tc tc-top">
            <span class="tc-top-icon">@include('admin::settings.txn.partials.icon', ['name' => 'calendar', 'size' => 22])</span>
            <div class="tc-top-text">
                <span class="tc-crumb">Appointments</span>
                <h1>{{ $start->format('l, F j') }} at {{ $start->format('g:i A') }}</h1>
                <p>{{ $customer['name'] ?? 'No customer linked' }} · {{ $assigned->pluck('name')->implode(', ') ?: 'No worker' }} · {{ $timezoneLabel }}</p>
            </div>
            <span class="tc-status {{ $statusKind }}">{{ $statusText }}</span>
            @if ($assigned->first())
                <a href="{{ route('admin.contacts.workers.schedule', ['worker' => $assigned->first()->id, 'date' => $start->toDateString()]) }}" class="secondary-button">Schedule</a>
            @endif
        </div>

        @if (session('success'))
            <div class="tc ap-flash" role="status">{{ session('success') }}</div>
        @endif

        <div class="tc ap">
            {{-- Details --}}
            <section class="tc-card is-plain">
                @include('admin::settings.txn.partials.card-head', ['icon' => 'user', 'title' => 'Visit', 'text' => $inCalcom ? 'Booked in Cal.com too: changes here update Cal.com.' : 'Saved in Krayin only.'])
                <div class="tc-body ap-facts">
                    <div><span>Customer</span>
                        @if ($customer)
                            <a href="{{ $customer['url'] }}">{{ $customer['name'] }}</a>
                            <small>{{ collect([$customer['phone'], $customer['email']])->filter()->implode(' · ') ?: 'No phone or email' }}</small>
                        @else
                            <strong>—</strong>
                        @endif
                    </div>
                    <div><span>When</span><strong>{{ $start->format('D M j, g:i A') }} – {{ $end->format('g:i A') }}</strong></div>
                    <div><span>Worker</span><strong>{{ $assigned->pluck('name')->implode(', ') ?: 'Not assigned' }}</strong></div>
                    <div><span>Address</span><strong>{{ $activity->location ?: 'No address' }}</strong>
                        <small v-pre>@include('admin::partials.maps-button', ['maps' => \Webkul\Admin\Support\Contact\MapsLink::for($activity->latitude, $activity->longitude, $activity->location, $customer['name'] ?? null)])</small>
                    </div>
                    @if ($lead)
                        <div><span>Lead</span><a href="{{ route('admin.leads.view', $lead->id) }}">{{ trim(preg_replace('/\s*\[TXN-[A-Z]+-[^\]]*\]/', '', (string) $lead->title)) }}</a></div>
                    @endif
                    @if (filled($activity->comment))
                        <div class="ap-wide"><span>Notes</span><p>{!! nl2br(e($activity->comment)) !!}</p></div>
                    @endif
                </div>
            </section>

            {{-- The worker: "Can't finish" report (VisitThread) and the visit's photos and files (LeadFiles); the chat is per worker (Workers chat). --}}
            @if ($problem || $files->isNotEmpty() || $assigned->isNotEmpty())
                <section class="tc-card {{ $problem ? 'tc-guard-on' : 'is-plain' }}" id="worker">
                    @include('admin::settings.txn.partials.card-head', [
                        'icon' => 'wrench',
                        'title' => 'From the worker',
                        'text' => '"Can\'t finish" reports, photos and files from the worker\'s My work page.',
                        'aside' => $lead && bouncer()->hasPermission('leads.view') ? '<a href="'.e(route('admin.leads.view', $lead->id)).'#files" class="tc-btn">All files of the lead</a>' : '',
                    ])
                    <div class="tc-body ap-chat" v-pre>
                        @if ($problem)
                            <div class="ap-problem" role="status">
                                <strong>{{ $problem['by'] ?? 'The worker' }} can't finish: {{ $problem['reason'] }}</strong>
                                @if (! empty($problem['note']))
                                    <p>{{ $problem['note'] }}</p>
                                @endif
                                <small>{{ isset($problem['at']) ? \Carbon\CarbonImmutable::parse($problem['at'])->setTimezone(config('slot_finder.timezone'))->format('M j, g:i A') : '' }}. Sort it out in the Workers chat, then mark it handled (or reschedule or cancel below).</small>
                                <form method="POST" action="{{ route('admin.appointments.problem.handled', $activity->id) }}" class="ap-problem-form">
                                    @csrf
                                    <input type="text" name="note" maxlength="1000" class="tc-input" placeholder="What was decided (optional)">
                                    <button type="submit" class="tc-btn">Mark handled</button>
                                </form>
                            </div>
                        @endif

                        @if ($files->isNotEmpty())
                            <div class="ap-photos">
                                @foreach ($files as $file)
                                    @php
                                        $url = route('admin.appointments.files.show', $file->id);
                                        $fileTitle = \Webkul\Admin\Support\Portal\LeadFiles::name($file).', '.$file->uploaded_by.', '.\Carbon\Carbon::parse($file->created_at)->setTimezone(config('slot_finder.timezone'))->format('M j, g:i A');
                                    @endphp
                                    @if (\Webkul\Admin\Support\Portal\LeadFiles::isImage($file))
                                        <a href="{{ $url }}" target="_blank" rel="noopener" title="{{ $fileTitle }}"><img src="{{ $url }}" alt="Photo {{ $loop->iteration }} from the visit" loading="lazy"></a>
                                    @else
                                        <a href="{{ $url }}" target="_blank" rel="noopener" class="is-file" title="{{ $fileTitle }}"><strong>{{ \Webkul\Admin\Support\Portal\LeadFiles::kind($file) }}</strong>{{ \Illuminate\Support\Str::limit(\Webkul\Admin\Support\Portal\LeadFiles::name($file), 28) }}</a>
                                    @endif
                                @endforeach
                            </div>
                        @elseif (! $problem)
                            <p class="ap-muted">No photos, files or problems reported yet.</p>
                        @endif

                        @if (bouncer()->hasPermission('workers_chat'))
                            <div class="ap-choice">
                                @foreach ($assigned as $assignedWorker)
                                    <a href="{{ route('admin.workers_chat.index', ['worker' => $assignedWorker->id]) }}" class="tc-btn">@include('admin::settings.txn.partials.icon', ['name' => 'message', 'size' => 14]) Open chat with {{ $assignedWorker->name }}</a>
                                @endforeach
                            </div>
                        @endif
                    </div>
                </section>
            @endif

            {{-- Admin actions --}}
            @if ($open && ($canReschedule || $canCancel))
                <section class="tc-card is-plain">
                    @include('admin::settings.txn.partials.card-head', ['icon' => 'sliders', 'title' => 'Change this appointment', 'text' => 'The customer is told automatically (text message and Yelp chat'.($inCalcom ? '; Cal.com emails them too' : ', email').'). Safety guards still apply.'])
                    <div class="tc-body">
                        <div class="ap-choice">
                            @if ($canReschedule)
                                <button type="button" class="tc-btn" data-open="ap-reschedule">@include('admin::settings.txn.partials.icon', ['name' => 'clock', 'size' => 14]) Reschedule</button>
                            @endif
                            @if ($canCancel)
                                <button type="button" class="tc-btn is-danger" data-open="ap-cancel">Cancel appointment</button>
                            @endif
                        </div>

                        @if ($canReschedule)
                            <form method="POST" action="{{ route('admin.appointments.reschedule', $activity->id) }}" id="ap-reschedule" class="ap-panel" @unless ($showReschedule) hidden @endunless>
                                @csrf
                                <input type="hidden" name="_form" value="reschedule">

                                @if ($customer)
                                    <div>
                                        <span class="tc-label">Suggested times</span>
                                        <div id="ap-suggest" class="ap-suggest" data-person="{{ $customer['id'] }}" data-lead="{{ $lead?->id }}"><p class="tc-empty">Open to load suggestions.</p></div>
                                    </div>
                                    <div class="ap-or"><span>or choose yourself</span></div>
                                @endif

                                <div class="ap-pick">
                                    <div class="tc-field"><label class="tc-label" for="rs-date">Day</label><input id="rs-date" type="date" name="date" value="{{ old('date') }}" class="tc-input" required></div>
                                    <div class="tc-field"><label class="tc-label" for="rs-time">Time</label>
                                        <input id="rs-time" type="time" name="time" value="{{ old('time') }}" step="900" list="rs-times" class="tc-input" required>
                                        <datalist id="rs-times">@foreach (config('slot_finder.slot_times', []) as $time)<option value="{{ $time }}">{{ $clock($time) }}</option>@endforeach</datalist>
                                    </div>
                                    <div class="tc-field"><label class="tc-label" for="rs-worker">Worker</label>
                                        <select id="rs-worker" name="worker_id" class="tc-input" required>
                                            @foreach ($workers as $worker)
                                                <option value="{{ $worker->id }}" @selected((string) old('worker_id', $assigned->first()?->id) === (string) $worker->id) @disabled(! $worker->is_active)>{{ $worker->name }}{{ $worker->is_active ? '' : ' (inactive)' }}</option>
                                            @endforeach
                                        </select>
                                    </div>
                                </div>

                                <p id="ap-check" class="ap-check" role="status" @if (! $scheduleError) hidden @endif data-kind="{{ $scheduleError ? 'bad' : '' }}">{{ $scheduleError }}</p>
                                <label class="ap-force" id="ap-force" @if (! $scheduleError) hidden @endif><input type="checkbox" name="force" value="1"> Move anyway, even though the worker isn't free then</label>

                                <div class="tc-field">
                                    <label class="tc-label" for="rs-reason">Why is it moved?</label>
                                    <input id="rs-reason" type="text" name="reason" value="{{ old('_form') === 'reschedule' ? old('reason') : '' }}" maxlength="500" class="tc-input" placeholder="e.g. Customer asked for the afternoon" required>
                                    @if (old('_form') === 'reschedule' && $reasonError) <p class="tc-help" style="color: var(--tc-bad);">{{ $reasonError }}</p> @endif
                                </div>

                                <div class="ap-panel-foot">
                                    <button type="button" class="tc-btn" data-close>Never mind</button>
                                    <button type="submit" class="primary-button">Move appointment</button>
                                </div>
                            </form>
                        @endif

                        @if ($canCancel)
                            <form method="POST" action="{{ route('admin.appointments.cancel', $activity->id) }}" id="ap-cancel" class="ap-panel is-danger" @unless ($showCancel) hidden @endunless>
                                @csrf
                                <input type="hidden" name="_form" value="cancel">
                                <div class="tc-field">
                                    <label class="tc-label" for="cn-reason">Why is it cancelled?</label>
                                    <input id="cn-reason" type="text" name="reason" value="{{ old('_form') === 'cancel' ? old('reason') : '' }}" maxlength="500" class="tc-input" placeholder="e.g. Customer no longer needs the estimate" required>
                                    @if ($showCancel && $reasonError) <p class="tc-help" style="color: var(--tc-bad);">{{ $reasonError }}</p> @endif
                                </div>
                                <div class="tc-field">
                                    <label class="tc-label" for="cn-confirm">To confirm, type <strong>CANCEL</strong></label>
                                    <input id="cn-confirm" type="text" name="confirm" autocomplete="off" spellcheck="false" maxlength="20" class="tc-input" placeholder="CANCEL" required>
                                    <p class="tc-help">The customer and the worker are told{{ $inCalcom ? ', and the booking is cancelled in Cal.com' : '' }}. This can't be undone; book a new visit instead.</p>
                                    @if ($showCancel && $confirmError) <p class="tc-help" style="color: var(--tc-bad);">{{ $confirmError }}</p> @endif
                                </div>
                                <div class="ap-panel-foot">
                                    <button type="button" class="tc-btn" data-close>Keep it</button>
                                    <button type="submit" class="tc-btn is-danger is-solid" id="cn-submit" disabled>Cancel appointment</button>
                                </div>
                            </form>
                        @endif
                    </div>
                </section>
            @elseif ($open)
                <p class="tc-foot">Only admins can move or cancel appointments.</p>
            @endif

            {{-- Worker notes (from their My work page) --}}
            @if ($workerNotes)
                <section class="tc-card is-plain">
                    @include('admin::settings.txn.partials.card-head', ['icon' => 'pen', 'title' => 'Worker notes', 'text' => 'Written by the worker after or during the visit.'])
                    <div class="tc-body ap-history">
                        @foreach ($workerNotes as $note)
                            <div><strong>{{ $note['by'] ?? 'Worker' }}</strong><span>{{ isset($note['at']) ? \Carbon\CarbonImmutable::parse($note['at'])->setTimezone(config('slot_finder.timezone'))->format('M j, g:i A') : '' }}</span><p>{{ $note['text'] ?? '' }}</p></div>
                        @endforeach
                    </div>
                </section>
            @endif

            {{-- History --}}
            @if ($history)
                <section class="tc-card is-plain">
                    @include('admin::settings.txn.partials.card-head', ['icon' => 'history', 'title' => 'Changes made in Krayin', 'text' => 'Who booked, moved or cancelled this visit, and why.'])
                    <div class="tc-body ap-history">
                        @foreach ($history as $entry)
                            <div>
                                <strong>{{ $actionLabels[$entry['action'] ?? ''] ?? ucfirst($entry['action'] ?? '') }} by {{ $entry['by'] ?? 'staff' }}</strong>
                                <span>{{ isset($entry['at']) ? \Carbon\CarbonImmutable::parse($entry['at'])->setTimezone(config('slot_finder.timezone'))->format('M j, g:i A') : '' }}</span>
                                @if (! empty($entry['text'])) <p>{{ $entry['text'] }}</p> @endif
                            </div>
                        @endforeach
                    </div>
                </section>
            @endif
        </div>
    </div>

    @pushOnce('styles')
        <style>
            .tc.ap { display: flex; flex-direction: column; gap: 16px; }
            .tc.ap-flash { padding: 12px 16px; border-radius: 10px; background: var(--tc-ok-soft); color: var(--tc-ok); font-weight: 600; font-size: 13.5px; }
            .tc .ap-facts { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 14px 24px; }
            .tc .ap-facts > div { display: flex; flex-direction: column; gap: 2px; min-width: 0; }
            .tc .ap-facts span { color: var(--tc-muted); font-size: 12px; font-weight: 600; text-transform: uppercase; letter-spacing: .03em; }
            .tc .ap-facts small { color: var(--tc-muted); font-size: 12px; }
            .tc .ap-facts a { color: var(--tc-brand); font-weight: 600; }
            .tc .ap-facts p { margin: 0; }
            .tc .ap-wide { grid-column: 1 / -1; }
            .tc .ap-choice { display: flex; flex-wrap: wrap; gap: 10px; }
            .tc .ap-panel { display: flex; flex-direction: column; gap: 14px; margin-top: 14px; padding: 16px; border: 1px solid var(--tc-line); border-left: 4px solid var(--tc-brand); border-radius: 10px; }
            .tc .ap-panel.is-danger { border-left-color: var(--tc-bad); }
            .tc .ap-panel-foot { display: flex; justify-content: flex-end; gap: 10px; }
            .tc .tc-btn.is-solid { background: var(--tc-bad); border-color: var(--tc-bad); color: #fff; }
            .tc .ap-suggest { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 6px; }
            .tc .ap-slot { display: flex; flex-direction: column; align-items: flex-start; gap: 2px; padding: 9px 12px; border: 1px solid var(--tc-line); border-left: 4px solid var(--slot-color, var(--tc-brand)); border-radius: 10px; background: var(--tc-panel); color: var(--tc-ink); cursor: pointer; text-align: left; }
            .tc .ap-slot strong { font-size: 13.5px; }
            .tc .ap-slot span { color: var(--tc-muted); font-size: 12px; }
            .tc .ap-slot.is-picked { background: var(--tc-brand-soft); border-color: var(--tc-brand); }
            .tc .ap-or { display: flex; align-items: center; gap: 10px; color: var(--tc-muted); font-size: 12px; }
            .tc .ap-or::before, .tc .ap-or::after { content: ""; flex: 1; height: 1px; background: var(--tc-line); }
            .tc .ap-pick { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
            .tc .ap-check { margin: 0; padding: 9px 12px; border-radius: 8px; font-size: 13px; font-weight: 600; }
            .tc .ap-check[data-kind="ok"] { background: var(--tc-ok-soft); color: var(--tc-ok); }
            .tc .ap-check[data-kind="bad"] { background: var(--tc-warn-soft); color: var(--tc-warn); }
            .tc .ap-check[data-kind="wait"] { background: var(--tc-band); color: var(--tc-muted); }
            .tc .ap-force { display: inline-flex; align-items: center; gap: 8px; font-size: 13px; cursor: pointer; }
            .tc .ap-history { display: flex; flex-direction: column; gap: 10px; }
            .tc .ap-history > div { display: grid; grid-template-columns: 1fr auto; gap: 2px 12px; padding-bottom: 10px; border-bottom: 1px dashed var(--tc-line); }
            .tc .ap-history > div:last-child { border-bottom: 0; padding-bottom: 0; }
            .tc .ap-history span { color: var(--tc-muted); font-size: 12px; }
            .tc .ap-history p { grid-column: 1 / -1; margin: 0; color: var(--tc-muted); font-size: 13px; }
            .tc .ap-chat { display: flex; flex-direction: column; gap: 10px; }
            .tc .ap-problem { display: flex; flex-direction: column; gap: 6px; padding: 12px 14px; border-radius: 10px; background: var(--tc-warn-soft); color: var(--tc-ink); border-left: 4px solid var(--tc-warn); }
            .tc .ap-problem p { margin: 0; white-space: pre-line; }
            .tc .ap-problem small { color: var(--tc-muted); font-size: 12px; }
            .tc .ap-problem-form { display: flex; gap: 8px; margin-top: 4px; }
            .tc .ap-problem-form .tc-input { flex: 1; }
            .tc .ap-photos { display: grid; grid-template-columns: repeat(auto-fill, minmax(96px, 1fr)); gap: 8px; }
            .tc .ap-photos a { display: block; aspect-ratio: 1; border-radius: 8px; overflow: hidden; border: 1px solid var(--tc-line); background: var(--tc-band); }
            .tc .ap-photos img { width: 100%; height: 100%; object-fit: cover; display: block; }
            .tc .ap-photos .is-file { display: flex; flex-direction: column; align-items: center; justify-content: center; gap: 4px; font-size: 11px; color: var(--tc-muted); text-align: center; padding: 6px; text-decoration: none; word-break: break-word; }
            .tc .ap-photos .is-file strong { font-size: 13px; color: var(--tc-ink); }
            .tc .ap-msg { max-width: 80%; padding: 9px 12px; border-radius: 12px; background: var(--tc-brand-soft); align-self: flex-end; white-space: pre-line; overflow-wrap: anywhere; font-size: 14px; }
            .tc .ap-msg small { display: block; color: var(--tc-muted); font-size: 11.5px; margin-bottom: 2px; }
            .tc .ap-msg.is-worker { background: var(--tc-band); align-self: flex-start; }
            .tc .ap-msg.is-problem { background: var(--tc-warn-soft); border: 1px solid var(--tc-warn); }
            .tc .ap-msg.is-resolved { align-self: center; background: var(--tc-ok-soft); color: var(--tc-ok); }
            .tc .ap-muted { margin: 0; color: var(--tc-muted); font-size: 13px; }
            .tc .ap-reply { display: flex; flex-direction: column; gap: 8px; align-items: flex-end; }
            .tc .ap-reply textarea { width: 100%; }
            [hidden] { display: none !important; }
            @media (max-width: 720px) { .tc .ap-facts, .tc .ap-pick { grid-template-columns: 1fr; } }
        </style>
    @endPushOnce

    @pushOnce('scripts')
        <script>
            // Vue re-renders the page when it mounts on "load": start after that.
            (() => {
            const txnStart = () => {
                const urls = { suggest: @json(route('admin.appointments.suggest')), check: @json(route('admin.appointments.check')) };
                const activityId = {{ $activity->id }};
                const minutes = {{ $minutes }};
                const getJson = (url, params) => fetch(`${url}?${new URLSearchParams(params)}`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } }).then((r) => r.json());
                const esc = (text) => String(text ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);
                let suggestionsLoaded = false;

                const loadSuggestions = () => {
                    const box = document.getElementById('ap-suggest');
                    if (!box || suggestionsLoaded) { return; }
                    suggestionsLoaded = true;
                    box.innerHTML = '<p class="tc-empty">Finding the best times…</p>';
                    getJson(urls.suggest, { person: box.dataset.person, lead: box.dataset.lead || '' }).then((result) => {
                        if (!result.options.length) {
                            box.innerHTML = `<p class="tc-empty">${esc(result.message || 'No suggested times. Choose a time yourself.')}</p>`;
                            return;
                        }
                        box.innerHTML = result.options.map((o, i) => `<button type="button" class="ap-slot" data-i="${i}" style="--slot-color:${esc(o.color || '')}"><strong>${esc(o.label)}</strong><span>${esc(o.worker)} · ${o.late ? 'tight on time' : `+${o.drive} min driving`}</span></button>`).join('');
                        box.querySelectorAll('.ap-slot').forEach((button) => button.addEventListener('click', () => {
                            const o = result.options[button.dataset.i];
                            document.getElementById('rs-date').value = o.date;
                            document.getElementById('rs-time').value = o.time;
                            document.getElementById('rs-worker').value = o.worker_id;
                            box.querySelectorAll('.ap-slot').forEach((b) => b.classList.toggle('is-picked', b === button));
                            runCheck();
                        }));
                    }).catch(() => { box.innerHTML = '<p class="tc-empty">Times could not be loaded. Choose a time yourself.</p>'; });
                };

                let checkTimer;
                const runCheck = () => {
                    const date = document.getElementById('rs-date')?.value;
                    const time = document.getElementById('rs-time')?.value;
                    const worker = document.getElementById('rs-worker')?.value;
                    const check = document.getElementById('ap-check');
                    const force = document.getElementById('ap-force');
                    clearTimeout(checkTimer);
                    if (!check || !date || !time || !worker) { return; }
                    check.hidden = false;
                    check.dataset.kind = 'wait';
                    check.textContent = 'Checking the worker\'s schedule…';
                    checkTimer = setTimeout(() => getJson(urls.check, { worker, date, time, ignore: activityId, minutes }).then((result) => {
                        check.dataset.kind = result.ok ? 'ok' : 'bad';
                        check.textContent = result.ok ? `✓ ${result.text}` : `${result.problem}.`;
                        force.hidden = result.ok;
                    }), 250);
                };

                // Document-level listeners: Krayin re-mounts the page with Vue after load.
                document.addEventListener('click', (event) => {
                    const opener = event.target.closest?.('[data-open]');
                    const closer = event.target.closest?.('[data-close]');

                    if (opener) {
                        document.querySelectorAll('.ap-panel').forEach((panel) => { panel.hidden = panel.id !== opener.dataset.open; });
                        if (opener.dataset.open === 'ap-reschedule') { loadSuggestions(); }
                        document.getElementById(opener.dataset.open)?.querySelector('input:not([type=hidden])')?.focus();
                    }

                    if (closer) {
                        closer.closest('.ap-panel').hidden = true;
                    }
                });

                document.addEventListener('input', (event) => {
                    if (event.target.id === 'cn-confirm') {
                        const button = document.getElementById('cn-submit');

                        if (button) {
                            button.disabled = event.target.value.trim().toUpperCase() !== 'CANCEL';
                        }
                    }
                });

                document.addEventListener('change', (event) => {
                    if (event.target.matches?.('#rs-date, #rs-time, #rs-worker')) {
                        document.querySelectorAll('#ap-suggest .ap-slot').forEach((b) => b.classList.remove('is-picked'));
                        runCheck();
                    }
                });

                if (!document.getElementById('ap-reschedule')?.hidden) { loadSuggestions(); }
            };

            if (document.readyState === 'complete') { setTimeout(txnStart, 0); } else { window.addEventListener('load', () => setTimeout(txnStart, 0)); }
            })();
        </script>
    @endPushOnce
</x-admin::layouts>
