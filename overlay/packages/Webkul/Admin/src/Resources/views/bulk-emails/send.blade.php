{{-- Leads > Bulk emails > one send (BulkEmailsController::showSend). Reloads every 20 s while sending.
     Styles: settings/txn/partials/tc-styles (.tc). --}}
<x-admin::layouts>
    <x-slot:title>
        {{ $send->subject }}
    </x-slot>

    @include('admin::settings.txn.partials.tc-styles')

    @php
        $tz = config('slot_finder.timezone');
        $when = fn ($value) => $value ? \Carbon\CarbonImmutable::parse($value, config('app.timezone'))->setTimezone($tz)->format('D M j, g:i A') : '—';
        $running = in_array($send->status, ['queued', 'sending'], true);
        $statusClass = ['queued' => 'is-warn', 'sending' => 'is-warn', 'paused' => 'is-warn', 'done' => 'is-on', 'cancelled' => 'is-off'];
        $statusText = ['queued' => 'Queued', 'sending' => 'Sending', 'paused' => 'Paused', 'done' => 'Done', 'cancelled' => 'Stopped'];
        $itemClass = ['pending' => 'is-off', 'sent' => 'is-on', 'skipped' => 'is-off', 'failed' => 'is-warn'];
        $done = $send->total ? (int) round(100 * ($send->total - $pending) / $send->total) : 100;
    @endphp

    @if ($running)
        @pushOnce('scripts')
            <script>setTimeout(() => window.location.reload(), 20000);</script>
        @endPushOnce
    @endif

    <div class="flex flex-col gap-4">
        <div class="tc tc-top">
            <span class="tc-top-icon">@include('admin::settings.txn.partials.icon', ['name' => 'mail', 'size' => 22])</span>
            <div class="tc-top-text">
                <span class="tc-crumb">Bulk emails · {{ $send->kind === 'monthly' ? 'Monthly email' : 'Send' }}</span>
                <h1>{{ $send->subject }}</h1>
                <p>To "{{ $send->list_name }}". Started {{ $when($send->created_at) }} by {{ $send->started_by }}{{ $send->finished_at ? ', finished '.$when($send->finished_at) : '' }}.</p>
                <div class="tc-stats">
                    <span class="tc-status {{ $statusClass[$send->status] ?? 'is-off' }}">{{ $statusText[$send->status] ?? $send->status }}</span>
                    @if ($send->note)
                        <span class="tc-stat">{{ $send->note }}</span>
                    @endif
                </div>
            </div>
            @if ($canSend && in_array($send->status, ['paused', 'sending', 'queued'], true))
                <form method="POST" action="{{ route('admin.leads.bulk_emails.resume', $send->id) }}">
                    @csrf
                    <button type="submit" class="secondary-button" title="Goes on after a pause, or if sending seems stuck">Resume</button>
                </form>
                <form method="POST" action="{{ route('admin.leads.bulk_emails.cancel', $send->id) }}" onsubmit="return confirm('Stop this send? Nobody else gets it.')">
                    @csrf
                    <button type="submit" class="secondary-button">Stop</button>
                </form>
            @endif
            <a href="{{ route('admin.leads.bulk_emails') }}" class="secondary-button">Back to Bulk emails</a>
        </div>

        <div class="tc tc-statgrid" style="grid-template-columns: repeat(5, minmax(0, 1fr));">
            <div class="tc-statcard"><b>{{ $done }}%</b><span>done</span></div>
            <div class="tc-statcard"><b>{{ $send->sent }}</b><span>sent</span></div>
            <div class="tc-statcard"><b>{{ $pending }}</b><span>waiting</span></div>
            <div class="tc-statcard"><b>{{ $send->skipped }}</b><span>skipped</span></div>
            <div class="tc-statcard"><b>{{ $send->failed }}</b><span>failed</span></div>
        </div>

        <form method="GET" class="tc tc-card is-plain">
            <div class="tc-body" style="flex-direction: row; flex-wrap: wrap; align-items: center; gap: 10px;">
                <div class="tc-switch" role="tablist">
                    @foreach (['' => 'All', 'pending' => 'Waiting', 'sent' => 'Sent', 'skipped' => 'Skipped', 'failed' => 'Failed'] as $key => $label)
                        <label>
                            <input type="radio" name="status" value="{{ $key }}" @checked((string) $status === $key) onchange="this.form.submit()">
                            <span>{{ $label }}</span>
                        </label>
                    @endforeach
                </div>
            </div>
        </form>

        <section class="tc tc-card is-plain">
            @if ($items->isEmpty())
                <div class="tc-empty-state">Nothing here.</div>
            @else
                <div class="tc-table-wrap">
                    <table class="tc-table">
                        <thead><tr><th>Email</th><th>Name</th><th>Result</th><th>When</th><th>Why</th></tr></thead>
                        <tbody>
                            @foreach ($items as $item)
                                <tr>
                                    <td>{{ $item->email }}@if ($item->lead_id) <a class="tc-link" href="{{ route('admin.leads.view', $item->lead_id) }}">lead</a>@endif</td>
                                    <td>{{ $item->first_name ?: '—' }}</td>
                                    <td><span class="tc-status {{ $itemClass[$item->status] ?? 'is-off' }}">{{ ['pending' => 'Waiting', 'sent' => 'Sent', 'skipped' => 'Skipped', 'failed' => 'Failed'][$item->status] ?? $item->status }}</span></td>
                                    <td>{{ $item->sent_at ? $when($item->sent_at) : '' }}</td>
                                    <td class="tc-sub" style="max-width: 380px;">{{ $item->reason }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        <div>{{ $items->links() }}</div>
    </div>
</x-admin::layouts>
