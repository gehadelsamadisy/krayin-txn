{{-- My work header. Data: $worker, $tab (day|week|route), $title, $summary, $date (day shown), $step (days per arrow), $isCurrent, $today. --}}
@php
    $routeName = ['day' => 'admin.my_work.index', 'week' => 'admin.my_work.week', 'route' => 'admin.my_work.route'][$tab];
    $urlFor = fn ($value) => route($routeName, ['date' => $value->toDateString()]);
    $tabUrl = fn (string $name) => route($name, $date->isSameDay($today) ? [] : ['date' => $date->toDateString()]);
    $firstName = trim(strtok((string) $worker->name, ' ')) ?: $worker->name;
@endphp

<div class="mw-panel mw-head">
    <div class="mw-head-text">
        <p class="mw-kicker">My work · {{ $firstName }}</p>
        <h1 class="mw-title">{{ $title }}</h1>
        @if (! empty($summary))
            <p class="mw-summary">{!! $summary !!}</p>
        @endif
    </div>

    <nav class="mw-tabs" aria-label="My work views">
        <a href="{{ $tabUrl('admin.my_work.index') }}" @if ($tab === 'day') aria-current="page" @endif>Day</a>
        <a href="{{ $tabUrl('admin.my_work.week') }}" @if ($tab === 'week') aria-current="page" @endif>Week</a>
        <a href="{{ $tabUrl('admin.my_work.route') }}" @if ($tab === 'route') aria-current="page" @endif>Route</a>
    </nav>

    <form method="GET" action="{{ route($routeName) }}" class="mw-daynav" aria-label="Change {{ $tab === 'week' ? 'week' : 'day' }}">
        <a class="is-arrow" href="{{ $urlFor($date->subDays($step)) }}" aria-label="Previous {{ $tab === 'week' ? 'week' : 'day' }}">&lsaquo;</a>
        <a href="{{ route($routeName) }}" @if ($isCurrent) aria-current="date" @endif>{{ $tab === 'week' ? 'This week' : 'Today' }}</a>
        <label class="mw-grow">
            <span class="sr-only">Pick a date</span>
            <input type="date" name="date" value="{{ $date->toDateString() }}" onchange="this.form.submit()">
        </label>
        <a class="is-arrow" href="{{ $urlFor($date->addDays($step)) }}" aria-label="Next {{ $tab === 'week' ? 'week' : 'day' }}">&rsaquo;</a>
    </form>
</div>
