{{-- Leads list header (hook admin.leads.index.header.right.before, AppServiceProvider), next to "Create Lead":
     small tab links to the TXN lead pages (Waiting, Yelp messages, Scheduled, Event log) and one
     "Import" menu holding "Import leads (CSV)", "Import from lead database" and "Check new leads".
     Styles: scoped .lt block below (Krayin's Tailwind is precompiled). --}}
@if (bouncer()->hasPermission('leads.edit'))
    @php
        $yelpUnread = bouncer()->hasPermission('yelp_messages') && \Webkul\Admin\Support\Contact\ServiceHealth::hasKey('msg_db')
            ? app(\Webkul\Admin\Support\Contact\YelpMessageStore::class)->unreadCount() : 0;
        $tabs = array_filter([
            bouncer()->hasPermission('leads.find') ? ['Find & export', route('admin.leads.find'), 'Search leads by any field (ZIP, city, stage, …), export them or add their emails to a bulk list', 0] : null,
            bouncer()->hasPermission('leads.waiting') ? ['Waiting', route('admin.leads.waiting'), 'Customers sent a booking link who haven\'t booked yet', 0] : null,
            bouncer()->hasPermission('yelp_messages') ? ['Yelp messages', route('admin.leads.yelp_messages', $yelpUnread ? ['show' => 'unread'] : []), 'Yelp chats saved from Zapier: the customer\'s messages and ours', $yelpUnread] : null,
            bouncer()->hasPermission('leads.scheduled') ? ['Scheduled', route('admin.leads.scheduled'), 'Follow-ups planned with their exact times: cancel, send now or move', 0] : null,
            bouncer()->hasPermission('leads.event_log') ? ['Event log', route('admin.leads.event_log'), 'Every step of the pipeline: leads checked, links sent, bookings received', 0] : null,
        ]);
    @endphp

    {{-- The header spreads its children apart; the auto margin keeps these next to "Create Lead". --}}
    <div class="lt">
        @if ($tabs)
            <nav class="lt-tabs" aria-label="Lead pages">
                @foreach ($tabs as [$label, $url, $title, $count])
                    <a href="{{ $url }}" class="lt-tab" title="{{ $title }}">
                        {{ $label }}@if ($count)<span class="lt-badge">{{ $count }}</span>@endif
                    </a>
                @endforeach
            </nav>
        @endif

        <details class="lt-menu" id="txn-lead-tools">
            <summary class="lt-menu-btn" title="Bring leads in and check them">
                Import
                <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
            </summary>

            <div class="lt-menu-list" role="menu">
                {{-- Clicking the label opens the browser's file window; choosing a file shows the
                     "Importing leads" panel and submits the form (script below). --}}
                <form id="txn-lead-import-form" method="POST" action="{{ route('admin.leads.import_csv') }}" enctype="multipart/form-data">
                    @csrf
                    <label class="lt-item" for="txn-lead-csv" role="menuitem">
                        <strong>Import leads (CSV)</strong>
                        <span>A Yelp / Angi lead file. Existing leads are updated, never duplicated.</span>
                    </label>
                    <input type="file" id="txn-lead-csv" name="file" accept=".csv,text/csv" style="display: none;">
                </form>

                <form method="POST" action="{{ route('admin.leads.import_db') }}">
                    @csrf
                    <button type="submit" class="lt-item" role="menuitem">
                        <strong>Import from lead database</strong>
                        <span>Yelp / Angi leads received in the last 48 hours.</span>
                    </button>
                </form>

                <form method="POST" action="{{ route('admin.leads.triage_new') }}">
                    @csrf
                    <button type="submit" class="lt-item" role="menuitem">
                        <strong>Check new leads</strong>
                        <span>Clean, classify and locate every lead in Raw Lead and Needs Review.</span>
                    </button>
                </form>
            </div>
        </details>
    </div>

    @pushOnce('styles')
        <style>
            .lt { margin-left: auto; margin-right: 12px; display: flex; align-items: center; gap: 10px; flex-wrap: wrap; justify-content: flex-end; }
            .lt-tabs { display: inline-flex; align-items: center; gap: 2px; padding: 3px; border-radius: 10px; background: #f3f4f6; }
            .lt-tab { display: inline-flex; align-items: center; gap: 6px; padding: 6px 12px; border-radius: 8px; color: #374151; font-size: 13.5px; font-weight: 600; white-space: nowrap; text-decoration: none; transition: background .15s, color .15s; }
            .lt-tab:hover { background: #fff; color: #0e90d9; box-shadow: 0 1px 2px rgba(16, 24, 40, .1); }
            .lt-badge { min-width: 20px; padding: 0 6px; border-radius: 999px; background: #0e90d9; color: #fff; font-size: 11.5px; font-weight: 700; line-height: 18px; text-align: center; }
            .lt-menu { position: relative; }
            .lt-menu-btn { display: inline-flex; align-items: center; gap: 6px; padding: 7px 12px; border: 1px solid #d1d5db; border-radius: 8px; background: #fff; color: #374151; font-size: 13.5px; font-weight: 600; cursor: pointer; list-style: none; user-select: none; white-space: nowrap; }
            .lt-menu-btn::-webkit-details-marker { display: none; }
            .lt-menu-btn:hover, .lt-menu[open] .lt-menu-btn { border-color: #0e90d9; color: #0e90d9; }
            .lt-menu[open] .lt-menu-btn svg { transform: rotate(180deg); }
            .lt-menu-list { position: absolute; right: 0; top: calc(100% + 6px); z-index: 10030; width: 300px; padding: 6px; border: 1px solid #e5e7eb; border-radius: 12px; background: #fff; box-shadow: 0 12px 32px rgba(16, 24, 40, .16); }
            .lt-item { display: flex; flex-direction: column; gap: 2px; width: 100%; padding: 9px 10px; border: 0; border-radius: 8px; background: transparent; color: #1f2937; text-align: left; cursor: pointer; }
            .lt-item:hover, .lt-item:focus-visible { background: #e3f2fb; outline: none; }
            .lt-item strong { font-size: 13.5px; font-weight: 600; }
            .lt-item span { color: #6b7280; font-size: 12px; line-height: 1.4; }
            .dark .lt-tabs { background: #111827; }
            .dark .lt-tab { color: #d1d5db; }
            .dark .lt-tab:hover { background: #030712; color: #38bdf8; }
            .dark .lt-menu-btn { background: #111827; border-color: #374151; color: #d1d5db; }
            .dark .lt-menu-list { background: #111827; border-color: #1f2937; }
            .dark .lt-item { color: #e5e7eb; }
            .dark .lt-item:hover { background: #0f2c40; }
            .dark .lt-item span { color: #9ca3af; }
            @media (max-width: 1280px) { .lt-tab { padding: 6px 9px; font-size: 13px; } }
        </style>
    @endPushOnce

    {{-- Plain script outside Vue (same pattern as the worker pages). The panel is added to <body>,
         outside the Vue app, and stays until the import's response replaces the page. The server
         sends no progress while it works, so the bar is an estimate from the elapsed time: it slows
         down near the end and never claims to be done. --}}
    @pushOnce('scripts')
        <script>
            (() => {
                const panelHtml = `
                    <div style="position: fixed; inset: 0; z-index: 10050; display: flex; align-items: center; justify-content: center;
                                background: rgba(17, 24, 39, 0.45);">
                        <div role="status" aria-live="polite" style="width: min(440px, calc(100vw - 32px)); padding: 20px 22px; border-radius: 10px;
                                    background: #fff; color: #1f2937; box-shadow: 0 20px 45px rgba(0,0,0,.25); font-size: 14px; line-height: 1.5;">
                            <div style="font-size: 16px; font-weight: 600;">Importing leads…</div>
                            <div data-file style="margin-top: 2px; color: #4b5563; overflow-wrap: anywhere;"></div>
                            <div style="margin-top: 14px; height: 8px; border-radius: 999px; background: #e5e7eb; overflow: hidden;">
                                <div data-bar style="height: 100%; width: 3%; border-radius: 999px; background: #0E90D9; transition: width .4s ease;"></div>
                            </div>
                            <div style="margin-top: 10px; display: flex; justify-content: space-between; gap: 12px; color: #4b5563;">
                                <span data-step>Uploading the file</span>
                                <span data-time style="font-variant-numeric: tabular-nums;">0:00</span>
                            </div>
                            <div style="margin-top: 10px; font-size: 13px; color: #6b7280;">
                                New and changed leads also get the lead check, which can take a few minutes for a big file.
                                Keep this page open; the result appears when it's done.
                            </div>
                        </div>
                    </div>`;

                const showPanel = (fileName) => {
                    const panel = document.createElement('div');
                    panel.innerHTML = panelHtml;
                    panel.querySelector('[data-file]').textContent = fileName;
                    document.body.appendChild(panel);

                    const bar = panel.querySelector('[data-bar]');
                    const step = panel.querySelector('[data-step]');
                    const time = panel.querySelector('[data-time]');
                    const started = Date.now();

                    setInterval(() => {
                        const seconds = (Date.now() - started) / 1000;
                        // Fast at first, then slower: about 60% after 30 s, never past 95%.
                        bar.style.width = (3 + 92 * (1 - Math.exp(-seconds / 33))).toFixed(1) + '%';
                        step.textContent = seconds < 2 ? 'Uploading the file' : 'Saving leads and running the lead check';
                        time.textContent = Math.floor(seconds / 60) + ':' + String(Math.floor(seconds % 60)).padStart(2, '0');
                    }, 250);
                };

                // The Import menu closes on a click outside it, or once an item is chosen.
                document.addEventListener('click', (event) => {
                    const menu = document.getElementById('txn-lead-tools');

                    if (menu && menu.open && (! menu.contains(event.target) || event.target.closest('.lt-item'))) {
                        if (! event.target.closest('label.lt-item')) {
                            menu.open = false;
                        }
                    }
                });

                document.addEventListener('change', (event) => {
                    const input = event.target;

                    if (! (input instanceof HTMLInputElement) || input.id !== 'txn-lead-csv' || ! input.files.length) {
                        return;
                    }

                    showPanel(input.files[0].name);
                    input.form.submit();
                });
            })();
        </script>
    @endPushOnce
@endif
