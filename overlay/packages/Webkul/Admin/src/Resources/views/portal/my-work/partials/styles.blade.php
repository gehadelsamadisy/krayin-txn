{{-- My work look, scoped to .mw (the precompiled Tailwind build ignores new classes). Phone first: one column, big tap targets. --}}
@pushOnce('styles')
<style>
    .mw {
        --mw-ink: #1c2b39; --mw-muted: #5f6f7f; --mw-line: #e3e8ee; --mw-panel: #fff; --mw-band: #f6f8fa;
        --mw-brand: #0e90d9; --mw-brand-soft: #e3f2fb; --mw-ok: #1f9d6b; --mw-ok-soft: #e4f5ee;
        --mw-warn: #b76e12; --mw-warn-soft: #fbf1e3; --mw-bad: #d1453b; --mw-bad-soft: #fbe9e7;
        color: var(--mw-ink); font-size: 15px; line-height: 1.45;
        width: 100%; max-width: 760px; margin: 0 auto; display: flex; flex-direction: column; gap: 14px;
        font-variant-numeric: tabular-nums;
    }
    .dark .mw {
        --mw-ink: #e6ebf0; --mw-muted: #9aa8b5; --mw-line: #243041; --mw-panel: #111827; --mw-band: #161f2e;
        --mw-brand: #38a9e8; --mw-brand-soft: #0f2c40; --mw-ok: #3cc28f; --mw-ok-soft: #10302a;
        --mw-warn: #e3a356; --mw-warn-soft: #33260f; --mw-bad: #f07167; --mw-bad-soft: #3a1714;
    }
    .mw a { color: inherit; }
    .mw-panel { background: var(--mw-panel); border: 1px solid var(--mw-line); border-radius: 14px; }

    /* Header: who, which day, Day / Week / Route */
    .mw-head { padding: 16px; display: flex; flex-direction: column; gap: 12px; }
    .mw-kicker { color: var(--mw-muted); font-size: 12px; font-weight: 600; letter-spacing: .05em; text-transform: uppercase; }
    .mw-title { font-size: 22px; font-weight: 700; line-height: 1.25; margin: 2px 0 0; }
    .mw-summary { color: var(--mw-muted); font-size: 14px; margin-top: 2px; }
    .mw-summary strong { color: var(--mw-ink); }
    .mw-tabs { display: grid; grid-template-columns: repeat(3, 1fr); background: var(--mw-band); border: 1px solid var(--mw-line); border-radius: 12px; padding: 4px; gap: 4px; }
    .mw-tabs a { display: flex; align-items: center; justify-content: center; min-height: 44px; border-radius: 9px; font-weight: 600; font-size: 15px; color: var(--mw-muted); text-decoration: none; }
    .mw-tabs a[aria-current="page"] { background: var(--mw-panel); color: var(--mw-brand); box-shadow: 0 1px 3px rgba(0, 0, 0, .12); }
    .mw-daynav { display: flex; align-items: center; gap: 8px; }
    .mw-daynav > a, .mw-daynav > label { display: inline-flex; align-items: center; justify-content: center; min-width: 48px; min-height: 48px; padding: 0 14px; border: 1px solid var(--mw-line); border-radius: 12px; background: var(--mw-panel); font-weight: 600; font-size: 15px; text-decoration: none; cursor: pointer; }
    .mw-daynav > a.is-arrow { font-size: 24px; line-height: 1; padding: 0; }
    .mw-daynav > a[aria-current="date"] { color: var(--mw-brand); border-color: var(--mw-brand); }
    .mw-daynav .mw-grow { flex: 1; }
    .mw-daynav input[type=date] { border: 0; background: transparent; color: var(--mw-ink); font: inherit; font-weight: 600; min-height: 46px; width: 100%; }

    /* Visit card */
    .mw-list { display: flex; flex-direction: column; gap: 12px; }
    .mw-card { position: relative; overflow: hidden; padding: 14px 16px 16px 20px; display: flex; flex-direction: column; gap: 10px; scroll-margin-top: 80px; }
    .mw-card::before { content: ""; position: absolute; inset: 0 auto 0 0; width: 5px; background: var(--mw-rail, var(--mw-brand)); }
    .mw-card.is-done { --mw-rail: var(--mw-ok); }
    .mw-card.is-past { --mw-rail: var(--mw-warn); }
    .mw-card.is-cancelled { --mw-rail: var(--mw-line); opacity: .7; }
    .mw-card.is-task { --mw-rail: #8a96a3; }
    .mw-card-top { display: flex; align-items: center; justify-content: space-between; gap: 10px; flex-wrap: wrap; }
    .mw-time { font-size: 17px; font-weight: 700; }
    .mw-name { font-size: 19px; font-weight: 700; line-height: 1.3; margin: 0; overflow-wrap: anywhere; }
    .mw-card.is-cancelled .mw-name { text-decoration: line-through; }
    .mw-name a { text-decoration: none; }
    .mw-sub { color: var(--mw-muted); font-size: 14px; overflow-wrap: anywhere; }
    .mw-chip { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px; font-size: 13px; font-weight: 600; white-space: nowrap; background: var(--mw-band); color: var(--mw-muted); border: 1px solid var(--mw-line); }
    .mw-chip.is-upcoming, .mw-chip.is-now { background: var(--mw-brand-soft); color: var(--mw-brand); border-color: transparent; }
    .mw-chip.is-done { background: var(--mw-ok-soft); color: var(--mw-ok); border-color: transparent; }
    .mw-chip.is-past { background: var(--mw-warn-soft); color: var(--mw-warn); border-color: transparent; }
    .mw-chip.is-service { background: transparent; color: var(--mw-ink); }
    .mw-addr { display: flex; flex-direction: column; gap: 8px; }
    .mw-notes { background: var(--mw-band); border-radius: 10px; padding: 10px 12px; font-size: 14px; white-space: pre-line; overflow-wrap: anywhere; }
    .mw-notes.is-clipped { display: -webkit-box; -webkit-line-clamp: 3; -webkit-box-orient: vertical; overflow: hidden; }
    .mw-notes-label { display: block; font-size: 12px; font-weight: 700; color: var(--mw-muted); text-transform: uppercase; letter-spacing: .04em; margin-bottom: 2px; white-space: normal; }

    /* Buttons: at least 48px high for thumbs */
    .mw-actions { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 8px; }
    .mw-btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; min-height: 48px; padding: 0 16px; border-radius: 12px; border: 1px solid var(--mw-line); background: var(--mw-panel); color: var(--mw-ink); font: inherit; font-size: 15px; font-weight: 600; text-decoration: none; cursor: pointer; width: 100%; text-align: center; }
    .mw-btn:hover { border-color: var(--mw-brand); color: var(--mw-brand); }
    .mw-btn.is-primary { background: var(--mw-brand); border-color: var(--mw-brand); color: #fff; }
    .mw-btn.is-primary:hover { filter: brightness(1.06); color: #fff; }
    .mw-btn.is-ok { background: var(--mw-ok); border-color: var(--mw-ok); color: #fff; }
    .mw-btn.is-ok:hover { filter: brightness(1.06); color: #fff; }
    .mw-btn.is-link { border: 0; background: none; min-height: 40px; color: var(--mw-muted); font-size: 14px; text-decoration: underline; width: auto; padding: 0 6px; }
    .mw-btn svg { flex: none; }
    .mw-done-line { display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; color: var(--mw-ok); font-weight: 600; font-size: 14px; }
    .mw-done-line form { margin: 0; }

    .mw-empty { padding: 36px 20px; text-align: center; color: var(--mw-muted); }
    .mw-empty strong { display: block; color: var(--mw-ink); font-size: 17px; margin-bottom: 4px; }

    /* Week */
    .mw-day { padding: 0; overflow: hidden; }
    .mw-day-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 12px 16px; background: var(--mw-band); border-bottom: 1px solid var(--mw-line); text-decoration: none; }
    .mw-day-head strong { font-size: 16px; }
    .mw-day.is-today .mw-day-head { background: var(--mw-brand-soft); }
    .mw-day.is-today .mw-day-head strong { color: var(--mw-brand); }
    .mw-rows { list-style: none; margin: 0; padding: 0; }
    .mw-rows li + li { border-top: 1px solid var(--mw-line); }
    .mw-row { display: grid; grid-template-columns: 92px minmax(0, 1fr) auto; gap: 10px; align-items: center; padding: 12px 16px; min-height: 56px; text-decoration: none; }
    .mw-row:hover { background: var(--mw-band); }
    .mw-row-time { font-weight: 700; font-size: 14px; }
    .mw-row-name { font-weight: 600; overflow-wrap: anywhere; }
    .mw-row-name small { display: block; color: var(--mw-muted); font-weight: 400; font-size: 13px; }
    .mw-row.is-cancelled .mw-row-name { text-decoration: line-through; color: var(--mw-muted); }
    .mw-day-empty { padding: 12px 16px; color: var(--mw-muted); font-size: 14px; }

    /* Visit detail */
    .mw-back { display: inline-flex; align-items: center; gap: 6px; min-height: 44px; font-weight: 600; color: var(--mw-brand) !important; text-decoration: none; }
    .mw-section { padding: 16px; display: flex; flex-direction: column; gap: 12px; }
    .mw-section h2 { font-size: 16px; font-weight: 700; margin: 0; }
    .mw-facts { display: grid; gap: 10px; margin: 0; }
    .mw-facts dt { font-size: 12px; font-weight: 700; color: var(--mw-muted); text-transform: uppercase; letter-spacing: .04em; }
    .mw-facts dd { margin: 2px 0 0; overflow-wrap: anywhere; white-space: pre-line; }
    .mw-note { border-left: 3px solid var(--mw-brand); padding: 4px 0 4px 12px; }
    .mw-note small { display: block; color: var(--mw-muted); font-size: 12px; }
    .mw-note p { margin: 2px 0 0; white-space: pre-line; overflow-wrap: anywhere; }
    .mw-textarea { width: 100%; min-height: 96px; padding: 10px 12px; border: 1px solid var(--mw-line); border-radius: 12px; background: var(--mw-panel); color: var(--mw-ink); font: inherit; font-size: 16px; }
    .mw-textarea:focus { outline: none; border-color: var(--mw-brand); box-shadow: 0 0 0 3px var(--mw-brand-soft); }
    .mw-error { color: var(--mw-bad); font-size: 14px; margin: 0; }

    /* Route */
    .mw-map { height: 360px; width: 100%; position: relative; z-index: 0; border-radius: 14px; overflow: hidden; }
    .mw-stats { display: flex; flex-wrap: wrap; gap: 6px 16px; color: var(--mw-muted); font-size: 14px; }
    .mw-stats strong { color: var(--mw-ink); }
    .mw-stop { display: grid; grid-template-columns: 34px minmax(0, 1fr); gap: 12px; padding: 12px 16px; align-items: start; }
    .mw-stop + .mw-stop, .mw-drive + .mw-stop, .mw-stop + .mw-drive { border-top: 1px solid var(--mw-line); }
    .mw-pin { width: 30px; height: 30px; border-radius: 50%; display: grid; place-items: center; color: #fff; font-weight: 700; font-size: 13px; background: var(--mw-route, var(--mw-brand)); }
    .mw-pin.is-start { background: #374151; }
    .mw-stop.is-done .mw-pin { opacity: .45; }
    .mw-drive { padding: 6px 16px 6px 62px; color: var(--mw-muted); font-size: 13px; }

    .mw-notice { background: var(--mw-warn-soft); color: var(--mw-warn); border-radius: 12px; padding: 10px 14px; font-size: 14px; }

    @media (min-width: 640px) {
        .mw-head { flex-direction: row; flex-wrap: wrap; align-items: center; justify-content: space-between; }
        .mw-head > .mw-head-text { flex: 1 1 260px; }
        .mw-tabs { flex: 0 0 300px; }
        .mw-daynav { flex: 1 1 100%; }
        .mw-map { height: 440px; }
    }
</style>
@endPushOnce
