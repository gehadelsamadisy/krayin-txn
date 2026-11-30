{{-- My work > Route: the worker's day on the map (MyWorkController::route, WorkerRouteService). --}}
<x-admin::layouts>
    <x-slot:title>
        My work: route
    </x-slot>

    @include('admin::portal.my-work.partials.styles')

    @push('styles')
        <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
        <style>
            .mw-marker { align-items: center; border: 2px solid #fff; border-radius: 50%; box-shadow: 0 1px 4px rgba(0, 0, 0, .45); color: #fff; display: flex; font: 700 13px/1 Inter, Arial, sans-serif; height: 30px; justify-content: center; width: 30px; }
            .mw-marker.is-start { background: #374151; }
            .mw-marker.is-done { opacity: .5; }
            .mw-marker-icon { background: none; border: 0; }
            .mw-popup { color: #1f2937; font: 14px/1.5 Inter, Arial, sans-serif; }
            .mw-popup strong { display: block; }
            .mw-popup a { color: #0e90d9; font-weight: 600; }
        </style>
    @endpush

    @php
        $time = fn ($value) => $value->format($value->minute ? 'g:i A' : 'g A');
        $duration = fn (int $minutes) => $minutes >= 60
            ? intdiv($minutes, 60).' h'.($minutes % 60 ? ' '.($minutes % 60).' min' : '')
            : $minutes.' min';
        $stops = $route['stops'];
        $summary = $stops
            ? '<strong>'.count($stops).'</strong> '.\Illuminate\Support\Str::plural('stop', count($stops)).' · <strong>'.e($duration($route['drive_minutes'])).'</strong> driving · <strong>'.e($route['miles']).'</strong> mi'
            : null;

        $markers = [];
        if ($route['start'] && $stops) {
            $markers[] = ['start' => true, 'label' => 'S', 'lat' => $route['start'][0], 'lon' => $route['start'][1], 'title' => 'Start', 'line' => $worker->start_address, 'url' => null, 'done' => false];
        }
        foreach ($stops as $number => $stop) {
            $markers[] = [
                'start' => false,
                'label' => (string) ($number + 1),
                'lat' => $stop['lat'],
                'lon' => $stop['lon'],
                'title' => ($number + 1).'. '.$stop['customer'],
                'line' => $time($stop['start']).' – '.$time($stop['end']).($stop['done'] ? ' (done)' : ''),
                'url' => route('admin.my_work.visits.show', $stop['activity_id']),
                'done' => $stop['done'],
            ];
        }
        $mapData = ['color' => $route['color'], 'geometry' => $route['geometry'], 'markers' => $markers];
        $mapsUrl = fn ($address) => 'https://www.google.com/maps/search/?api=1&query='.rawurlencode((string) $address);
    @endphp

    <div class="mw" v-pre style="--mw-route: {{ $route['color'] }}">
        @include('admin::portal.my-work.partials.head', [
            'tab' => 'route',
            'title' => $day->isSameDay($today) ? 'Today, '.$day->format('l M j') : $day->format('l, M j, Y'),
            'summary' => $summary,
            'date' => $day,
            'step' => 1,
            'isCurrent' => $day->isSameDay($today),
        ])

        @if ($route['estimated'])
            <div class="mw-notice" role="status">The road map service could not be reached: straight lines and estimated drive times. Reload to try again.</div>
        @endif

        @if (! $stops && ! $route['off_map'])
            <div class="mw-panel mw-empty">
                <strong>No visits on this day</strong>
                Nothing to drive to.
            </div>
        @else
            @if ($stops)
                <div class="mw-panel" style="overflow: hidden;">
                    <div id="mw-map" class="mw-map" role="region" aria-label="Route map" style="border-radius: 0;"></div>
                </div>
            @endif

            <div class="mw-panel" style="overflow: hidden;">
                @if ($stops && $route['start'])
                    <div class="mw-stop">
                        <span class="mw-pin is-start" aria-hidden="true">S</span>
                        <div>
                            <strong>Start{{ $stops[0]['leg'] ? ': leave by '.$stops[0]['leg']['depart']->format('g:i A') : '' }}</strong>
                            <div class="mw-sub">{{ $worker->start_address }}</div>
                        </div>
                    </div>
                @endif

                @foreach ($stops as $number => $stop)
                    @if ($stop['leg'])
                        <div class="mw-drive">&darr; {{ $duration($stop['leg']['minutes']) }} · {{ $stop['leg']['miles'] }} mi</div>
                    @endif
                    <div @class(['mw-stop', 'is-done' => $stop['done']])>
                        <span class="mw-pin" aria-hidden="true">{{ $number + 1 }}</span>
                        <div style="display: flex; flex-direction: column; gap: 8px; min-width: 0;">
                            <div>
                                <strong>{{ $time($stop['start']) }} – {{ $time($stop['end']) }}</strong>
                                @if ($stop['done'])
                                    <span class="mw-chip is-done">Done</span>
                                @endif
                                @if ($stop['late_minutes'])
                                    <span class="mw-chip is-past">About {{ $stop['late_minutes'] }} min late</span>
                                @endif
                                <div style="font-weight: 600; overflow-wrap: anywhere;">{{ $stop['customer'] }}</div>
                                <div class="mw-sub">{{ $stop['address'] }}</div>
                            </div>
                            <div class="mw-actions">
                                @if ($stop['address'])
                                    <a class="mw-btn" href="{{ $mapsUrl($stop['address']) }}" target="_blank" rel="noopener">Open in Maps</a>
                                @endif
                                <a class="mw-btn" href="{{ route('admin.my_work.visits.show', $stop['activity_id']) }}">Details</a>
                            </div>
                        </div>
                    </div>
                @endforeach

                @if ($route['back'])
                    <div class="mw-drive">&darr; {{ $duration($route['back']['minutes']) }} · {{ $route['back']['miles'] }} mi</div>
                    <div class="mw-stop">
                        <span class="mw-pin is-start" aria-hidden="true">S</span>
                        <div><strong>Back about {{ $route['back']['arrive']->format('g:i A') }}</strong></div>
                    </div>
                @endif

                @if ($route['off_map'])
                    <div class="mw-stop" style="grid-template-columns: 1fr;">
                        <div class="mw-sub">
                            Not on the map:
                            @foreach ($route['off_map'] as $entry)
                                <div>
                                    <a href="{{ route('admin.my_work.visits.show', $entry['activity_id']) }}" style="text-decoration: underline;">{{ $time($entry['start']) }}</a>
                                    {{ $entry['customer'] }} ({{ $entry['reason'] }})
                                </div>
                            @endforeach
                        </div>
                    </div>
                @endif
            </div>
        @endif
    </div>

    @if ($stops)
        @pushOnce('scripts')
            <script type="application/json" id="mw-data">@json($mapData)</script>
            <script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>
            <script>
                (() => {
                    const data = JSON.parse(document.getElementById('mw-data').textContent);

                    const popupFor = (point) => {
                        const box = document.createElement('div');
                        box.className = 'mw-popup';
                        const title = document.createElement('strong');
                        title.textContent = point.title;
                        box.appendChild(title);
                        if (point.line) {
                            box.appendChild(Object.assign(document.createElement('div'), { textContent: point.line }));
                        }
                        if (point.url) {
                            box.appendChild(Object.assign(document.createElement('a'), { href: point.url, textContent: 'Open visit' }));
                        }
                        return box;
                    };

                    const iconFor = (point) => {
                        const pin = document.createElement('div');
                        pin.className = 'mw-marker' + (point.start ? ' is-start' : '') + (point.done ? ' is-done' : '');
                        pin.textContent = point.label;
                        if (! point.start) {
                            pin.style.backgroundColor = data.color;
                        }
                        return L.divIcon({ html: pin, className: 'mw-marker-icon', iconSize: [30, 30], iconAnchor: [15, 15], popupAnchor: [0, -15] });
                    };

                    const init = () => {
                        const element = document.getElementById('mw-map');
                        if (! element || ! window.L) {
                            return;
                        }

                        const map = L.map(element).setView([29.76, -95.37], 9);
                        L.tileLayer('https://tile.openstreetmap.org/{z}/{x}/{y}.png', {
                            maxZoom: 19,
                            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors',
                        }).addTo(map);

                        // Geometry is [lon, lat] (GeoJSON order, as OSRM returns it).
                        if (data.geometry.length > 1) {
                            const path = data.geometry.map(([lon, lat]) => [lat, lon]);
                            L.polyline(path, { color: '#ffffff', weight: 8, opacity: 0.9, interactive: false }).addTo(map);
                            L.polyline(path, { color: data.color, weight: 5, opacity: 0.9 }).addTo(map);
                        }

                        const points = data.markers.map((point) => {
                            L.marker([point.lat, point.lon], { icon: iconFor(point), zIndexOffset: point.start ? 0 : 1000, title: point.title })
                                .bindPopup(popupFor(point))
                                .addTo(map);
                            return [point.lat, point.lon];
                        });

                        if (points.length === 1) {
                            map.setView(points[0], 13);
                        } else if (points.length > 1) {
                            map.fitBounds(points, { padding: [30, 30], maxZoom: 14 });
                        }
                    };

                    // Vue re-renders the page content when it mounts on "load", so the map is created after that.
                    window.addEventListener('load', () => setTimeout(init, 0));
                })();
            </script>
        @endPushOnce
    @endif
</x-admin::layouts>
