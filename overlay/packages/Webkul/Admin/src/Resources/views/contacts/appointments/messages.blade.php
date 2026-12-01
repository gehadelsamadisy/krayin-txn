{{-- Contacts > Workers > Visit messages (AppointmentController::messages): every visit with a worker chat,
     "Can't finish" reports first, then unread. Styles: settings/txn/partials/tc-styles (.tc, scoped). --}}
<x-admin::layouts>
    <x-slot:title>
        Visit messages
    </x-slot>

    @include('admin::settings.txn.partials.tc-styles')

    @php
        $tz = config('slot_finder.timezone');
        $problems = $threads->filter(fn ($row) => ($row['card']['status'] ?? null) === 'problem')->count();
        $unread = $threads->sum(fn ($row) => (int) $row['thread']->unread);
    @endphp

    <div class="mx-auto flex w-full max-w-4xl flex-col gap-4">
        <div class="tc tc-top">
            <span class="tc-top-icon">@include('admin::settings.txn.partials.icon', ['name' => 'message', 'size' => 22])</span>
            <div class="tc-top-text">
                <span class="tc-crumb">Contacts &rsaquo; Workers</span>
                <h1>Visit messages</h1>
                <p>Messages, problems and photos from workers on their visits. Open a visit to answer: the worker gets a text.</p>
                <div class="tc-stats">
                    <span class="tc-stat"><b>{{ $problems }}</b> can't finish</span>
                    <span class="tc-stat"><b>{{ $unread }}</b> unread</span>
                </div>
            </div>
            <div class="tc-top-actions">
                <a href="{{ route('admin.contacts.workers.index') }}" class="secondary-button">Workers</a>
            </div>
        </div>

        <section class="tc tc-card is-plain">
            @if ($threads->isEmpty())
                <div class="tc-empty-state">
                    @include('admin::settings.txn.partials.icon', ['name' => 'message', 'size' => 34])
                    <strong>No messages from workers yet</strong>
                    When a worker writes from a visit or reports a problem, it shows up here and you get an email.
                </div>
            @else
                <div class="tc-table-wrap" v-pre>
                    <table class="tc-table">
                        <thead>
                            <tr>
                                <th>Visit</th>
                                <th>Worker</th>
                                <th>Latest message</th>
                                <th class="tc-right">Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($threads as $row)
                                @php
                                    $t = $row['thread'];
                                    $card = $row['card'];
                                    $status = $card['status'] ?? null;
                                @endphp
                                <tr>
                                    <td>
                                        <a href="{{ route('admin.appointments.show', $t->activity_id) }}#chat" style="font-weight: 600; color: var(--tc-brand);">{{ $card ? ($card['customer'] ?: $card['title']) : $t->activity_title }}</a>
                                        <span class="tc-sub">{{ $card && $card['start'] ? $card['start']->format('D M j, g:i A') : '' }}</span>
                                    </td>
                                    <td>{{ $row['workers'] ?: '—' }}</td>
                                    <td>
                                        <span class="tc-sub" style="color: var(--tc-ink);">{{ $t->sender_name }}: {{ \Illuminate\Support\Str::limit($t->body, 120) }}</span>
                                        <span class="tc-sub">{{ \Carbon\Carbon::parse($t->created_at)->setTimezone($tz)->format('M j, g:i A') }}</span>
                                    </td>
                                    <td class="tc-right">
                                        @if ($status === 'problem')
                                            <span class="tc-status is-warn">Can't finish</span>
                                        @elseif ((int) $t->unread > 0)
                                            <span class="tc-status is-on">{{ $t->unread }} unread</span>
                                        @else
                                            <span class="tc-status is-off">Read</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    </div>
</x-admin::layouts>
