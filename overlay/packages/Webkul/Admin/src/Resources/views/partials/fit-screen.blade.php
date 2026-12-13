{{-- Chat pages: the chat fills exactly the screen height that is left, so the typing box is always
     visible and only the messages scroll (never the page).
     Mark-up:
       .txn-fit        the box to size (a grid or column). Its sections become columns.
       .txn-fit-col    a wrapper between a section and the scrolling part (also a column).
       .txn-fit-grow   the part that takes the free height and scrolls (message list, conversation list).
       data-fit-bottom on a .txn-fit-grow: kept scrolled to the newest message (bottom).
       data-fit-mobile on .txn-fit: also on narrow screens (the worker's phone); otherwise only from 900px.
       data-fit-key    on .txn-fit: localStorage key of a height the user dragged to; used instead of the fit.
     When the box starts too low on the page (notes above it), the page scrolls once so the chat fills the screen. --}}
@pushOnce('styles')
    <style>
        .txn-fit { min-height: 0; }
        .txn-fit.is-fitted { align-items: stretch !important; }
        .txn-fit.is-fitted > section, .txn-fit.is-fitted > nav { display: flex; flex-direction: column; min-height: 0; max-height: none !important; overflow: hidden; }
        .txn-fit.is-fitted .txn-fit-col { flex: 1 1 auto; min-height: 0; display: flex; flex-direction: column; }
        .txn-fit.is-fitted .txn-fit-grow { flex: 1 1 auto; min-height: 0; max-height: none !important; overflow-y: auto; }
        /* .is-column: the box itself is the column (one panel: messages + reply box). */
        .txn-fit.is-fitted.is-column { display: flex; flex-direction: column; }
        .txn-fit.is-fitted.is-column > :not(.txn-fit-col):not(.txn-fit-grow) { flex: none; }
        /* Everything else (headers, search, the reply box) keeps its own height. */
        .txn-fit.is-fitted > section > :not(.txn-fit-col):not(.txn-fit-grow),
        .txn-fit.is-fitted .txn-fit-col > :not(.txn-fit-col):not(.txn-fit-grow) { flex: none; }
    </style>
@endPushOnce

@pushOnce('scripts')
    <script>
        (() => {
            const MIN = 360, GAP = 16;

            const fit = () => {
                document.querySelectorAll('.txn-fit').forEach((box) => {
                    if (! box.hasAttribute('data-fit-mobile') && window.innerWidth < 900) {
                        box.style.height = '';
                        box.classList.remove('is-fitted');
                        return;
                    }

                    const bar = document.querySelector('header.sticky, .mw-bar');
                    const barHeight = bar ? bar.offsetHeight : 0;
                    const top = box.getBoundingClientRect().top + window.scrollY;
                    let height = window.innerHeight - top - GAP;

                    // Starts too low (notes above it): scroll the page once so the chat fills the screen.
                    if (height < MIN + 120) {
                        height = window.innerHeight - barHeight - GAP * 2;
                        if (! box.dataset.fitScrolled) {
                            box.dataset.fitScrolled = '1';
                            window.scrollTo({ top: Math.max(0, top - barHeight - GAP) });
                        }
                    }

                    // data-fit-key: a height the user dragged to (yelp-chat-thread grip) wins over the screen fit.
                    let chosen = null;
                    try { chosen = box.dataset.fitKey ? parseInt(localStorage.getItem(box.dataset.fitKey) || '', 10) : null; } catch (e) {}
                    if (chosen) height = chosen;

                    box.style.height = Math.max(MIN, Math.floor(height)) + 'px';
                    box.classList.add('is-fitted');
                    box.querySelectorAll('[data-fit-bottom]').forEach((list) => { list.scrollTop = list.scrollHeight; });
                });
            };

            window.txnFitScreen = fit;
            const start = () => setTimeout(fit, 0);
            if (document.readyState === 'complete') { start(); } else { window.addEventListener('load', start); }
            let timer = null;
            window.addEventListener('resize', () => { clearTimeout(timer); timer = setTimeout(fit, 100); });
        })();
    </script>
@endPushOnce
