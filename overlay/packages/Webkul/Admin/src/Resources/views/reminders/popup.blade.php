{{-- Reminder popups on every admin page for office staff (included by components/layouts/index).
     Every 15 seconds (and when the tab comes back) it asks reminders.ringing, which rings what is due;
     each ringing reminder shows as a card bottom-right with Snooze (−/+, 10 min to start), Done and
     Open. A short chime plays once per ring (Sound on the Reminders page, remembered per browser).
     Also handles the snooze steppers and the Sound button on the Reminders page itself.
     Plain script outside Vue; cards are added to <body>, values set as text. --}}
@if (\Webkul\Admin\Support\Reminders\Reminders::ready())
<style>
    #rmp-stack { position: fixed; right: 20px; bottom: 20px; z-index: 10060; display: flex; flex-direction: column-reverse; gap: 12px; width: min(380px, calc(100vw - 32px)); pointer-events: none; }
    .rmp-card { pointer-events: auto; position: relative; overflow: hidden; border-radius: 16px; background: #fff; color: #1c2b39; box-shadow: 0 18px 50px rgba(16, 24, 40, .22), 0 2px 6px rgba(16, 24, 40, .08); border: 1px solid #e3e8ee; animation: rmp-in .35s cubic-bezier(.2, .9, .3, 1.2); font: 14px/1.45 system-ui, -apple-system, "Segoe UI", sans-serif; }
    .dark .rmp-card { background: #111827; color: #e6ebf0; border-color: #243041; }
    .rmp-band { display: flex; align-items: center; gap: 12px; padding: 14px 16px 12px; background: #0e90d9; color: #fff; }
    .rmp-icon { flex: 0 0 auto; display: grid; place-items: center; width: 40px; height: 40px; border-radius: 50%; background: rgba(255, 255, 255, .2); }
    .rmp-icon svg { transform-origin: 50% 15%; animation: rmp-ring 1.8s ease-in-out infinite; }
    .rmp-head { flex: 1 1 auto; min-width: 0; }
    .rmp-kicker { display: block; font-size: 12px; font-weight: 600; opacity: .9; }
    .rmp-title { display: block; margin-top: 1px; font-size: 16px; font-weight: 700; line-height: 1.3; overflow-wrap: anywhere; }
    .rmp-close { flex: 0 0 auto; align-self: flex-start; width: 30px; height: 30px; border: 0; border-radius: 8px; background: transparent; color: #fff; font-size: 20px; line-height: 1; cursor: pointer; opacity: .85; }
    .rmp-close:hover { background: rgba(255, 255, 255, .2); opacity: 1; }
    .rmp-body { padding: 12px 16px 0; }
    .rmp-note { margin: 0 0 10px; font-size: 14px; white-space: pre-line; max-height: 7.5em; overflow: auto; }
    .rmp-meta { display: flex; flex-wrap: wrap; gap: 6px; margin-bottom: 12px; }
    .rmp-meta:empty { display: none; }
    .rmp-chip { display: inline-flex; align-items: center; gap: 5px; padding: 3px 9px; border-radius: 999px; background: #eef4f9; color: #5f6f7f; font-size: 12px; font-weight: 600; text-decoration: none; }
    .dark .rmp-chip { background: #161f2e; color: #9aa8b5; }
    a.rmp-chip { background: #e3f2fb; color: #0e90d9; }
    .dark a.rmp-chip { background: #0f2c40; color: #38a9e8; }
    .rmp-foot { display: flex; align-items: center; gap: 8px; padding: 0 16px 16px; flex-wrap: wrap; }
    .rmp-done { margin-left: auto; min-height: 40px; padding: 0 20px; border: 0; border-radius: 10px; background: #0e90d9; color: #fff; font-weight: 700; font-size: 14px; cursor: pointer; }
    .rmp-done:hover { filter: brightness(1.07); }
    .rmp-more { pointer-events: auto; align-self: flex-end; padding: 8px 14px; border-radius: 999px; background: #1c2b39; color: #fff; font: 600 13px/1 system-ui, sans-serif; text-decoration: none; box-shadow: 0 8px 20px rgba(16, 24, 40, .2); }

    /* The snooze stepper (popup, and the Reminders page). */
    .rmp-snooze { display: inline-flex; align-items: center; gap: 2px; padding: 3px; border-radius: 11px; background: #f1f4f7; border: 1px solid #e3e8ee; }
    .dark .rmp-snooze { background: #161f2e; border-color: #243041; }
    .rmp-step { width: 34px; height: 34px; border: 0; border-radius: 8px; background: transparent; color: #1c2b39; font-size: 20px; font-weight: 600; line-height: 1; cursor: pointer; }
    .dark .rmp-step { color: #e6ebf0; }
    .rmp-step:hover:not(:disabled) { background: #fff; box-shadow: 0 1px 2px rgba(16, 24, 40, .12); }
    .dark .rmp-step:hover:not(:disabled) { background: #0b1220; }
    .rmp-step:disabled { opacity: .35; cursor: default; }
    .rmp-snooze-label { min-width: 62px; text-align: center; font-weight: 700; font-size: 13.5px; font-variant-numeric: tabular-nums; }
    .rmp-snooze-go { min-height: 34px; padding: 0 12px; border: 0; border-radius: 8px; background: #fff; color: #0e90d9; font-weight: 700; font-size: 13px; cursor: pointer; box-shadow: 0 1px 2px rgba(16, 24, 40, .12); }
    .dark .rmp-snooze-go { background: #0b1220; color: #38a9e8; }
    .rmp-snooze.is-light { background: rgba(255, 255, 255, .16); border-color: rgba(255, 255, 255, .28); color: #fff; }
    .rmp-snooze.is-light .rmp-step { color: #fff; }
    .rmp-snooze.is-light .rmp-step:hover:not(:disabled) { background: rgba(255, 255, 255, .2); box-shadow: none; }
    .rmp-snooze.is-light .rmp-snooze-go { background: rgba(255, 255, 255, .95); color: #1c2b39; }
    .rmp-card button:focus-visible, .rmp-snooze button:focus-visible { outline: 2px solid #0e90d9; outline-offset: 2px; }

    /* Top-bar button. */
    .txn-rem { position: relative; display: flex; }
    .txn-rem-count { position: absolute; top: -2px; right: -4px; min-width: 18px; height: 18px; padding: 0 5px; border-radius: 999px; background: #c2410c; color: #fff; font: 700 11px/18px system-ui, sans-serif; text-align: center; }
    .txn-rem.is-ringing svg { animation: rmp-ring 1.8s ease-in-out infinite; transform-origin: 50% 15%; }

    @keyframes rmp-in { from { opacity: 0; transform: translateY(16px) scale(.97); } to { opacity: 1; transform: none; } }
    @keyframes rmp-ring { 0%, 55%, 100% { transform: rotate(0); } 10%, 30% { transform: rotate(-14deg); } 20%, 40% { transform: rotate(14deg); } }
    @media (max-width: 520px) { #rmp-stack { right: 16px; bottom: 16px; } }
    @media (prefers-reduced-motion: reduce) { .rmp-card { animation: none; } .rmp-icon svg, .txn-rem.is-ringing svg { animation: none; } }
</style>
<script>
    (() => {
        const URL_RINGING = @json(route('admin.reminders.ringing'));
        const URL_ACT = @json(route('admin.reminders.act', ['id' => 0])); // ".../reminders/0/act": the 0 becomes the id
        const URL_PAGE = @json(route('admin.reminders.index'));
        const TOKEN = @json(csrf_token());
        const STEPS = @json(\Webkul\Admin\Support\Reminders\Reminders::SNOOZE_STEPS);
        const EVERY = 15000;
        const MAX_CARDS = 3;
        const onPage = () => location.pathname.replace(/\/+$/, '').endsWith('/reminders');
        const store = (kind) => { try { return kind === 'local' ? localStorage : sessionStorage; } catch (e) { return null; } };
        const readSet = (key) => new Set(JSON.parse(store('session')?.getItem(key) || '[]'));
        const saveSet = (key, set) => store('session')?.setItem(key, JSON.stringify([...set].slice(-200)));
        const soundOn = () => (store('local')?.getItem('txnRemSound') ?? '1') !== '0';
        const baseTitle = document.title;
        let ringing = [];
        let flash = null;

        const icon = '<svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><circle cx="12" cy="13" r="8"/><path d="M12 9v4l2.5 2.5M5 3 2 6M19 3l3 3"/></svg>';
        const repeatIcon = '<svg width="12" height="12" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m17 2 4 4-4 4"/><path d="M3 11v-1a4 4 0 0 1 4-4h14"/><path d="m7 22-4-4 4-4"/><path d="M21 13v1a4 4 0 0 1-4 4H3"/></svg>';

        const minutesLabel = (m) => m < 60 ? `${m} min` : (m % 1440 === 0 ? `${m / 1440} day` : (m % 60 === 0 ? `${m / 60} h` : `${Math.floor(m / 60)} h ${m % 60} min`));
        const keyOf = (r) => `${r.id}|${r.ring_label}`;
        const el = (tag, cls, text) => { const n = document.createElement(tag); if (cls) n.className = cls; if (text != null) n.textContent = text; return n; };

        // A soft two-note chime (no sound file; the browser may hold it until the page was clicked once).
        const chime = () => {
            if (! soundOn()) return;
            try {
                const Ctx = window.AudioContext || window.webkitAudioContext;
                const ctx = new Ctx();
                [[880, 0], [1318.5, 0.18]].forEach(([freq, at]) => {
                    const osc = ctx.createOscillator();
                    const gain = ctx.createGain();
                    osc.type = 'sine';
                    osc.frequency.value = freq;
                    gain.gain.setValueAtTime(0.0001, ctx.currentTime + at);
                    gain.gain.exponentialRampToValueAtTime(0.22, ctx.currentTime + at + 0.02);
                    gain.gain.exponentialRampToValueAtTime(0.0001, ctx.currentTime + at + 0.5);
                    osc.connect(gain).connect(ctx.destination);
                    osc.start(ctx.currentTime + at);
                    osc.stop(ctx.currentTime + at + 0.55);
                });
                setTimeout(() => ctx.close(), 1200);
            } catch (e) {}
        };

        const stepper = (id) => {
            const box = el('div', 'rmp-snooze');
            box.dataset.remId = id;
            box.dataset.minutes = '10';
            const minus = el('button', 'rmp-step', '−'); minus.type = 'button'; minus.dataset.remStep = '-1'; minus.setAttribute('aria-label', 'Snooze for less time');
            const label = el('span', 'rmp-snooze-label', '10 min'); label.dataset.remLabel = ''; label.setAttribute('aria-live', 'polite');
            const plus = el('button', 'rmp-step', '+'); plus.type = 'button'; plus.dataset.remStep = '1'; plus.setAttribute('aria-label', 'Snooze for more time');
            const go = el('button', 'rmp-snooze-go', 'Snooze'); go.type = 'button'; go.dataset.remAct = 'snooze';
            box.append(minus, label, plus, go);
            return box;
        };

        const card = (r) => {
            const c = el('div', 'rmp-card');
            c.dataset.remId = r.id;
            c.dataset.key = keyOf(r);
            c.setAttribute('role', 'alertdialog');
            c.setAttribute('aria-label', 'Reminder: ' + r.title);

            const band = el('div', 'rmp-band');
            const ic = el('span', 'rmp-icon'); ic.innerHTML = icon;
            const head = el('div', 'rmp-head');
            head.append(el('span', 'rmp-kicker', `Reminder · due ${r.ring_label} · ${r.ring_ago}`), el('span', 'rmp-title', r.title));
            const close = el('button', 'rmp-close', '×'); close.type = 'button'; close.dataset.remHide = ''; close.setAttribute('aria-label', 'Hide this popup (it stays in Reminders)'); close.title = 'Hide (it stays ringing in Reminders)';
            band.append(ic, head, close);

            const body = el('div', 'rmp-body');
            if (r.note) body.appendChild(el('p', 'rmp-note', r.note));
            const meta = el('div', 'rmp-meta');
            if (r.repeating) { const chip = el('span', 'rmp-chip'); chip.innerHTML = repeatIcon; chip.append(' ' + r.summary); meta.appendChild(chip); }
            if (r.link) { const a = el('a', 'rmp-chip', `Open ${r.link.kind.toLowerCase()}: ${r.link.label} →`); a.href = r.link.url; meta.appendChild(a); }
            body.appendChild(meta);

            const foot = el('div', 'rmp-foot');
            const done = el('button', 'rmp-done', 'Done'); done.type = 'button'; done.dataset.remAct = 'done';
            foot.append(stepper(r.id), done);

            c.append(band, body, foot);
            return c;
        };

        const stack = () => {
            let s = document.getElementById('rmp-stack');
            if (! s) { s = el('div'); s.id = 'rmp-stack'; s.setAttribute('aria-live', 'assertive'); document.body.appendChild(s); }
            return s;
        };

        const render = () => {
            const hidden = readSet('txnRemHidden');
            // On the Reminders page the list itself shows them; no cards there.
            const show = onPage() ? [] : ringing.filter((r) => ! hidden.has(keyOf(r)));
            const s = stack();
            const wanted = new Set(show.slice(0, MAX_CARDS).map(keyOf));
            s.querySelectorAll('.rmp-card').forEach((c) => { if (! wanted.has(c.dataset.key)) c.remove(); });
            show.slice(0, MAX_CARDS).forEach((r) => { if (! s.querySelector(`.rmp-card[data-key="${CSS.escape(keyOf(r))}"]`)) s.appendChild(card(r)); });
            s.querySelector('.rmp-more')?.remove();
            if (show.length > MAX_CARDS) { const more = el('a', 'rmp-more', `+${show.length - MAX_CARDS} more in Reminders`); more.href = URL_PAGE; s.appendChild(more); }

            // Top-bar count.
            const badge = document.getElementById('txn-rem-count');
            if (badge) { badge.textContent = ringing.length > 99 ? '99+' : String(ringing.length); badge.hidden = ! ringing.length; }
            document.querySelector('.txn-rem')?.classList.toggle('is-ringing', ringing.length > 0);

            // A tab in the background says so in its title.
            clearInterval(flash);
            document.title = baseTitle;
            if (ringing.length && document.hidden) {
                let on = false;
                flash = setInterval(() => { on = ! on; document.title = on ? `(${ringing.length}) Reminder: ${ringing[0].title}` : baseTitle; }, 1500);
            }
        };

        const check = async () => {
            try {
                const response = await fetch(URL_RINGING, { headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin', cache: 'no-store' });
                if (! response.ok) return;
                const data = await response.json();
                ringing = data.reminders || [];
                // Chime once per ring (not again on every page of the same visit).
                const seen = readSet('txnRemSeen');
                const fresh = ringing.filter((r) => ! seen.has(keyOf(r)));
                if (fresh.length) {
                    fresh.forEach((r) => seen.add(keyOf(r)));
                    saveSet('txnRemSeen', seen);
                    chime();
                    // The Reminders page reloads only for a ring it doesn't show yet.
                    if (onPage() && fresh.some((r) => ! document.querySelector(`[data-rem-key="${CSS.escape(keyOf(r))}"]`))) { location.reload(); return; }
                }
                render();
            } catch (e) {
                // Offline for a moment: the next check catches up.
            }
        };

        const act = async (id, action, minutes, button) => {
            if (button) { button.disabled = true; }
            const data = new FormData();
            data.append('_token', TOKEN);
            data.append('action', action);
            if (minutes) data.append('minutes', String(minutes));
            try {
                await fetch(URL_ACT.replace(/\/0\/act$/, `/${encodeURIComponent(id)}/act`), { method: 'POST', body: data, headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' }, credentials: 'same-origin' });
            } catch (e) {}
            if (onPage()) { location.reload(); return; }
            ringing = ringing.filter((r) => String(r.id) !== String(id));
            render();
            check();
        };

        document.addEventListener('click', (event) => {
            const t = event.target instanceof Element ? event.target : null;
            if (! t) return;

            const step = t.closest('[data-rem-step]');
            if (step) {
                const box = step.closest('.rmp-snooze');
                let i = STEPS.indexOf(Number(box.dataset.minutes));
                if (i < 0) i = STEPS.indexOf(10);
                i = Math.max(0, Math.min(STEPS.length - 1, i + Number(step.dataset.remStep)));
                box.dataset.minutes = String(STEPS[i]);
                box.querySelector('[data-rem-label]').textContent = minutesLabel(STEPS[i]);
                box.querySelectorAll('[data-rem-step]').forEach((b) => { b.disabled = (b.dataset.remStep === '-1' && i === 0) || (b.dataset.remStep === '1' && i === STEPS.length - 1); });
                return;
            }

            const action = t.closest('[data-rem-act]');
            if (action) {
                const holder = action.closest('[data-rem-id]');
                const minutes = action.dataset.remAct === 'snooze' ? Number(action.closest('.rmp-snooze')?.dataset.minutes || 10) : null;
                act(holder.dataset.remId, action.dataset.remAct, minutes, action);
                return;
            }

            if (t.closest('[data-rem-hide]')) {
                const c = t.closest('.rmp-card');
                const hidden = readSet('txnRemHidden');
                hidden.add(c.dataset.key);
                saveSet('txnRemHidden', hidden);
                c.remove();
                return;
            }

            // Reminders page: Sound on / off (remembered in this browser; turning it on plays the chime once).
            const sound = t.closest('#rm-sound');
            if (sound) {
                const on = ! soundOn();
                store('local')?.setItem('txnRemSound', on ? '1' : '0');
                paintSound();
                if (on) chime();
            }
        });

        const paintSound = () => {
            const b = document.getElementById('rm-sound');
            if (! b) return;
            b.setAttribute('aria-pressed', soundOn() ? 'true' : 'false');
            b.querySelector('span').textContent = soundOn() ? 'Sound on' : 'Sound off';
        };

        document.addEventListener('visibilitychange', () => { if (! document.hidden) { check(); } else { render(); } });
        setInterval(check, EVERY);
        // Vue re-renders the page on "load"; start after it.
        window.addEventListener('load', () => setTimeout(() => { paintSound(); check(); }, 0));
    })();
</script>
@endif
