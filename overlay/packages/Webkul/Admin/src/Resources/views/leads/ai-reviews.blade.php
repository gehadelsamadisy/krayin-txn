{{-- Human Review Needed (AiReviewsController): new leads with a problem (Needs review stage) and customer replies the AI handed to a person.
     v-pre: customer text must never be read as a Vue template. Styles: settings/txn/partials/tc-styles (.tc). --}}
<x-admin::layouts>
    <x-slot:title>
        Human Review Needed
    </x-slot>

    @include('admin::settings.txn.partials.tc-styles')

    @pushOnce('styles')
        <style>
            .tc .ar-row { display: grid; grid-template-columns: minmax(0, 1fr) minmax(260px, 360px); gap: 16px; padding: 16px; border-bottom: 1px solid var(--tc-line); }
            @media (max-width: 900px) { .tc .ar-row { grid-template-columns: minmax(0, 1fr); } }
            .tc .ar-quote { margin: 8px 0; padding: 10px 12px; border-left: 3px solid var(--tc-brand); background: var(--tc-band); border-radius: 6px; white-space: pre-wrap; word-break: break-word; font-size: 13.5px; }
            .tc .ar-meta { display: flex; flex-wrap: wrap; gap: 6px; align-items: center; font-size: 12.5px; color: var(--tc-muted); }
            .tc .ar-reason { margin-top: 6px; font-size: 13px; }
            .tc .ar-form { display: flex; flex-direction: column; gap: 8px; }
            .tc .ar-actions { display: flex; gap: 8px; flex-wrap: wrap; }
        </style>
    @endPushOnce

    <div class="flex flex-col gap-4" v-pre>
        <div class="tc tc-top">
            <span class="tc-top-icon">@include('admin::settings.txn.partials.icon', ['name' => 'sparkle', 'size' => 22])</span>
            <div class="tc-top-text">
                <span class="tc-crumb">Leads</span>
                <h1>Human Review Needed</h1>
                <p>
                    Everything that waits for a person: new leads the lead check could not pass (out of area, missing service, address not found ...) and customer replies the AI does not answer itself.
                    The AI sends times (to a customer who writes before getting any, and to anyone asking for times) and books the time a customer picks once they confirm it. A question, a move or cancellation, a booking that could not be made and anything unclear wait here; while the AI guard is on, chosen times wait here too.
                    The AI guard is <strong>{{ $guardOn ? 'on' : 'off' }}</strong>{{ $guardOn ? ': the AI sends nothing except to the test contacts, so every reply waits here with what it would have sent.' : '.' }}
                    @unless ($engineOn) AI replies are <strong>off</strong> (Settings &gt; TXN Settings &gt; Automation). @endunless
                </p>
            </div>
            @if (bouncer()->hasPermission('settings.txn.automation'))
                <a href="{{ route('admin.settings.txn.automation') }}" class="secondary-button">AI settings</a>
            @endif
            <a href="{{ route('admin.leads.index') }}" class="secondary-button">Back to leads</a>
        </div>

        <div class="tc tc-card is-plain">
            <div class="tc-body" style="flex-direction: row; flex-wrap: wrap; gap: 6px;">
                @foreach (['pending' => 'Waiting', 'approved' => 'Booked', 'rejected' => 'Handled by staff', 'all' => 'All'] as $value => $label)
                    <a href="{{ route('admin.leads.ai_reviews', ['status' => $value]) }}" class="tc-btn" @if ($status === $value) style="border-color: var(--tc-brand); color: var(--tc-brand);" @endif>
                        {{ $label }}{{ $value !== 'all' && ! empty($counts[$value]) ? ' ('.$counts[$value].')' : '' }}
                    </a>
                @endforeach
            </div>
        </div>

        @php($recheckRunning = $recheck && ! $recheck['finished'] && ! $recheck['stale'])
        @if ($problemLeads->isNotEmpty() || $recheckRunning)
            <section class="tc tc-card is-plain">
                @include('admin::settings.txn.partials.card-head', [
                    'icon' => 'alert',
                    'title' => 'New leads with a problem ('.$problemLeads->count().')',
                    'text' => 'In the Needs review stage. Open the lead, fix what the reason says (or decide what to do with it) and run the lead check again.',
                    'aside' => bouncer()->hasPermission('leads.edit')
                        ? '<form method="POST" action="'.e(route('admin.leads.triage_review')).'" style="margin-left: auto;" onsubmit="this.querySelector(\'button\').disabled = true; this.querySelector(\'button\').innerText = \'Starting...\';">'
                            .csrf_field()
                            .'<button type="submit" class="secondary-button"'.($recheckRunning ? ' disabled' : '').' title="Run the lead check again on every lead in Needs Review, in the background: each lead goes to the stage that fits it, the rest get an up-to-date reason">'
                            .($recheckRunning ? 'Re-checking...' : 'Re-check all').'</button></form>'
                        : null,
                ])
                @if ($recheck)
                    <div class="ar-row" style="font-size: 13px;">
                        @if ($recheckRunning)
                            <span><strong>Re-check running:</strong> {{ $recheck['done'] }} of {{ $recheck['total'] }} leads checked. Refresh the page to see more.</span>
                        @elseif ($recheck['stale'])
                            <span><strong>Last re-check stopped</strong> after {{ $recheck['done'] }} of {{ $recheck['total'] }} leads (is the queue worker running?). Press Re-check all to try again.</span>
                        @else
                            <span><strong>Last re-check</strong> ({{ \Carbon\Carbon::parse($recheck['started_at'])->diffForHumans() }}{{ $recheck['by'] ? ', '.$recheck['by'] : '' }}): {{ $recheck['total'] }} leads checked, {{ $recheck['ready'] }} moved on, {{ $recheck['review'] }} still need review{{ $recheck['failed'] ? ', '.$recheck['failed'].' failed (see laravel.log)' : '' }}.</span>
                        @endif
                    </div>
                @endif
                @foreach ($problemLeads as $problem)
                    <div class="ar-row">
                        <div>
                            <div class="ar-meta">
                                <span class="tc-chip is-bad">{{ $problem->stage_name ?: 'Needs review' }}</span>
                                <span>{{ \Carbon\Carbon::parse($problem->created_at)->diffForHumans() }}</span>
                                <span>{{ $problem->person_name ?: 'No contact' }}</span>
                            </div>
                            <div class="ar-reason"><strong>{{ $problem->title ?: 'Lead #'.$problem->id }}</strong></div>
                            <div class="ar-reason"><strong>Why:</strong> {{ $problem->summary }}</div>
                            <div class="ar-reason" style="color: #6b7280; font-size: 12px;">{{ $problem->reason }}</div>
                        </div>
                        <div class="ar-actions" style="align-items: flex-start;">
                            <a href="{{ route('admin.leads.view', $problem->id) }}" class="primary-button">Open lead</a>
                        </div>
                    </div>
                @endforeach
            </section>
        @endif

        <section class="tc tc-card is-plain">
            @include('admin::settings.txn.partials.card-head', ['icon' => 'message', 'title' => 'Customer replies', 'text' => 'Messages the AI handed to a person, with its reading and the reason.'])
            @if (! $ready)
                <div class="tc-empty-state">
                    @include('admin::settings.txn.partials.icon', ['name' => 'alert', 'size' => 34])
                    <strong>Not set up yet</strong>
                    Run the database update (php artisan migrate) first.
                </div>
            @elseif ($rows->isEmpty())
                <div class="tc-empty-state">
                    @include('admin::settings.txn.partials.icon', ['name' => 'check', 'size' => 34])
                    <strong>No replies to review</strong>
                    No customer reply is waiting for a person.
                </div>
            @else
                @foreach ($rows as $row)
                    <div class="ar-row">
                        <div>
                            <div class="ar-meta">
                                <span class="tc-chip {{ $row->kind === 'booking' ? '' : 'is-bad' }}">{{ $row->kind === 'booking' ? 'Booking to approve' : 'Needs a person' }}</span>
                                <span class="tc-chip is-muted">{{ $channels[$row->channel] ?? $row->channel }}</span>
                                <span>{{ \Carbon\Carbon::parse($row->created_at)->diffForHumans() }}</span>
                                @if ($row->lead_id)
                                    <a href="{{ route('admin.leads.view', $row->lead_id) }}" style="color: var(--tc-brand);">{{ $row->person_name ?: 'Lead #'.$row->lead_id }}</a>
                                @else
                                    <span>{{ $row->person_name }}</span>
                                @endif
                            </div>
                            <div class="ar-quote">{{ $row->customer_text }}</div>
                            <div class="ar-reason"><strong>Why:</strong> {{ $row->reason }}</div>
                            @if ($row->ai)
                                <div class="ar-meta" style="margin-top: 4px;">
                                    AI: {{ $row->ai['intent'] ?? '?' }}{{ ! empty($row->ai['choice']) ? ', time '.$row->ai['choice'] : '' }}{{ isset($row->ai['confidence']) ? ', confidence '.$row->ai['confidence'] : '' }}{{ ! empty($row->ai['model']) ? ' · '.$row->ai['model'] : '' }}
                                </div>
                            @endif
                            @if ($row->status !== 'pending')
                                <div class="ar-meta" style="margin-top: 6px;">
                                    {{ $row->status === 'approved' ? 'Booked' : 'Handled by staff' }} by {{ $row->decided_by_name ?: 'someone' }} {{ $row->decided_at ? \Carbon\Carbon::parse($row->decided_at)->diffForHumans() : '' }}{{ $row->result ? ': '.$row->result : '' }}
                                </div>
                            @endif
                        </div>

                        <div>
                            @if ($row->status === 'pending' && $canDecide)
                                <form method="POST" action="{{ route('admin.leads.ai_reviews.decide', $row->id) }}" class="ar-form">
                                    @csrf

                                    @if (! empty($row->booked))
                                        <p class="tc-help">This customer is already booked. Mark it handled.</p>
                                    @elseif ($row->times)
                                        <label class="tc-label" for="slot-{{ $row->id }}">Time to book</label>
                                        <select id="slot-{{ $row->id }}" name="slot" class="tc-input">
                                            @foreach ($row->times as $slot => $label)
                                                <option value="{{ $slot }}" @selected($row->proposed_slot === $slot)>{{ $label }}</option>
                                            @endforeach
                                        </select>

                                        @foreach ($row->details as $key => $detail)
                                            <label class="tc-label" for="d-{{ $row->id }}-{{ $key }}">{{ ucfirst($detail['label']) }}</label>
                                            <input id="d-{{ $row->id }}-{{ $key }}" type="text" name="details[{{ $key }}]" value="{{ $detail['value'] }}" class="tc-input" maxlength="255">
                                        @endforeach
                                    @else
                                        <p class="tc-help">No open times left on this customer's link. Answer them yourself, then mark it handled.</p>
                                    @endif

                                    <div class="ar-actions">
                                        @if (empty($row->booked) && $row->times)
                                            <button type="submit" name="decision" value="approve" class="primary-button">Book this time</button>
                                        @endif
                                        <button type="submit" name="decision" value="reject" class="secondary-button">Mark handled</button>
                                    </div>
                                    <p class="tc-help">Booking sends the confirmation to the customer on the same channel (the guards apply).</p>
                                </form>
                            @elseif ($row->status === 'pending')
                                <p class="tc-help">Waiting for someone allowed to approve.</p>
                            @endif
                        </div>
                    </div>
                @endforeach
            @endif
        </section>
    </div>
</x-admin::layouts>
