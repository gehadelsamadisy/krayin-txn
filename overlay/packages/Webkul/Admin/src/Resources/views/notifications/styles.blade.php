{{-- Styles for notification rows and the bell (admin top bar and the "See all" pages). --}}
<style>
    .txn-note { display: flex; gap: 10px; align-items: flex-start; padding: 10px 14px; color: #111827; text-decoration: none; border-bottom: 1px solid #f1f2f4; }
    .txn-note:hover { background: #f6f8fb; }
    .txn-note.is-unread { background: #eef6fd; }
    .txn-note.is-unread:hover { background: #e3f0fc; }
    .txn-note-dot { flex: none; width: 9px; height: 9px; margin-top: 6px; border-radius: 50%; }
    .txn-note-main { min-width: 0; display: flex; flex-direction: column; gap: 1px; }
    .txn-note-title { font-weight: 600; font-size: 14px; line-height: 1.35; }
    .txn-note-body { color: #4b5563; font-size: 13px; line-height: 1.35; overflow-wrap: anywhere; }
    .txn-note-meta { color: #6b7280; font-size: 12px; }
    .txn-note-meta strong { color: #0e90d9; }
    .dark .txn-note { color: #f3f4f6; border-bottom-color: #1f2937; }
    .dark .txn-note:hover { background: #111827; }
    .dark .txn-note.is-unread { background: #0c2235; }
    .dark .txn-note-body, .dark .txn-note-meta { color: #9ca3af; }

    .txn-bell { position: relative; display: flex; }
    .txn-bell-btn { position: relative; }
    .txn-bell-count { position: absolute; top: -2px; right: -4px; min-width: 18px; height: 18px; padding: 0 5px; border-radius: 999px; background: #d1453b; color: #fff; font: 700 11px/18px system-ui, sans-serif; text-align: center; }
    .txn-bell-panel { position: absolute; right: 0; top: calc(100% + 8px); z-index: 10060; width: min(380px, calc(100vw - 24px)); max-height: min(520px, calc(100vh - 90px)); display: flex; flex-direction: column; background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; box-shadow: 0 12px 32px rgba(17, 24, 39, .18); overflow: hidden; }
    .dark .txn-bell-panel { background: #111827; border-color: #374151; }
    .txn-bell-head { display: flex; align-items: center; justify-content: space-between; gap: 10px; padding: 12px 14px; border-bottom: 1px solid #e5e7eb; }
    .dark .txn-bell-head { border-bottom-color: #374151; color: #f3f4f6; }
    .txn-bell-head button { border: 0; background: none; color: #0e90d9; font-weight: 600; font-size: 13px; cursor: pointer; }
    .txn-bell-items { overflow-y: auto; flex: 1 1 auto; }
    .txn-bell-empty { margin: 0; padding: 22px 16px; color: #6b7280; font-size: 13px; text-align: center; }
    .txn-bell-all { display: block; padding: 10px 14px; text-align: center; font-weight: 600; font-size: 13px; color: #0e90d9; border-top: 1px solid #e5e7eb; text-decoration: none; }
    .dark .txn-bell-all { border-top-color: #374151; }
</style>
