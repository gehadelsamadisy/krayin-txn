{{-- Book an appointment (AppointmentController::create). Three steps on one page: customer, time + worker, details.
     Styles: settings/txn/partials/tc-styles (.tc) + the scoped .ap block below. --}}
<x-admin::layouts>
    <x-slot:title>
        Book an appointment
    </x-slot>

    @php
        $timezoneLabel = \Webkul\Admin\Support\Contact\TxnSettings::timezoneLabel(config('slot_finder.timezone'));
        $slotTimes = config('slot_finder.slot_times', []);
        $oldWorker = old('worker_id', $preset['worker']);
        $oldDate = old('date', $preset['date']);
        $oldTime = old('time', $preset['time']);
        $oldLead = old('lead_id', $lead?->id);
        $calcomChecked = (bool) old('in_calcom', $calcomReady ? 1 : 0);
        $scheduleError = $errors->first('schedule');
        $clock = fn (string $time) => \Carbon\CarbonImmutable::createFromFormat('H:i', $time)->format('g:i A');
    @endphp

    @include('admin::settings.txn.partials.tc-styles')

    <div class="mx-auto flex w-full max-w-4xl flex-col gap-4">
        <div class="tc tc-top">
            <span class="tc-top-icon">@include('admin::settings.txn.partials.icon', ['name' => 'calendar', 'size' => 22])</span>
            <div class="tc-top-text">
                <span class="tc-crumb">Appointments</span>
                <h1>Book an appointment</h1>
                <p>Pick the customer, then a suggested time or your own. It goes on the worker's schedule and the routes map.</p>
            </div>
            <a href="{{ url()->previous() !== url()->current() ? url()->previous() : route('admin.contacts.workers.index') }}" class="secondary-button">Back</a>
        </div>

        <form method="POST" action="{{ route('admin.appointments.store') }}" class="tc tc-form ap" id="ap-form">
            @csrf

            @if ($errors->any() && ! $scheduleError)
                <div class="tc-alert" role="alert">
                    @include('admin::settings.txn.partials.icon', ['name' => 'alert'])
                    <div><strong>Not booked</strong>{{ $errors->first() }}</div>
                </div>
            @endif

            {{-- 1. Customer --}}
            <section class="tc-card is-plain">
                <div class="tc-head">
                    <span class="ap-step">1</span>
                    <div class="tc-title"><h2>Customer</h2><p>Who the visit is for. The visit goes to the address on their contact.</p></div>
                </div>
                <div class="tc-body">
                    <input type="hidden" name="person_id" id="ap-person" value="{{ old('person_id', $person?->id) }}">

                    <div id="ap-search" @if ($customer) hidden @endif>
                        <label for="ap-q" class="tc-label">Find a contact</label>
                        <input id="ap-q" type="search" class="tc-input" placeholder="Name, email or phone" autocomplete="off">
                        <div id="ap-results" class="ap-results" role="listbox"></div>
                    </div>

                    <div id="ap-customer" class="ap-customer" @unless ($customer) hidden @endunless>
                        <div class="ap-customer-main">
                            <strong data-c="name">{{ $customer['name'] ?? '' }}</strong>
                            <span data-c="details" class="tc-help">{{ collect([$customer['phone'] ?? null, $customer['email'] ?? null])->filter()->implode(' · ') ?: 'No phone or email' }}</span>
                            <span data-c="address" class="tc-help">{{ $customer['address'] ?? 'No address on the contact' }}</span>
                        </div>
                        <button type="button" class="tc-btn" id="ap-change">Change</button>
                    </div>

                    <div class="tc-field" id="ap-lead-field" @if (! $customer || ! count($customer['leads'])) hidden @endif style="margin-top: 12px;">
                        <label for="ap-lead" class="tc-label">Lead <span class="tc-sublabel">(the stage moves to Appointment Set)</span></label>
                        <select id="ap-lead" name="lead_id" class="tc-input">
                            <option value="">All of this contact's leads</option>
                            @foreach ($customer['leads'] ?? [] as $option)
                                <option value="{{ $option['id'] }}" @selected((string) $oldLead === (string) $option['id'])>{{ $option['title'] }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
            </section>

            {{-- 2. When and who --}}
            <section class="tc-card is-plain">
                <div class="tc-head">
                    <span class="ap-step">2</span>
                    <div class="tc-title"><h2>When and who</h2><p>Times are {{ $timezoneLabel }}. Suggested times fit the workers' routes best.</p></div>
                </div>
                <div class="tc-body">
                    <div>
                        <span class="tc-label">Suggested times</span>
                        <div id="ap-suggest" class="ap-suggest">
                            <p class="tc-empty">{{ $customer ? 'Finding the best times…' : 'Choose a customer to see suggested times.' }}</p>
                        </div>
                    </div>

                    <div class="ap-or"><span>or choose yourself</span></div>

                    <div class="ap-pick">
                        <div class="tc-field">
                            <label for="ap-date" class="tc-label">Day</label>
                            <input id="ap-date" type="date" name="date" value="{{ $oldDate }}" class="tc-input" required>
                        </div>
                        <div class="tc-field">
                            <label for="ap-time" class="tc-label">Time</label>
                            <input id="ap-time" type="time" name="time" value="{{ $oldTime }}" step="900" list="ap-times" class="tc-input" required>
                            <datalist id="ap-times">
                                @foreach ($slotTimes as $time)
                                    <option value="{{ $time }}">{{ $clock($time) }}</option>
                                @endforeach
                            </datalist>
                        </div>
                        <div class="tc-field">
                            <label for="ap-worker" class="tc-label">Worker</label>
                            <select id="ap-worker" name="worker_id" class="tc-input" required>
                                <option value="">Choose…</option>
                                @foreach ($workers as $worker)
                                    <option value="{{ $worker->id }}" @selected((string) $oldWorker === (string) $worker->id) @disabled(! $worker->is_active)>{{ $worker->name }}{{ $worker->is_active ? '' : ' (inactive)' }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>

                    <p id="ap-check" class="ap-check" role="status" @if (! $scheduleError) hidden @endif data-kind="{{ $scheduleError ? 'bad' : '' }}">{{ $scheduleError }}</p>

                    <label class="ap-force" id="ap-force" @if (! $scheduleError) hidden @endif>
                        <input type="checkbox" name="force" value="1"> Book anyway, even though the worker isn't free then
                    </label>
                </div>
            </section>

            {{-- 3. Details --}}
            <section class="tc-card is-plain">
                <div class="tc-head">
                    <span class="ap-step">3</span>
                    <div class="tc-title"><h2>Details</h2><p>Optional note for the worker, and where the booking is kept.</p></div>
                </div>
                <div class="tc-body">
                    <div class="tc-field">
                        <label for="ap-note" class="tc-label">Note for the worker <span class="tc-sublabel">(optional)</span></label>
                        <textarea id="ap-note" name="note" rows="2" maxlength="2000" class="tc-input" placeholder="e.g. Gate code 1234, side door">{{ old('note') }}</textarea>
                    </div>

                    <label class="ap-calcom">
                        <input type="hidden" name="in_calcom" value="0">
                        <input type="checkbox" name="in_calcom" value="1" @checked($calcomChecked) @disabled(! $calcomReady)>
                        <span>
                            <strong>Also book in Cal.com</strong>
                            @if ($calcomReady)
                                Recommended: keeps one calendar, so the time can't be booked twice. Cal.com emails the customer its confirmation (the email guard does not cover Cal.com's own emails).
                            @else
                                Cal.com isn't connected (Settings > TXN Settings > Connections), so the visit is saved in Krayin only.
                            @endif
                        </span>
                    </label>
                </div>
            </section>

            <div class="ap-actions">
                <span class="tc-help" id="ap-summary">Fill in the steps above.</span>
                <button type="submit" class="primary-button" id="ap-submit">Book appointment</button>
            </div>
        </form>
    </div>

    @pushOnce('styles')
        <style>
            .tc.ap .tc-body { display: flex; flex-direction: column; gap: 14px; }
            .tc .ap-step { flex: 0 0 auto; width: 32px; height: 32px; border-radius: 50%; display: grid; place-items: center; background: var(--tc-brand); color: #fff; font-weight: 700; }
            .tc .ap-results { display: flex; flex-direction: column; margin-top: 6px; border-radius: 10px; overflow: hidden; }
            .tc .ap-results:not(:empty) { border: 1px solid var(--tc-line); }
            .tc .ap-result { display: flex; flex-direction: column; gap: 2px; padding: 10px 12px; border: 0; border-bottom: 1px solid var(--tc-line); background: var(--tc-panel); color: var(--tc-ink); text-align: left; cursor: pointer; }
            .tc .ap-result:last-child { border-bottom: 0; }
            .tc .ap-result:hover, .tc .ap-result:focus-visible { background: var(--tc-brand-soft); outline: none; }
            .tc .ap-result span { color: var(--tc-muted); font-size: 12px; }
            .tc .ap-customer { display: flex; align-items: center; gap: 14px; padding: 12px 14px; border: 1px solid var(--tc-line); border-left: 4px solid var(--tc-brand); border-radius: 10px; }
            .tc .ap-customer-main { display: flex; flex-direction: column; gap: 2px; flex: 1 1 auto; min-width: 0; }
            .tc .ap-customer-main strong { font-size: 15px; }
            .tc .ap-suggest { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 6px; }
            .tc .ap-slot { display: flex; flex-direction: column; align-items: flex-start; gap: 2px; padding: 9px 12px; border: 1px solid var(--tc-line); border-left: 4px solid var(--slot-color, var(--tc-brand)); border-radius: 10px; background: var(--tc-panel); color: var(--tc-ink); cursor: pointer; text-align: left; }
            .tc .ap-slot strong { font-size: 13.5px; }
            .tc .ap-slot span { color: var(--tc-muted); font-size: 12px; }
            .tc .ap-slot:hover { border-color: var(--tc-brand); }
            .tc .ap-slot.is-picked { background: var(--tc-brand-soft); border-color: var(--tc-brand); }
            .tc .ap-or { display: flex; align-items: center; gap: 10px; color: var(--tc-muted); font-size: 12px; }
            .tc .ap-or::before, .tc .ap-or::after { content: ""; flex: 1; height: 1px; background: var(--tc-line); }
            .tc .ap-pick { display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 12px; }
            .tc .ap-check { margin: 0; padding: 9px 12px; border-radius: 8px; font-size: 13px; font-weight: 600; }
            .tc .ap-check[data-kind="ok"] { background: var(--tc-ok-soft); color: var(--tc-ok); }
            .tc .ap-check[data-kind="bad"] { background: var(--tc-warn-soft); color: var(--tc-warn); }
            .tc .ap-check[data-kind="wait"] { background: var(--tc-band); color: var(--tc-muted); }
            .tc .ap-force { display: inline-flex; align-items: center; gap: 8px; font-size: 13px; cursor: pointer; }
            .tc .ap-calcom { display: flex; align-items: flex-start; gap: 10px; padding: 10px 12px; border-radius: 10px; background: var(--tc-band); cursor: pointer; }
            .tc .ap-calcom input { margin-top: 3px; }
            .tc .ap-calcom span { color: var(--tc-muted); font-size: 12.5px; line-height: 1.45; }
            .tc .ap-calcom strong { display: block; color: var(--tc-ink); font-size: 13.5px; }
            .tc .ap-actions { position: sticky; bottom: 0; display: flex; align-items: center; justify-content: space-between; gap: 12px; padding: 12px 16px; border: 1px solid var(--tc-line); border-radius: 12px; background: var(--tc-panel); box-shadow: 0 -4px 14px rgba(16, 24, 40, .06); }
            .tc .ap-actions .tc-help { font-size: 13px; color: var(--tc-ink); }
            [hidden] { display: none !important; }
            @media (max-width: 720px) { .tc .ap-pick { grid-template-columns: 1fr; } }
        </style>
    @endPushOnce

    @pushOnce('scripts')
        <script>
            // Vue re-renders the page when it mounts on "load": start after that.
            (() => {
            const txnStart = () => {
                const urls = {
                    customers: @json(route('admin.appointments.customers')),
                    suggest: @json(route('admin.appointments.suggest')),
                    check: @json(route('admin.appointments.check')),
                };
                const $ = (id) => document.getElementById(id);
                const person = $('ap-person');
                const lead = $('ap-lead');
                const date = $('ap-date');
                const time = $('ap-time');
                const worker = $('ap-worker');
                const check = $('ap-check');
                const force = $('ap-force');
                const summary = $('ap-summary');
                let customerName = @json($customer['name'] ?? '');
                const getJson = (url, params) => fetch(`${url}?${new URLSearchParams(params)}`, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } }).then((r) => r.json());
                const esc = (text) => String(text ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c]);

                // --- Customer search ---
                let searchTimer;
                $('ap-q').addEventListener('input', (event) => {
                    clearTimeout(searchTimer);
                    const q = event.target.value.trim();
                    searchTimer = setTimeout(() => {
                        if (q.length < 2) { $('ap-results').innerHTML = ''; return; }
                        getJson(urls.customers, { q }).then(({ data }) => {
                            $('ap-results').innerHTML = data.length
                                ? data.map((c, i) => `<button type="button" class="ap-result" data-i="${i}"><strong>${esc(c.name)}</strong><span>${esc([c.phone, c.email, c.address].filter(Boolean).join(' · ') || 'No details')}</span></button>`).join('')
                                : '<p class="tc-empty" style="padding:10px 12px">No contacts found.</p>';
                            $('ap-results').querySelectorAll('.ap-result').forEach((button) => {
                                button.addEventListener('click', () => chooseCustomer(data[button.dataset.i]));
                            });
                        });
                    }, 250);
                });

                const chooseCustomer = (c) => {
                    person.value = c.id;
                    customerName = c.name;
                    $('ap-customer').querySelector('[data-c=name]').textContent = c.name;
                    $('ap-customer').querySelector('[data-c=details]').textContent = [c.phone, c.email].filter(Boolean).join(' · ') || 'No phone or email';
                    $('ap-customer').querySelector('[data-c=address]').textContent = c.address || 'No address on the contact';
                    lead.innerHTML = '<option value="">All of this contact\'s leads</option>' + c.leads.map((l) => `<option value="${l.id}">${esc(l.title)}</option>`).join('');
                    if (c.leads.length === 1) { lead.value = c.leads[0].id; }
                    $('ap-lead-field').hidden = !c.leads.length;
                    $('ap-search').hidden = true;
                    $('ap-customer').hidden = false;
                    loadSuggestions();
                    refresh();
                };

                $('ap-change').addEventListener('click', () => {
                    $('ap-customer').hidden = true;
                    $('ap-search').hidden = false;
                    $('ap-q').focus();
                });

                // --- Suggested times ---
                const loadSuggestions = () => {
                    const box = $('ap-suggest');
                    if (!person.value) { return; }
                    box.innerHTML = '<p class="tc-empty">Finding the best times…</p>';
                    getJson(urls.suggest, { person: person.value, lead: lead.value || '' }).then((result) => {
                        if (!result.options.length) {
                            box.innerHTML = `<p class="tc-empty">${esc(result.message || 'No suggested times. Choose a time yourself.')}</p>`;
                            return;
                        }
                        box.innerHTML = result.options.map((o, i) => `<button type="button" class="ap-slot" data-i="${i}" style="--slot-color:${esc(o.color || '')}"><strong>${esc(o.label)}</strong><span>${esc(o.worker)} · ${o.late ? 'tight on time' : `+${o.drive} min driving`}</span></button>`).join('');
                        box.querySelectorAll('.ap-slot').forEach((button) => {
                            button.addEventListener('click', () => {
                                const o = result.options[button.dataset.i];
                                date.value = o.date;
                                time.value = o.time;
                                worker.value = o.worker_id;
                                box.querySelectorAll('.ap-slot').forEach((b) => b.classList.toggle('is-picked', b === button));
                                refresh();
                            });
                        });
                    }).catch(() => { box.innerHTML = '<p class="tc-empty">Times could not be loaded. Choose a time yourself.</p>'; });
                };

                // --- Live availability check ---
                let checkTimer;
                const refresh = () => {
                    const ready = date.value && time.value && worker.value;
                    const who = worker.selectedOptions[0]?.textContent || '';
                    summary.textContent = ready && customerName
                        ? `${customerName} · ${new Date(`${date.value}T${time.value}`).toLocaleString([], { weekday: 'short', month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' })} · ${who}`
                        : 'Fill in the steps above.';

                    clearTimeout(checkTimer);
                    if (!ready) { check.hidden = true; force.hidden = true; return; }
                    check.hidden = false;
                    check.dataset.kind = 'wait';
                    check.textContent = 'Checking the worker\'s schedule…';
                    checkTimer = setTimeout(() => {
                        getJson(urls.check, { worker: worker.value, date: date.value, time: time.value }).then((result) => {
                            check.dataset.kind = result.ok ? 'ok' : 'bad';
                            check.textContent = result.ok ? `✓ ${result.text}` : `${result.problem}.`;
                            force.hidden = result.ok;
                            if (result.ok) { force.querySelector('input').checked = false; }
                        }).catch(() => { check.hidden = true; });
                    }, 250);
                };

                [date, time, worker].forEach((field) => field.addEventListener('change', () => {
                    $('ap-suggest').querySelectorAll('.ap-slot').forEach((b) => b.classList.remove('is-picked'));
                    refresh();
                }));
                lead.addEventListener('change', loadSuggestions);

                $('ap-form').addEventListener('submit', (event) => {
                    if (!person.value) {
                        event.preventDefault();
                        $('ap-q').focus();
                        summary.textContent = 'Choose a customer first.';
                    }
                });

                if (person.value) { loadSuggestions(); }
                refresh();
            };

            if (document.readyState === 'complete') { setTimeout(txnStart, 0); } else { window.addEventListener('load', () => setTimeout(txnStart, 0)); }
            })();
        </script>
    @endPushOnce
</x-admin::layouts>
