{{-- "Appointments" card on a lead or contact page (view hooks in AppServiceProvider): that customer's
     home visits, upcoming first, each opening its appointment page (reschedule / cancel there, admins only),
     and a "Book appointment" button. Data: $lead or $person (from the hook). --}}
@if (bouncer()->hasPermission('appointments'))
    @php
        $forLead = isset($lead) && $lead;
        $personId = $forLead ? $lead->person_id : $person->id;
        $visits = \Webkul\Activity\Models\ActivityProxy::modelClass()::query()
            ->where('type', 'meeting')
            ->when($forLead,
                fn ($q) => $q->whereExists(fn ($s) => $s->select(\Illuminate\Support\Facades\DB::raw(1))->from('lead_activities')->whereColumn('lead_activities.activity_id', 'activities.id')->where('lead_activities.lead_id', $lead->id)),
                fn ($q) => $q->whereExists(fn ($s) => $s->select(\Illuminate\Support\Facades\DB::raw(1))->from('person_activities')->whereColumn('person_activities.activity_id', 'activities.id')->where('person_activities.person_id', $personId)))
            ->with('workers:workers.id,workers.name,workers.calendar_color')
            ->orderByDesc('schedule_from')
            ->limit(12)
            ->get();
        $now = now(config('slot_finder.timezone'))->format('Y-m-d H:i:s');
        $upcoming = $visits->filter(fn ($v) => ! $v->is_done && $v->schedule_from && $v->schedule_from->format('Y-m-d H:i:s') >= $now)->sortBy('schedule_from');
        $earlier = $visits->reject(fn ($v) => $upcoming->contains('id', $v->id));
        $bookUrl = route('admin.appointments.create', array_filter(['person' => $personId, 'lead' => $forLead ? $lead->id : null]));
        $canBook = bouncer()->hasPermission('appointments.create') && $personId;
    @endphp

    @include('admin::settings.txn.partials.tc-styles')

    <section v-pre class="tc tc-card is-plain" style="margin-top: 12px;">
        @include('admin::settings.txn.partials.card-head', [
            'icon' => 'calendar',
            'title' => 'Appointments',
            'text' => $visits->isEmpty() ? 'No home visits yet.' : ($upcoming->count() ? $upcoming->count().' upcoming' : 'No upcoming visit'),
            'aside' => $canBook ? '<a href="'.e($bookUrl).'" class="tc-btn">+ Book</a>' : '',
        ])
        @if ($visits->isNotEmpty())
            <div class="tc-body" style="display: flex; flex-direction: column; gap: 6px;">
                @foreach ($upcoming->concat($earlier) as $visit)
                    @php
                        $cancelled = $visit->is_done && str_starts_with((string) $visit->title, 'Cancelled');
                        $state = $cancelled ? 'Cancelled' : ($visit->is_done ? 'Done' : ($upcoming->contains('id', $visit->id) ? 'Upcoming' : 'Past'));
                        $color = $visit->workers->first()?->calendar_color ?: 'var(--tc-brand)';
                    @endphp
                    <a href="{{ route('admin.appointments.show', $visit->id) }}" class="tc-visit-row" style="--row-color: {{ $color }}; {{ $state === 'Upcoming' ? '' : 'opacity: .7;' }}">
                        <strong>{{ $visit->schedule_from?->format('D M j, g:i A') }}</strong>
                        <span>{{ $visit->workers->pluck('name')->implode(', ') ?: 'No worker' }}</span>
                        <span class="tc-status {{ $state === 'Upcoming' ? 'is-on' : ($cancelled ? 'is-warn' : 'is-off') }}">{{ $state }}</span>
                    </a>
                @endforeach
            </div>
        @endif
    </section>

    @pushOnce('styles')
        <style>
            .tc .tc-visit-row { display: grid; grid-template-columns: auto 1fr auto; align-items: center; gap: 10px; padding: 8px 10px; border: 1px solid var(--tc-line); border-left: 4px solid var(--row-color); border-radius: 8px; color: var(--tc-ink); text-decoration: none; font-size: 13px; }
            .tc .tc-visit-row:hover { border-color: var(--tc-brand); }
            .tc .tc-visit-row span:not(.tc-status) { color: var(--tc-muted); overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
        </style>
    @endPushOnce
@endif
