{{-- Contacts > Workers > Company schedule and holidays (WorkerController). Styles: settings/txn/partials/tc-styles (.tc, scoped). --}}
<x-admin::layouts>
    <x-slot:title>
        Company schedule and holidays
    </x-slot>

    @php
        $hours = collect($weekdays)->mapWithKeys(fn ($dayName, $day) => [$day => old("default_work_hours.{$day}", $settings->default_work_hours[$day] ?? [])])->all();
        $holidays = array_values(old('holidays', $settings->holidays ?? []));
        $special = array_values(old('special_hours', $specialHours->map(fn ($entry) => [
            'date' => $entry->date->format('Y-m-d'),
            'start' => $entry->ranges[0][0] ?? '',
            'end' => $entry->ranges[0][1] ?? '',
            'note' => $entry->note,
        ])->all()));
    @endphp

    @include('admin::settings.txn.partials.tc-styles')

    <div class="mx-auto flex w-full max-w-4xl flex-col gap-4">
        <div class="tc tc-top">
            <span class="tc-top-icon">@include('admin::settings.txn.partials.icon', ['name' => 'calendar', 'size' => 22])</span>
            <div class="tc-top-text">
                <span class="tc-crumb">Workers</span>
                <h1>Company schedule and holidays</h1>
                <p>The hours for every worker without hours of their own, the days nobody works, and days with shorter hours.</p>
            </div>
            <a href="{{ route('admin.contacts.workers.index') }}" class="secondary-button">Back to workers</a>
        </div>

        <form method="POST" action="{{ route('admin.contacts.workers.settings.update') }}" class="tc tc-form">
            @csrf
            @method('PUT')

            @if ($errors->any())
                <div class="tc-alert" role="alert">
                    @include('admin::settings.txn.partials.icon', ['name' => 'alert'])
                    <div><strong>Not saved</strong>{{ $errors->first() }}</div>
                </div>
            @endif

            <section class="tc-card is-plain">
                @include('admin::settings.txn.partials.card-head', ['icon' => 'clock', 'title' => 'Default weekly hours', 'text' => 'A day with no hours is a day off. Use "+ Hours" for a break (e.g. 9–12 and 1–6). A time is only offered if the whole visit fits inside these hours.'])
                <div class="tc-body">
                    @include('admin::settings.txn.partials.week-hours', ['field' => 'default_work_hours', 'hours' => $hours, 'allBlankLabel' => 'Day off'])
                </div>
            </section>

            <section class="tc-card is-plain">
                @include('admin::settings.txn.partials.card-head', [
                    'icon' => 'beach',
                    'title' => 'Company holidays',
                    'text' => 'Nobody is offered visits on these days. A holiday can last several days and can repeat every year. A worker with "Different hours on a date" set for that day still works it.',
                    'aside' => '<button id="add-holiday" type="button" class="tc-add">+ Add holiday</button>',
                ])
                <div class="tc-body">
                    <p class="tc-empty" id="holiday-empty" @if ($holidays) style="display: none;" @endif>No company holidays yet.</p>

                    <div id="holiday-list" class="tc-rows">
                        @foreach ($holidays as $index => $holiday)
                            <div class="holiday-entry cs-entry">
                                <div class="tc-field"><label class="tc-label">Name</label><input type="text" name="holidays[{{ $index }}][name]" maxlength="255" value="{{ $holiday['name'] ?? '' }}" placeholder="e.g. Christmas" class="tc-input"></div>
                                <div class="tc-field"><label class="tc-label">First day</label><input type="date" name="holidays[{{ $index }}][date]" value="{{ $holiday['date'] ?? '' }}" class="tc-input"></div>
                                <div class="tc-field"><label class="tc-label">Last day <span class="tc-sublabel">(optional)</span></label><input type="date" name="holidays[{{ $index }}][end_date]" value="{{ $holiday['end_date'] ?? '' }}" class="tc-input"></div>
                                <label class="cs-yearly"><input type="hidden" name="holidays[{{ $index }}][yearly]" value="0"><input type="checkbox" name="holidays[{{ $index }}][yearly]" value="1" @checked(! empty($holiday['yearly']))> Every year</label>
                                <button type="button" class="remove-row tc-btn is-danger">Remove</button>
                            </div>
                        @endforeach
                    </div>
                </div>
            </section>

            <section class="tc-card is-plain">
                @include('admin::settings.txn.partials.card-head', [
                    'icon' => 'clock',
                    'title' => 'Special hours on a date',
                    'text' => 'Everyone works only within these hours that day, e.g. close at 1 PM on Christmas Eve.',
                    'aside' => '<button id="add-special" type="button" class="tc-add">+ Add a date</button>',
                ])
                <div class="tc-body">
                    <p class="tc-empty" id="special-empty" @if ($special) style="display: none;" @endif>No special hours planned.</p>

                    <div id="special-list" class="tc-rows">
                        @foreach ($special as $index => $entry)
                            <div class="special-entry cs-entry is-special">
                                <div class="tc-field"><label class="tc-label">Date</label><input type="date" name="special_hours[{{ $index }}][date]" value="{{ $entry['date'] ?? '' }}" class="tc-input"></div>
                                <div class="tc-field"><label class="tc-label">From</label><input type="time" name="special_hours[{{ $index }}][start]" value="{{ $entry['start'] ?? '' }}" class="tc-input"></div>
                                <div class="tc-field"><label class="tc-label">To</label><input type="time" name="special_hours[{{ $index }}][end]" value="{{ $entry['end'] ?? '' }}" class="tc-input"></div>
                                <div class="tc-field"><label class="tc-label">Note <span class="tc-sublabel">(optional)</span></label><input type="text" name="special_hours[{{ $index }}][note]" maxlength="255" value="{{ $entry['note'] ?? '' }}" placeholder="e.g. Christmas Eve" class="tc-input"></div>
                                <button type="button" class="remove-row tc-btn is-danger">Remove</button>
                            </div>
                        @endforeach
                    </div>
                </div>
            </section>

            @include('admin::settings.txn.partials.savebar', ['noReset' => true, 'saveLabel' => 'Save company schedule', 'cancelUrl' => route('admin.contacts.workers.index'), 'idleText' => 'No changes yet'])
        </form>
    </div>

    <template id="holiday-template">
        <div class="holiday-entry cs-entry">
            <div class="tc-field"><label class="tc-label">Name</label><input type="text" data-field="name" maxlength="255" placeholder="e.g. Christmas" class="tc-input"></div>
            <div class="tc-field"><label class="tc-label">First day</label><input type="date" data-field="date" class="tc-input"></div>
            <div class="tc-field"><label class="tc-label">Last day <span class="tc-sublabel">(optional)</span></label><input type="date" data-field="end_date" class="tc-input"></div>
            <label class="cs-yearly"><input type="hidden" data-field="yearly" value="0"><input type="checkbox" data-field="yearly" value="1"> Every year</label>
            <button type="button" class="remove-row tc-btn is-danger">Remove</button>
        </div>
    </template>

    <template id="special-template">
        <div class="special-entry cs-entry is-special">
            <div class="tc-field"><label class="tc-label">Date</label><input type="date" data-field="date" class="tc-input"></div>
            <div class="tc-field"><label class="tc-label">From</label><input type="time" data-field="start" class="tc-input"></div>
            <div class="tc-field"><label class="tc-label">To</label><input type="time" data-field="end" class="tc-input"></div>
            <div class="tc-field"><label class="tc-label">Note <span class="tc-sublabel">(optional)</span></label><input type="text" data-field="note" maxlength="255" placeholder="e.g. Christmas Eve" class="tc-input"></div>
            <button type="button" class="remove-row tc-btn is-danger">Remove</button>
        </div>
    </template>

    @pushOnce('styles')
        <style>
            .tc .cs-entry { display: grid; grid-template-columns: minmax(0, 2fr) minmax(0, 1.2fr) minmax(0, 1.2fr) auto auto; gap: 12px; align-items: end; padding: 12px 14px; border: 1px solid var(--tc-line); border-left: 4px solid var(--tc-brand); border-radius: 10px; background: var(--tc-panel); }
            .tc .cs-entry.is-special { grid-template-columns: minmax(0, 1.2fr) minmax(0, .8fr) minmax(0, .8fr) minmax(0, 2fr) auto; border-left-color: var(--tc-warn); }
            .tc .cs-yearly { display: inline-flex; align-items: center; gap: 6px; padding-bottom: 9px; font-size: 13px; font-weight: 600; white-space: nowrap; cursor: pointer; }
            @media (max-width: 720px) { .tc .cs-entry, .tc .cs-entry.is-special { grid-template-columns: 1fr 1fr; } .tc .cs-entry > :first-child { grid-column: 1 / -1; } }
        </style>
    @endPushOnce

    @pushOnce('scripts')
        <script>
            // Vue re-renders the page when it mounts on "load": start after that.
            (() => {
            const txnStart = () => {
                const lists = [
                    { button: 'add-holiday', list: 'holiday-list', template: 'holiday-template', empty: 'holiday-empty', field: 'holidays', next: {{ count($holidays) }} },
                    { button: 'add-special', list: 'special-list', template: 'special-template', empty: 'special-empty', field: 'special_hours', next: {{ count($special) }} },
                ];

                lists.forEach((config) => {
                    const list = document.getElementById(config.list);
                    const empty = document.getElementById(config.empty);
                    const showEmpty = () => { empty.style.display = list.children.length ? 'none' : ''; };

                    document.getElementById(config.button).addEventListener('click', () => {
                        const template = document.getElementById(config.template);
                        // Krayin's Vue re-renders the page: a template's rows may be plain children (empty .content).
                        const entry = (template.content && template.content.firstElementChild ? template.content.firstElementChild : template.firstElementChild).cloneNode(true);
                        entry.querySelectorAll('[data-field]').forEach((input) => {
                            input.name = `${config.field}[${config.next}][${input.dataset.field}]`;
                        });
                        config.next += 1;
                        list.appendChild(entry);
                        showEmpty();
                        entry.querySelector('input:not([type=hidden])').focus();
                    });

                    list.addEventListener('click', (event) => {
                        if (event.target.closest('.remove-row')) {
                            event.target.closest('.cs-entry').remove();
                            showEmpty();
                            list.closest('form').dispatchEvent(new Event('input', { bubbles: true }));
                        }
                    });
                });
            };

            if (document.readyState === 'complete') { setTimeout(txnStart, 0); } else { window.addEventListener('load', () => setTimeout(txnStart, 0)); }
            })();
        </script>
    @endPushOnce
</x-admin::layouts>
