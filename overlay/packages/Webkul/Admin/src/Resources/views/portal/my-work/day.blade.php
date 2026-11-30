{{-- My work > Day: the logged-in worker's visits in time order (MyWorkController::index). --}}
<x-admin::layouts>
    <x-slot:title>
        My work
    </x-slot>

    @include('admin::portal.my-work.partials.styles')

    @php
        $open = $cards->whereNotIn('status', ['cancelled'])->count();
        $done = $cards->where('status', 'done')->count();
        $summary = $open
            ? '<strong>'.$open.'</strong> '.\Illuminate\Support\Str::plural('visit', $open).($done ? ' · <strong>'.$done.'</strong> done' : '')
            : null;
    @endphp

    <div class="mw" v-pre>
        @include('admin::portal.my-work.partials.head', [
            'tab' => 'day',
            'title' => $day->isSameDay($today) ? 'Today, '.$day->format('l M j') : $day->format('l, M j, Y'),
            'summary' => $summary,
            'date' => $day,
            'step' => 1,
            'isCurrent' => $day->isSameDay($today),
        ])

        <div class="mw-list">
            @forelse ($cards as $card)
                @include('admin::portal.my-work.partials.card', ['card' => $card])
            @empty
                <div class="mw-panel mw-empty">
                    <strong>No visits on this day</strong>
                    Use the arrows to see other days, or open Week.
                </div>
            @endforelse
        </div>
    </div>
</x-admin::layouts>
