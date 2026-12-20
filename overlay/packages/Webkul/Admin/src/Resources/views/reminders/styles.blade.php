{{-- Reminders page look (scoped to .rm; colours from the .tc palette, so dark mode follows). --}}
<style>
    .rm { --rm-ring: #b45309; --rm-ring-soft: #fdf3e7; font-size: 14px; }
    .dark .rm { --rm-ring: #e39a3c; --rm-ring-soft: #33230f; }
    .rm * { box-sizing: border-box; min-width: 0; }
    .rm button { font: inherit; }

    /* Title row */
    .rm-top { display: flex; align-items: flex-end; justify-content: space-between; gap: 16px; flex-wrap: wrap; }
    .rm-top h1 { margin: 0; font-size: 32px; line-height: 1.05; font-weight: 700; letter-spacing: -.02em; color: var(--tc-ink); }
    .rm-top p { margin: 6px 0 0; color: var(--tc-muted); font-size: 14px; }
    .rm-top-actions { display: flex; align-items: center; gap: 10px; flex-wrap: wrap; }

    .rm-primary { display: inline-flex; align-items: center; gap: 8px; min-height: 42px; padding: 0 18px; border: 0; border-radius: 10px; background: var(--tc-brand); color: #fff; font-weight: 600; font-size: 14px; cursor: pointer; box-shadow: 0 1px 2px rgba(14, 144, 217, .3); }
    .rm-primary:hover { filter: brightness(1.06); }
    .rm-ghost { min-height: 42px; padding: 0 16px; border: 1px solid var(--tc-line); border-radius: 10px; background: var(--tc-panel); color: var(--tc-ink); font-weight: 600; cursor: pointer; }
    .rm-sound { display: inline-flex; align-items: center; gap: 7px; min-height: 42px; padding: 0 14px; border: 1px solid var(--tc-line); border-radius: 10px; background: var(--tc-panel); color: var(--tc-ink); font-weight: 600; font-size: 13px; cursor: pointer; }
    .rm-sound .rm-sound-off { display: none; }
    .rm-sound[aria-pressed="false"] { color: var(--tc-muted); }
    .rm-sound[aria-pressed="false"] .rm-sound-on { display: none; }
    .rm-sound[aria-pressed="false"] .rm-sound-off { display: inline; }

    /* Next up band */
    .rm-hero { display: grid; grid-template-columns: minmax(170px, auto) minmax(0, 1fr) auto; gap: 28px; align-items: center; padding: 28px 30px; border-radius: 16px; background: var(--tc-brand); color: #fff; }
    .rm-hero.is-ringing { background: var(--rm-ring); }
    .rm-hero.is-empty { grid-template-columns: auto minmax(0, 1fr); background: var(--tc-band); color: var(--tc-ink); border: 1px solid var(--tc-line); }
    .rm-hero-time { display: flex; flex-direction: column; gap: 6px; }
    .rm-hero-kicker { font-size: 13px; font-weight: 600; opacity: .85; }
    .rm-hero-big { font-size: 68px; line-height: .95; font-weight: 700; letter-spacing: -.03em; font-variant-numeric: tabular-nums; }
    .rm-hero-big small { margin-left: 6px; font-size: 22px; font-weight: 600; letter-spacing: 0; }
    .rm-hero-day { font-size: 15px; font-weight: 600; opacity: .92; }
    .rm-clock { display: inline-grid; place-items: center; width: 76px; height: 76px; border-radius: 50%; background: rgba(255, 255, 255, .16); }
    .rm-clock svg { transform-origin: 50% 20%; animation: rm-ring 1.8s ease-in-out infinite; }
    .rm-clock.is-calm { background: var(--tc-brand-soft); color: var(--tc-brand); }
    .rm-clock.is-calm svg { animation: none; }
    @keyframes rm-ring { 0%, 55%, 100% { transform: rotate(0); } 10%, 30% { transform: rotate(-12deg); } 20%, 40% { transform: rotate(12deg); } }
    .rm-hero-main h2 { margin: 0; font-size: 26px; line-height: 1.2; font-weight: 700; letter-spacing: -.01em; overflow-wrap: anywhere; }
    .rm-hero-note { margin: 8px 0 0; font-size: 15px; line-height: 1.5; opacity: .92; max-width: 62ch; white-space: pre-line; }
    .rm-hero.is-empty .rm-hero-note { color: var(--tc-muted); opacity: 1; }
    .rm-hero-chips { display: flex; flex-wrap: wrap; gap: 8px; margin-top: 14px; }
    .rm-hchip { display: inline-flex; align-items: center; gap: 6px; padding: 5px 11px; border-radius: 999px; background: rgba(255, 255, 255, .18); color: #fff; font-size: 12.5px; font-weight: 600; text-decoration: none; }
    .rm-hchip.is-link:hover { background: rgba(255, 255, 255, .3); }
    .rm-hero-actions { display: flex; flex-wrap: wrap; align-items: center; gap: 10px; margin-top: 18px; }
    .rm-hero-done { min-height: 42px; padding: 0 22px; border: 0; border-radius: 10px; background: #fff; color: var(--tc-ink); font-weight: 700; cursor: pointer; }
    .rm-hero.is-empty .rm-hero-done { background: var(--tc-brand); color: #fff; }
    .rm-hero-stats { display: grid; grid-template-columns: repeat(2, minmax(84px, auto)); gap: 14px 22px; margin: 0; padding-left: 26px; border-left: 1px solid rgba(255, 255, 255, .28); }
    .rm-hero-stats div { display: flex; flex-direction: column-reverse; }
    .rm-hero-stats dt { font-size: 12px; font-weight: 600; opacity: .8; }
    .rm-hero-stats dd { margin: 0; font-size: 30px; line-height: 1.1; font-weight: 700; font-variant-numeric: tabular-nums; }

    /* Composer */
    .rm-composer { border: 1px solid var(--tc-line); border-radius: 16px; background: var(--tc-panel); box-shadow: 0 10px 30px rgba(16, 24, 40, .07); }
    .rm-composer[hidden] { display: none; }
    .rm-composer-head { display: flex; align-items: center; justify-content: space-between; padding: 18px 24px 0; }
    .rm-composer-head h2 { margin: 0; font-size: 20px; font-weight: 700; color: var(--tc-ink); }
    .rm-x { width: 36px; height: 36px; border: 0; border-radius: 9px; background: transparent; color: var(--tc-muted); font-size: 24px; line-height: 1; cursor: pointer; }
    .rm-x:hover { background: var(--tc-band); color: var(--tc-ink); }
    .rm-errors { margin: 14px 24px 0; padding: 10px 14px; border-radius: 10px; background: var(--tc-bad-soft); color: var(--tc-bad); font-size: 13.5px; font-weight: 600; line-height: 1.5; }
    .rm-composer-grid { display: grid; grid-template-columns: minmax(0, 1.5fr) minmax(260px, 1fr); gap: 24px; padding: 18px 24px; }
    .rm-composer-fields { display: flex; flex-direction: column; gap: 16px; }
    .rm-field { display: flex; flex-direction: column; gap: 7px; }
    .rm-field label, .rm-label { font-size: 13px; font-weight: 600; color: var(--tc-ink); display: flex; align-items: center; gap: 8px; flex-wrap: wrap; }
    .rm-field label span, .rm-label span { color: var(--tc-muted); font-weight: 500; }
    .rm-input { width: 100%; min-height: 42px; padding: 9px 12px; border: 1px solid var(--tc-line); border-radius: 10px; background: var(--tc-field); color: var(--tc-ink); font: inherit; font-size: 16px; }
    .rm-input:focus { outline: none; border-color: var(--tc-brand); box-shadow: 0 0 0 3px var(--tc-brand-soft); }
    .rm-input-lg { font-size: 18px; font-weight: 600; min-height: 48px; }
    textarea.rm-input { resize: vertical; line-height: 1.45; }
    .rm-num { width: 84px; text-align: center; }
    .rm-inline { display: inline-block; width: auto; min-height: 36px; padding: 5px 9px; font-size: 14px; }
    .rm-row { display: flex; gap: 14px; flex-wrap: wrap; align-items: flex-start; }
    .rm-row > .rm-field { flex: 0 1 190px; }
    .rm-row > .rm-grow { flex: 1 1 260px; }
    .rm-times { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; }
    .rm-time { position: relative; display: inline-flex; }
    .rm-time input { width: 140px; padding-right: 30px; }
    .rm-time button { position: absolute; right: 4px; top: 50%; transform: translateY(-50%); width: 24px; height: 24px; border: 0; border-radius: 6px; background: transparent; color: var(--tc-muted); font-size: 17px; cursor: pointer; }
    .rm-time button:hover { background: var(--tc-bad-soft); color: var(--tc-bad); }
    .rm-addtime { min-height: 42px; padding: 0 14px; border: 1px dashed var(--tc-brand); border-radius: 10px; background: transparent; color: var(--tc-brand); font-weight: 600; cursor: pointer; }
    .rm-addtime:hover { background: var(--tc-brand-soft); }

    .rm-seg { display: inline-flex; flex-wrap: wrap; gap: 4px; padding: 4px; border-radius: 12px; background: var(--tc-band); border: 1px solid var(--tc-line); align-self: flex-start; }
    .rm-seg label { position: relative; cursor: pointer; }
    .rm-seg input { position: absolute; opacity: 0; pointer-events: none; }
    .rm-seg span { display: block; min-width: 76px; padding: 9px 14px; border-radius: 9px; text-align: center; font-size: 13.5px; font-weight: 600; color: var(--tc-muted); }
    .rm-seg input:checked + span { background: var(--tc-panel); color: var(--tc-brand); box-shadow: 0 1px 3px rgba(16, 24, 40, .14); }
    .rm-seg input:focus-visible + span { outline: 2px solid var(--tc-brand); outline-offset: 1px; }

    .rm-repeat { display: flex; flex-direction: column; gap: 16px; padding: 16px; border-radius: 12px; background: var(--tc-band); border: 1px solid var(--tc-line); }
    .rm-repeat[hidden], .rm-repeat [hidden] { display: none !important; }
    .rm-every { display: flex; align-items: center; gap: 10px; font-weight: 600; font-size: 14px; color: var(--tc-ink); }
    .rm-quick { padding: 3px 10px; border: 1px solid var(--tc-line); border-radius: 999px; background: var(--tc-panel); color: var(--tc-brand); font-size: 12px; font-weight: 600; cursor: pointer; }
    .rm-quick:hover { border-color: var(--tc-brand); }
    .rm-days { display: flex; flex-wrap: wrap; gap: 6px; }
    .rm-days label { position: relative; cursor: pointer; }
    .rm-days input { position: absolute; opacity: 0; pointer-events: none; }
    .rm-days span { display: grid; place-items: center; width: 48px; height: 44px; border-radius: 10px; border: 1px solid var(--tc-line); background: var(--tc-panel); font-size: 13px; font-weight: 700; color: var(--tc-muted); }
    .rm-days input:checked + span { background: var(--tc-brand); border-color: var(--tc-brand); color: #fff; }
    .rm-days input:focus-visible + span { outline: 2px solid var(--tc-brand); outline-offset: 2px; }
    .rm-ends { display: flex; flex-direction: column; gap: 8px; }
    .rm-ends label { display: flex; align-items: center; gap: 8px; font-size: 14px; font-weight: 500; color: var(--tc-ink); cursor: pointer; }

    .rm-linkchip { display: inline-flex; align-items: center; gap: 8px; align-self: flex-start; padding: 6px 8px 6px 12px; border-radius: 999px; background: var(--tc-brand-soft); color: var(--tc-ink); font-size: 13px; font-weight: 600; }
    .rm-linkchip a { color: var(--tc-brand); text-decoration: none; }
    .rm-linkchip button { width: 22px; height: 22px; border: 0; border-radius: 50%; background: transparent; color: var(--tc-muted); cursor: pointer; font-size: 15px; }
    .rm-linkchip button:hover { background: var(--tc-panel); color: var(--tc-bad); }

    .rm-preview { display: flex; flex-direction: column; gap: 10px; padding: 20px; border-radius: 14px; background: var(--tc-brand-soft); align-self: start; position: sticky; top: 84px; }
    .rm-preview-kicker { font-size: 12.5px; font-weight: 700; color: var(--tc-brand); }
    .rm-preview-summary { margin: 0; font-size: 18px; line-height: 1.35; font-weight: 700; color: var(--tc-ink); }
    .rm-preview-list { list-style: none; margin: 4px 0 0; padding: 0; display: flex; flex-direction: column; gap: 6px; }
    .rm-preview-list li { display: flex; justify-content: space-between; gap: 10px; padding: 8px 12px; border-radius: 9px; background: var(--tc-panel); font-size: 13.5px; }
    .rm-preview-list li b { font-weight: 600; color: var(--tc-ink); }
    .rm-preview-list li span { color: var(--tc-muted); font-variant-numeric: tabular-nums; white-space: nowrap; }
    .rm-preview-list li.is-first { outline: 2px solid var(--tc-brand); }
    .rm-preview-error { margin: 0; color: var(--tc-bad); font-size: 13px; font-weight: 600; }
    .rm-preview-error[hidden] { display: none; }
    .rm-preview-foot { margin: 6px 0 0; color: var(--tc-muted); font-size: 12px; line-height: 1.45; }
    .rm-composer-foot { display: flex; gap: 10px; padding: 0 24px 22px; }

    /* Lists */
    .rm-tabs { display: flex; gap: 4px; border-bottom: 1px solid var(--tc-line); }
    .rm-tabs a { display: inline-flex; align-items: center; gap: 8px; padding: 10px 14px; margin-bottom: -1px; border-bottom: 2px solid transparent; color: var(--tc-muted); font-weight: 600; font-size: 14px; text-decoration: none; }
    .rm-tabs a span { min-width: 22px; padding: 1px 7px; border-radius: 999px; background: var(--tc-band); font-size: 12px; text-align: center; }
    .rm-tabs a.is-active { color: var(--tc-brand); border-bottom-color: var(--tc-brand); }
    .rm-tabs a.is-active span { background: var(--tc-brand-soft); color: var(--tc-brand); }
    .rm-group { display: flex; flex-direction: column; gap: 8px; }
    .rm-day { margin: 8px 0 2px; font-size: 13px; font-weight: 700; color: var(--tc-muted); }
    .rm-day.is-ringing { color: var(--rm-ring); }
    .rm-empty { margin: 8px 0; padding: 26px; border: 1px dashed var(--tc-line); border-radius: 12px; text-align: center; color: var(--tc-muted); }

    .rm-item { display: grid; grid-template-columns: 92px minmax(0, 1fr) auto; gap: 16px; align-items: center; padding: 14px 16px; border: 1px solid var(--tc-line); border-radius: 12px; background: var(--tc-panel); }
    .rm-item:hover { border-color: color-mix(in srgb, var(--tc-brand) 40%, var(--tc-line)); }
    .rm-item.is-ringing { border-color: var(--rm-ring); background: var(--rm-ring-soft); }
    .rm-item.is-done { opacity: .72; }
    .rm-item-time { display: flex; align-items: baseline; gap: 4px; color: var(--tc-ink); font-variant-numeric: tabular-nums; }
    .rm-item-time b { font-size: 22px; font-weight: 700; letter-spacing: -.02em; }
    .rm-item-time small { font-size: 12px; font-weight: 600; color: var(--tc-muted); }
    .rm-item.is-ringing .rm-item-time b { color: var(--rm-ring); }
    .rm-item-check { display: grid; place-items: center; width: 34px; height: 34px; border-radius: 50%; background: var(--tc-ok-soft); color: var(--tc-ok); }
    .rm-item-main h4 { margin: 0; font-size: 15.5px; font-weight: 650; color: var(--tc-ink); overflow-wrap: anywhere; }
    .rm-item.is-done h4 { text-decoration: line-through; text-decoration-color: var(--tc-muted); }
    .rm-item-note { margin: 3px 0 0; color: var(--tc-muted); font-size: 13.5px; line-height: 1.45; display: -webkit-box; -webkit-line-clamp: 2; -webkit-box-orient: vertical; overflow: hidden; }
    .rm-chips { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 8px; }
    .rm-chips:empty { display: none; }
    .rm-chip { display: inline-flex; align-items: center; gap: 5px; padding: 3px 9px; border-radius: 999px; background: var(--tc-band); color: var(--tc-muted); font-size: 12px; font-weight: 600; text-decoration: none; }
    .rm-chip.is-repeat { background: var(--tc-brand-soft); color: var(--tc-brand); }
    .rm-chip.is-ringing { background: var(--rm-ring); color: #fff; }
    .rm-chip.is-link { color: var(--tc-brand); }
    .rm-chip.is-link:hover { text-decoration: underline; }
    .rm-item-actions { display: flex; align-items: center; gap: 8px; flex-wrap: wrap; justify-content: flex-end; }
    .rm-btn { display: inline-flex; align-items: center; justify-content: center; min-height: 38px; padding: 0 14px; border: 1px solid var(--tc-line); border-radius: 9px; background: var(--tc-panel); color: var(--tc-ink); font-size: 13px; font-weight: 600; cursor: pointer; list-style: none; }
    .rm-btn::-webkit-details-marker { display: none; }
    .rm-btn:hover { border-color: var(--tc-brand); color: var(--tc-brand); }
    .rm-btn.is-solid { background: var(--rm-ring); border-color: var(--rm-ring); color: #fff; }
    .rm-btn.is-icon { width: 38px; padding: 0; }
    .rm-more { position: relative; }
    .rm-menu { position: absolute; right: 0; top: calc(100% + 6px); z-index: 20; min-width: 170px; padding: 6px; border: 1px solid var(--tc-line); border-radius: 12px; background: var(--tc-panel); box-shadow: 0 12px 32px rgba(16, 24, 40, .16); display: flex; flex-direction: column; }
    .rm-menu a, .rm-menu button { display: block; width: 100%; padding: 9px 10px; border: 0; border-radius: 8px; background: transparent; color: var(--tc-ink); font-size: 13.5px; text-align: left; text-decoration: none; cursor: pointer; }
    .rm-menu a:hover, .rm-menu button:hover { background: var(--tc-band); }
    .rm-menu .is-danger { color: var(--tc-bad); }

    .rm button:focus-visible, .rm a:focus-visible, .rm summary:focus-visible { outline: 2px solid var(--tc-brand); outline-offset: 2px; }

    @media (max-width: 1100px) {
        .rm-hero { grid-template-columns: minmax(0, 1fr); gap: 18px; }
        .rm-hero-stats { grid-template-columns: repeat(4, minmax(0, 1fr)); padding: 16px 0 0; border-left: 0; border-top: 1px solid rgba(255, 255, 255, .28); }
        .rm-composer-grid { grid-template-columns: minmax(0, 1fr); }
        .rm-preview { position: static; }
    }
    @media (max-width: 640px) {
        .rm-hero { padding: 22px 18px; }
        .rm-hero-big { font-size: 54px; }
        .rm-hero-stats { grid-template-columns: repeat(2, minmax(0, 1fr)); }
        .rm-item { grid-template-columns: minmax(0, 1fr); gap: 10px; }
        .rm-item-actions { justify-content: flex-start; }
        .rm-composer-head, .rm-composer-grid, .rm-composer-foot { padding-left: 16px; padding-right: 16px; }
        .rm-seg span { min-width: 0; padding: 9px 11px; }
    }
    @media (prefers-reduced-motion: reduce) { .rm-clock svg { animation: none; } }
</style>
