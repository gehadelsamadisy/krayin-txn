{{-- Reminders (RemindersController, Support\Reminders): your own reminders. The "Next up" band, the
     composer (live summary from reminders.preview), and Upcoming / Repeating / Done. Everything inside
     v-pre (titles are text, never Vue); the script runs again after Krayin's Vue mount.
     Styles: settings/txn/partials/tc-styles (.tc palette, dark mode) + the scoped .rm block. --}}
<x-admin::layouts>
    <x-slot:title>
        Reminders
    </x-slot>

    @include('admin::settings.txn.partials.tc-styles')

    @php
        $days = \Webkul\Admin\Support\Reminders\ReminderSchedule::DAYS;
        $repeats = \Webkul\Admin\Support\Reminders\ReminderSchedule::REPEATS;
        $hasErrors = $errors->any();
        $todayIso = \Carbon\CarbonImmutable::parse($today)->dayOfWeekIso;
        // Composer values: what was just typed (refused save), the reminder being edited, or a fresh one.
        $form = $hasErrors ? [
            'id' => old('id'), 'title' => old('title'), 'note' => old('note'), 'repeat' => old('repeat', 'none'), 'every' => old('every', 1),
            'days' => array_map('intval', (array) old('days', [])), 'times' => array_values(array_filter((array) old('times', []))) ?: [$nextHour],
            'starts_on' => old('starts_on', $today), 'ends' => old('ends', 'never'), 'ends_on' => old('ends_on'), 'ends_after' => old('ends_after'),
        ] : ($editing ?? [
            'id' => null, 'title' => '', 'note' => '', 'repeat' => 'none', 'every' => 1, 'days' => [$todayIso],
            'times' => [$nextHour], 'starts_on' => $today, 'ends' => 'never', 'ends_on' => null, 'ends_after' => null,
        ]);
        $unit = ['daily' => 'day', 'weekly' => 'week', 'monthly' => 'month', 'yearly' => 'year'];
        $tabs = ['upcoming' => ['Upcoming', $upcoming->count() + $ringing->count()], 'repeating' => ['Repeating', $repeating->count()], 'done' => ['Done', $done->count()]];
    @endphp

    <div class="rm tc flex flex-col gap-4" v-pre>
        {{-- Title row --}}
        <div class="rm-top">
            <div class="rm-top-text">
                <h1>Reminders</h1>
                <p>Only you see these. When one is due it pops up on whatever Krayin page you have open.</p>
            </div>
            <div class="rm-top-actions">
                <button type="button" class="rm-sound" id="rm-sound" aria-pressed="true" title="Play a chime when a reminder rings">
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M11 5 6 9H2v6h4l5 4V5z"/><path class="rm-sound-on" d="M15.5 8.5a5 5 0 0 1 0 7M19 5a10 10 0 0 1 0 14"/><path class="rm-sound-off" d="m23 9-6 6M17 9l6 6"/></svg>
                    <span>Sound on</span>
                </button>
                <button type="button" class="rm-primary" data-rm-new>
                    <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>
                    New reminder
                </button>
            </div>
        </div>

        {{-- Next up --}}
        @if ($hero)
            <section @class(['rm-hero', 'is-ringing' => $hero['ringing']]) @if ($hero['ringing']) data-rem-key="{{ $hero['id'] }}|{{ $hero['ring_label'] }}" @endif>
                <div class="rm-hero-time">
                    <span class="rm-hero-kicker">{{ $hero['ringing'] ? 'Ringing now' : 'Next up' }}</span>
                    @if ($hero['ringing'])
                        <span class="rm-clock">
                            <svg width="46" height="46" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="13" r="8"/><path d="M12 9v4l2.5 2.5M5 3 2 6M19 3l3 3"/></svg>
                        </span>
                        <span class="rm-hero-day">Due {{ $hero['ring_label'] }} · {{ $hero['ring_ago'] }}</span>
                    @else
                        <span class="rm-hero-big">{{ $hero['next_time'] }}<small>{{ $hero['next_meridiem'] }}</small></span>
                        <span class="rm-hero-day">{{ \Illuminate\Support\Str::beforeLast($hero['next_label'], ', ') }}</span>
                    @endif
                </div>
                <div class="rm-hero-main">
                    <h2>{{ $hero['title'] }}</h2>
                    @if ($hero['note'])
                        <p class="rm-hero-note">{{ $hero['note'] }}</p>
                    @endif
                    <div class="rm-hero-chips">
                        @if ($hero['repeating'])
                            <span class="rm-hchip">@include('admin::reminders.repeat-icon') {{ $hero['summary'] }}</span>
                        @endif
                        @if ($hero['snoozed'])
                            <span class="rm-hchip">Snoozed until {{ $hero['snoozed'] }}</span>
                        @endif
                        @if ($hero['link'])
                            <a href="{{ $hero['link']['url'] }}" class="rm-hchip is-link">{{ $hero['link']['kind'] }}: {{ $hero['link']['label'] }} →</a>
                        @endif
                    </div>
                    @if ($hero['ringing'])
                        <div class="rm-hero-actions">
                            @include('admin::reminders.snooze', ['id' => $hero['id'], 'light' => true])
                            <form method="POST" action="{{ route('admin.reminders.done', $hero['id']) }}">@csrf<button type="submit" class="rm-hero-done">Done</button></form>
                        </div>
                    @endif
                </div>
                <dl class="rm-hero-stats">
                    <div><dt>Ringing</dt><dd>{{ $stats['ringing'] }}</dd></div>
                    <div><dt>Today</dt><dd>{{ $stats['today'] }}</dd></div>
                    <div><dt>Next 7 days</dt><dd>{{ $stats['week'] }}</dd></div>
                    <div><dt>Repeating</dt><dd>{{ $stats['repeating'] }}</dd></div>
                </dl>
            </section>
        @else
            <section class="rm-hero is-empty">
                <div class="rm-hero-time">
                    <span class="rm-clock is-calm">
                        <svg width="56" height="56" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="13" r="8"/><path d="M12 9v4l2.5 2.5M5 3 2 6M19 3l3 3"/></svg>
                    </span>
                </div>
                <div class="rm-hero-main">
                    <h2>Nothing coming up</h2>
                    <p class="rm-hero-note">Set a reminder for a call back, a follow-up or anything else. Once or on repeat: every weekday at 9, every other Friday, the 1st of each month.</p>
                    <div class="rm-hero-actions"><button type="button" class="rm-hero-done" data-rm-new>Create a reminder</button></div>
                </div>
            </section>
        @endif

        {{-- Composer --}}
        <section class="rm-composer" id="rm-composer" @unless ($composerOpen) hidden @endunless>
            <form method="POST" action="{{ $form['id'] ? route('admin.reminders.update', $form['id']) : route('admin.reminders.store') }}" id="rm-form" novalidate>
                @csrf
                @if ($form['id'])
                    @method('PUT')
                    <input type="hidden" name="id" value="{{ $form['id'] }}">
                @endif

                <div class="rm-composer-head">
                    <h2>{{ $form['id'] ? 'Edit reminder' : 'New reminder' }}</h2>
                    <button type="button" class="rm-x" data-rm-close aria-label="Close">×</button>
                </div>

                @if ($hasErrors)
                    <div class="rm-errors" role="alert">
                        @foreach ($errors->all() as $message)
                            <div>{{ $message }}</div>
                        @endforeach
                    </div>
                @endif

                <div class="rm-composer-grid">
                    <div class="rm-composer-fields">
                        <div class="rm-field">
                            <label for="rm-title">What should we remind you about?</label>
                            <input id="rm-title" name="title" type="text" maxlength="200" value="{{ $form['title'] }}" placeholder="e.g. Call Jane back about the gutter quote" class="rm-input rm-input-lg" autocomplete="off" required>
                        </div>
                        <div class="rm-field">
                            <label for="rm-note">Note <span>(optional)</span></label>
                            <textarea id="rm-note" name="note" rows="2" maxlength="2000" class="rm-input" placeholder="Anything you want to see when it rings">{{ $form['note'] }}</textarea>
                        </div>

                        @if ($link)
                            <div class="rm-field" id="rm-link">
                                <span class="rm-label">Linked to</span>
                                <span class="rm-linkchip">
                                    {{ $link['kind'] }}: <a href="{{ $link['url'] }}" target="_blank">{{ $link['label'] }}</a>
                                    <button type="button" data-rm-unlink aria-label="Remove the link">×</button>
                                </span>
                                <input type="hidden" name="lead_id" value="{{ $link['lead_id'] }}">
                                <input type="hidden" name="person_id" value="{{ $link['person_id'] }}">
                            </div>
                        @endif

                        <div class="rm-row">
                            <div class="rm-field">
                                <label for="rm-start" data-rm-startlabel>{{ $form['repeat'] === 'none' ? 'Day' : 'Starts on' }}</label>
                                <input id="rm-start" name="starts_on" type="date" value="{{ $form['starts_on'] }}" min="{{ $form['id'] ? '' : $today }}" class="rm-input" required>
                            </div>
                            <div class="rm-field rm-grow">
                                <span class="rm-label">Time <span>(add more to ring several times that day)</span></span>
                                <div class="rm-times" id="rm-times">
                                    @foreach ($form['times'] as $time)
                                        <span class="rm-time"><input type="time" name="times[]" value="{{ $time }}" class="rm-input" required aria-label="Time"><button type="button" data-rm-deltime aria-label="Remove this time">×</button></span>
                                    @endforeach
                                    <button type="button" class="rm-addtime" data-rm-addtime>+ Add time</button>
                                </div>
                            </div>
                        </div>

                        <div class="rm-field">
                            <span class="rm-label">Repeat</span>
                            <div class="rm-seg" role="radiogroup" aria-label="Repeat">
                                @foreach ($repeats as $value => $label)
                                    <label><input type="radio" name="repeat" value="{{ $value }}" @checked($form['repeat'] === $value)><span>{{ $label }}</span></label>
                                @endforeach
                            </div>
                        </div>

                        <div class="rm-repeat" data-rm-show="daily weekly monthly yearly">
                            <div class="rm-every">
                                <label for="rm-every">Every</label>
                                <input id="rm-every" name="every" type="number" min="1" max="99" value="{{ $form['every'] ?: 1 }}" class="rm-input rm-num">
                                @foreach ($unit as $repeat => $word)
                                    <span data-rm-show="{{ $repeat }}" data-rm-unit="{{ $word }}">{{ $word }}{{ (int) $form['every'] === 1 ? '' : 's' }}</span>
                                @endforeach
                            </div>

                            <div class="rm-field" data-rm-show="weekly">
                                <span class="rm-label">On
                                    <button type="button" class="rm-quick" data-rm-days="1,2,3,4,5">Weekdays</button>
                                    <button type="button" class="rm-quick" data-rm-days="6,7">Weekends</button>
                                    <button type="button" class="rm-quick" data-rm-days="1,2,3,4,5,6,7">Every day</button>
                                </span>
                                <div class="rm-days">
                                    @foreach ($days as $number => $name)
                                        <label><input type="checkbox" name="days[]" value="{{ $number }}" @checked(in_array($number, $form['days'] ?? [], true))><span>{{ $name }}</span></label>
                                    @endforeach
                                </div>
                            </div>

                            <div class="rm-field">
                                <span class="rm-label">Ends</span>
                                <div class="rm-ends">
                                    <label><input type="radio" name="ends" value="never" @checked($form['ends'] === 'never')> Never</label>
                                    <label><input type="radio" name="ends" value="on" @checked($form['ends'] === 'on')> On
                                        <input type="date" name="ends_on" value="{{ $form['ends_on'] }}" class="rm-input rm-inline" aria-label="End date"></label>
                                    <label><input type="radio" name="ends" value="after" @checked($form['ends'] === 'after')> After
                                        <input type="number" name="ends_after" min="1" max="999" value="{{ $form['ends_after'] ?: 10 }}" class="rm-input rm-num rm-inline" aria-label="Number of times"> times</label>
                                </div>
                            </div>
                        </div>
                    </div>

                    <aside class="rm-preview" aria-live="polite">
                        <span class="rm-preview-kicker">It will ring</span>
                        <p class="rm-preview-summary" id="rm-summary">…</p>
                        <ol class="rm-preview-list" id="rm-next"></ol>
                        <p class="rm-preview-error" id="rm-preview-error" hidden></p>
                        <p class="rm-preview-foot">Times are {{ \Webkul\Admin\Support\Contact\TxnSettings::timezoneLabel() }}. It pops up on any open Krayin page, with Snooze and Done.</p>
                    </aside>
                </div>

                <div class="rm-composer-foot">
                    <button type="submit" class="rm-primary">{{ $form['id'] ? 'Save changes' : 'Set reminder' }}</button>
                    <button type="button" class="rm-ghost" data-rm-close>Cancel</button>
                </div>
            </form>
        </section>

        {{-- Lists --}}
        <nav class="rm-tabs" aria-label="Reminder lists">
            @foreach ($tabs as $key => [$label, $count])
                <a href="{{ route('admin.reminders.index', ['tab' => $key]) }}" @class(['is-active' => $tab === $key]) @if ($tab === $key) aria-current="page" @endif>{{ $label }} <span>{{ $count }}</span></a>
            @endforeach
        </nav>

        @if ($tab === 'upcoming')
            @if ($ringing->count() > ($hero && $hero['ringing'] ? 1 : 0))
                <section class="rm-group">
                    <h3 class="rm-day is-ringing">Ringing</h3>
                    @foreach ($ringing as $r)
                        @include('admin::reminders.row', ['r' => $r, 'ring' => true])
                    @endforeach
                </section>
            @endif

            @forelse ($groups as $day => $group)
                <section class="rm-group">
                    <h3 class="rm-day">{{ $group['label'] }}</h3>
                    @foreach ($group['items'] as $r)
                        @include('admin::reminders.row', ['r' => $r, 'ring' => false])
                    @endforeach
                </section>
            @empty
                @unless ($ringing->count())
                    <p class="rm-empty">No upcoming reminders. Press "New reminder" to add one.</p>
                @endunless
            @endforelse
        @elseif ($tab === 'repeating')
            <section class="rm-group">
                @forelse ($repeating as $r)
                    @include('admin::reminders.row', ['r' => $r, 'ring' => $r['ringing'], 'series' => true])
                @empty
                    <p class="rm-empty">No repeating reminders. Choose Daily, Weekly, Monthly or Yearly when you set one.</p>
                @endforelse
            </section>
        @else
            <section class="rm-group">
                @forelse ($done as $r)
                    @include('admin::reminders.row', ['r' => $r, 'ring' => false])
                @empty
                    <p class="rm-empty">Nothing done yet.</p>
                @endforelse
            </section>
        @endif
    </div>

    @push('styles')
        @include('admin::reminders.styles')
    @endpush

    @pushOnce('scripts')
        <script>
            // Composer: repeat sections, time chips, weekday shortcuts, the live summary. Plain script outside
            // Vue; listeners on the document, the state set up again after Vue's mount on "load".
            (() => {
                const previewUrl = @json(route('admin.reminders.preview'));
                const byId = (id) => document.getElementById(id);
                let timer = null;

                const form = () => byId('rm-form');
                const repeat = () => form()?.querySelector('input[name=repeat]:checked')?.value || 'none';

                const sync = () => {
                    const f = form();
                    if (! f) return;
                    const r = repeat();
                    f.querySelectorAll('[data-rm-show]').forEach((el) => { el.hidden = ! el.dataset.rmShow.split(' ').includes(r); });
                    const every = Number(byId('rm-every')?.value || 1);
                    f.querySelectorAll('[data-rm-unit]').forEach((el) => { el.textContent = el.dataset.rmUnit + (every === 1 ? '' : 's'); });
                    const label = f.querySelector('[data-rm-startlabel]');
                    if (label) label.textContent = r === 'none' ? 'Day' : 'Starts on';
                    f.querySelectorAll('[data-rm-deltime]').forEach((b) => { b.hidden = f.querySelectorAll('input[name="times[]"]').length < 2; });
                };

                const preview = () => {
                    clearTimeout(timer);
                    timer = setTimeout(async () => {
                        const f = form();
                        if (! f || f.closest('[hidden]')) return;
                        const data = new FormData(f);
                        data.delete('_method');
                        try {
                            const response = await fetch(previewUrl, { method: 'POST', body: data, headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
                            const result = await response.json();
                            const list = byId('rm-next');
                            const error = byId('rm-preview-error');
                            list.replaceChildren();
                            if (! result.ok) {
                                byId('rm-summary').textContent = 'Not set yet';
                                error.textContent = result.error;
                                error.hidden = false;
                                return;
                            }
                            error.hidden = true;
                            byId('rm-summary').textContent = result.summary;
                            result.next.forEach((label, i) => {
                                const li = document.createElement('li');
                                const [day, ...rest] = label.split(', ');
                                const b = document.createElement('b');
                                b.textContent = rest.length ? label.slice(0, label.lastIndexOf(', ')) : day;
                                const s = document.createElement('span');
                                s.textContent = label.slice(label.lastIndexOf(', ') + 2);
                                li.append(b, s);
                                if (i === 0) li.className = 'is-first';
                                list.appendChild(li);
                            });
                        } catch (e) {
                            byId('rm-summary').textContent = 'Preview unavailable';
                        }
                    }, 250);
                };

                const open = () => {
                    const box = byId('rm-composer');
                    if (! box) return;
                    box.hidden = false;
                    sync();
                    preview();
                    box.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    setTimeout(() => byId('rm-title')?.focus(), 250);
                };

                document.addEventListener('click', (event) => {
                    const t = event.target instanceof Element ? event.target : null;
                    if (! t) return;

                    if (t.closest('[data-rm-new]')) {
                        // Editing another one: start a fresh form.
                        if (form()?.querySelector('input[name=id]')) { window.location = @json(route('admin.reminders.index', ['new' => 1])); return; }
                        open();
                        return;
                    }
                    if (t.closest('[data-rm-close]')) {
                        if (form()?.querySelector('input[name=id]') || new URLSearchParams(location.search).has('lead') || new URLSearchParams(location.search).has('person')) {
                            window.location = @json(route('admin.reminders.index'));
                            return;
                        }
                        byId('rm-composer').hidden = true;
                        return;
                    }
                    if (t.closest('[data-rm-addtime]')) {
                        const times = byId('rm-times');
                        const last = [...times.querySelectorAll('input[name="times[]"]')].pop();
                        const chip = document.createElement('span');
                        chip.className = 'rm-time';
                        chip.innerHTML = '<input type="time" name="times[]" class="rm-input" required aria-label="Time"><button type="button" data-rm-deltime aria-label="Remove this time">×</button>';
                        // One hour after the last time, as a starting point.
                        if (last && last.value) {
                            const [h, m] = last.value.split(':').map(Number);
                            chip.querySelector('input').value = String(Math.min(23, h + 1)).padStart(2, '0') + ':' + String(m).padStart(2, '0');
                        }
                        times.insertBefore(chip, t.closest('[data-rm-addtime]'));
                        chip.querySelector('input').focus();
                        sync();
                        preview();
                        return;
                    }
                    if (t.closest('[data-rm-deltime]')) {
                        t.closest('.rm-time').remove();
                        sync();
                        preview();
                        return;
                    }
                    const quick = t.closest('[data-rm-days]');
                    if (quick) {
                        const want = quick.dataset.rmDays.split(',');
                        form().querySelectorAll('input[name="days[]"]').forEach((box) => { box.checked = want.includes(box.value); });
                        preview();
                        return;
                    }
                    if (t.closest('[data-rm-unlink]')) {
                        byId('rm-link')?.remove();
                        return;
                    }
                    const confirmBtn = t.closest('[data-rm-confirm]');
                    if (confirmBtn && ! confirm(confirmBtn.dataset.rmConfirm)) {
                        event.preventDefault();
                    }
                });

                document.addEventListener('input', (event) => {
                    if (event.target instanceof Element && event.target.closest('#rm-form')) { sync(); preview(); }
                });
                document.addEventListener('change', (event) => {
                    if (event.target instanceof Element && event.target.closest('#rm-form')) {
                        // Choosing a date for "ends on" or a number for "after" picks that option.
                        if (event.target.name === 'ends_on') form().querySelector('input[name=ends][value=on]').checked = true;
                        if (event.target.name === 'ends_after') form().querySelector('input[name=ends][value=after]').checked = true;
                        sync();
                        preview();
                    }
                });

                const start = () => {
                    sync();
                    if (! byId('rm-composer')?.hidden) preview();
                };
                start();
                window.addEventListener('load', () => setTimeout(start, 0));
            })();
        </script>
    @endPushOnce
</x-admin::layouts>
