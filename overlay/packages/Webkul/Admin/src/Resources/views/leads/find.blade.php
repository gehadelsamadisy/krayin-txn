{{-- Leads > Find & export (LeadFinderController, Support\Search\LeadFinder).
     The condition rows are built by the script below from $fields (outside Vue: v-pre, set up again
     after Krayin's Vue mount on "load"). Styles: settings/txn/partials/tc-styles (.tc) + the scoped .lf block. --}}
<x-admin::layouts>
    <x-slot:title>
        Find & export
    </x-slot>

    @include('admin::settings.txn.partials.tc-styles')

    @php
        // Fields for the script, options as [value, label] pairs (keeps their order).
        $jsFields = collect($fields)->map(fn ($f, $key) => [
            'key' => $key, 'label' => $f['label'], 'group' => $f['group'], 'type' => $f['type'], 'help' => $f['help'],
            'zip' => $f['zip'], 'filter' => $f['filter'],
            'options' => collect($f['options'])->map(fn ($label, $value) => [(string) $value, $label])->values()->all(),
        ])->values()->all();
        $groups = collect($fields)->groupBy('group', true);
        $searchable = collect($fields)->filter(fn ($f) => $f['search']);
        $allSearch = count($criteria['in']) === $searchable->count();
        $total = $results->total();
    @endphp

    <div class="flex flex-col gap-4" v-pre>
        <div class="tc tc-top">
            <span class="tc-top-icon">@include('admin::settings.txn.partials.icon', ['name' => 'list', 'size' => 22])</span>
            <div class="tc-top-text">
                <span class="tc-crumb">Leads</span>
                <h1>Find & export</h1>
                <p>Search every lead by any of its fields or its contact's fields, choose the columns, then export them, copy their emails or add them to a bulk email list.</p>
            </div>
            <a href="{{ route('admin.leads.index') }}" class="secondary-button">Back to leads</a>
        </div>

        {{-- How to search --}}
        <details class="tc tc-card is-plain lf-how" open>
            <summary class="tc-head">
                <span class="tc-mark">@include('admin::settings.txn.partials.icon', ['name' => 'info'])</span>
                <div class="tc-title"><h2>How to search</h2><p>Every field also shows its own instructions under it.</p></div>
                <span class="tc-chevron">@include('admin::settings.txn.partials.icon', ['name' => 'chevron'])</span>
            </summary>
            <div class="tc-body">
                <ul class="lf-tips">
                    <li><b>Conditions:</b> press "Add condition", pick a field (any lead or contact field, ZIP, city, stage, email…), how to match it, and the value. Add as many as you need.</li>
                    <li><b>ZIP codes:</b> paste as many as you like, separated by commas or new lines. A prefix like 770* matches every ZIP starting with 770.</li>
                    <li><b>Lists of anything:</b> choose "is any of (a list)" and paste values separated by commas or new lines (cities, emails, names…). A value ending in * matches everything starting with it.</li>
                    <li><b>All or any:</b> "all conditions" finds leads that match every condition; "any condition" finds leads that match at least one.</li>
                    <li><b>Free text:</b> type a word, a name, part of an email or a phone number and tick the fields to look in. Phone numbers match in any format.</li>
                    <li><b>Columns:</b> tick what the results table shows. Your choice is remembered, and the export starts with the same columns.</li>
                    <li><b>Selecting:</b> tick leads on this page, or press "Select all … matching" to take every lead the search found (all pages).</li>
                    <li><b>Then:</b> "Export CSV" (choose the columns, one row per lead or one per email), "Copy emails", or "Add to bulk list" (a new list or one you made). Unsubscribed addresses and leads without an email are left out of lists, and every address goes in only once.</li>
                </ul>
            </div>
        </details>

        {{-- The search --}}
        <form method="GET" action="{{ route('admin.leads.find') }}" id="lf-search" class="flex flex-col gap-4">
            <section class="tc tc-card is-plain">
                @include('admin::settings.txn.partials.card-head', ['icon' => 'sliders', 'title' => 'Conditions', 'text' => 'Which leads to find. No condition = every lead.'])
                <div class="tc-body">
                    <div class="lf-match">
                        <span>Find leads that match</span>
                        <label><input type="radio" name="match" value="all" @checked($criteria['match'] === 'all')> all conditions</label>
                        <label><input type="radio" name="match" value="any" @checked($criteria['match'] === 'any')> any condition</label>
                    </div>
                    <div id="lf-conditions" class="lf-conds"></div>
                    <button type="button" class="tc-btn" id="lf-add">+ Add condition</button>

                    @if ($criteria['ignored'])
                        <p class="lf-warn">Left out of the search: {{ implode('; ', $criteria['ignored']) }}.</p>
                    @endif
                </div>
            </section>

            <section class="tc tc-card is-plain">
                @include('admin::settings.txn.partials.card-head', ['icon' => 'eye', 'title' => 'Free text (optional)', 'text' => 'Also require this text in at least one of the ticked fields.'])
                <div class="tc-body">
                    <div class="tc-field">
                        <label for="lf-q" class="tc-label">Search for</label>
                        <input id="lf-q" type="search" name="q" value="{{ $criteria['q'] }}" placeholder="e.g. Jane, @gmail.com, 713 555, gutter" class="tc-input" autocomplete="off">
                        <p class="tc-help">A word, a name, part of an email or a phone number (any format). Capitals don't matter.</p>
                    </div>
                    <div class="tc-field">
                        <span class="tc-label">Look in <button type="button" class="tc-link" data-lf-all="in">all</button> · <button type="button" class="tc-link" data-lf-none="in">none</button></span>
                        <div class="lf-chips" data-lf-group="in">
                            @foreach ($searchable as $key => $field)
                                <label class="lf-chip"><input type="checkbox" name="in[]" value="{{ $key }}" @checked($allSearch || in_array($key, $criteria['in'], true))> {{ $field['label'] }}</label>
                            @endforeach
                        </div>
                        <p class="tc-help">Nothing ticked = every field.</p>
                    </div>
                </div>
            </section>

            <details class="tc tc-card is-plain" id="lf-columns">
                <summary class="tc-head">
                    <span class="tc-mark">@include('admin::settings.txn.partials.icon', ['name' => 'layers'])</span>
                    <div class="tc-title"><h2>Columns, order and page size</h2><p>Showing {{ count($criteria['cols']) }} columns: {{ collect($criteria['cols'])->map(fn ($key) => $fields[$key]['label'])->implode(', ') }}.</p></div>
                    <span class="tc-chevron">@include('admin::settings.txn.partials.icon', ['name' => 'chevron'])</span>
                </summary>
                <div class="tc-body">
                    <p class="tc-help">Tick the columns for the results table (remembered for you; the export starts with them too).
                        <button type="button" class="tc-link" data-lf-all="cols">all</button> · <button type="button" class="tc-link" data-lf-none="cols">none</button></p>
                    @foreach ($groups as $group => $groupFields)
                        <div class="tc-field">
                            <span class="tc-label">{{ $group }}</span>
                            <div class="lf-chips" data-lf-group="cols">
                                @foreach ($groupFields as $key => $field)
                                    <label class="lf-chip" title="{{ $field['help'] }}"><input type="checkbox" name="cols[]" value="{{ $key }}" @checked(in_array($key, $criteria['cols'], true))> {{ $field['label'] }}</label>
                                @endforeach
                            </div>
                        </div>
                    @endforeach
                    <div class="lf-row">
                        <div class="tc-field">
                            <label for="lf-sort" class="tc-label">Order</label>
                            <select id="lf-sort" name="sort" class="tc-input">
                                @foreach (\Webkul\Admin\Support\Search\LeadFinder::SORTS as $value => $label)
                                    <option value="{{ $value }}" @selected($criteria['sort'] === $value)>{{ $label }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="tc-field">
                            <label for="lf-per" class="tc-label">Leads per page</label>
                            <select id="lf-per" name="per_page" class="tc-input">
                                @foreach (\Webkul\Admin\Support\Search\LeadFinder::PER_PAGE as $value)
                                    <option value="{{ $value }}" @selected($criteria['per_page'] === $value)>{{ $value }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                </div>
            </details>

            <div class="lf-actions-row">
                <button type="submit" class="primary-button">Search</button>
                <a href="{{ route('admin.leads.find', ['q' => '']) }}" class="secondary-button">Clear the search</a>
            </div>
        </form>

        {{-- Results --}}
        <section class="tc tc-card is-plain">
            @include('admin::settings.txn.partials.card-head', [
                'icon' => 'users',
                'title' => number_format($total).' '.($total === 1 ? 'lead' : 'leads').' found',
                'text' => $criteria['searched'] ? 'Matching your search.' : 'Every lead, newest first. Add conditions above and press Search.',
            ])
            <div class="tc-body">
                @if ($summary)
                    <div class="tc tc-statgrid">
                        <div class="tc-statcard"><b>{{ number_format($summary['leads']) }}</b><span>Leads</span></div>
                        <div class="tc-statcard"><b>{{ number_format(count($summary['rows'])) }}</b><span>Different emails, ready for a list</span></div>
                        <div class="tc-statcard"><b>{{ number_format(count($summary['unsubscribed'])) }}</b><span>Unsubscribed (left out of lists)</span></div>
                        <div class="tc-statcard"><b>{{ number_format($summary['no_email']) }}</b><span>Leads without a usable email</span></div>
                    </div>
                @endif

                @if ($total)
                    <div class="lf-selbar">
                        <span id="lf-selcount">Nothing selected</span>
                        <button type="button" class="tc-link" id="lf-selall" data-total="{{ $total }}">Select all {{ number_format($total) }} matching</button>
                        <button type="button" class="tc-link" id="lf-selnone" hidden>Clear selection</button>
                        <span class="lf-spacer"></span>
                        @if ($canExport)
                            <button type="button" class="tc-btn" data-lf-open="lf-export">Export CSV</button>
                            <button type="button" class="tc-btn" id="lf-copy">Copy emails</button>
                            @if ($canList)
                                <button type="button" class="tc-btn" data-lf-open="lf-list">Add to bulk list</button>
                            @endif
                        @endif
                    </div>

                    @if ($canExport)
                        {{-- Export: columns and rows chosen here. --}}
                        <form method="POST" action="{{ route('admin.leads.find.export') }}" class="lf-panel" id="lf-export" hidden data-lf-action>
                            @csrf
                            <input type="hidden" name="query" value="{{ $queryString }}">
                            <strong>Export the selected leads to a CSV file</strong>
                            <div class="tc-field">
                                <span class="tc-label">Rows</span>
                                <label class="lf-radio"><input type="radio" name="rows" value="lead" checked> One row per lead</label>
                                <label class="lf-radio"><input type="radio" name="rows" value="email"> One row per email address (each address once; leads without an email left out)</label>
                            </div>
                            <div class="tc-field">
                                <span class="tc-label">Columns <button type="button" class="tc-link" data-lf-all="xcols">all</button> · <button type="button" class="tc-link" data-lf-none="xcols">none</button></span>
                                <div class="lf-chips" data-lf-group="xcols">
                                    @foreach ($fields as $key => $field)
                                        <label class="lf-chip"><input type="checkbox" name="cols[]" value="{{ $key }}" @checked(in_array($key, $criteria['cols'], true))> {{ $field['label'] }}</label>
                                    @endforeach
                                </div>
                                <p class="tc-help">The file opens in Excel or Google Sheets. "First name" is handy for "Hi Jane" in emails.</p>
                            </div>
                            <div class="lf-actions-row">
                                <button type="submit" class="primary-button">Download CSV</button>
                                <button type="button" class="secondary-button" data-lf-close>Cancel</button>
                            </div>
                        </form>

                        {{-- Copy emails: the addresses, also shown here when the browser won't copy. --}}
                        <div class="lf-panel" id="lf-copied" hidden>
                            <strong id="lf-copied-title">Emails</strong>
                            <p class="tc-help" id="lf-copied-text"></p>
                            <textarea id="lf-copied-box" class="tc-input" rows="6" readonly></textarea>
                            <div class="lf-actions-row"><button type="button" class="secondary-button" data-lf-close>Close</button></div>
                        </div>
                    @endif

                    @if ($canList)
                        <form method="POST" action="{{ route('admin.leads.find.add_to_list') }}" class="lf-panel" id="lf-list" hidden data-lf-action>
                            @csrf
                            <input type="hidden" name="query" value="{{ $queryString }}">
                            <strong>Add the selected leads' emails to a bulk email list</strong>
                            <div class="lf-row">
                                <div class="tc-field">
                                    <label for="lf-newname" class="tc-label">A new list named</label>
                                    <input id="lf-newname" type="text" name="new_name" maxlength="150" placeholder="e.g. Katy ZIPs, December" class="tc-input">
                                </div>
                                <div class="tc-field">
                                    <label for="lf-listid" class="tc-label">or a list you made</label>
                                    <select id="lf-listid" name="list_id" class="tc-input">
                                        <option value="">Choose…</option>
                                        @foreach ($lists as $list)
                                            <option value="{{ $list->id }}">{{ $list->name }}</option>
                                        @endforeach
                                    </select>
                                </div>
                            </div>
                            <p class="tc-help">Each address goes in once, with the contact's first name. Unsubscribed addresses and leads without an email are left out. The list is a snapshot: leads that match later are not added. You then send it from Leads &gt; Bulk emails.</p>
                            <div class="lf-actions-row">
                                <button type="submit" class="primary-button">Add to list</button>
                                <button type="button" class="secondary-button" data-lf-close>Cancel</button>
                            </div>
                        </form>
                    @endif

                    <div class="lf-allnote" id="lf-allnote" hidden>All {{ number_format($total) }} leads matching the search are selected (every page), not only the ones shown.</div>

                    <div class="lf-tablewrap">
                        <table class="lf-table">
                            <thead>
                                <tr>
                                    <th class="lf-pickcell"><input type="checkbox" id="lf-pickpage" aria-label="Select the leads on this page"></th>
                                    @foreach ($criteria['cols'] as $key)
                                        <th>{{ $fields[$key]['label'] }}</th>
                                    @endforeach
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach ($rows as $row)
                                    <tr>
                                        <td class="lf-pickcell"><input type="checkbox" class="lf-pick" value="{{ $row['id'] }}" aria-label="Select lead {{ $row['id'] }}"></td>
                                        @foreach ($criteria['cols'] as $key)
                                            <td>{{ \Illuminate\Support\Str::limit($row['values'][$key] ?? '', 120) }}</td>
                                        @endforeach
                                        <td><a href="{{ route('admin.leads.view', $row['id']) }}" class="tc-link" target="_blank">Open</a></td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>

                    <div class="lf-pages">{{ $results->links() }}</div>
                @else
                    <div class="tc-empty-state">
                        @include('admin::settings.txn.partials.icon', ['name' => 'users', 'size' => 34])
                        <strong>No lead matches</strong>
                        Loosen a condition, switch to "any condition", or clear the search.
                    </div>
                @endif
            </div>
        </section>
    </div>

    @push('styles')
        <style>
            .lf-tips { margin: 0; padding-left: 18px; display: flex; flex-direction: column; gap: 6px; font-size: 13.5px; line-height: 1.5; color: var(--tc-ink, #1f2937); }
            .lf-match { display: flex; flex-wrap: wrap; align-items: center; gap: 14px; margin-bottom: 12px; font-size: 13.5px; font-weight: 600; }
            .lf-match label { display: inline-flex; align-items: center; gap: 5px; font-weight: 500; cursor: pointer; }
            .lf-conds { display: flex; flex-direction: column; gap: 10px; margin-bottom: 12px; }
            .lf-cond { display: grid; grid-template-columns: minmax(180px, 1.1fr) minmax(150px, .8fr) minmax(220px, 1.6fr) auto; gap: 8px; align-items: start; padding: 10px 12px; border: 1px solid var(--tc-line, #e5e7eb); border-radius: 10px; background: var(--tc-panel, #fff); }
            .lf-cond select, .lf-cond input[type=text], .lf-cond input[type=number], .lf-cond input[type=date], .lf-cond textarea { width: 100%; }
            .lf-cond .lf-help { grid-column: 1 / -1; margin: 0; font-size: 12.5px; line-height: 1.45; color: var(--tc-muted, #6b7280); }
            .lf-cond .lf-help b { color: var(--tc-ink, #1f2937); font-weight: 600; }
            .lf-two { display: flex; align-items: center; gap: 6px; }
            .lf-two span { font-size: 12.5px; color: var(--tc-muted, #6b7280); }
            .lf-opts { max-height: 170px; overflow: auto; display: flex; flex-direction: column; gap: 3px; padding: 6px 8px; border: 1px solid var(--tc-line, #e5e7eb); border-radius: 8px; }
            .lf-opts label { display: flex; align-items: center; gap: 6px; font-size: 13px; cursor: pointer; }
            .lf-opts input[type=search] { margin-bottom: 4px; }
            .lf-remove { border: 0; background: transparent; color: var(--tc-muted, #6b7280); font-size: 20px; line-height: 1; cursor: pointer; padding: 6px; }
            .lf-remove:hover { color: #dc2626; }
            .lf-none { font-size: 12.5px; color: var(--tc-muted, #6b7280); padding-top: 8px; }
            .lf-chips { display: flex; flex-wrap: wrap; gap: 6px; }
            .lf-chip { display: inline-flex; align-items: center; gap: 5px; padding: 4px 10px; border: 1px solid var(--tc-line, #e5e7eb); border-radius: 999px; font-size: 12.5px; cursor: pointer; background: var(--tc-panel, #fff); }
            .lf-chip:has(input:checked) { border-color: var(--tc-brand, #0e90d9); background: var(--tc-brand-soft, #e3f2fb); }
            .lf-row { display: flex; flex-wrap: wrap; gap: 14px; }
            .lf-row .tc-field { flex: 1 1 220px; }
            .lf-actions-row { display: flex; flex-wrap: wrap; gap: 10px; align-items: center; }
            .lf-warn { margin: 10px 0 0; font-size: 13px; color: #b45309; }
            .lf-selbar { display: flex; flex-wrap: wrap; align-items: center; gap: 12px; margin: 14px 0 10px; font-size: 13.5px; }
            .lf-selbar #lf-selcount { font-weight: 600; }
            .lf-spacer { flex: 1 1 auto; }
            .lf-panel { display: flex; flex-direction: column; gap: 10px; margin: 0 0 12px; padding: 14px; border: 1px solid var(--tc-brand, #0e90d9); border-radius: 10px; background: var(--tc-brand-soft, #f0f8fd); }
            .lf-panel[hidden], .lf-allnote[hidden] { display: none; }
            .lf-radio { display: flex; align-items: center; gap: 6px; font-size: 13.5px; cursor: pointer; }
            .lf-allnote { margin-bottom: 10px; padding: 8px 12px; border-radius: 8px; background: #fef3c7; color: #92400e; font-size: 13px; font-weight: 600; }
            .lf-tablewrap { overflow-x: auto; border: 1px solid var(--tc-line, #e5e7eb); border-radius: 10px; }
            .lf-table { width: 100%; border-collapse: collapse; font-size: 13px; }
            .lf-table th { position: sticky; top: 0; background: var(--tc-band, #f9fafb); text-align: left; font-weight: 600; padding: 8px 10px; border-bottom: 1px solid var(--tc-line, #e5e7eb); white-space: nowrap; }
            .lf-table td { padding: 7px 10px; border-bottom: 1px solid var(--tc-line, #f1f3f5); vertical-align: top; }
            .lf-table tr:hover td { background: var(--tc-brand-soft, #f5fbff); }
            .lf-table tr.is-picked td { background: #e3f2fb; }
            .lf-pickcell { width: 34px; }
            .lf-pages { margin-top: 12px; }
            @media (max-width: 900px) { .lf-cond { grid-template-columns: 1fr; } }
        </style>
    @endpush

    @pushOnce('scripts')
        <script>
            // Plain script, outside Vue: Krayin mounts Vue over the page on "load", which replaces these
            // elements, so the rows are built again then and every listener is on the document.
            (() => {
                const fields = @json($jsFields);
                const operators = @json(\Webkul\Admin\Support\Search\LeadFinder::OPERATORS);
                const typeOps = @json(\Webkul\Admin\Support\Search\LeadFinder::TYPE_OPERATORS);
                const opHelp = @json(\Webkul\Admin\Support\Search\LeadFinder::OPERATOR_HELP);
                const initial = @json(array_values($conditions));
                const emailsUrl = @json(route('admin.leads.find.emails'));
                const queryString = @json($queryString);
                const byKey = Object.fromEntries(fields.map((f) => [f.key, f]));
                let counter = 0;
                let allMode = false;
                const conditions = initial.slice();

                const el = (tag, attrs = {}, text = null) => {
                    const node = document.createElement(tag);
                    for (const [name, value] of Object.entries(attrs)) {
                        if (value === true) node.setAttribute(name, '');
                        else if (value !== false && value !== null && value !== undefined) node.setAttribute(name, value);
                    }
                    if (text !== null) node.textContent = text;
                    return node;
                };

                // ---- Condition rows ----
                const fieldSelect = (name, current) => {
                    const select = el('select', { name, class: 'tc-input', 'aria-label': 'Field' });
                    const groups = {};
                    fields.filter((f) => f.filter).forEach((f) => {
                        if (! groups[f.group]) {
                            groups[f.group] = el('optgroup', { label: f.group });
                            select.appendChild(groups[f.group]);
                        }
                        const option = el('option', { value: f.key }, f.label);
                        if (f.key === current) option.selected = true;
                        groups[f.group].appendChild(option);
                    });
                    return select;
                };

                const valueWidget = (base, field, op, c) => {
                    const box = el('div');
                    const text = (name, value, attrs = {}) => el('input', { type: 'text', name: base + name, value: value || '', class: 'tc-input', ...attrs });

                    if (['empty', 'filled', 'yes', 'no'].includes(op)) {
                        box.appendChild(el('div', { class: 'lf-none' }, 'No value needed.'));
                    } else if (op === 'any_of') {
                        const area = el('textarea', { name: base + '[v]', rows: 3, class: 'tc-input', placeholder: field.zip ? '77002, 77003\n770*' : 'one per line, or separated by commas' });
                        area.value = c.v || '';
                        box.appendChild(area);
                    } else if (field.type === 'number') {
                        if (op === 'between') {
                            const two = el('div', { class: 'lf-two' });
                            two.append(el('input', { type: 'number', step: 'any', name: base + '[v]', value: c.v || '', class: 'tc-input' }), el('span', {}, 'and'), el('input', { type: 'number', step: 'any', name: base + '[v2]', value: c.v2 || '', class: 'tc-input' }));
                            box.appendChild(two);
                        } else {
                            box.appendChild(el('input', { type: 'number', step: 'any', name: base + '[v]', value: c.v || '', class: 'tc-input' }));
                        }
                    } else if (field.type === 'date') {
                        if (op === 'between') {
                            const two = el('div', { class: 'lf-two' });
                            two.append(el('input', { type: 'date', name: base + '[v]', value: c.v || '', class: 'tc-input' }), el('span', {}, 'and'), el('input', { type: 'date', name: base + '[v2]', value: c.v2 || '', class: 'tc-input' }));
                            box.appendChild(two);
                        } else if (op === 'last_days') {
                            const two = el('div', { class: 'lf-two' });
                            two.append(el('input', { type: 'number', min: 1, step: 1, name: base + '[v]', value: c.v || '30', class: 'tc-input' }), el('span', {}, 'days'));
                            box.appendChild(two);
                        } else {
                            box.appendChild(el('input', { type: 'date', name: base + '[v]', value: c.v || '', class: 'tc-input' }));
                        }
                    } else if (field.type === 'choice') {
                        const opts = el('div', { class: 'lf-opts' });
                        const chosen = (c.vs || []).map(String);
                        if (field.options.length > 10) {
                            opts.appendChild(el('input', { type: 'search', class: 'tc-input', placeholder: 'Filter the list', 'data-lf-optfilter': '1' }));
                        }
                        if (! field.options.length) {
                            opts.appendChild(el('span', { class: 'lf-none' }, 'Nothing to choose from yet.'));
                        }
                        field.options.forEach(([value, label]) => {
                            const row = el('label');
                            const box2 = el('input', { type: 'checkbox', name: base + '[vs][]', value });
                            box2.checked = chosen.includes(String(value));
                            row.append(box2, document.createTextNode(' ' + label));
                            opts.appendChild(row);
                        });
                        box.appendChild(opts);
                    } else {
                        box.appendChild(text('[v]', c.v, { placeholder: field.zip ? '77002' : '' }));
                    }

                    return box;
                };

                const helpLine = (field, op) => {
                    const p = el('p', { class: 'lf-help' });
                    p.appendChild(el('b', {}, field.help));
                    // The ZIP help already explains the list.
                    if (opHelp[op] && ! (field.zip && op === 'any_of')) {
                        p.appendChild(document.createTextNode(' ' + opHelp[op]));
                    }
                    return p;
                };

                const buildRow = (c) => {
                    const field = byKey[c.field] || fields.find((f) => f.filter);
                    const ops = typeOps[field.type];
                    const op = ops.includes(c.op) ? c.op : ops[0];
                    const base = `f[${counter++}]`;
                    const row = el('div', { class: 'lf-cond' });

                    const fSel = fieldSelect(base + '[field]', field.key);
                    const oSel = el('select', { name: base + '[op]', class: 'tc-input', 'aria-label': 'How to match' });
                    ops.forEach((o) => {
                        const option = el('option', { value: o }, operators[o]);
                        if (o === op) option.selected = true;
                        oSel.appendChild(option);
                    });

                    const remove = el('button', { type: 'button', class: 'lf-remove', title: 'Remove this condition', 'aria-label': 'Remove this condition' }, '×');
                    row.append(fSel, oSel, valueWidget(base, field, op, c), remove, helpLine(field, op));

                    // Another field or operator: the row is rebuilt for it (the value is kept when it still fits).
                    const rebuild = (changed) => {
                        const next = { field: fSel.value, op: changed === 'field' ? '' : oSel.value, v: '', v2: '', vs: [] };
                        const sameType = byKey[next.field].type === field.type;
                        const values = new FormData();
                        row.querySelectorAll('[name]').forEach((input) => {
                            if ((input.type === 'checkbox' && ! input.checked) || input.tagName === 'SELECT') return;
                            values.append(input.name, input.value);
                        });
                        if (sameType) {
                            next.v = values.get(base + '[v]') || '';
                            next.v2 = values.get(base + '[v2]') || '';
                            next.vs = changed === 'field' ? [] : values.getAll(base + '[vs][]');
                            if (changed === 'field') next.op = op;
                        }
                        row.replaceWith(buildRow(next));
                    };
                    fSel.addEventListener('change', () => rebuild('field'));
                    oSel.addEventListener('change', () => rebuild('op'));
                    remove.addEventListener('click', () => row.remove());

                    return row;
                };

                const renderConditions = () => {
                    const box = document.getElementById('lf-conditions');
                    if (! box) return;
                    box.replaceChildren(...conditions.map(buildRow));
                };

                // ---- Selection ----
                const picks = () => [...document.querySelectorAll('.lf-pick')];
                const pickedIds = () => picks().filter((p) => p.checked).map((p) => p.value);

                const refreshSelection = () => {
                    const count = document.getElementById('lf-selcount');
                    if (! count) return;
                    const all = document.getElementById('lf-selall');
                    const ids = pickedIds();
                    picks().forEach((p) => p.closest('tr').classList.toggle('is-picked', allMode || p.checked));
                    count.textContent = allMode
                        ? `All ${Number(all.dataset.total).toLocaleString()} matching leads selected`
                        : (ids.length ? `${ids.length} selected on this page` : 'Nothing selected');
                    document.getElementById('lf-selnone').hidden = ! allMode && ! ids.length;
                    document.getElementById('lf-allnote').hidden = ! allMode;
                    const page = document.getElementById('lf-pickpage');
                    page.checked = allMode || (picks().length > 0 && ids.length === picks().length);
                };

                const hasSelection = () => allMode || pickedIds().length > 0;
                const needSelection = () => {
                    if (hasSelection()) return true;
                    alert('Tick some leads first, or press "Select all … matching".');
                    return false;
                };

                // The action forms carry the selection: mode=all, or the ticked ids.
                const fillSelection = (form) => {
                    form.querySelectorAll('[data-lf-sel]').forEach((input) => input.remove());
                    const add = (name, value) => form.appendChild(el('input', { type: 'hidden', name, value, 'data-lf-sel': '1' }));
                    add('mode', allMode ? 'all' : 'selected');
                    if (! allMode) pickedIds().forEach((id) => add('ids[]', id));
                };

                const closePanels = () => document.querySelectorAll('.lf-panel').forEach((panel) => { panel.hidden = true; });

                const copyEmails = async () => {
                    if (! needSelection()) return;
                    const button = document.getElementById('lf-copy');
                    const token = document.querySelector('#lf-export input[name=_token]')?.value || '';
                    const data = new FormData();
                    data.append('_token', token);
                    data.append('query', queryString);
                    data.append('mode', allMode ? 'all' : 'selected');
                    if (! allMode) pickedIds().forEach((id) => data.append('ids[]', id));
                    button.disabled = true;
                    button.textContent = 'Copying…';

                    try {
                        const response = await fetch(emailsUrl, { method: 'POST', body: data, headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' } });
                        if (! response.ok) throw new Error('HTTP ' + response.status);
                        const result = await response.json();
                        const text = result.emails.join('\n');
                        let copied = false;

                        // The clipboard API needs https; on the office address fall back to a selected box.
                        const box = document.getElementById('lf-copied-box');
                        box.value = text;
                        if (navigator.clipboard && window.isSecureContext) {
                            try { await navigator.clipboard.writeText(text); copied = true; } catch (e) {}
                        }
                        closePanels();
                        document.getElementById('lf-copied').hidden = false;
                        if (! copied) {
                            box.focus();
                            box.select();
                            try { copied = document.execCommand('copy'); } catch (e) {}
                        }

                        const left = [result.unsubscribed ? `${result.unsubscribed} unsubscribed` : '', result.no_email ? `${result.no_email} without an email` : ''].filter(Boolean).join(' and ');
                        document.getElementById('lf-copied-title').textContent = `${result.emails.length} email ${result.emails.length === 1 ? 'address' : 'addresses'} from ${result.leads} ${result.leads === 1 ? 'lead' : 'leads'}`;
                        document.getElementById('lf-copied-text').textContent = (copied ? 'Copied to the clipboard: paste them anywhere.' : 'Your browser didn\'t allow copying: select the box below and press Ctrl+C.')
                            + ' Each address once' + (left ? `; ${left} left out.` : '.');
                    } catch (error) {
                        alert('The emails could not be read: ' + error.message);
                    } finally {
                        button.disabled = false;
                        button.textContent = 'Copy emails';
                    }
                };

                // ---- Listeners (on the document: they survive the Vue mount) ----
                document.addEventListener('click', (event) => {
                    const target = event.target instanceof Element ? event.target : null;
                    if (! target) return;

                    if (target.closest('#lf-add')) {
                        const box = document.getElementById('lf-conditions');
                        const first = fields.find((f) => f.filter);
                        box.appendChild(buildRow({ field: first.key, op: '', v: '', v2: '', vs: [] }));
                        return;
                    }

                    const all = target.closest('[data-lf-all]');
                    const none = target.closest('[data-lf-none]');
                    if (all || none) {
                        const group = (all || none).dataset.lfAll || (all || none).dataset.lfNone;
                        document.querySelectorAll(`[data-lf-group="${group}"] input[type=checkbox]`).forEach((box) => { box.checked = !! all; });
                        return;
                    }

                    if (target.closest('#lf-selall')) {
                        allMode = true;
                        picks().forEach((p) => { p.checked = true; });
                        refreshSelection();
                        return;
                    }

                    if (target.closest('#lf-selnone')) {
                        allMode = false;
                        picks().forEach((p) => { p.checked = false; });
                        refreshSelection();
                        return;
                    }

                    const open = target.closest('[data-lf-open]');
                    if (open) {
                        if (! needSelection()) return;
                        closePanels();
                        const panel = document.getElementById(open.dataset.lfOpen);
                        panel.hidden = false;
                        panel.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
                        return;
                    }

                    if (target.closest('[data-lf-close]')) {
                        closePanels();
                        return;
                    }

                    if (target.closest('#lf-copy')) {
                        copyEmails();
                    }
                });

                document.addEventListener('change', (event) => {
                    const target = event.target;
                    if (! (target instanceof HTMLInputElement)) return;

                    if (target.id === 'lf-pickpage') {
                        allMode = false;
                        picks().forEach((p) => { p.checked = target.checked; });
                        refreshSelection();
                    } else if (target.classList.contains('lf-pick')) {
                        // Unticking one leaves "all matching" for "these on the page".
                        allMode = false;
                        refreshSelection();
                    }
                });

                document.addEventListener('input', (event) => {
                    const target = event.target;
                    if (target instanceof HTMLInputElement && target.dataset.lfOptfilter) {
                        const words = target.value.trim().toLowerCase();
                        target.closest('.lf-opts').querySelectorAll('label').forEach((label) => {
                            label.style.display = ! words || label.textContent.toLowerCase().includes(words) ? '' : 'none';
                        });
                    }
                });

                document.addEventListener('submit', (event) => {
                    const form = event.target;
                    if (! (form instanceof HTMLFormElement)) return;

                    if (form.matches('[data-lf-action]')) {
                        if (! needSelection()) {
                            event.preventDefault();
                            return;
                        }
                        if (form.id === 'lf-list' && ! form.new_name.value.trim() && ! form.list_id.value) {
                            event.preventDefault();
                            alert('Type a name for a new list, or choose one you made.');
                            return;
                        }
                        fillSelection(form);
                    }
                });

                const start = () => {
                    renderConditions();
                    if (document.getElementById('lf-selcount')) refreshSelection();
                };

                start();
                window.addEventListener('load', () => setTimeout(start, 0));
            })();
        </script>
    @endPushOnce
</x-admin::layouts>
