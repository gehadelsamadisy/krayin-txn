{{-- "Reminders" card on a lead or contact page (view hooks in AppServiceProvider): your own reminders about this
     customer (a contact page also shows those on the contact's leads), and "Add reminder", linked to them.
     Data: $lead or $person (from the hook). --}}
@if (\Webkul\Admin\Support\Reminders\Reminders::ready() && \Webkul\Admin\Support\Reminders\Reminders::allowed(auth()->guard('user')->user()))
    @php
        $forLead = isset($lead) && $lead;
        $owner = $forLead ? $lead : ($person ?? null);
    @endphp

    @if ($owner)
        @php
            $service = app(\Webkul\Admin\Support\Reminders\Reminders::class);
            $leadIds = $forLead ? [$lead->id] : \Illuminate\Support\Facades\DB::table('leads')->where('person_id', $person->id)->pluck('id')->all();
            $items = \Illuminate\Support\Facades\DB::table('txn_reminders')
                ->where('user_id', auth()->guard('user')->id())
                ->whereNull('done_at')
                ->where(fn ($q) => $q->whereIn('lead_id', $leadIds ?: [0])->when(! $forLead, fn ($w) => $w->orWhere('person_id', $person->id)))
                ->get()
                ->map(fn ($row) => $service->present($row))
                ->sortBy([['ringing', 'desc'], ['sort', 'asc']])
                ->values();
            $addUrl = route('admin.reminders.index', $forLead ? ['lead' => $lead->id] : ['person' => $person->id]);
        @endphp

        @include('admin::settings.txn.partials.tc-styles')

        <section v-pre class="tc tc-card is-plain rmc" style="margin-top: 12px;">
            @include('admin::settings.txn.partials.card-head', [
                'icon' => 'bell',
                'title' => 'Reminders',
                'text' => $items->isEmpty() ? 'Nothing set for this '.($forLead ? 'lead' : 'contact').'. Only you see your reminders.' : $items->count().' set for this '.($forLead ? 'lead' : 'contact').' (only you see them).',
                'aside' => '<a href="'.e($addUrl).'" class="tc-btn">+ Add reminder</a>',
            ])
            @if ($items->isNotEmpty())
                <div class="tc-body" style="gap: 8px;">
                    @foreach ($items as $r)
                        <a href="{{ route('admin.reminders.index', ['edit' => $r['id']]) }}" @class(['rmc-item', 'is-ringing' => $r['ringing']])>
                            <span class="rmc-when">{{ $r['ringing'] ? 'Ringing' : $r['next_label'] }}</span>
                            <span class="rmc-title">{{ $r['title'] }}</span>
                            @if ($r['repeating'])
                                <span class="rmc-repeat">@include('admin::reminders.repeat-icon') {{ $r['summary'] }}</span>
                            @endif
                        </a>
                    @endforeach
                </div>
            @endif
        </section>

        @pushOnce('styles')
            <style>
                .rmc-item { display: grid; grid-template-columns: minmax(130px, auto) minmax(0, 1fr); gap: 2px 12px; padding: 9px 12px; border: 1px solid var(--tc-line); border-radius: 10px; color: var(--tc-ink); text-decoration: none; }
                .rmc-item:hover { border-color: var(--tc-brand); }
                .rmc-item.is-ringing { border-color: #b45309; background: #fdf3e7; }
                .dark .rmc-item.is-ringing { background: #33230f; }
                .rmc-when { font-size: 12.5px; font-weight: 700; color: var(--tc-brand); font-variant-numeric: tabular-nums; }
                .rmc-item.is-ringing .rmc-when { color: #b45309; }
                .rmc-title { font-weight: 600; font-size: 13.5px; overflow-wrap: anywhere; }
                .rmc-repeat { grid-column: 2; display: inline-flex; align-items: center; gap: 5px; color: var(--tc-muted); font-size: 12px; }
            </style>
        @endPushOnce
    @endif
@endif
