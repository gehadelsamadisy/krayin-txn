{{-- My work look (portal/layout.blade.php). Field crew on a phone, outdoors: high contrast, big type,
     48px+ tap targets, system fonts (nothing to download). One accent: the company colour (Settings). --}}
<style>
    :root {
        --ink: #1d2733; --muted: #5b6776; --line: #dde3ea; --bg: #f2f4f7; --panel: #fff;
        --accent: {{ $accent ?? '#0B84C6' }};
        --ok: #17834f; --ok-soft: #e3f3ea; --warn: #a65d00; --warn-soft: #fcefdc; --bad: #c2362b; --bad-soft: #fbe6e4;
        --radius: 14px;
        color-scheme: light dark;
    }
    @media (prefers-color-scheme: dark) {
        :root { --ink: #e8edf2; --muted: #9eabb8; --line: #2a3442; --bg: #0f151d; --panel: #18202b;
            --ok: #4cc488; --ok-soft: #12301f; --warn: #f0a845; --warn-soft: #36260d; --bad: #f2776c; --bad-soft: #3a1714; }
    }
    *, *::before, *::after { box-sizing: border-box; }
    html { -webkit-text-size-adjust: 100%; }
    body.mw-body { margin: 0; background: var(--bg); color: var(--ink); font: 16px/1.45 system-ui, -apple-system, "Segoe UI", Roboto, Arial, sans-serif; font-variant-numeric: tabular-nums; }
    a { color: inherit; }
    button, input, select, textarea { font: inherit; color: inherit; }
    :focus-visible { outline: 3px solid var(--accent); outline-offset: 2px; }
    .sr-only { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }

    /* Top bar */
    .mw-bar { position: sticky; top: 0; z-index: 10; display: flex; align-items: center; gap: 12px; padding: 10px 16px; padding-top: max(10px, env(safe-area-inset-top)); background: var(--accent); color: #fff; }
    .mw-brand { font-weight: 700; font-size: 17px; text-decoration: none; margin-right: auto; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .mw-bar-user { font-size: 14px; opacity: .9; white-space: nowrap; overflow: hidden; text-overflow: ellipsis; max-width: 40vw; }
    .mw-bar form { margin: 0; }
    .mw-bar-chat { display: inline-flex; align-items: center; gap: 6px; min-height: 40px; padding: 0 12px; border-radius: 10px; background: rgba(255, 255, 255, .18); color: #fff; font-size: 15px; font-weight: 700; text-decoration: none; white-space: nowrap; }
    .mw-bar-chat[aria-current="page"] { background: #fff; color: var(--accent); }
    .mw-bar-count { min-width: 20px; height: 20px; padding: 0 6px; border-radius: 999px; background: #d1453b; color: #fff; font-size: 12px; line-height: 20px; text-align: center; }
    .mw-bar-count[hidden] { display: none; }
    .mw-bar-bell { padding: 0 10px; }
    @media (max-width: 420px) { .mw-bar-user { display: none; } }
    .mw-bar-out { min-height: 40px; padding: 0 12px; border: 1px solid rgba(255, 255, 255, .55); border-radius: 10px; background: transparent; color: #fff; font-size: 14px; font-weight: 600; cursor: pointer; }

    .mw { width: 100%; max-width: 720px; margin: 0 auto; padding: 16px 14px 48px; display: flex; flex-direction: column; gap: 14px; }
    .mw-page { display: flex; flex-direction: column; gap: 14px; }
    .mw-panel { background: var(--panel); border: 1px solid var(--line); border-radius: var(--radius); }
    .mw-sub { color: var(--muted); font-size: 15px; overflow-wrap: anywhere; }
    .mw-flash { margin: 0; padding: 12px 14px; border-radius: 12px; font-weight: 600; }
    .mw-flash.is-ok { background: var(--ok-soft); color: var(--ok); }
    .mw-flash.is-warn, .mw-notice { background: var(--warn-soft); color: var(--warn); }
    .mw-flash.is-bad, .mw-error { background: var(--bad-soft); color: var(--bad); }
    .mw-notice { margin: 0; padding: 12px 14px; border-radius: 12px; font-size: 15px; }
    .mw-error { margin: 0; padding: 10px 12px; border-radius: 10px; font-size: 15px; }

    /* Header: day title, Day / Week / Route, day arrows */
    .mw-head { display: flex; flex-direction: column; gap: 12px; }
    .mw-title { font-size: 26px; font-weight: 750; line-height: 1.15; margin: 0; letter-spacing: -.01em; }
    .mw-summary { margin: 4px 0 0; color: var(--muted); }
    .mw-summary strong { color: var(--ink); }
    .mw-tabs { display: grid; grid-template-columns: repeat(4, 1fr); gap: 4px; padding: 4px; background: var(--panel); border: 1px solid var(--line); border-radius: 12px; }
    .mw-tabs a { display: flex; align-items: center; justify-content: center; text-align: center; line-height: 1.15; padding: 0 4px; min-height: 44px; border-radius: 9px; font-weight: 650; color: var(--muted); text-decoration: none; }
    .mw-tabs a[aria-current="page"] { background: var(--accent); color: #fff; }
    .mw-daynav { display: flex; align-items: center; gap: 8px; }
    .mw-daynav > a, .mw-daynav > label { display: inline-flex; align-items: center; justify-content: center; min-width: 48px; min-height: 48px; padding: 0 14px; border: 1px solid var(--line); border-radius: 12px; background: var(--panel); font-weight: 650; text-decoration: none; }
    .mw-daynav > a.is-arrow { font-size: 26px; line-height: 1; padding: 0; }
    .mw-daynav > a[aria-current="date"] { color: var(--accent); border-color: var(--accent); }
    .mw-daynav .mw-grow { flex: 1; padding: 0 8px; }
    .mw-daynav input[type=date] { border: 0; background: transparent; font-weight: 650; min-height: 46px; width: 100%; }

    /* Day: a timeline of stops */
    .mw-timeline { list-style: none; margin: 0; padding: 0; }
    .mw-stopline { display: grid; grid-template-columns: 58px 18px minmax(0, 1fr); column-gap: 8px; }
    .mw-stopline-time { padding-top: 16px; text-align: right; font-weight: 750; font-size: 15px; line-height: 1.2; }
    .mw-stopline-time small { display: block; color: var(--muted); font-weight: 500; font-size: 13px; }
    .mw-rail { position: relative; }
    .mw-rail::before { content: ""; position: absolute; left: 8px; top: 0; bottom: 0; width: 2px; background: var(--line); }
    .mw-stopline:first-child .mw-rail::before { top: 20px; }
    .mw-stopline:last-child .mw-rail::before { bottom: calc(100% - 20px); }
    .mw-rail::after { content: ""; position: absolute; left: 2px; top: 18px; width: 14px; height: 14px; border-radius: 50%; background: var(--panel); border: 3px solid var(--dot, var(--accent)); }
    .mw-stopline.is-done { --dot: var(--ok); } .mw-stopline.is-done .mw-rail::after { background: var(--ok); }
    .mw-stopline.is-problem { --dot: var(--warn); } .mw-stopline.is-problem .mw-rail::after { background: var(--warn); }
    .mw-stopline.is-past { --dot: var(--warn); }
    .mw-stopline.is-cancelled { --dot: var(--line); opacity: .65; }
    .mw-stopline.is-now .mw-rail::after { background: var(--accent); box-shadow: 0 0 0 5px color-mix(in srgb, var(--accent) 25%, transparent); }
    .mw-stopline > .mw-card { margin-bottom: 12px; }

    .mw-card { display: flex; flex-direction: column; gap: 10px; padding: 14px 16px; scroll-margin-top: 80px; }
    .mw-card-top { display: flex; align-items: flex-start; justify-content: space-between; gap: 10px; }
    .mw-name { margin: 0; font-size: 20px; font-weight: 750; line-height: 1.25; overflow-wrap: anywhere; }
    .mw-name a { text-decoration: none; }
    .mw-stopline.is-cancelled .mw-name { text-decoration: line-through; }
    .mw-meta { display: flex; flex-wrap: wrap; gap: 6px; }
    .mw-chip { display: inline-flex; align-items: center; gap: 6px; padding: 3px 10px; border-radius: 999px; font-size: 13px; font-weight: 650; white-space: nowrap; background: var(--bg); color: var(--muted); }
    .mw-chip.is-upcoming, .mw-chip.is-now { background: color-mix(in srgb, var(--accent) 14%, var(--panel)); color: var(--accent); }
    .mw-chip.is-done { background: var(--ok-soft); color: var(--ok); }
    .mw-chip.is-past, .mw-chip.is-problem { background: var(--warn-soft); color: var(--warn); }
    .mw-chip.is-new { background: var(--accent); color: #fff; }
    .mw-notes { background: var(--bg); border-radius: 10px; padding: 10px 12px; font-size: 15px; white-space: pre-line; overflow-wrap: anywhere; display: -webkit-box; -webkit-line-clamp: 4; -webkit-box-orient: vertical; overflow: hidden; }
    .mw-notes-label { display: block; font-size: 13px; font-weight: 700; color: var(--muted); white-space: normal; }

    /* Buttons */
    .mw-actions { display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 8px; }
    .mw-btn { display: inline-flex; align-items: center; justify-content: center; gap: 8px; width: 100%; min-height: 50px; padding: 0 16px; border: 1px solid var(--line); border-radius: 12px; background: var(--panel); font-weight: 650; font-size: 16px; text-align: center; text-decoration: none; cursor: pointer; }
    .mw-btn:hover { border-color: var(--accent); }
    .mw-btn svg { flex: none; }
    .mw-btn.is-primary { background: var(--accent); border-color: var(--accent); color: #fff; }
    .mw-btn.is-ok { background: var(--ok); border-color: var(--ok); color: #fff; }
    .mw-btn.is-warn { background: var(--panel); border: 2px solid var(--warn); color: var(--warn); }
    .mw-btn.is-link { width: auto; min-height: 40px; padding: 0 6px; border: 0; background: none; color: var(--muted); font-size: 15px; text-decoration: underline; }
    .mw-btn:disabled { opacity: .6; cursor: progress; }

    .mw-empty { padding: 36px 20px; text-align: center; color: var(--muted); }
    .mw-empty strong { display: block; color: var(--ink); font-size: 18px; margin-bottom: 4px; }

    /* Week */
    .mw-day { overflow: hidden; }
    .mw-day-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 12px 16px; border-bottom: 1px solid var(--line); text-decoration: none; }
    .mw-day-head strong { font-size: 17px; }
    .mw-day.is-today .mw-day-head { background: var(--accent); color: #fff; border-color: var(--accent); }
    .mw-day.is-today .mw-day-head .mw-sub { color: #fff; opacity: .85; }
    .mw-rows { list-style: none; margin: 0; padding: 0; }
    .mw-rows li + li { border-top: 1px solid var(--line); }
    .mw-row { display: grid; grid-template-columns: 78px minmax(0, 1fr) auto; gap: 10px; align-items: center; padding: 12px 16px; min-height: 58px; text-decoration: none; }
    .mw-row-time { font-weight: 750; font-size: 15px; }
    .mw-row-name { font-weight: 650; overflow-wrap: anywhere; }
    .mw-row-name small { display: block; color: var(--muted); font-weight: 400; font-size: 14px; }
    .mw-row.is-cancelled .mw-row-name { text-decoration: line-through; color: var(--muted); }
    .mw-day-empty { margin: 0; padding: 12px 16px; color: var(--muted); }

    /* Visit page */
    .mw-back { display: inline-flex; align-items: center; gap: 6px; min-height: 44px; font-weight: 650; color: var(--accent); text-decoration: none; }
    .mw-hero { padding: 18px 16px; display: flex; flex-direction: column; gap: 10px; }
    .mw-hero-time { font-size: 17px; font-weight: 750; }
    .mw-hero .mw-name { font-size: 26px; }
    .mw-section { padding: 16px; display: flex; flex-direction: column; gap: 12px; scroll-margin-top: 70px; }
    .mw-section h2 { margin: 0; font-size: 18px; font-weight: 750; }
    .mw-facts { display: grid; gap: 12px; margin: 0; }
    .mw-facts dt { font-size: 14px; font-weight: 650; color: var(--muted); }
    .mw-facts dd { margin: 2px 0 0; overflow-wrap: anywhere; white-space: pre-line; }
    .mw-decide { display: grid; grid-template-columns: 1fr 1fr; gap: 10px; }
    .mw-decide form { margin: 0; }
    .mw-problem-form { display: flex; flex-direction: column; gap: 10px; padding: 14px; border: 2px solid var(--warn); border-radius: 12px; }
    .mw-problem-form[hidden] { display: none; }
    .mw-reasons { display: grid; gap: 6px; border: 0; margin: 0; padding: 0; }
    .mw-reasons legend { font-weight: 700; margin-bottom: 4px; }
    .mw-reasons label { display: flex; align-items: center; gap: 10px; min-height: 48px; padding: 0 12px; border: 1px solid var(--line); border-radius: 10px; cursor: pointer; }
    .mw-reasons input { width: 20px; height: 20px; accent-color: var(--warn); }
    .mw-reasons label:has(input:checked) { border-color: var(--warn); background: var(--warn-soft); }
    .mw-done-line { display: flex; align-items: center; justify-content: space-between; gap: 8px; flex-wrap: wrap; padding: 12px 14px; border-radius: 12px; background: var(--ok-soft); color: var(--ok); font-weight: 650; }
    .mw-done-line form { margin: 0; }
    .mw-problem-box { padding: 12px 14px; border-radius: 12px; background: var(--warn-soft); color: var(--warn); }
    .mw-problem-box strong { display: block; }
    .mw-problem-box p { margin: 4px 0 0; color: var(--ink); white-space: pre-line; }
    .mw-textarea { width: 100%; min-height: 96px; padding: 12px; border: 1px solid var(--line); border-radius: 12px; background: var(--panel); font-size: 16px; }
    .mw-textarea:focus { outline: none; border-color: var(--accent); box-shadow: 0 0 0 3px color-mix(in srgb, var(--accent) 25%, transparent); }

    /* Photos */
    .mw-photos { display: grid; grid-template-columns: repeat(auto-fill, minmax(96px, 1fr)); gap: 8px; }
    .mw-photos a { display: block; aspect-ratio: 1; border-radius: 10px; overflow: hidden; background: var(--bg); border: 1px solid var(--line); }
    .mw-photos img { width: 100%; height: 100%; object-fit: cover; display: block; }
    .mw-photos .is-file { display: grid; place-items: center; padding: 6px; font-size: 13px; color: var(--muted); text-align: center; text-decoration: none; }
    .mw-upload input[type=file] { position: absolute; width: 1px; height: 1px; opacity: 0; }
    .mw-files { list-style: none; margin: 0; padding: 0; display: flex; flex-direction: column; gap: 8px; }
    .mw-files li { display: flex; flex-direction: column; gap: 2px; padding: 10px 12px; border: 1px solid var(--line); border-radius: 10px; }
    .mw-files a { display: flex; align-items: center; gap: 10px; color: inherit; text-decoration: none; min-width: 0; }
    .mw-files small { color: var(--muted); font-size: 13px; padding-left: 52px; }
    .mw-file-kind { flex: none; width: 42px; height: 42px; display: grid; place-items: center; border-radius: 8px; background: var(--bg); border: 1px solid var(--line); font-size: 11px; font-weight: 700; color: var(--muted); }
    .mw-file-name { font-weight: 600; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; text-decoration: underline; }
    .mw-mine summary { cursor: pointer; color: var(--muted); font-size: 14px; }
    .mw-mine ul { list-style: none; margin: 8px 0 0; padding: 0; display: flex; flex-direction: column; gap: 4px; }
    .mw-mine li { display: flex; align-items: center; justify-content: space-between; gap: 8px; font-size: 14px; }
    .mw-mine li span { overflow: hidden; text-overflow: ellipsis; white-space: nowrap; min-width: 0; }

    /* Chat with the office */
    .mw-chat { display: flex; flex-direction: column; gap: 10px; }
    .mw-msg { max-width: 85%; padding: 10px 12px; border-radius: 14px; overflow-wrap: anywhere; }
    .mw-msg-body { display: block; white-space: pre-line; }
    .mw-msg small { display: block; font-size: 12px; opacity: .8; margin-bottom: 2px; }
    .mw-msg.is-office { align-self: flex-start; background: var(--bg); border-bottom-left-radius: 4px; }
    .mw-msg.is-me { align-self: flex-end; background: var(--accent); color: #fff; border-bottom-right-radius: 4px; }
    .mw-msg.is-problem { background: var(--warn-soft); color: var(--ink); border: 1px solid var(--warn); }
    .mw-msg-link { display: inline-block; margin-top: 4px; font-weight: 700; font-size: 14px; text-decoration: underline; }
    .mw-msg.is-resolved { align-self: center; background: var(--ok-soft); color: var(--ok); font-size: 14px; text-align: center; }
    .mw-note { border-left: 3px solid var(--accent); padding: 4px 0 4px 12px; }
    .mw-note small { display: block; color: var(--muted); font-size: 13px; }
    .mw-note p { margin: 2px 0 0; white-space: pre-line; overflow-wrap: anywhere; }

    /* Route */
    .mw-map { height: 360px; width: 100%; position: relative; z-index: 0; }
    .mw-stop { display: grid; grid-template-columns: 34px minmax(0, 1fr); gap: 12px; padding: 12px 16px; align-items: start; }
    .mw-stop + .mw-stop, .mw-drive + .mw-stop, .mw-stop + .mw-drive { border-top: 1px solid var(--line); }
    .mw-pin { width: 30px; height: 30px; border-radius: 50%; display: grid; place-items: center; color: #fff; font-weight: 700; font-size: 13px; background: var(--mw-route, var(--accent)); }
    .mw-pin.is-start { background: #374151; }
    .mw-stop.is-done .mw-pin { opacity: .45; }
    .mw-drive { padding: 6px 16px 6px 62px; color: var(--muted); font-size: 14px; }

    @media (min-width: 640px) {
        .mw { padding: 24px 20px 64px; }
        .mw-head { flex-direction: row; flex-wrap: wrap; align-items: flex-end; justify-content: space-between; }
        .mw-head > .mw-head-text { flex: 1 1 260px; }
        .mw-tabs { flex: 0 0 420px; }
        .mw-daynav { flex: 1 1 100%; }
        .mw-map { height: 440px; }
        .mw-stopline { grid-template-columns: 72px 18px minmax(0, 1fr); }
    }
    @media (prefers-reduced-motion: reduce) { * { scroll-behavior: auto !important; } }
</style>
