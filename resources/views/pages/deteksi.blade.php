@extends('layouts.app', ['title' => 'Deteksi - Sistem Deteksi Gempa IoT'])
@section('main-content')
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" integrity="sha256-p4NxAoJBhIIN+hmNHrzRCf9tD/miZyoHS5obTRR9BMY=" crossorigin="" />
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" integrity="sha256-20nQCchB9co0qIjJZRGuk2/Z9VM+kNiyxNV1lvTlZBo=" crossorigin=""></script>
<style>
    #map-respons-warga .leaflet-pane { z-index: 10 !important; }
    #map-respons-warga .leaflet-top, #map-respons-warga .leaflet-bottom { z-index: 20 !important; }
    .custom-node-icon, .warga-pin-icon { background: transparent !important; border: none !important; }

    /* Pulsing ring animation for butuh_bantuan markers */
    @keyframes pulse-ring {
        0% { transform: scale(1); opacity: 0.8; }
        70% { transform: scale(2.2); opacity: 0; }
        100% { transform: scale(2.2); opacity: 0; }
    }
    .warga-sos-pulse {
        position: relative;
    }
    .warga-sos-pulse::before {
        content: '';
        position: absolute;
        inset: -2px;
        border-radius: 50%;
        background: rgba(239, 68, 68, 0.5);
        animation: pulse-ring 1.5s ease-out infinite;
        z-index: -1;
    }
</style>
@include('components.navbar', ['title' => 'Deteksi dan Peta Respons Warga', 'subtitle' => 'Riwayat kejadian getaran dan hasil verifikasi konsensus 2 node'])

<main class="p-6 space-y-5">
    {{-- ═══ Table Card ═══ --}}
    <div class="bg-white p-5 rounded-2xl border border-brand-border shadow-sm">
        {{-- Filter tabs --}}
        <div class="flex items-center justify-between mb-4">
            <div class="flex items-center gap-2" id="filterTabContainer">
                <a href="{{ url('/deteksi') }}" data-filter=""
                   class="rounded-full px-4 py-1.5 text-[11px] font-semibold transition {{ $filter === '' ? 'bg-brand-text text-white shadow-sm' : 'bg-[#F3F5F1] text-brand-muted hover:text-brand-text' }}">
                    Semua
                </a>
                <a href="{{ url('/deteksi?filter=gempa') }}" data-filter="gempa"
                   class="rounded-full px-4 py-1.5 text-[11px] font-semibold transition {{ $filter === 'gempa' ? 'bg-brand-text text-white shadow-sm' : 'bg-[#F3F5F1] text-brand-muted hover:text-brand-text' }}">
                    Gempa terkonfirmasi
                </a>
                <a href="{{ url('/deteksi?filter=gangguan') }}" data-filter="gangguan"
                   class="rounded-full px-4 py-1.5 text-[11px] font-semibold transition {{ $filter === 'gangguan' ? 'bg-brand-text text-white shadow-sm' : 'bg-[#F3F5F1] text-brand-muted hover:text-brand-text' }}">
                    Gangguan lokal
                </a>
                <a href="{{ url('/deteksi?filter=uji_coba') }}" data-filter="uji_coba"
                   class="rounded-full px-4 py-1.5 text-[11px] font-semibold transition {{ $filter === 'uji_coba' ? 'bg-brand-text text-white shadow-sm' : 'bg-[#F3F5F1] text-brand-muted hover:text-brand-text' }}">
                    Uji coba
                </a>
            </div>
        </div>

        {{-- Table --}}
        <div class="overflow-x-auto">
            <table class="w-full text-left text-xs">
                <thead>
                    <tr class="border-b text-brand-muted uppercase text-[10px] font-bold tracking-wide">
                        <th class="py-3">WAKTU</th>
                        <th>LOKASI</th>
                        <th>NODE</th>
                        <th>SELISIH</th>
                        <th>KONSENSUS</th>
                        <th>TINGKAT GETARAN</th>
                        <th>RESPONS WARGA</th>
                    </tr>
                </thead>
                <tbody id="detectionRows" class="divide-y">
                    @forelse($deteksi as $item)
                        @php
                            $lokasiName = optional(optional($item->perangkatA)->lokasi)->nama_lokasi ?? optional($lokasi)->nama_lokasi ?? '-';
                            $nodeLabel = optional($item->perangkatA)->kode_perangkat ?? '-';
                            if ($item->perangkatB) $nodeLabel .= ' + ' . $item->perangkatB->kode_perangkat;
                            $jedaFormatted = $item->jeda_waktu_node !== null ? number_format((float)$item->jeda_waktu_node, 1, ',', '.') . ' dtk' : '–';
                            $isKonsensus = $item->status_konsensus;
                            $keparahanKey = strtolower($item->tingkat_keparahan ?? '');

                            // Respons warga (selalu 'Tidak ada notifikasi' untuk gangguan lokal)
                            $isGangguanRow = in_array($item->jenis, ['gangguan_lokal', 'gangguan'], true) || ! $item->status_konsensus;
                            if ($isGangguanRow) {
                                $responsText = 'Tidak ada notifikasi';
                            } else {
                                $responsAman = $item->responsWarga->where('status', 'aman')->count();
                                $responsBantuan = $item->responsWarga->where('status', 'butuh_bantuan')->count();
                                $responsBelum = $item->responsWarga->whereNull('status')->count();
                                $responsTotal = $item->responsWarga->count();
                                $responsText = $responsTotal > 0
                                    ? "{$responsAman} aman · {$responsBantuan} bantuan · {$responsBelum} belum"
                                    : '-';
                            }

                            // Jenis label for keparahan badge
                            $keparahanLabel = $item->tingkat_keparahan ? ucfirst($item->tingkat_keparahan) : ($item->jenis === 'gangguan_lokal' ? 'Gangguan lokal' : '-');
                            $keparahanClass = match($keparahanKey) {
                                'kuat' => 'bg-red-100 text-red-800',
                                'sedang' => 'bg-amber-100 text-amber-800',
                                'ringan' => 'bg-gray-100 text-gray-700',
                                default => $item->jenis === 'gangguan_lokal' ? 'bg-amber-100 text-amber-800' : 'bg-gray-100 text-gray-700',
                            };

                            // Waktu formatting
                            $waktuCarbon = $item->waktu_node_a?->timezone(config('app.display_timezone'));
                            $isToday = $waktuCarbon && $waktuCarbon->isToday();
                            $isYesterday = $waktuCarbon && $waktuCarbon->isYesterday();
                            $waktuPrefix = $isToday ? 'Hari ini' : ($isYesterday ? 'Kemarin' : ($waktuCarbon ? $waktuCarbon->format('d M') : ''));
                            $waktuTime = $waktuCarbon ? $waktuCarbon->format('H:i:s') : '-';
                        @endphp
                        <tr data-live-id="{{ $item->getKey() }}" data-deteksi-id="{{ $item->getKey() }}" class="cursor-pointer hover:bg-gray-50 transition {{ $loop->first ? 'bg-blue-50/40' : '' }}">
                            <td class="py-3 font-mono text-[11px]">
                                <span class="font-medium text-brand-text">{{ $waktuPrefix }}</span>
                                {{ $waktuTime }}
                            </td>
                            <td class="font-medium">{{ $lokasiName }}</td>
                            <td>
                                <span class="font-medium">{{ str_replace(['ND-001','ND-002'],['Node A','Node B'], $nodeLabel) }}</span>
                            </td>
                            <td class="font-mono">{{ $jedaFormatted }}</td>
                            <td>
                                <span class="status-pill px-2 py-1 text-[10px] font-bold {{ $isKonsensus ? 'bg-emerald-100 text-emerald-800' : 'bg-gray-100 text-gray-700' }}">
                                    {{ $isKonsensus ? 'Terpenuhi' : 'Tidak terpenuhi' }}
                                </span>
                            </td>
                            <td>
                                <span class="status-pill px-2 py-1 text-[10px] font-bold {{ $keparahanClass }}">
                                    {{ $keparahanLabel }}
                                </span>
                            </td>
                            <td class="text-[10px] text-brand-muted">{{ $responsText }}</td>
                        </tr>
                    @empty
                        <tr data-live-empty>
                            <td colspan="7" class="py-8 text-center text-brand-muted">Belum ada data deteksi</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        <div class="mt-4">{{ $deteksi->links() }}</div>
    </div>

    {{-- ═══ Detail Panel + Lokasi Respons ═══ --}}
    <div class="grid grid-cols-5 gap-4" id="detailSection">
        {{-- Detail Deteksi: 2 cols --}}
        <div class="col-span-2 bg-white p-5 rounded-2xl border border-brand-border shadow-sm">
            <div class="flex items-center justify-between mb-1">
                <h3 class="text-sm font-bold text-brand-text">Detail Deteksi</h3>
                @if($deteksiDetail)
                    @php
                        $badgeClass = match($deteksiDetail['jenis_label']) {
                            'Gempa' => 'bg-red-100 text-red-800',
                            'Uji coba' => 'bg-blue-100 text-blue-800',
                            default => 'bg-amber-100 text-amber-800',
                        };
                    @endphp
                    <span id="detailJenisBadge" class="status-pill px-2 py-1 text-[10px] font-bold {{ $badgeClass }}">{{ $deteksiDetail['jenis_label'] }}</span>
                @endif
            </div>
            <p id="detailSubtitle" class="text-[10px] text-brand-muted mb-5">
                @if($deteksiDetail)
                    {{ $deteksiDetail['waktu_full'] }} · {{ $deteksiDetail['lokasi'] }}
                @else
                    Pilih baris deteksi di tabel
                @endif
            </p>

            {{-- Timeline --}}
            <div id="detailTimeline" class="relative pl-5 space-y-5">
                @if($deteksiDetail && isset($deteksiDetail['timeline']))
                    {{-- Vertical line --}}
                    <div class="absolute left-[7px] top-1 bottom-1 w-px bg-gray-200"></div>

                    @foreach($deteksiDetail['timeline'] as $step)
                        @php
                            $dotColor = match($step['color']) {
                                'blue' => 'bg-blue-500',
                                'amber' => 'bg-amber-500',
                                'green' => 'bg-emerald-500',
                                default => 'bg-gray-400',
                            };
                        @endphp
                        <div class="relative">
                            <span class="absolute -left-5 top-0.5 w-3.5 h-3.5 rounded-full {{ $dotColor }} border-2 border-white shadow-sm"></span>
                            <p class="text-xs font-bold text-brand-text">{{ $step['title'] }}</p>
                            <p class="text-[10px] text-brand-muted mt-0.5">{{ $step['detail'] }}</p>
                        </div>
                    @endforeach
                @else
                    <p class="text-xs text-brand-muted">Tidak ada data detail</p>
                @endif
            </div>
        </div>

        {{-- Lokasi dan Respons Warga: 3 cols --}}
        <div class="col-span-3 bg-white p-5 rounded-2xl border border-brand-border shadow-sm flex flex-col justify-between">
            <div>
                <div class="flex items-center justify-between mb-3">
                    <div>
                        <h3 class="text-sm font-bold text-brand-text">Peta Sebaran & Respons Warga</h3>
                        <p class="text-[10px] text-brand-muted">Titik sensor diagonal & koordinat GPS warga real-time</p>
                    </div>
                    @if($deteksiDetail)
                        <div class="flex items-center gap-3 text-[11px] font-semibold">
                            <div class="flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-emerald-50 border border-emerald-200 text-emerald-800">
                                <span class="w-2.5 h-2.5 rounded-full bg-emerald-500"></span>
                                Aman <span id="respAmanCount" class="font-bold">{{ $deteksiDetail['respons_warga']['aman'] }}</span>
                            </div>
                            <div class="flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-red-50 border border-red-200 text-red-800">
                                <span class="w-2.5 h-2.5 rounded-full bg-red-500 animate-pulse"></span>
                                Butuh bantuan <span id="respBantuanCount" class="font-bold">{{ $deteksiDetail['respons_warga']['butuh_bantuan'] }}</span>
                            </div>
                            <div class="flex items-center gap-1.5 px-2.5 py-1 rounded-full bg-gray-100 border border-gray-200 text-gray-700">
                                <span class="w-2.5 h-2.5 rounded-full bg-gray-400"></span>
                                Belum merespons <span id="respBelumCount" class="font-bold">{{ $deteksiDetail['respons_warga']['belum_merespons'] }}</span>
                            </div>
                        </div>
                    @endif
                </div>

                {{-- Real-time Leaflet Map Container --}}
                <div id="map-respons-warga" class="w-full rounded-xl border border-brand-border overflow-hidden mb-4 shadow-inner" style="height: 320px; z-index: 1;"></div>
            </div>

            {{-- Warga needing help list --}}
            <div>
                <div class="text-[11px] font-bold text-brand-text mb-2 flex items-center justify-between">
                    <span>Daftar Warga Butuh Bantuan</span>
                    <span class="text-[10px] text-brand-muted font-normal">Klik "Buka di peta" untuk fokus ke lokasi warga</span>
                </div>
                <div class="space-y-2 max-h-[140px] overflow-y-auto pr-1" id="respBantuanList">
                    @if($deteksiDetail && count($deteksiDetail['respons_warga']['list_bantuan']) > 0)
                        @foreach($deteksiDetail['respons_warga']['list_bantuan'] as $w)
                            <div class="flex items-center justify-between p-2.5 rounded-xl bg-red-50/50 border border-red-100 hover:border-red-200 transition">
                                <div class="flex items-center gap-3">
                                    <span class="w-2.5 h-2.5 rounded-full bg-red-500 shrink-0"></span>
                                    <div>
                                        <div class="flex items-center gap-2">
                                            <p class="text-xs font-bold text-brand-text">{{ $w['nama'] }}</p>
                                            <span class="text-[10px] font-mono text-gray-500">Rumah {{ $w['nomor_rumah'] ?? '-' }}</span>
                                        </div>
                                        <p class="text-[10px] text-brand-muted">Lapor {{ $w['waktu'] ?? '-' }} · <span class="{{ $w['dalam_zona'] ? 'text-blue-600 font-medium' : 'text-amber-600 font-medium' }}">{{ $w['zona_label'] ?? '-' }}</span></p>
                                    </div>
                                </div>
                                <div class="flex items-center gap-2">
                                    @if($w['latitude'] && $w['longitude'])
                                        <button type="button" onclick="focusWargaOnMap('{{ $w['id'] }}', {{ $w['latitude'] }}, {{ $w['longitude'] }})" class="text-[10px] font-semibold text-brand-info hover:underline flex items-center gap-1">
                                            Buka di peta
                                        </button>
                                    @endif
                                    @if(!empty($w['no_telepon']) && $w['no_telepon'] !== '-')
                                        <a href="tel:{{ $w['no_telepon'] }}" class="px-2.5 py-1 rounded-lg border border-brand-border text-[10px] font-semibold text-brand-text hover:bg-gray-100 transition">Hubungi</a>
                                    @endif
                                </div>
                            </div>
                        @endforeach
                    @else
                        <p class="text-center py-4 text-xs text-brand-muted">
                            {{ $deteksiDetail ? 'Tidak ada warga yang membutuhkan bantuan' : 'Pilih baris deteksi untuk melihat detail' }}
                        </p>
                    @endif
                </div>
            </div>
        </div>
    </div>
</main>

<script>
document.addEventListener('DOMContentLoaded', () => {
(() => {
    const live = window.liveTable;
    const activeFilter = @json($filter);
    const baseDataUrl = @json(route('deteksi.data'));
    const currentPage = @json($deteksi->currentPage());
    let selectedDeteksiId = @json($deteksiDetail['id'] ?? null);

    const body = document.getElementById('detectionRows');

    // ═══ Leaflet Map Implementation ═══
    let map = null;
    let nodeAMarker = null;
    let nodeBMarker = null;
    let diagonalPolyline = null;
    let zoneCircle = null;
    let wargaLayerGroup = null;
    const wargaMarkersMap = new Map();

    let nodeALat = @json((float) ($deteksiDetail['nodes']['node_a']['latitude'] ?? -8.157800));
    let nodeALon = @json((float) ($deteksiDetail['nodes']['node_a']['longitude'] ?? 113.722500));
    let nodeBLat = @json((float) ($deteksiDetail['nodes']['node_b']['latitude'] ?? -8.159200));
    let nodeBLon = @json((float) ($deteksiDetail['nodes']['node_b']['longitude'] ?? 113.724100));
    let centerLat = @json((float) ($deteksiDetail['nodes']['center']['latitude'] ?? ($lokasi->latitude ?? -8.158500)));
    let centerLon = @json((float) ($deteksiDetail['nodes']['center']['longitude'] ?? ($lokasi->longitude ?? 113.723300)));
    let centerRadius = @json((int) ($deteksiDetail['nodes']['center']['radius'] ?? ($lokasi->radius_meter ?? 250)));

    function initMap() {
        const mapEl = document.getElementById('map-respons-warga');
        if (!mapEl || typeof L === 'undefined') return;

        if (map) {
            map.invalidateSize();
            return;
        }

        map = L.map('map-respons-warga', {
            center: [centerLat, centerLon],
            zoom: 16,
            zoomControl: true,
            scrollWheelZoom: true
        });

        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a>'
        }).addTo(map);

        // Marker Node A
        const iconNodeA = L.divIcon({
            className: 'custom-node-icon',
            html: `<div class="w-8 h-8 rounded-xl bg-blue-600 text-white flex items-center justify-center text-xs font-bold shadow-lg border-2 border-white ring-2 ring-blue-300">A</div>`,
            iconSize: [32, 32],
            iconAnchor: [16, 16],
            popupAnchor: [0, -18]
        });
        nodeAMarker = L.marker([nodeALat, nodeALon], { icon: iconNodeA, title: 'Node A (ND-001)' }).addTo(map);
        nodeAMarker.bindPopup(`
            <div class="text-xs p-1 font-sans">
                <div class="font-bold text-blue-700 flex items-center gap-1.5">
                    <span class="w-2 h-2 rounded-full bg-blue-600"></span> Node A (ND-001)
                </div>
                <div class="text-[10px] text-gray-500 mt-0.5">Titik Sensor Diagonal 1 (Utara-Barat)</div>
                <div class="text-[10px] font-mono text-gray-700 mt-1 bg-gray-50 p-1 rounded border">${nodeALat.toFixed(6)}, ${nodeALon.toFixed(6)}</div>
            </div>
        `);

        // Marker Node B
        const iconNodeB = L.divIcon({
            className: 'custom-node-icon',
            html: `<div class="w-8 h-8 rounded-xl bg-amber-600 text-white flex items-center justify-center text-xs font-bold shadow-lg border-2 border-white ring-2 ring-amber-300">B</div>`,
            iconSize: [32, 32],
            iconAnchor: [16, 16],
            popupAnchor: [0, -18]
        });
        nodeBMarker = L.marker([nodeBLat, nodeBLon], { icon: iconNodeB, title: 'Node B (ND-002)' }).addTo(map);
        nodeBMarker.bindPopup(`
            <div class="text-xs p-1 font-sans">
                <div class="font-bold text-amber-700 flex items-center gap-1.5">
                    <span class="w-2 h-2 rounded-full bg-amber-600"></span> Node B (ND-002)
                </div>
                <div class="text-[10px] text-gray-500 mt-0.5">Titik Sensor Diagonal 2 (Selatan-Timur)</div>
                <div class="text-[10px] font-mono text-gray-700 mt-1 bg-gray-50 p-1 rounded border">${nodeBLat.toFixed(6)}, ${nodeBLon.toFixed(6)}</div>
            </div>
        `);

        // Dashed polyline connecting Node A and Node B
        diagonalPolyline = L.polyline([
            [nodeALat, nodeALon],
            [nodeBLat, nodeBLon]
        ], {
            color: '#2563eb',
            weight: 2.5,
            dashArray: '6, 8',
            opacity: 0.8
        }).addTo(map);

        // Transparent circle (radius from Lokasi) around midpoint
        zoneCircle = L.circle([centerLat, centerLon], {
            radius: centerRadius,
            color: '#3b82f6',
            fillColor: '#93c5fd',
            fillOpacity: 0.15,
            weight: 1.5,
            dashArray: '5, 5'
        }).addTo(map);
        zoneCircle.bindTooltip(`Area Pantau Diagonal (Radius ${centerRadius}m)`, { direction: 'top', className: 'text-xs' });

        wargaLayerGroup = L.layerGroup().addTo(map);

        setTimeout(() => map.invalidateSize(), 300);
    }

    function updateWargaMarkers(listSemua) {
        if (!map || !wargaLayerGroup) return;

        wargaLayerGroup.clearLayers();
        wargaMarkersMap.clear();

        if (!Array.isArray(listSemua) || listSemua.length === 0) return;

        listSemua.forEach(w => {
            if (!w.latitude || !w.longitude) return;

            const isBantuan = (w.status === 'butuh_bantuan');
            const markerSize = isBantuan ? 'w-7 h-7' : 'w-6 h-6';
            const badgeBg = isBantuan ? 'bg-red-600 ring-2 ring-red-300' : 'bg-emerald-500 ring-2 ring-emerald-300';
            const glyph = isBantuan ? '!' : '✓';
            const pulseClass = isBantuan ? 'warga-sos-pulse' : '';
            const iconDim = isBantuan ? [28, 28] : [24, 24];
            const iconAnch = isBantuan ? [14, 14] : [12, 12];

            const icon = L.divIcon({
                className: 'warga-pin-icon',
                html: `<div class="${markerSize} rounded-full ${badgeBg} ${pulseClass} text-white flex items-center justify-center text-[10px] font-bold shadow-md border-2 border-white cursor-pointer hover:scale-125 transition-transform">${glyph}</div>`,
                iconSize: iconDim,
                iconAnchor: iconAnch,
                popupAnchor: [0, -14]
            });

            const marker = L.marker([w.latitude, w.longitude], { icon: icon });

            const zonaBadgeCls = w.dalam_zona
                ? 'text-blue-700 bg-blue-50 border-blue-200'
                : 'text-amber-700 bg-amber-50 border-amber-200';

            const popupContent = `
                <div class="text-xs p-1 space-y-1.5 min-w-[210px] font-sans">
                    <div class="flex items-center justify-between border-b pb-1">
                        <span class="font-bold text-gray-900">${escapeHtml(w.nama)}</span>
                        <span class="text-[10px] font-mono text-gray-500">Rumah ${escapeHtml(w.nomor_rumah || '-')}</span>
                    </div>
                    <div class="flex items-center justify-between text-[11px]">
                        <span class="text-gray-500">Status:</span>
                        ${isBantuan 
                            ? '<span class="px-2 py-0.5 rounded font-bold bg-red-100 text-red-800 text-[10px]">BUTUH BANTUAN</span>' 
                            : '<span class="px-2 py-0.5 rounded font-bold bg-emerald-100 text-emerald-800 text-[10px]">AMAN</span>'}
                    </div>
                    <div class="flex items-center justify-between text-[11px]">
                        <span class="text-gray-500">Waktu Lapor:</span>
                        <span class="font-mono text-gray-700 text-[10px]">${escapeHtml(w.waktu_full || w.waktu || '-')}</span>
                    </div>
                    <div class="flex items-center justify-between text-[11px]">
                        <span class="text-gray-500">No. Telepon:</span>
                        <span class="font-mono text-gray-700 text-[10px]">${escapeHtml(w.no_telepon || '-')}</span>
                    </div>
                    <div class="pt-1 border-t">
                        <span class="inline-block px-2 py-0.5 rounded text-[10px] font-semibold border ${zonaBadgeCls}">
                            ${escapeHtml(w.zona_label || (w.dalam_zona ? 'Dalam Area Pantau' : 'Di Luar Area Pantau'))}
                        </span>
                    </div>
                </div>
            `;

            marker.bindPopup(popupContent);
            wargaLayerGroup.addLayer(marker);

            if (w.id) {
                wargaMarkersMap.set(String(w.id), marker);
            }
        });
    }

    window.focusWargaOnMap = function(wargaId, lat, lon) {
        if (!map) return;
        map.setView([lat, lon], 17, { animate: true });
        const marker = wargaMarkersMap.get(String(wargaId));
        if (marker) {
            setTimeout(() => {
                marker.openPopup();
            }, 300);
        }
    };

    // ═══ Row click for detail ═══
    body.addEventListener('click', e => {
        const row = e.target.closest('tr[data-deteksi-id]');
        if (!row) return;
        const id = parseInt(row.dataset.deteksiId);
        if (id === selectedDeteksiId) return;
        selectedDeteksiId = id;

        // Highlight selected row
        body.querySelectorAll('tr').forEach(r => r.classList.remove('bg-blue-50/40'));
        row.classList.add('bg-blue-50/40');

        // Fetch detail
        fetchDetail(id);
    });

    async function fetchDetail(deteksiId) {
        try {
            const url = new URL(baseDataUrl, window.location.origin);
            url.searchParams.set('page', currentPage);
            if (activeFilter) url.searchParams.set('filter', activeFilter);
            url.searchParams.set('detail_id', deteksiId);

            const resp = await fetch(url, { headers: { Accept: 'application/json' }, cache: 'no-store' });
            if (!resp.ok) throw new Error(`HTTP ${resp.status}`);
            const result = await resp.json();
            if (result.detail) updateDetailPanel(result.detail);
        } catch (err) {
            console.error('Detail fetch error:', err);
        }
    }

    // ═══ Update Detail Panel ═══
    function updateDetailPanel(detail) {
        if (!detail) return;

        // Subtitle
        const subtitle = document.getElementById('detailSubtitle');
        if (subtitle) live.setText(subtitle, `${detail.waktu_full} · ${detail.lokasi}`);

        // Jenis badge
        const jenisBadge = document.getElementById('detailJenisBadge');
        if (jenisBadge) {
            live.setText(jenisBadge, detail.jenis_label);
            const cls = detail.jenis_label === 'Gempa' ? 'bg-red-100 text-red-800'
                : detail.jenis_label === 'Uji coba' ? 'bg-blue-100 text-blue-800'
                : 'bg-amber-100 text-amber-800';
            jenisBadge.className = `status-pill px-2 py-1 text-[10px] font-bold ${cls}`;
        }

        // Timeline
        const timeline = document.getElementById('detailTimeline');
        if (timeline && detail.timeline) {
            const dotColorMap = { blue: 'bg-blue-500', amber: 'bg-amber-500', green: 'bg-emerald-500', gray: 'bg-gray-400' };
            let html = '<div class="absolute left-[7px] top-1 bottom-1 w-px bg-gray-200"></div>';
            detail.timeline.forEach(step => {
                const dotClass = dotColorMap[step.color] || 'bg-gray-400';
                html += `<div class="relative">
                    <span class="absolute -left-5 top-0.5 w-3.5 h-3.5 rounded-full ${dotClass} border-2 border-white shadow-sm"></span>
                    <p class="text-xs font-bold text-brand-text">${escapeHtml(step.title)}</p>
                    <p class="text-[10px] text-brand-muted mt-0.5">${escapeHtml(step.detail)}</p>
                </div>`;
            });
            timeline.innerHTML = html;
        }

        // Sync nodes, center coordinates, & circle radius from Lokasi on LIVE polling
        if (detail.nodes) {
            const na = detail.nodes.node_a;
            const nb = detail.nodes.node_b;
            const nc = detail.nodes.center;

            if (na && (na.latitude !== nodeALat || na.longitude !== nodeALon)) {
                nodeALat = na.latitude;
                nodeALon = na.longitude;
                if (nodeAMarker) {
                    nodeAMarker.setLatLng([nodeALat, nodeALon]);
                    nodeAMarker.setPopupContent(`
                        <div class="text-xs p-1 font-sans">
                            <div class="font-bold text-blue-700 flex items-center gap-1.5">
                                <span class="w-2 h-2 rounded-full bg-blue-600"></span> Node A (ND-001)
                            </div>
                            <div class="text-[10px] text-gray-500 mt-0.5">Titik Sensor Diagonal 1 (Utara-Barat)</div>
                            <div class="text-[10px] font-mono text-gray-700 mt-1 bg-gray-50 p-1 rounded border">${nodeALat.toFixed(6)}, ${nodeALon.toFixed(6)}</div>
                        </div>
                    `);
                }
            }

            if (nb && (nb.latitude !== nodeBLat || nb.longitude !== nodeBLon)) {
                nodeBLat = nb.latitude;
                nodeBLon = nb.longitude;
                if (nodeBMarker) {
                    nodeBMarker.setLatLng([nodeBLat, nodeBLon]);
                    nodeBMarker.setPopupContent(`
                        <div class="text-xs p-1 font-sans">
                            <div class="font-bold text-amber-700 flex items-center gap-1.5">
                                <span class="w-2 h-2 rounded-full bg-amber-600"></span> Node B (ND-002)
                            </div>
                            <div class="text-[10px] text-gray-500 mt-0.5">Titik Sensor Diagonal 2 (Selatan-Timur)</div>
                            <div class="text-[10px] font-mono text-gray-700 mt-1 bg-gray-50 p-1 rounded border">${nodeBLat.toFixed(6)}, ${nodeBLon.toFixed(6)}</div>
                        </div>
                    `);
                }
            }

            if (diagonalPolyline) {
                diagonalPolyline.setLatLngs([[nodeALat, nodeALon], [nodeBLat, nodeBLon]]);
            }

            if (nc && (nc.latitude !== centerLat || nc.longitude !== centerLon)) {
                centerLat = nc.latitude;
                centerLon = nc.longitude;
                if (zoneCircle) zoneCircle.setLatLng([centerLat, centerLon]);
                if (map) map.panTo([centerLat, centerLon]);
            }

            const newRadius = nc?.radius;
            if (newRadius && zoneCircle && newRadius !== centerRadius) {
                centerRadius = newRadius;
                zoneCircle.setRadius(centerRadius);
                zoneCircle.setTooltipContent(`Area Pantau Diagonal (Radius ${centerRadius}m)`);
            }
        }

        // Respons counts
        const rw = detail.respons_warga;
        if (rw) {
            live.setText(document.getElementById('respAmanCount'), rw.aman);
            live.setText(document.getElementById('respBantuanCount'), rw.butuh_bantuan);
            live.setText(document.getElementById('respBelumCount'), rw.belum_merespons);

            // Update real-time markers on map
            updateWargaMarkers(rw.list_semua || []);

            // List bantuan
            const listEl = document.getElementById('respBantuanList');
            if (listEl) {
                if (rw.list_bantuan && rw.list_bantuan.length > 0) {
                    let html = '';
                    rw.list_bantuan.forEach(w => {
                        const zonaClass = w.dalam_zona ? 'text-blue-600 font-medium' : 'text-amber-600 font-medium';
                        const mapBtn = (w.latitude && w.longitude)
                            ? `<button type="button" onclick="focusWargaOnMap('${w.id}', ${w.latitude}, ${w.longitude})" class="text-[10px] font-semibold text-brand-info hover:underline flex items-center gap-1">Buka di peta</button>`
                            : '';
                        const telBtn = (w.no_telepon && w.no_telepon !== '-')
                            ? `<a href="tel:${escapeHtml(w.no_telepon)}" class="px-2.5 py-1 rounded-lg border border-brand-border text-[10px] font-semibold text-brand-text hover:bg-gray-100 transition">Hubungi</a>`
                            : '';

                        html += `<div class="flex items-center justify-between p-2.5 rounded-xl bg-red-50/50 border border-red-100 hover:border-red-200 transition">
                            <div class="flex items-center gap-3">
                                <span class="w-2.5 h-2.5 rounded-full bg-red-500 shrink-0"></span>
                                <div>
                                    <div class="flex items-center gap-2">
                                        <p class="text-xs font-bold text-brand-text">${escapeHtml(w.nama)}</p>
                                        <span class="text-[10px] font-mono text-gray-500">Rumah ${escapeHtml(w.nomor_rumah || '-')}</span>
                                    </div>
                                    <p class="text-[10px] text-brand-muted">Lapor ${escapeHtml(w.waktu || '-')} · <span class="${zonaClass}">${escapeHtml(w.zona_label || '-')}</span></p>
                                </div>
                            </div>
                            <div class="flex items-center gap-2">
                                ${mapBtn}
                                ${telBtn}
                            </div>
                        </div>`;
                    });
                    listEl.innerHTML = html;
                } else {
                    listEl.innerHTML = '<p class="text-center py-4 text-xs text-brand-muted">Tidak ada warga yang membutuhkan bantuan</p>';
                }
            }
        }
    }

    function escapeHtml(str) {
        const div = document.createElement('div');
        div.textContent = str || '';
        return div.innerHTML;
    }

    // ═══ Table helpers ═══
    function formatWaktu(isoStr) {
        if (!isoStr) return '-';
        const d = new Date(isoStr);
        if (isNaN(d.getTime())) return '-';
        const now = new Date();
        const isToday = d.toDateString() === now.toDateString();
        const yesterday = new Date(now); yesterday.setDate(yesterday.getDate() - 1);
        const isYesterday = d.toDateString() === yesterday.toDateString();
        const prefix = isToday ? 'Hari ini' : (isYesterday ? 'Kemarin' : d.toLocaleDateString('id-ID', { day: '2-digit', month: 'short' }));
        const time = d.toLocaleTimeString('id-ID', { hour12: false, hour: '2-digit', minute: '2-digit', second: '2-digit' });
        return `${prefix} ${time}`;
    }

    const makeRow = () => {
        const row = document.createElement('tr');
        row.className = 'cursor-pointer hover:bg-gray-50 transition';
        for (let c = 0; c < 7; c++) {
            const td = document.createElement('td');
            if (c === 0) td.className = 'py-3 font-mono text-[11px]';
            if (c === 1) td.className = 'font-medium';
            if (c === 3) td.className = 'font-mono';
            if (c === 4 || c === 5) {
                const badge = document.createElement('span');
                badge.className = 'status-pill px-2 py-1 text-[10px] font-bold';
                td.appendChild(badge);
            }
            if (c === 6) td.className = 'text-[10px] text-brand-muted';
            row.appendChild(td);
        }
        return row;
    };

    const updateRow = (row, item) => {
        row.dataset.deteksiId = item.id;

        const cells = row.cells;
        live.setText(cells[0], formatWaktu(item.detected_at));
        live.setText(cells[1], item.lokasi);

        const nodeDisplay = (item.node_label || '').replace(/ND-001/g, 'Node A').replace(/ND-002/g, 'Node B');
        cells[2].innerHTML = `<span class="font-medium">${escapeHtml(nodeDisplay)}</span>`;

        live.setText(cells[3], item.jeda_formatted || '–');

        // Konsensus
        live.setBadge(cells[4].firstElementChild, item.konsensus_label,
            item.konsensus_key === 'terpenuhi' ? 'bg-emerald-100 text-emerald-800' : 'bg-gray-100 text-gray-700');

        // Keparahan
        const kepColors = { kuat: 'bg-red-100 text-red-800', sedang: 'bg-amber-100 text-amber-800', ringan: 'bg-gray-100 text-gray-700' };
        const kepCls = kepColors[item.keparahan_key] || (item.jenis === 'gangguan_lokal' ? 'bg-amber-100 text-amber-800' : 'bg-gray-100 text-gray-700');
        live.setBadge(cells[5].firstElementChild, item.keparahan_label || (item.jenis === 'gangguan_lokal' ? 'Gangguan lokal' : '-'), kepCls);

        // Respons warga
        const isGangguan = item.jenis === 'gangguan_lokal' || item.jenis === 'gangguan' || item.konsensus_key === 'tidak';
        const rw = isGangguan ? null : item.respons_warga;
        live.setText(cells[6], isGangguan ? 'Tidak ada notifikasi' : (rw ? rw.text : '-'));

        // Highlight selected
        if (parseInt(item.id) === selectedDeteksiId) {
            row.classList.add('bg-blue-50/40');
        } else {
            row.classList.remove('bg-blue-50/40');
        }
    };

    // ═══ Initialize Leaflet Map on Page Load ═══
    initMap();
    const initialResponsSemua = @json($deteksiDetail['respons_warga']['list_semua'] ?? []);
    if (initialResponsSemua.length > 0) {
        updateWargaMarkers(initialResponsSemua);
    }

    // ═══ Live Polling ═══
    const dataUrl = (() => {
        const url = new URL(baseDataUrl, window.location.origin);
        if (activeFilter) url.searchParams.set('filter', activeFilter);
        if (selectedDeteksiId) url.searchParams.set('detail_id', selectedDeteksiId);
        return url.toString();
    })();

    live.poll(dataUrl, result => {
        live.syncRows(body, result.items || [], makeRow, updateRow, 'Belum ada data deteksi', 7);
        if (result.detail && !selectedDeteksiId) updateDetailPanel(result.detail);
    }, currentPage);

    // Polling detail berkala agar status dan marker warga terbaru selalu ter-update secara real-time
    setInterval(() => {
        if (!document.hidden && selectedDeteksiId) {
            fetchDetail(selectedDeteksiId);
        }
    }, 3000);

})();
});
</script>
@endsection
