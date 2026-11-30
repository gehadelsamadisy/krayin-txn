{{-- Weekly hours, one row per day. A day can have several blocks of hours (a break between them).
     Used by the worker form and the company schedule.
     Data: $field (input name, e.g. "work_hours"), $weekdays (day => name),
     $hours (day => [[start, end], ...]; the older [start, end] also reads),
     $allBlankLabel (label when every day is blank: "Company hours" for a worker, "Day off" for the company).
     Optional (worker form): $slotOptions (the company's visit start times) and $slotChoice
     (null = every time that fits, or day => [times]) show a "which visit times" picker per day.
     Inputs: field[day][n][start|end], pick_slots, slot_times[day][]. --}}
@php
    $rowsOf = function ($value) {
        if (! is_array($value) || ! $value) {
            return [['', '']];
        }

        $first = reset($value);

        if (is_string($first) || isset($value['start']) || isset($value['end'])) {
            $value = [$value];
        }

        $rows = [];

        foreach ($value as $row) {
            if (is_array($row)) {
                $rows[] = [(string) ($row['start'] ?? $row[0] ?? ''), (string) ($row['end'] ?? $row[1] ?? '')];
            }
        }

        return $rows ?: [['', '']];
    };
    $withSlots = isset($slotOptions) && $slotOptions;
    $slotChoice = $slotChoice ?? null;
    $picking = $withSlots && is_array($slotChoice);
    $clockLabel = fn (string $time) => \Carbon\CarbonImmutable::createFromFormat('H:i', $time)->format('g A');
@endphp

<div class="tc-days wh" data-week data-field="{{ $field }}" data-all-blank="{{ $allBlankLabel }}">
    @if ($withSlots)
        <label class="wh-pick">
            <input type="hidden" name="pick_slots" value="0">
            <input type="checkbox" name="pick_slots" value="1" data-pick-slots @checked($picking)>
            <span><strong>Choose which visit times they take each day</strong> Off: every visit time that fits their hours.</span>
        </label>
    @endif

    @foreach ($weekdays as $day => $dayName)
        @php
            $rows = $rowsOf($hours[$day] ?? null);
            $chosen = $picking ? ($slotChoice[$day] ?? []) : null;
        @endphp
        <div class="tc-dayrow wh-row" data-day="{{ $day }}" data-next="{{ count($rows) }}">
            <strong>{{ $dayName }}</strong>
            <div class="wh-blocks" data-blocks>
                @foreach ($rows as $index => [$start, $end])
                    <span class="wh-block" data-block>
                        <input type="time" name="{{ $field }}[{{ $day }}][{{ $index }}][start]" value="{{ $start }}" class="tc-input" aria-label="{{ $dayName }} start">
                        <span class="tc-arrow">to</span>
                        <input type="time" name="{{ $field }}[{{ $day }}][{{ $index }}][end]" value="{{ $end }}" class="tc-input" aria-label="{{ $dayName }} end">
                        <button type="button" class="wh-x" data-remove-block title="Remove these hours" aria-label="Remove these hours">&times;</button>
                    </span>
                @endforeach
                <button type="button" class="wh-more" data-add-block title="Add another block of hours on {{ $dayName }} (e.g. after a break)">+ Hours</button>
            </div>
            <span class="tc-status" data-day-label></span>

            @if ($withSlots)
                <div class="wh-slots" data-slots @if (! $picking) hidden @endif>
                    <span class="wh-slots-label">Visit times</span>
                    @foreach ($slotOptions as $time)
                        <label class="wh-slot">
                            <input type="checkbox" name="slot_times[{{ $day }}][]" value="{{ $time }}" @checked($chosen === null || in_array($time, $chosen, true))>
                            <span>{{ $clockLabel($time) }}</span>
                        </label>
                    @endforeach
                </div>
            @endif
        </div>
        @error("{$field}.{$day}.start") <p class="tc-help" style="color: var(--tc-bad);" role="alert">{{ $message }}</p> @enderror
    @endforeach
</div>

@pushOnce('styles')
    <style>
        .tc .wh-row { grid-template-columns: 110px minmax(0, 1fr) auto; align-items: start; }
        .tc .wh-row > strong { padding-top: 7px; }
        .tc .wh-row > .tc-status { margin-top: 4px; }
        .tc .wh-blocks { display: flex; flex-wrap: wrap; align-items: center; gap: 6px 12px; }
        .tc .wh-block { display: inline-flex; align-items: center; gap: 6px; }
        .tc .wh-x { width: 24px; height: 24px; border: 0; border-radius: 6px; background: transparent; color: var(--tc-muted); font-size: 17px; line-height: 1; cursor: pointer; }
        .tc .wh-x:hover { background: var(--tc-bad-soft); color: var(--tc-bad); }
        .tc .wh-blocks [data-block]:only-of-type .wh-x { visibility: hidden; }
        .tc .wh-more { padding: 4px 9px; border: 1px dashed var(--tc-line); border-radius: 7px; background: transparent; color: var(--tc-brand); font-size: 12px; font-weight: 600; cursor: pointer; }
        .tc .wh-more:hover { border-color: var(--tc-brand); background: var(--tc-brand-soft); }
        .tc .wh-slots { grid-column: 1 / -1; display: flex; flex-wrap: wrap; align-items: center; gap: 6px; padding: 8px 0 2px 120px; border-top: 1px dashed var(--tc-line); }
        .tc .wh-slots[hidden] { display: none; }
        .tc .wh-slots-label { margin-right: 4px; color: var(--tc-muted); font-size: 12px; font-weight: 600; }
        .tc .wh-slot input { position: absolute; opacity: 0; pointer-events: none; }
        .tc .wh-slot span { display: inline-block; padding: 3px 10px; border: 1px solid var(--tc-line); border-radius: 999px; color: var(--tc-muted); font-size: 12.5px; font-weight: 600; cursor: pointer; font-variant-numeric: tabular-nums; }
        .tc .wh-slot input:checked + span { border-color: var(--tc-brand); background: var(--tc-brand-soft); color: var(--tc-brand); }
        .tc .wh-slot input:focus-visible + span { outline: 2px solid var(--tc-brand); outline-offset: 1px; }
        .tc .wh-pick { display: flex; align-items: flex-start; gap: 10px; margin-bottom: 4px; padding: 10px 12px; border-radius: 10px; background: var(--tc-band); cursor: pointer; }
        .tc .wh-pick input { margin-top: 3px; }
        .tc .wh-pick span { color: var(--tc-muted); font-size: 12.5px; line-height: 1.45; }
        .tc .wh-pick strong { display: block; color: var(--tc-ink); font-size: 13.5px; }
        .tc .wh-row.is-off .wh-slots { opacity: .5; }
        @media (max-width: 640px) {
            .tc .wh-row { grid-template-columns: 1fr; }
            .tc .wh-row > .tc-status { justify-self: start; }
            .tc .wh-slots { padding-left: 0; }
        }
    </style>
@endPushOnce

@pushOnce('scripts')
    <script>
        (() => {
            const clock = (value) => {
                const [h, m] = value.split(':').map(Number);
                return `${(h % 12) || 12}:${String(m).padStart(2, '0')} ${h < 12 ? 'AM' : 'PM'}`;
            };

            const blocksOf = (row) => [...row.querySelectorAll('[data-block]')].map((block) => {
                const [start, end] = [...block.querySelectorAll('input')].map((input) => input.value);
                return { start, end };
            });

            const update = (week) => {
                const rows = [...week.querySelectorAll('[data-day]')];
                const anyFilled = rows.some((row) => blocksOf(row).some((b) => b.start || b.end));

                rows.forEach((row) => {
                    const blocks = blocksOf(row).filter((b) => b.start || b.end);
                    const label = row.querySelector('[data-day-label]');
                    let text;
                    let kind = 'is-on';

                    if (!blocks.length) {
                        text = anyFilled ? 'Day off' : week.dataset.allBlank;
                        kind = 'is-off';
                    } else if (blocks.some((b) => !b.start || !b.end)) {
                        text = 'Needs a start and an end';
                        kind = 'is-warn';
                    } else if (blocks.some((b) => b.start >= b.end)) {
                        text = 'End is before start';
                        kind = 'is-warn';
                    } else {
                        const sorted = [...blocks].sort((a, b) => a.start.localeCompare(b.start));
                        const overlap = sorted.some((b, i) => i && b.start < sorted[i - 1].end);
                        text = overlap ? 'Hours overlap' : sorted.map((b) => `${clock(b.start)} – ${clock(b.end)}`).join(', ');
                        kind = overlap ? 'is-warn' : 'is-on';
                    }

                    label.className = `tc-status ${kind}`;
                    label.textContent = text;
                    row.classList.toggle('is-off', kind === 'is-off');
                });
            };

            // Vue re-renders the page when it mounts on "load": set up after that.
            const setup = () => document.querySelectorAll('[data-week]').forEach((week) => {
                const field = week.dataset.field;

                week.addEventListener('input', () => update(week));
                week.addEventListener('change', (event) => {
                    if (event.target.matches('[data-pick-slots]')) {
                        week.querySelectorAll('[data-slots]').forEach((slots) => { slots.hidden = !event.target.checked; });
                    }
                });

                week.addEventListener('click', (event) => {
                    const add = event.target.closest('[data-add-block]');
                    const remove = event.target.closest('[data-remove-block]');

                    if (add) {
                        const row = add.closest('[data-day]');
                        const index = Number(row.dataset.next);
                        const day = row.dataset.day;
                        const block = row.querySelector('[data-block]').cloneNode(true);
                        const [start, end] = block.querySelectorAll('input');
                        start.name = `${field}[${day}][${index}][start]`;
                        end.name = `${field}[${day}][${index}][end]`;
                        start.value = '';
                        end.value = '';
                        row.dataset.next = index + 1;
                        add.before(block);
                        start.focus();
                        update(week);
                    }

                    if (remove) {
                        const block = remove.closest('[data-block]');
                        const row = block.closest('[data-day]');

                        if (row.querySelectorAll('[data-block]').length > 1) {
                            block.remove();
                        } else {
                            block.querySelectorAll('input').forEach((input) => { input.value = ''; });
                        }

                        week.dispatchEvent(new Event('input', { bubbles: true }));
                    }
                });

                update(week);
            });

            if (document.readyState === 'complete') { setTimeout(setup, 0); } else { window.addEventListener('load', () => setTimeout(setup, 0)); }
        })();
    </script>
@endPushOnce
