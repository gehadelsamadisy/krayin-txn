{{-- My work > Week: Monday to Sunday for the logged-in worker (MyWorkController::week). --}}
<x-admin::layouts>
    <x-slot:title>
        My work: week
    </x-slot>

    @include('admin::portal.my-work.partials.styles')

    @php
        $time = fn ($value) => $value ? $value->format('g:i A') : '';
        $statusLabels = ['upcoming' => 'Upcoming', 'now' => 'Now', 'past' => 'Not done', 'done' => 'Done', 'cancelled' => 'Cancelled'];
        $total = $days->sum(fn ($entry) => $entry['cards']->where('status', '!=', 'cancelled')->count());
        $weekEnd = $weekStart->addDays(6);
        $isThisWeek = $today->betweenIncluded($weekStart, $weekEnd->endOfDay());
    @endphp

    <div class="mw" v-pre>
        @include('admin::portal.my-work.partials.head', [
            'tab' => 'week',
            'title' => $weekStart->format('M j').' – '.$weekEnd->format($weekStart->month === $weekEnd->month ? 'j, Y' : 'M j, Y'),
            'summary' => '<strong>'.$total.'</strong> '.\Illuminate\Support\Str::plural('visit', $total).' this week',
            'date' => $isThisWeek ? $today : $weekStart,
            'step' => 7,
            'isCurrent' => $isThisWeek,
        ])

        @foreach ($days as $entry)
            <section @class(['mw-panel', 'mw-day', 'is-today' => $entry['date']->isSameDay($today)])>
                <a class="mw-day-head" href="{{ route('admin.my_work.index', ['date' => $entry['date']->toDateString()]) }}">
                    <strong>{{ $entry['date']->isSameDay($today) ? 'Today, ' : '' }}{{ $entry['date']->format('l M j') }}</strong>
                    <span class="mw-sub">{{ $entry['cards']->count() ? $entry['cards']->count().' '.\Illuminate\Support\Str::plural('visit', $entry['cards']->count()) : '' }} &rsaquo;</span>
                </a>

                @if ($entry['cards']->isEmpty())
                    <p class="mw-day-empty">Nothing booked.</p>
                @else
                    <ul class="mw-rows">
                        @foreach ($entry['cards'] as $card)
                            <li>
                                <a @class(['mw-row', 'is-cancelled' => $card['status'] === 'cancelled']) href="{{ route('admin.my_work.visits.show', $card['id']) }}">
                                    <span class="mw-row-time">{{ $time($card['start']) }}</span>
                                    <span class="mw-row-name">
                                        {{ $card['customer'] ?: $card['title'] }}
                                        @if ($card['address'] || $card['service'])
                                            <small>{{ collect([$card['service'], $card['address']])->filter()->implode(' · ') }}</small>
                                        @endif
                                    </span>
                                    <span class="mw-chip is-{{ $card['status'] }}">{{ $statusLabels[$card['status']] }}</span>
                                </a>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </section>
        @endforeach
    </div>
</x-admin::layouts>
