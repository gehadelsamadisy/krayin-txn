{{-- My work > Full schedule (MyWorkController::schedule): the same weekly timetable as the admin
     Workers Schedules page (contacts/workers/partials/timetable, worker mode), for the logged-in worker only.
     Route buttons open My work > Route for that day; a visit opens the worker's visit page. --}}
@extends('admin::portal.layout')

@section('title', 'My work: full schedule')

@push('styles')
    @include('admin::contacts.workers.schedule-styles')
    <style>
        /* The timetable needs the full width (the other My work pages are phone-width). */
        .mw.mw-wide { max-width: 1400px; }
        .mw-wide .ws { font-size: 14px; }
        .mw-wide .ws-actions .mw-btn { min-height: 40px; }
    </style>
@endpush

@section('content')
    <div class="mw-page">
        @include('admin::portal.my-work.partials.head', [
            'tab' => 'schedule',
            'title' => 'Full schedule',
            'summary' => 'Your week as the office sees it. Tap a visit for its details, or Route for the day on the map.',
            'date' => $today->between($weekStart, $weekStart->addDays(6)->endOfDay()) ? $today : $weekStart,
            'step' => 7,
            'isCurrent' => true,
        ])

        @include('admin::contacts.workers.partials.timetable', ['mode' => 'worker'])
    </div>
@endsection

@push('scripts')
    <script>
        // Wide page, and today's column in view on a phone (the grid scrolls sideways).
        document.querySelector('main.mw')?.classList.add('mw-wide');
        const today = document.querySelector('.ws-dayhead.is-today');
        const scroller = document.querySelector('.ws-scroll');
        if (today && scroller && scroller.scrollWidth > scroller.clientWidth) {
            scroller.scrollLeft = Math.max(0, today.offsetLeft - 60);
        }
    </script>
@endpush
