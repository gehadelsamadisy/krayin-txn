{{-- Workers chat (WorkersChatController): workers on the left, the chosen worker's conversation on the right.
     New messages appear without a reload (server-sent events -> the page fetches itself and swaps #wc-list and #wc-thread).
     Styles: settings/txn/partials/tc-styles (.tc) + the scoped .wc block below. --}}
<x-admin::layouts>
    <x-slot:title>
        Workers chat
    </x-slot>

    @include('admin::settings.txn.partials.tc-styles')
    @include('admin::partials.fit-screen')

    @php
        $tz = config('slot_finder.timezone');
        $at = fn ($value) => $value ? \Carbon\Carbon::parse($value)->setTimezone($tz)->format('M j, g:i A') : '';
        $unreadTotal = $conversations->sum('unread');
    @endphp

    <div class="tc wc-page" id="wc-page" data-stream-url="{{ $live ? route('admin.workers_chat.stream') : '' }}" data-unread="{{ $unreadTotal }}" v-pre>
        <div class="tc-top">
            <span class="tc-top-icon">@include('admin::settings.txn.partials.icon', ['name' => 'message', 'size' => 22])</span>
            <div class="tc-top-text">
                <span class="tc-crumb">Contacts</span>
                <h1>Workers chat</h1>
                <p>One conversation with each worker. They write from My work; your answer reaches them by text.</p>
            </div>
            @if ($live)
                <span class="wc-live is-off" id="wc-live">● Connecting…</span>
            @endif
        </div>

        @if (session('success'))
            <p class="wc-flash" role="status">{{ session('success') }}</p>
        @endif

        <div class="wc-grid txn-fit">
            <nav class="tc-card is-plain wc-list txn-fit-grow" id="wc-list" aria-label="Workers">
                @forelse ($conversations as $row)
                    @php $w = $row['worker']; @endphp
                    <a href="{{ route('admin.workers_chat.index', ['worker' => $w->id]) }}" @class(['wc-person', 'is-chosen' => $chosen && $chosen->id === $w->id]) @if ($chosen && $chosen->id === $w->id) aria-current="true" @endif>
                        <span class="wc-avatar" style="{{ $w->calendar_color ? "background: {$w->calendar_color};" : '' }}">{{ mb_strtoupper(mb_substr($w->name, 0, 1)) }}</span>
                        <span class="wc-person-text">
                            <strong>{{ $w->name }}</strong>
                            <small>{{ $row['last'] ? \Illuminate\Support\Str::limit(($row['last']->sender === 'admin' ? 'You: ' : '').$row['last']->body, 60) : 'No messages yet' }}</small>
                        </span>
                        <span class="wc-person-side">
                            @if ($row['problems'])
                                <span class="wc-tag is-warn" title="Visits this worker couldn't finish">{{ $row['problems'] }} can't finish</span>
                            @endif
                            @if ($row['unread'])
                                <span class="wc-count">{{ $row['unread'] }}</span>
                            @endif
                        </span>
                    </a>
                @empty
                    <p class="wc-empty">No workers yet. Register workers on Contacts &gt; Workers.</p>
                @endforelse
            </nav>

            <section class="tc-card is-plain wc-thread" id="wc-thread" aria-label="Conversation">
                @if ($chosen)
                    <header class="wc-thread-head">
                        <strong>{{ $chosen->name }}</strong>
                        <span>{{ $chosen->phone ?: 'No phone: answers can\'t be texted' }}</span>
                    </header>

                    <div class="wc-messages txn-fit-grow" id="wc-messages" data-fit-bottom>
                        @forelse ($messages as $msg)
                            <div @class(['wc-msg', 'is-worker' => $msg->sender === 'worker', 'is-problem' => $msg->kind === 'problem', 'is-resolved' => $msg->kind === 'resolved'])>
                                <small>{{ $msg->sender_name }}, {{ $at($msg->created_at) }}</small><span class="wc-body">{{ $msg->body }}</span>
                                @if ($msg->activity_id)
                                    <a href="{{ route('admin.appointments.show', $msg->activity_id) }}">Open the visit</a>
                                @endif
                            </div>
                        @empty
                            <p class="wc-empty">No messages with {{ $chosen->name }} yet. Write below: they get a text with a link to their chat.</p>
                        @endforelse
                    </div>

                    <form method="POST" action="{{ route('admin.workers_chat.send', $chosen->id) }}" class="wc-reply" id="wc-reply">
                        @csrf
                        <label for="wc-body" class="sr-only">Message to {{ $chosen->name }}</label>
                        <textarea id="wc-body" name="body" maxlength="2000" required rows="2" class="tc-input" placeholder="Message to {{ $chosen->name }}">{{ old('body') }}</textarea>
                        @error('body') <p class="wc-error" role="alert">{{ $message }}</p> @enderror
                        <button type="submit" class="primary-button">Send</button>
                    </form>
                @else
                    <p class="wc-empty">Choose a worker on the left.</p>
                @endif
            </section>
        </div>
    </div>

    @pushOnce('styles')
        <style>
            .tc.wc-page { display: flex; flex-direction: column; gap: 16px; }
            .tc .wc-live { margin-left: auto; font-size: 12px; font-weight: 600; color: var(--tc-ok); white-space: nowrap; }
            .tc .wc-live.is-off { color: var(--tc-muted); }
            .tc .wc-flash { margin: 0; padding: 10px 14px; border-radius: 10px; background: var(--tc-ok-soft); color: var(--tc-ok); font-weight: 600; font-size: 13.5px; }
            .tc .wc-grid { display: grid; grid-template-columns: minmax(240px, 320px) minmax(0, 1fr); gap: 16px; align-items: start; }
            .tc .wc-list { padding: 6px; display: flex; flex-direction: column; gap: 2px; max-height: 72vh; overflow: auto; }
            .tc .wc-person { display: flex; align-items: center; gap: 10px; padding: 10px; border-radius: 10px; color: var(--tc-ink); text-decoration: none; }
            .tc .wc-person:hover { background: var(--tc-band); }
            .tc .wc-person.is-chosen { background: var(--tc-brand-soft); }
            .tc .wc-avatar { flex: none; width: 34px; height: 34px; border-radius: 50%; display: grid; place-items: center; background: var(--tc-brand); color: #fff; font-weight: 700; }
            .tc .wc-person-text { min-width: 0; flex: 1; display: flex; flex-direction: column; }
            .tc .wc-person-text strong { font-size: 14px; }
            .tc .wc-person-text small { color: var(--tc-muted); font-size: 12px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
            .tc .wc-person-side { display: flex; flex-direction: column; align-items: flex-end; gap: 4px; }
            .tc .wc-count { min-width: 20px; height: 20px; padding: 0 6px; border-radius: 999px; background: #d1453b; color: #fff; font-size: 12px; font-weight: 700; line-height: 20px; text-align: center; }
            .tc .wc-tag { padding: 1px 8px; border-radius: 999px; font-size: 11px; font-weight: 600; white-space: nowrap; }
            .tc .wc-tag.is-warn { background: var(--tc-warn-soft); color: var(--tc-warn); }
            .tc .wc-thread { display: flex; flex-direction: column; min-height: 420px; }
            .tc .wc-thread-head { display: flex; flex-direction: column; gap: 2px; padding: 14px 16px; border-bottom: 1px solid var(--tc-line); }
            .tc .wc-thread-head span { color: var(--tc-muted); font-size: 12px; }
            .tc .wc-messages { flex: 1; display: flex; flex-direction: column; gap: 10px; padding: 16px; max-height: 58vh; overflow: auto; }
            .tc .wc-msg { max-width: 78%; align-self: flex-end; padding: 9px 12px; border-radius: 12px; border-bottom-right-radius: 4px; background: var(--tc-brand-soft); overflow-wrap: anywhere; font-size: 14px; }
            .tc .wc-msg small { display: block; color: var(--tc-muted); font-size: 11.5px; margin-bottom: 2px; }
            .tc .wc-body { display: block; white-space: pre-line; }
            .tc .wc-msg a { display: inline-block; margin-top: 4px; color: var(--tc-brand); font-weight: 600; font-size: 13px; }
            .tc .wc-msg.is-worker { align-self: flex-start; background: var(--tc-band); border-bottom-right-radius: 12px; border-bottom-left-radius: 4px; }
            .tc .wc-msg.is-problem { background: var(--tc-warn-soft); border: 1px solid var(--tc-warn); }
            .tc .wc-msg.is-resolved { align-self: center; background: var(--tc-ok-soft); color: var(--tc-ok); text-align: center; }
            .tc .wc-reply { flex: none; display: flex; flex-direction: column; gap: 8px; align-items: flex-end; padding: 12px 16px 16px; border-top: 1px solid var(--tc-line); }
            .tc .wc-reply textarea { width: 100%; }
            .tc .wc-error { margin: 0; color: var(--tc-bad); font-size: 13px; }
            .tc .wc-empty { margin: 0; padding: 16px; color: var(--tc-muted); font-size: 13px; }
            .tc .sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); }
            @media (max-width: 860px) { .tc .wc-grid { grid-template-columns: 1fr; } }
        </style>
    @endPushOnce

    @pushOnce('scripts')
        <script>
            (() => {
                const start = () => {
                    const root = document.getElementById('wc-page');
                    if (! root) return;

                    const scrollDown = () => { const box = document.getElementById('wc-messages'); if (box) box.scrollTop = box.scrollHeight; };
                    const badge = () => { if (window.txnWorkersChatBadge) window.txnWorkersChatBadge(document.getElementById('wc-page')?.dataset.unread || 0); };
                    scrollDown();
                    badge();

                    // Fetch this page and swap in the list and the conversation (keeps a half-typed message).
                    let busy = false, again = false;
                    const reload = async () => {
                        if (busy) { again = true; return; }
                        busy = true;
                        try {
                            const response = await fetch(window.location.href, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
                            if (response.ok) {
                                const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                                const freshList = page.getElementById('wc-list');
                                const freshMessages = page.getElementById('wc-messages');
                                if (freshList) document.getElementById('wc-list')?.replaceWith(freshList);
                                if (freshMessages) document.getElementById('wc-messages')?.replaceWith(freshMessages);
                                const freshRoot = page.getElementById('wc-page');
                                if (freshRoot) root.dataset.unread = freshRoot.dataset.unread;
                                scrollDown();
                                badge();
                            }
                        } catch (error) {}
                        busy = false;
                        if (again) { again = false; reload(); }
                    };

                    // Send without leaving the page.
                    document.addEventListener('submit', async (event) => {
                        const form = event.target;
                        if (form.id !== 'wc-reply') return;
                        event.preventDefault();
                        const button = form.querySelector('button[type=submit]');
                        button.disabled = true;
                        try {
                            const response = await fetch(form.action, { method: 'POST', body: new FormData(form), headers: { 'X-Requested-With': 'XMLHttpRequest', Accept: 'application/json' }, credentials: 'same-origin' });
                            if (response.ok) {
                                form.querySelector('textarea').value = '';
                                await reload();
                            } else {
                                form.submit();
                            }
                        } catch (error) {
                            form.submit();
                        }
                        button.disabled = false;
                    });

                    const url = root.dataset.streamUrl;
                    if (! url || ! window.EventSource) return;

                    const live = document.getElementById('wc-live');
                    const show = (on) => { if (live) { live.className = on ? 'wc-live' : 'wc-live is-off'; live.textContent = on ? '● Live' : '● Connecting…'; } };
                    let source = null, version = null;
                    const open = () => {
                        if (source) return;
                        source = new EventSource(url, { withCredentials: true });
                        source.addEventListener('ready', (event) => {
                            const now = JSON.parse(event.data).version;
                            show(true);
                            if (version !== null && now !== version) reload();
                            version = now;
                        });
                        source.addEventListener('update', (event) => { version = JSON.parse(event.data).version; reload(); });
                        source.onerror = () => show(false);
                    };
                    const close = () => { if (source) { source.close(); source = null; } };
                    document.addEventListener('visibilitychange', () => (document.hidden ? close() : open()));
                    open();
                };

                // Vue re-renders the page content when it mounts on "load"; start after that.
                window.addEventListener('load', () => setTimeout(start, 0));
            })();
        </script>
    @endPushOnce
</x-admin::layouts>
