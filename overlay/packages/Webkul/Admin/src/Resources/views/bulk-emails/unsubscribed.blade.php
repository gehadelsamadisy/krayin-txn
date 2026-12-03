{{-- Leads > Bulk emails > Unsubscribed (BulkEmailsController::unsubscribed). Styles: settings/txn/partials/tc-styles (.tc). --}}
<x-admin::layouts>
    <x-slot:title>
        Unsubscribed
    </x-slot>

    @include('admin::settings.txn.partials.tc-styles')

    @php
        $tz = config('slot_finder.timezone');
        $when = fn ($value) => $value ? \Carbon\CarbonImmutable::parse($value, config('app.timezone'))->setTimezone($tz)->format('D M j, Y g:i A') : '—';
    @endphp

    <div class="flex flex-col gap-4">
        <div class="tc tc-top">
            <span class="tc-top-icon">@include('admin::settings.txn.partials.icon', ['name' => 'shield', 'size' => 22])</span>
            <div class="tc-top-text">
                <span class="tc-crumb">Bulk emails</span>
                <h1>Unsubscribed</h1>
                <p>These addresses never get a bulk email, whatever list they are on: people who clicked Unsubscribe or replied STOP, and addresses staff blocked. Booking emails and replies to customers are not affected.</p>
            </div>
            <a href="{{ route('admin.leads.bulk_emails') }}" class="secondary-button">Back to Bulk emails</a>
        </div>

        @if ($canEdit)
            <details class="tc tc-card is-plain">
                <summary class="tc-body" style="cursor: pointer; list-style: none;"><strong>@include('admin::settings.txn.partials.icon', ['name' => 'plus', 'size' => 14]) Block addresses</strong></summary>
                <form method="POST" action="{{ route('admin.leads.bulk_emails.block') }}" class="tc-body" style="padding-top: 0;">
                    @csrf
                    <div class="tc-field">
                        <label class="tc-label" for="b-emails">Emails, one per line</label>
                        <textarea id="b-emails" name="emails" rows="4" required class="tc-input"></textarea>
                        <p class="tc-help">For someone who asked by phone or in person. Their leads are not changed.</p>
                    </div>
                    <div><button type="submit" class="primary-button">Block</button></div>
                </form>
            </details>
        @endif

        <section class="tc tc-card is-plain">
            <form method="GET" class="tc-body" style="flex-direction: row; align-items: center; gap: 10px;">
                <input type="search" name="q" value="{{ $q }}" placeholder="Search email" class="tc-input" style="max-width: 280px;">
                <button type="submit" class="secondary-button">Search</button>
            </form>

            @if ($rows->isEmpty())
                <div class="tc-empty-state">
                    @include('admin::settings.txn.partials.icon', ['name' => 'check', 'size' => 34])
                    <strong>Nobody has unsubscribed</strong>
                </div>
            @else
                <div class="tc-table-wrap">
                    <table class="tc-table">
                        <thead><tr><th>Email</th><th>How</th><th>When</th><th>Details</th><th></th></tr></thead>
                        <tbody>
                            @foreach ($rows as $row)
                                <tr>
                                    <td>{{ $row->email }}</td>
                                    <td>{{ $reasons[$row->reason] ?? $row->reason }}</td>
                                    <td>{{ $when($row->created_at) }}</td>
                                    <td class="tc-sub" style="max-width: 360px;">{{ $row->source }}</td>
                                    <td style="text-align: right;">
                                        @if ($canEdit)
                                            <form method="POST" action="{{ route('admin.leads.bulk_emails.unblock') }}" onsubmit="return confirm(@js("Send bulk emails to {$row->email} again? Only do this if they asked for it."))">
                                                @csrf
                                                <input type="hidden" name="email" value="{{ $row->email }}">
                                                <button type="submit" class="tc-btn">Remove</button>
                                            </form>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>

        <div>{{ $rows->links() }}</div>
    </div>
</x-admin::layouts>
