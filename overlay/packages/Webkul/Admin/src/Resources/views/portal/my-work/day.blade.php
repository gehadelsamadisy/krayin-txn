{{-- My work > Day: the logged-in worker's visits as a timeline (MyWorkController::index). --}}
@extends('admin::portal.layout')

@section('title', 'My work')

@section('content')
    @php
        $open = $cards->whereNotIn('status', ['cancelled'])->count();
        $done = $cards->where('status', 'done')->count();
        $problems = $cards->where('status', 'problem')->count();
        $summary = $open
            ? '<strong>'.$open.'</strong> '.\Illuminate\Support\Str::plural('visit', $open)
                .($done ? ', <strong>'.$done.'</strong> done' : '')
                .($problems ? ', <strong>'.$problems.'</strong> couldn\'t finish' : '')
            : null;
    @endphp

    @include('admin::portal.my-work.partials.head', [
        'tab' => 'day',
        'title' => $day->isSameDay($today) ? 'Today, '.$day->format('l M j') : $day->format('l, M j'),
        'summary' => $summary,
        'date' => $day,
        'step' => 1,
        'isCurrent' => $day->isSameDay($today),
    ])

    @if ($cards->isEmpty())
        <div class="mw-panel mw-empty">
            <strong>No visits this day</strong>
            Use the arrows for other days, or open Week.
        </div>
    @else
        <ol class="mw-timeline">
            @foreach ($cards as $card)
                @include('admin::portal.my-work.partials.card', ['card' => $card, 'unread' => $unread[$card['id']] ?? 0])
            @endforeach
        </ol>
    @endif
@endsection
