{{-- Customize sidebar (SidebarController): the user's own order and hidden main items.
     Drag a row by its handle or use the arrows; the switch shows or hides the item. Settings is always shown.
     Plain form inside v-pre (no Vue): order[] follows the rows top to bottom, shown[] = switches that are on. --}}
<x-admin::layouts>
    <x-slot:title>
        Customize sidebar
    </x-slot>

    @include('admin::settings.txn.partials.tc-styles')

    <div class="tc sb-page" v-pre>
        <div class="tc-top">
            <span class="tc-top-icon">@include('admin::settings.txn.partials.icon', ['name' => 'sliders', 'size' => 22])</span>
            <div class="tc-top-text">
                <span class="tc-crumb">Your account</span>
                <h1>Customize sidebar</h1>
                <p>Put the sidebar in your own order and hide what you don't use. Only your sidebar changes: hidden pages still open from links, and nothing changes for anyone else.</p>
            </div>
        </div>

        @if (session('success'))
            <p class="sb-flash" role="status">{{ session('success') }}</p>
        @endif

        <form method="POST" action="{{ route('admin.sidebar.update') }}" class="tc-card is-plain" id="sb-form">
            @csrf
            @method('PUT')

            <ol class="sb-list" id="sb-list" aria-label="Sidebar items, top to bottom">
                @foreach ($items as $item)
                    @php $shown = $item['locked'] || ! in_array($item['key'], $hidden, true); @endphp
                    <li class="sb-row {{ $shown ? '' : 'is-hidden' }}" draggable="true" data-key="{{ $item['key'] }}">
                        <input type="hidden" name="order[]" value="{{ $item['key'] }}">
                        <span class="sb-handle" aria-hidden="true" title="Drag to move">⋮⋮</span>
                        <span class="sb-icon {{ $item['icon'] }}" aria-hidden="true"></span>
                        <span class="sb-name">{{ $item['name'] }}</span>
                        <span class="sb-move">
                            <button type="button" class="sb-arrow" data-move="up" aria-label="Move {{ $item['name'] }} up">↑</button>
                            <button type="button" class="sb-arrow" data-move="down" aria-label="Move {{ $item['name'] }} down">↓</button>
                        </span>
                        <label class="tc-toggle is-plain" title="{{ $item['locked'] ? 'Always shown: the way back to this page' : 'Show in the sidebar' }}">
                            <input type="checkbox" name="shown[]" value="{{ $item['key'] }}" @checked($shown) @disabled($item['locked']) aria-label="Show {{ $item['name'] }}">
                            <span class="tc-toggle-track"></span>
                            <span data-switch-text>{{ $item['locked'] ? 'Always' : ($shown ? 'Shown' : 'Hidden') }}</span>
                        </label>
                    </li>
                @endforeach
            </ol>

            <div class="sb-bar">
                <button type="submit" class="primary-button">Save</button>
                <span class="sb-note">Sub-menus (like Mail &gt; Inbox) keep their order.</span>
            </div>
        </form>

        @if ($customized)
            <form method="POST" action="{{ route('admin.sidebar.reset') }}">
                @csrf
                @method('DELETE')
                <button type="submit" class="secondary-button">Reset to standard</button>
            </form>
        @endif
    </div>

    @pushOnce('styles')
        <style>
            .tc.sb-page { display: flex; flex-direction: column; gap: 16px; max-width: 760px; }
            .tc .sb-flash { margin: 0; padding: 10px 14px; border-radius: 10px; background: var(--tc-ok-soft); color: var(--tc-ok); font-weight: 600; font-size: 13.5px; }
            .tc .sb-list { list-style: none; margin: 0; padding: 8px; display: flex; flex-direction: column; gap: 4px; }
            .tc .sb-row { display: flex; align-items: center; gap: 12px; padding: 8px 10px; border-radius: 10px; border: 1px solid var(--tc-line); background: var(--tc-surface, #fff); }
            .tc .sb-row.is-hidden .sb-name, .tc .sb-row.is-hidden .sb-icon { opacity: .45; }
            .tc .sb-row.is-dragging { opacity: .5; border-style: dashed; }
            .tc .sb-handle { cursor: grab; color: var(--tc-muted); letter-spacing: -2px; font-weight: 700; user-select: none; padding: 0 2px; }
            .tc .sb-icon { font-size: 22px; color: var(--tc-muted); width: 24px; text-align: center; }
            .tc .sb-name { flex: 1; min-width: 0; font-weight: 600; font-size: 14px; }
            .tc .sb-move { display: flex; gap: 4px; }
            .tc .sb-arrow { width: 30px; height: 30px; border-radius: 8px; border: 1px solid var(--tc-line); background: transparent; color: var(--tc-ink); cursor: pointer; font-size: 15px; line-height: 1; }
            .tc .sb-arrow:hover { background: var(--tc-band); }
            .tc .sb-arrow:disabled { opacity: .35; cursor: default; }
            .tc .sb-row .tc-toggle { flex: none; min-width: 112px; }
            .tc .sb-bar { display: flex; align-items: center; gap: 14px; flex-wrap: wrap; padding: 12px 16px 16px; border-top: 1px solid var(--tc-line); }
            .tc .sb-note { color: var(--tc-muted); font-size: 12.5px; }
        </style>
    @endPushOnce

    @pushOnce('scripts')
        <script>
            (() => {
                // Delegated on document: Vue re-renders the page when it mounts, which drops listeners bound earlier.
                const list = () => document.getElementById('sb-list');
                const arrows = () => {
                    const rows = Array.from(list()?.children || []);
                    rows.forEach((row, i) => {
                        row.querySelector('[data-move="up"]').disabled = i === 0;
                        row.querySelector('[data-move="down"]').disabled = i === rows.length - 1;
                    });
                };

                document.addEventListener('click', (event) => {
                    const button = event.target.closest('#sb-list [data-move]');
                    if (! button) return;
                    const row = button.closest('.sb-row');
                    if (button.dataset.move === 'up' && row.previousElementSibling) row.parentNode.insertBefore(row, row.previousElementSibling);
                    if (button.dataset.move === 'down' && row.nextElementSibling) row.parentNode.insertBefore(row.nextElementSibling, row);
                    arrows();
                    button.focus();
                });

                document.addEventListener('change', (event) => {
                    const box = event.target.closest('#sb-list input[type=checkbox]');
                    if (! box) return;
                    box.closest('.sb-row').classList.toggle('is-hidden', ! box.checked);
                    box.parentNode.querySelector('[data-switch-text]').textContent = box.checked ? 'Shown' : 'Hidden';
                });

                // Drag and drop (mouse); the arrows do the same on touch screens and keyboards.
                let dragged = null;
                document.addEventListener('dragstart', (event) => {
                    dragged = event.target.closest?.('#sb-list .sb-row');
                    if (! dragged) return;
                    dragged.classList.add('is-dragging');
                    event.dataTransfer.effectAllowed = 'move';
                    event.dataTransfer.setData('text/plain', dragged.dataset.key);
                });
                document.addEventListener('dragover', (event) => {
                    const over = event.target.closest?.('#sb-list .sb-row');
                    if (! dragged || ! over || over === dragged) return;
                    event.preventDefault();
                    const box = over.getBoundingClientRect();
                    over.parentNode.insertBefore(dragged, event.clientY < box.top + box.height / 2 ? over : over.nextElementSibling);
                });
                document.addEventListener('drop', (event) => { if (dragged) event.preventDefault(); });
                document.addEventListener('dragend', () => { dragged?.classList.remove('is-dragging'); dragged = null; arrows(); });

                window.addEventListener('load', () => setTimeout(arrows, 0));
            })();
        </script>
    @endPushOnce
</x-admin::layouts>
