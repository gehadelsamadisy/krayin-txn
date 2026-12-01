{{-- My work > Chat (MyWorkController::chat): the worker's one conversation with the office.
     New messages appear without a reload (server-sent events -> the page fetches itself and swaps #mw-messages). --}}
@extends('admin::portal.layout')

@section('title', 'Chat with the office')

@section('content')
    @include('admin::partials.fit-screen')
    @php
        $at = fn ($value) => $value ? \Carbon\Carbon::parse($value)->setTimezone(config('slot_finder.timezone'))->format('M j, g:i A') : '';
    @endphp

    <div class="mw-page" id="mw-chat-page" data-stream-url="{{ $live ? route('admin.my_work.chat.stream') : '' }}">
        <div class="mw-head">
            <div class="mw-head-text">
                <h1 class="mw-title">Chat with the office</h1>
                <p class="mw-summary">Running late, a problem at a house, a question? The office gets it by email right away and answers here.</p>
            </div>
        </div>

        <section class="mw-panel mw-section txn-fit is-column" data-fit-mobile>
            <div class="mw-chat txn-fit-grow" id="mw-messages" aria-live="polite" data-fit-bottom>
                @forelse ($messages as $msg)
                    @php $mine = $msg->sender === 'worker'; @endphp
                    <div @class(['mw-msg', 'is-me' => $mine, 'is-office' => ! $mine, 'is-problem' => $msg->kind === 'problem', 'is-resolved' => $msg->kind === 'resolved'])>
                        <small>{{ $mine ? 'You' : $msg->sender_name }}, {{ $at($msg->created_at) }}</small><span class="mw-msg-body">{{ $msg->body }}</span>
                        @if ($msg->activity_id)
                            <a href="{{ route('admin.my_work.visits.show', $msg->activity_id) }}" class="mw-msg-link">Open the visit</a>
                        @endif
                    </div>
                @empty
                    <p class="mw-sub" style="margin: 0;">No messages yet. Write below.</p>
                @endforelse
            </div>

            <form method="POST" action="{{ route('admin.my_work.chat.send') }}" id="mw-chat-form" style="display: flex; flex-direction: column; gap: 10px;">
                @csrf
                <label for="chat-body" class="sr-only">Message to the office</label>
                <textarea id="chat-body" name="body" maxlength="2000" required class="mw-textarea" style="min-height: 72px;" placeholder="Message to the office">{{ old('body') }}</textarea>
                @error('body') <p class="mw-error" role="alert">{{ $message }}</p> @enderror
                <button type="submit" class="mw-btn is-primary">Send</button>
            </form>
        </section>
    </div>
@endsection

@push('scripts')
    <script>
        (() => {
            const root = document.getElementById('mw-chat-page');
            if (! root) return;

            // Newest message in view: inside the chat box once it fits the screen, else the page bottom.
            const scrollDown = () => { const box = document.getElementById('mw-messages'); if (box && box.closest('.is-fitted')) { box.scrollTop = box.scrollHeight; } else { window.scrollTo({ top: document.body.scrollHeight }); } };
            scrollDown();

            // Fetch this page and swap in the messages (a half-typed message stays).
            let busy = false, again = false;
            const reload = async () => {
                if (busy) { again = true; return; }
                busy = true;
                try {
                    const response = await fetch(window.location.href, { headers: { 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
                    if (response.ok) {
                        const page = new DOMParser().parseFromString(await response.text(), 'text/html');
                        const fresh = page.getElementById('mw-messages');
                        if (fresh) document.getElementById('mw-messages').replaceWith(fresh);
                        const count = document.getElementById('mw-chat-count');
                        if (count) { count.textContent = '0'; count.hidden = true; }
                        scrollDown();
                    }
                } catch (error) {}
                busy = false;
                if (again) { again = false; reload(); }
            };

            // Send without leaving the page.
            const form = document.getElementById('mw-chat-form');
            form.addEventListener('submit', async (event) => {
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

            let source = null, version = null;
            const open = () => {
                if (source) return;
                source = new EventSource(url, { withCredentials: true });
                source.addEventListener('ready', (event) => {
                    const now = JSON.parse(event.data).version;
                    if (version !== null && now !== version) reload();
                    version = now;
                });
                source.addEventListener('update', (event) => { version = JSON.parse(event.data).version; reload(); });
            };
            const close = () => { if (source) { source.close(); source = null; } };
            document.addEventListener('visibilitychange', () => (document.hidden ? close() : open()));
            open();
        })();
    </script>
@endpush
