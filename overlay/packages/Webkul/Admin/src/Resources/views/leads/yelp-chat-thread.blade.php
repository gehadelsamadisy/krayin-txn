{{-- One Yelp conversation as a chat (used by Leads > Yelp messages and the lead card).
     Data: $thread (yelp_message rows, oldest first), optional $height (CSS max-height). Customer left, us right. --}}
@pushOnce('styles')
    <style>
        /* column-reverse + newest first in the HTML: oldest at the top, and the box opens scrolled to the newest. */
        .tc .yc-thread { display: flex; flex-direction: column-reverse; gap: 10px; padding: 16px; overflow-y: auto; background: var(--tc-band); border-radius: 10px; }
        /* A row is only as wide as its bubble: customer on the left, us on the right. */
        .tc .yc-row { display: flex; flex-direction: column; align-items: flex-start; align-self: flex-start; max-width: min(75%, 520px); }
        .tc .yc-row.is-us { align-self: flex-end; align-items: flex-end; }
        .tc .yc-who { font-size: 12px; color: var(--tc-muted); margin: 0 6px 3px; }
        .tc .yc-bubble { padding: 9px 13px; border-radius: 14px; line-height: 1.45; white-space: normal; overflow-wrap: anywhere;
            background: var(--tc-panel); border: 1px solid var(--tc-line); color: var(--tc-ink); border-bottom-left-radius: 4px; }
        .tc .yc-row.is-us .yc-bubble { background: var(--tc-brand); border-color: var(--tc-brand); color: #fff; border-bottom-left-radius: 14px; border-bottom-right-radius: 4px; }
        .tc .yc-row.is-new .yc-bubble { box-shadow: 0 0 0 2px var(--tc-warn); }
        /* Only the message itself keeps its line breaks (not the indentation around it). */
        .tc .yc-text { display: block; white-space: pre-wrap; }
        .tc .yc-attach { display: inline-flex; align-items: center; gap: 6px; margin-top: 6px; font-size: 13px; text-decoration: underline; color: inherit; }
        .tc .yc-thumb { display: block; margin-top: 6px; max-width: 220px; max-height: 220px; border-radius: 8px; }
        .tc .yc-when { font-size: 11px; color: var(--tc-muted); margin: 3px 6px 0; }
        .tc .yc-empty { padding: 28px 12px; text-align: center; color: var(--tc-muted); }
        /* Replies typed in Krayin: where they are (sending, waiting for Yelp, seen in Yelp, not sent). */
        .tc .yc-state { font-size: 11px; color: var(--tc-muted); margin: 1px 6px 0; }
        .tc .yc-state.is-ok { color: var(--tc-ok); }
        .tc .yc-state.is-bad { color: var(--tc-bad); font-weight: 600; }
        /* Reply box under the chat. */
        .tc .yc-reply { display: flex; flex-direction: column; gap: 8px; margin-top: 12px; }
        .tc .yc-reply textarea { width: 100%; min-height: 70px; resize: vertical; }
        .tc .yc-reply-bar { display: flex; gap: 10px; align-items: center; justify-content: space-between; flex-wrap: wrap; }
        .tc .yc-reply-note { font-size: 12px; color: var(--tc-muted); }
        .tc .yc-reply-note.is-warn { color: var(--tc-warn); }
        /* Drag bar under a resizable thread (lead card): drag to change the height, double-click to reset. */
        .tc .yc-grip { display: flex; align-items: center; justify-content: center; height: 14px; margin-top: 2px; cursor: ns-resize; touch-action: none; user-select: none; border-radius: 6px; }
        .tc .yc-grip::before { content: ''; width: 44px; height: 4px; border-radius: 2px; background: var(--tc-line); }
        .tc .yc-grip:hover::before, .tc .yc-grip.is-dragging::before { background: var(--tc-muted); }
    </style>
@endPushOnce

@pushOnce('scripts')
    <script>
        // Resizable chat threads. Delegated from document, so it survives Vue re-rendering the page.
        // The chosen height is remembered in this browser (one value for every lead).
        (() => {
            const KEY = 'txn.yelpChat.height', MIN = 160;
            const saved = () => parseInt(localStorage.getItem(KEY) || '', 10) || null;
            const apply = (thread, px) => {
                thread.style.maxHeight = px ? 'none' : thread.dataset.ycDefault;
                thread.style.height = px ? px + 'px' : '';
            };
            const restore = () => {
                const px = saved();
                document.querySelectorAll('.yc-thread[data-yc-resizable]').forEach((t) => {
                    t.dataset.ycDefault ||= t.style.maxHeight;
                    if (px) apply(t, px);
                });
            };

            document.addEventListener('pointerdown', (e) => {
                const grip = e.target.closest('.yc-grip');
                const thread = grip && grip.previousElementSibling;
                if (! thread || ! thread.matches('.yc-thread[data-yc-resizable]')) return;

                e.preventDefault();
                thread.dataset.ycDefault ||= thread.style.maxHeight;
                const startY = e.clientY, startH = thread.getBoundingClientRect().height;
                let px = startH;
                grip.classList.add('is-dragging');
                grip.setPointerCapture(e.pointerId);

                const move = (ev) => { px = Math.max(MIN, Math.round(startH + ev.clientY - startY)); apply(thread, px); };
                const up = () => {
                    grip.classList.remove('is-dragging');
                    grip.removeEventListener('pointermove', move);
                    grip.removeEventListener('pointerup', up);
                    grip.removeEventListener('pointercancel', up);
                    localStorage.setItem(KEY, String(px));
                };
                grip.addEventListener('pointermove', move);
                grip.addEventListener('pointerup', up);
                grip.addEventListener('pointercancel', up);
            });

            document.addEventListener('dblclick', (e) => {
                const grip = e.target.closest('.yc-grip');
                const thread = grip && grip.previousElementSibling;
                if (! thread || ! thread.matches('.yc-thread[data-yc-resizable]')) return;
                localStorage.removeItem(KEY);
                apply(thread, null);
            });

            if (document.readyState === 'complete') { setTimeout(restore, 0); } else { window.addEventListener('load', () => setTimeout(restore, 0)); }
        })();
    </script>
@endPushOnce

@php $tzLabel = \Webkul\Admin\Support\Contact\TxnSettings::timezoneLabel(); @endphp

<div class="yc-thread{{ ! empty($fit) ? ' txn-fit-grow' : '' }}" style="max-height: {{ $height ?? '520px' }};"@if (empty($fit)) data-yc-resizable @endif>
    @forelse ($thread->reverse() as $m)
        @php
            $us = \Webkul\Admin\Support\Contact\YelpMessageStore::fromBusiness($m->user_type);
            $when = \Webkul\Admin\Support\Contact\YelpMessageStore::localTime($m->sent_at ?? $m->received_at);
            $isImage = $m->attachment_url && preg_match('~\.(jpe?g|png|gif|webp)(\?|$)~i', $m->attachment_url);
        @endphp
        <div class="yc-row {{ $us ? 'is-us' : '' }} {{ ! $us && ! $m->read_at ? 'is-new' : '' }}">
            <span class="yc-who">{{ $us ? 'Us'.($m->user_name ? ' ('.$m->user_name.')' : '') : ($m->user_name ?: 'Customer') }}</span>
            <div class="yc-bubble">
                @if ($m->text)<span class="yc-text">{{ $m->text }}</span>@endif
                @if ($m->attachment_url)
                    @if ($isImage)
                        <a href="{{ $m->attachment_url }}" target="_blank" rel="noopener noreferrer"><img class="yc-thumb" src="{{ $m->attachment_url }}" alt="{{ $m->attachment_text ?: 'Attachment' }}" loading="lazy" referrerpolicy="no-referrer"></a>
                    @endif
                    <a class="yc-attach" href="{{ $m->attachment_url }}" target="_blank" rel="noopener noreferrer">📎 {{ $m->attachment_text ?: 'Open attachment' }}</a>
                @endif
            </div>
            <span class="yc-when" title="{{ $tzLabel }}">{{ $when?->format('D M j, g:i A') }}</span>
            @if ($us && ($reply = \Webkul\Admin\Support\Contact\YelpMessageStore::reply($m)))
                @php
                    $status = $reply['status'] ?? 'sending';
                    $age = $m->received_at ? \Carbon\CarbonImmutable::parse($m->received_at, 'UTC')->diffInMinutes(now('UTC')) : 0;
                @endphp
                <span class="yc-state {{ $status === 'failed' || ($status === 'sending' && $age >= 5) ? 'is-bad' : ($status === 'confirmed' ? 'is-ok' : '') }}">
                    @if ($status === 'confirmed')
                        ✓ Seen in Yelp · typed in Krayin
                    @elseif ($status === 'failed')
                        Not sent: {{ mb_strimwidth((string) ($reply['error'] ?? 'unknown error'), 0, 160, '…') }}
                    @elseif ($status === 'sending' && $age >= 5)
                        Not sent: Krayin stopped while sending
                    @elseif ($status === 'sending')
                        Sending…
                    @elseif ($age >= 30)
                        Sent to Zapier, not seen in Yelp yet: check the reply Zap's history
                    @else
                        Sent to Zapier · waiting for Yelp
                    @endif
                </span>
            @endif
        </div>
    @empty
        <div class="yc-empty">No messages in this conversation yet.</div>
    @endforelse
</div>
@if (empty($fit))
    <div class="yc-grip" title="Drag to resize · double-click to reset"></div>
@endif
