{{-- Leads > Bulk emails (BulkEmailsController::index). Styles: settings/txn/partials/tc-styles (.tc). --}}
<x-admin::layouts>
    <x-slot:title>
        Bulk emails
    </x-slot>

    @include('admin::settings.txn.partials.tc-styles')

    @php
        $tz = config('slot_finder.timezone');
        $when = fn ($value) => $value ? \Carbon\CarbonImmutable::parse($value, config('app.timezone'))->setTimezone($tz)->format('D M j, g:i A') : '—';
        $statusClass = ['queued' => 'is-warn', 'sending' => 'is-warn', 'paused' => 'is-warn', 'done' => 'is-on', 'cancelled' => 'is-off'];
        $statusText = ['queued' => 'Queued', 'sending' => 'Sending', 'paused' => 'Paused', 'done' => 'Done', 'cancelled' => 'Stopped'];
    @endphp

    <div class="flex flex-col gap-4">
        <div class="tc tc-top">
            <span class="tc-top-icon">@include('admin::settings.txn.partials.icon', ['name' => 'mail', 'size' => 22])</span>
            <div class="tc-top-text">
                <span class="tc-crumb">Leads</span>
                <h1>Bulk emails</h1>
                <p>One email to a whole list: the monthly email to the leads in Monthly Emails, or a template to emails you collected at an event. One email per person, sent slowly, with an Unsubscribe link (a STOP reply works too). Unsubscribed people never get bulk email again.</p>
            </div>
            <a href="{{ route('admin.leads.bulk_emails.unsubscribed') }}" class="secondary-button">Unsubscribed ({{ $suppressedCount }})</a>
            @if (bouncer()->hasPermission('settings.txn.bulk_emails'))
                <a href="{{ route('admin.settings.txn.bulk_emails') }}" class="secondary-button">Settings</a>
            @endif
        </div>

        @if ($problems)
            <div class="tc tc-warnbox" role="status">
                @include('admin::settings.txn.partials.icon', ['name' => 'alert'])
                <div>
                    <strong>Nothing can be sent yet.</strong>
                    @foreach ($problems as $problem)
                        <div>{{ $problem }}</div>
                    @endforeach
                </div>
            </div>
        @endif

        @if (config('txn.guard_email', true))
            <div class="tc tc-note">@include('admin::settings.txn.partials.icon', ['name' => 'shield', 'size' => 15]) <span>The email guard is on (Safety): only the allowed test addresses really get bulk emails. Everyone else shows as "skipped (guard)".</span></div>
        @endif

        {{-- Monthly email --}}
        <section class="tc tc-card {{ $monthlyThisMonth ? 'tc-state-ready' : 'is-plain' }}">
            @include('admin::settings.txn.partials.card-head', [
                'icon' => 'calendar',
                'title' => 'Monthly email',
                'text' => 'To every lead in the Monthly Emails stage. '.($monthlyAuto
                    ? 'Automatic: goes out by itself on '.$monthlyDueAt->format('M j \a\t g:i A').' (once a month).'
                    : 'Manual: nothing goes out until someone presses "Send monthly email". It can also go out by itself (Automation > Monthly email).'),
                'aside' => '<span class="tc-status '.($monthlyAuto ? 'is-on">Automatic' : 'is-off">Manual').'</span>',
            ])
            <div class="tc-body">
                <div class="tc tc-statgrid" style="grid-template-columns: repeat(4, minmax(0, 1fr));">
                    <div class="tc-statcard"><b>{{ $monthlyCount }}</b><span>leads with an email</span></div>
                    <div class="tc-statcard"><b>{{ $monthlyNoEmail }}</b><span>without an email (can't get it)</span></div>
                    <div class="tc-statcard"><b style="font-size: 15px;">{{ $monthlyLast ? $when($monthlyLast->created_at) : 'Never' }}</b><span>last monthly email</span></div>
                    <div class="tc-statcard"><b style="font-size: 15px;">{{ $monthlyThisMonth ? 'Sent' : 'Not yet' }}</b><span>this month</span></div>
                </div>
                <div style="display: flex; flex-wrap: wrap; gap: 10px; align-items: center;">
                    <span class="tc-help" style="margin: 0;">Template:
                        @if ($monthlyTemplate)
                            <a class="tc-link" href="{{ route('admin.leads.bulk_emails.template', $monthlyTemplate->id) }}">{{ $monthlyTemplate->name }}</a> ("{{ $monthlyTemplate->subject }}")
                        @else
                            none yet
                        @endif
                        · <a class="tc-link" href="{{ $monthlyList ? route('admin.leads.bulk_emails.list', $monthlyList->id) : '#' }}">See who gets it</a>
                    </span>
                    <span style="flex: 1;"></span>
                    @if ($canSend)
                        <form method="POST" action="{{ route('admin.leads.bulk_emails.monthly') }}">
                            @csrf
                            <button type="submit" class="primary-button" @disabled($problems || ! $monthlyCount)>Send monthly email…</button>
                        </form>
                    @endif
                </div>
            </div>
        </section>

        {{-- New send --}}
        @if ($canSend)
            <form method="GET" action="{{ route('admin.leads.bulk_emails.confirm') }}" class="tc tc-card is-plain">
                @include('admin::settings.txn.partials.card-head', ['icon' => 'upload', 'title' => 'Send a template to a list', 'text' => 'Pick the list and the template. The next page shows how many get it and who is skipped, before anything is sent.'])
                <div class="tc-body" style="flex-direction: row; flex-wrap: wrap; align-items: end; gap: 12px;">
                    <div class="tc-field" style="flex: 1 1 220px;">
                        <label class="tc-label" for="s-list">List</label>
                        <select id="s-list" name="list_id" class="tc-input" required>
                            @foreach ($lists as $list)
                                <option value="{{ $list->id }}">{{ $list->name }} ({{ $list->count }})</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="tc-field" style="flex: 1 1 220px;">
                        <label class="tc-label" for="s-template">Template</label>
                        <select id="s-template" name="template_id" class="tc-input" required>
                            @foreach ($templates as $template)
                                <option value="{{ $template->id }}">{{ $template->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <button type="submit" class="primary-button" @disabled($lists->isEmpty() || $templates->isEmpty())>Check and send…</button>
                </div>
            </form>
        @endif

        {{-- Recent sends --}}
        <section class="tc tc-card is-plain">
            @include('admin::settings.txn.partials.card-head', ['icon' => 'history', 'title' => 'Sends', 'text' => 'The latest 20. Open one to see every address and its result.'])
            @if ($sends->isEmpty())
                <div class="tc-empty-state">
                    @include('admin::settings.txn.partials.icon', ['name' => 'mail', 'size' => 34])
                    <strong>Nothing sent yet</strong>
                </div>
            @else
                <div class="tc-table-wrap">
                    <table class="tc-table">
                        <thead><tr><th>Started</th><th>Email</th><th>List</th><th>Sent</th><th>Skipped</th><th>Failed</th><th>Status</th></tr></thead>
                        <tbody>
                            @foreach ($sends as $send)
                                <tr>
                                    <td><a class="tc-link" href="{{ route('admin.leads.bulk_emails.send', $send->id) }}">{{ $when($send->created_at) }}</a><span class="tc-sub">{{ $send->kind === 'monthly' ? 'Monthly email · ' : '' }}{{ $send->started_by }}</span></td>
                                    <td>{{ $send->subject }}</td>
                                    <td>{{ $send->list_name }}</td>
                                    <td>{{ $send->sent }} / {{ $send->total }}</td>
                                    <td>{{ $send->skipped }}</td>
                                    <td>{{ $send->failed }}</td>
                                    <td><span class="tc-status {{ $statusClass[$send->status] ?? 'is-off' }}">{{ $statusText[$send->status] ?? $send->status }}</span></td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        <div class="tc tc-split">
            {{-- Lists --}}
            <section class="tc-card is-plain">
                @include('admin::settings.txn.partials.card-head', ['icon' => 'users', 'title' => 'Lists', 'text' => 'Imported lists are only mailing lists: the people on them are not contacts or leads.'])
                <div class="tc-body">
                    <div class="tc-rows">
                        @foreach ($lists as $list)
                            <a href="{{ route('admin.leads.bulk_emails.list', $list->id) }}" class="tc-svc" style="grid-template-columns: 36px minmax(0, 1fr) auto; align-items: center; text-decoration: none; color: inherit;">
                                <span class="tc-mark">@include('admin::settings.txn.partials.icon', ['name' => $list->source === 'stage' ? 'layers' : 'list', 'size' => 16])</span>
                                <span style="min-width: 0;">
                                    <strong style="font-size: 14px;">{{ $list->name }}</strong>
                                    <span class="tc-sub">{{ $list->source === 'stage' ? 'Leads in the stage, live' : ($list->notes ?: 'Imported') }}</span>
                                </span>
                                <span class="tc-status is-off">{{ $list->count }}</span>
                            </a>
                        @endforeach
                    </div>

                    @if ($canEdit)
                        <details>
                            <summary class="tc-btn" style="list-style: none; display: inline-flex;">@include('admin::settings.txn.partials.icon', ['name' => 'plus', 'size' => 14]) New list from an event</summary>
                            <form method="POST" action="{{ route('admin.leads.bulk_emails.lists.store') }}" enctype="multipart/form-data" class="tc-body" style="padding: 12px 0 0;">
                                @csrf
                                <div class="tc-field">
                                    <label class="tc-label" for="l-name">Name</label>
                                    <input id="l-name" name="name" maxlength="150" required class="tc-input" placeholder="Home Show, March 2027">
                                </div>
                                <div class="tc-field">
                                    <label class="tc-label" for="l-notes">Notes (optional)</label>
                                    <input id="l-notes" name="notes" maxlength="500" class="tc-input" placeholder="Where and when the emails were collected">
                                </div>
                                <div class="tc-field">
                                    <label class="tc-label" for="l-emails">Paste emails</label>
                                    <textarea id="l-emails" name="emails" rows="6" class="tc-input" placeholder="jane@example.com, Jane&#10;John Smith &lt;john@example.com&gt;&#10;sam@example.com"></textarea>
                                    <p class="tc-help">One person per line: an email, optionally with a name (comma, semicolon or tab between). Spreadsheet columns pasted with a header row "Email" / "First name" work too.</p>
                                </div>
                                <div class="tc-field">
                                    <label class="tc-label" for="l-file">…or upload a CSV / text file</label>
                                    <input id="l-file" type="file" name="file" accept=".csv,.txt,.tsv" class="tc-input">
                                </div>
                                <div><button type="submit" class="primary-button">Create list</button></div>
                            </form>
                        </details>
                    @endif
                </div>
            </section>

            {{-- Templates --}}
            <section class="tc-card is-plain">
                @include('admin::settings.txn.partials.card-head', [
                    'icon' => 'pen',
                    'title' => 'Templates',
                    'text' => 'The wording of a bulk email. The footer with the Unsubscribe link and postal address is added to every one.',
                    'aside' => $canEdit ? '<a href="'.e(route('admin.leads.bulk_emails.template.create')).'" class="tc-btn">New template</a>' : null,
                ])
                <div class="tc-body">
                    <div class="tc-rows">
                        @forelse ($templates as $template)
                            <a href="{{ route('admin.leads.bulk_emails.template', $template->id) }}" class="tc-svc" style="grid-template-columns: 36px minmax(0, 1fr) auto; align-items: center; text-decoration: none; color: inherit;">
                                <span class="tc-mark">@include('admin::settings.txn.partials.icon', ['name' => 'mail', 'size' => 16])</span>
                                <span style="min-width: 0;">
                                    <strong style="font-size: 14px;">{{ $template->name }}</strong>
                                    <span class="tc-sub">{{ $template->subject }}</span>
                                </span>
                                @if ($monthlyTemplate && $monthlyTemplate->id === $template->id)
                                    <span class="tc-status is-on">Monthly</span>
                                @else
                                    <span></span>
                                @endif
                            </a>
                        @empty
                            <div class="tc-empty-state">No templates yet.</div>
                        @endforelse
                    </div>
                </div>
            </section>
        </div>
    </div>
</x-admin::layouts>
