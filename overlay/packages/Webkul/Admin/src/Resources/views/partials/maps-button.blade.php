{{-- "Open in Maps" for one place. Data: $maps (Support\Contact\MapsLink::for, may be null), optional $text, $class.
     Android: the phone's "Open with" chooser (geo: link). iPhone: a small menu (Apple Maps, Google Maps, Waze).
     Computer / no script: Google Maps in a new tab (the plain link). Map popups use the same data-maps-* attributes. --}}
@if (! empty($maps))
    <a href="{{ $maps['google'] }}" target="_blank" rel="noopener" class="{{ $class ?? 'txn-maps-btn' }}"
        data-maps-geo="{{ $maps['geo'] }}" data-maps-apple="{{ $maps['apple'] }}" data-maps-waze="{{ $maps['waze'] }}"
        title="{{ ! empty($maps['area']) ? 'Only the ZIP code is known: shows the ZIP area (Google Maps outlines it in red)' : ($maps['exact'] ? 'Show the exact point on the map' : 'Show on the map by address (no exact point saved)') }}">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s-7-6.2-7-12a7 7 0 0 1 14 0c0 5.8-7 12-7 12z"/><circle cx="12" cy="10" r="2.5"/></svg>
        <span>{{ $text ?? 'Open in Maps' }}</span>
    </a>
@elseif (! empty($disabledText))
    {{-- Nothing to show: a greyed-out button that says why. --}}
    <span class="{{ $class ?? 'txn-maps-btn' }} is-disabled" aria-disabled="true" title="{{ $disabledText }}">
        <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 22s-7-6.2-7-12a7 7 0 0 1 14 0c0 5.8-7 12-7 12z"/><circle cx="12" cy="10" r="2.5"/></svg>
        <span>{{ $disabledText }}</span>
    </span>
@endif

@pushOnce('scripts')
    <style>
        .txn-maps-btn { display: inline-flex; align-items: center; gap: 6px; padding: 5px 10px; border: 1px solid #d1d5db; border-radius: 8px; background: #fff; color: #1f2937; font-size: 13px; font-weight: 600; text-decoration: none; white-space: nowrap; }
        .txn-maps-btn:hover { border-color: #0e90d9; color: #0e90d9; }
        .dark .txn-maps-btn { background: #111827; border-color: #374151; color: #e5e7eb; }
        .txn-maps-btn.is-disabled { opacity: .5; cursor: not-allowed; }
        .txn-maps-btn.is-disabled:hover { border-color: #d1d5db; color: #1f2937; }
        .txn-maps-sheet { position: fixed; inset: 0; z-index: 100000; display: flex; align-items: flex-end; justify-content: center; background: rgba(0, 0, 0, .35); }
        .txn-maps-sheet > div { width: 100%; max-width: 420px; margin: 0 10px 14px; padding-bottom: env(safe-area-inset-bottom); display: flex; flex-direction: column; gap: 8px; }
        .txn-maps-sheet a, .txn-maps-sheet button { display: flex; align-items: center; justify-content: center; min-height: 54px; border: 0; border-radius: 14px; background: #fff; color: #0b6fd1; font: 600 17px/1 system-ui, -apple-system, sans-serif; text-decoration: none; cursor: pointer; }
        .txn-maps-sheet .is-group { display: flex; flex-direction: column; gap: 1px; border-radius: 14px; overflow: hidden; background: #d1d5db; }
        .txn-maps-sheet .is-group a { border-radius: 0; }
        .txn-maps-sheet button { color: #1f2937; }
    </style>
    <script>
        (() => {
            if (window.txnMapsReady) return;
            window.txnMapsReady = true;

            const ua = navigator.userAgent || '';
            const isIphone = /iPhone|iPad|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
            const isAndroid = /Android/i.test(ua);

            const sheet = (links) => {
                const box = document.createElement('div');
                box.className = 'txn-maps-sheet';
                box.setAttribute('role', 'dialog');
                box.setAttribute('aria-label', 'Open in');
                const inner = document.createElement('div');
                const group = document.createElement('div');
                group.className = 'is-group';
                [['Apple Maps', links.apple], ['Google Maps', links.google], ['Waze', links.waze]].forEach(([name, href]) => {
                    if (! href) return;
                    const a = Object.assign(document.createElement('a'), { href, textContent: name, target: '_blank', rel: 'noopener' });
                    a.addEventListener('click', () => setTimeout(() => box.remove(), 300));
                    group.appendChild(a);
                });
                const cancel = Object.assign(document.createElement('button'), { type: 'button', textContent: 'Cancel' });
                cancel.addEventListener('click', () => box.remove());
                box.addEventListener('click', (event) => { if (event.target === box) box.remove(); });
                inner.append(group, cancel);
                box.appendChild(inner);
                document.body.appendChild(box);
                group.querySelector('a')?.focus();
            };

            // One listener for every button, also the ones built later (map popups).
            document.addEventListener('click', (event) => {
                const link = event.target.closest && event.target.closest('[data-maps-geo]');
                if (! link) return;

                if (isAndroid) {
                    event.preventDefault();
                    window.location.href = link.dataset.mapsGeo;
                } else if (isIphone) {
                    event.preventDefault();
                    sheet({ apple: link.dataset.mapsApple, google: link.getAttribute('href'), waze: link.dataset.mapsWaze });
                }
                // Computers: the plain link (Google Maps in a new tab).
            });

            document.addEventListener('keydown', (event) => {
                if (event.key === 'Escape') document.querySelector('.txn-maps-sheet')?.remove();
            });
        })();
    </script>
@endPushOnce
