@extends('layouts.app', ['title' => 'Dashboard - Sistem Deteksi Gempa IoT'])
@section('main-content')
@include('components.navbar', ['title' => 'Dashboard Monitoring', 'subtitle' => ($lokasi ? $lokasi->nama_lokasi . ' · ' : '') . $totalNodes . ' node ESP32 diagonal · konsensus jika selisih waktu < 1,5 detik'])

<main class="p-6 space-y-5 overflow-y-auto">
    {{-- ═══ Banner Bahaya / Situasi Aman (Kondisional: HANYA muncul saat status BAHAYA) ═══ --}}
    <div id="dangerBanner" class="{{ $systemStatus['key'] === 'danger' ? 'flex' : 'hidden' }} bg-red-600 text-white p-4 rounded-2xl shadow-md items-center justify-between gap-4 border border-red-700 animate-pulse">
        <div class="flex items-center gap-3">
            <div class="w-10 h-10 rounded-xl bg-white/20 flex items-center justify-center font-bold text-white shrink-0">
                <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
            </div>
            <div>
                <h4 class="font-bold text-sm tracking-wide">PERINGATAN STATUS BAHAYA GEMPA BUMI!</h4>
                <p class="text-xs text-white/90">Sistem mendeteksi getaran gempa terverifikasi atau alarm sirine sedang menyala.</p>
            </div>
        </div>
        <form id="formSituasiAman" action="{{ route('dashboard.situasi-aman') }}" method="POST" class="inline shrink-0">
            @csrf
            <button id="btnSituasiAman" type="button" class="px-5 py-2.5 rounded-xl bg-white text-red-700 hover:bg-gray-100 font-bold text-xs shadow-md transition flex items-center gap-2 cursor-pointer disabled:opacity-50">
                <svg class="w-4 h-4 text-emerald-600" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 12l2 2 4-4m5.618-4.016A11.955 11.955 0 0112 2.944a11.955 11.955 0 01-8.618 3.04A12.02 12.02 0 003 9c0 5.591 3.824 10.29 9 11.622 5.176-1.332 9-6.03 9-11.622 0-1.042-.133-2.052-.382-3.016z"/></svg>
                <span id="btnSituasiAmanText">Nyatakan Situasi Aman / Terkendali</span>
            </button>
        </form>
    </div>

    {{-- ═══ 4 Summary Cards ═══ --}}
    <div class="grid grid-cols-4 gap-4">
        {{-- Card 1: Status Sistem --}}
        <div class="bg-white p-5 rounded-2xl border border-brand-border shadow-sm">
            <span class="text-[10px] font-bold text-brand-muted uppercase tracking-wide">STATUS SISTEM</span>
            <div class="mt-2">
                <span id="systemStatusBadge" class="inline-flex items-center justify-center px-5 py-2 rounded-lg text-2xl font-black tracking-wider {{ $systemStatus['class'] }}">
                    {{ $systemStatus['label'] }}
                </span>
            </div>
            <div class="flex items-center gap-2 mt-3">
                <span id="dotSafe" class="inline-block w-2.5 h-2.5 rounded-full {{ $systemStatus['key'] === 'safe' ? 'bg-brand-aman' : 'bg-gray-300' }}"></span>
                <span id="labelSafe" class="text-[9px] font-bold {{ $systemStatus['key'] === 'safe' ? 'text-brand-aman' : 'text-gray-400' }}">SAFE</span>
                <span id="dotWarning" class="inline-block w-2.5 h-2.5 rounded-full {{ $systemStatus['key'] === 'warning' ? 'bg-amber-500' : 'bg-gray-300' }}"></span>
                <span id="labelWarning" class="text-[9px] font-bold {{ $systemStatus['key'] === 'warning' ? 'text-amber-600' : 'text-gray-400' }}">WARNING</span>
                <span id="dotDanger" class="inline-block w-2.5 h-2.5 rounded-full {{ $systemStatus['key'] === 'danger' ? 'bg-red-600' : 'bg-gray-300' }}"></span>
                <span id="labelDanger" class="text-[9px] font-bold {{ $systemStatus['key'] === 'danger' ? 'text-red-600' : 'text-gray-400' }}">DANGER</span>
            </div>
        </div>

        {{-- Card 2: Node IoT --}}
        <div class="bg-white p-5 rounded-2xl border border-brand-border shadow-sm">
            <span class="text-[10px] font-bold text-brand-muted uppercase tracking-wide">NODE IOT</span>
            <p id="nodeOnlineCount" class="text-3xl font-bold mt-2">{{ $onlineCount }}/{{ $totalNodes }} <span class="text-base font-semibold text-brand-muted">Online</span></p>
            @php
                $formatHbAge = function ($sec) {
                    if ($sec === null || $sec === '') return 'Belum ada data';
                    $sec = abs((int)$sec);
                    if ($sec < 5) return 'Baru saja';
                    if ($sec < 60) return $sec . ' dtk lalu';
                    if ($sec < 3600) return round($sec / 60) . ' mnt lalu';
                    return round($sec / 3600) . ' jam lalu';
                };
                $validAges = collect($nodeStatus)->pluck('heartbeat_age_seconds')->filter(fn($v) => $v !== null);
                $latestHb = $validAges->isNotEmpty() ? $validAges->min() : null;
            @endphp
            <p id="nodeHeartbeatInfo" class="text-[11px] text-brand-muted mt-1">
                Heartbeat terakhir {{ $formatHbAge($latestHb) }}
            </p>
        </div>

        {{-- Card 3: Peak Getaran Hari Ini --}}
        <div class="bg-white p-5 rounded-2xl border border-brand-border shadow-sm">
            <span class="text-[10px] font-bold text-brand-muted uppercase tracking-wide">PEAK GETARAN HARI INI</span>
            <p id="peakToday" class="text-3xl font-bold mt-2">{{ $peakToday !== null ? number_format((float)$peakToday, 2, ',', '.') : '-' }} <span class="text-base font-semibold text-brand-muted">g</span></p>
            <p id="peakTodayTime" class="text-[11px] text-brand-muted mt-1">{{ $peakTodayTime ? $peakTodayTime . ' · uji sistem terjadwal' : 'Belum ada data hari ini' }}</p>
        </div>

        {{-- Card 4: Peringatan Terkirim --}}
        <div class="bg-white p-5 rounded-2xl border border-brand-border shadow-sm">
            <span class="text-[10px] font-bold text-brand-muted uppercase tracking-wide">PERINGATAN TERKIRIM</span>
            <p id="notifCount" class="text-3xl font-bold mt-2">{{ $notifikasiHariIni ?? 0 }} <span class="text-base font-semibold text-brand-muted">notifikasi</span></p>
            <p id="wargaTerdaftarSubtext" class="text-[11px] text-brand-muted mt-1">Hari ini, ke {{ $wargaTerdaftar ?? 0 }} warga terdaftar</p>
        </div>
    </div>

    {{-- ═══ Row 2: Chart + Monitoring Perangkat ═══ --}}
    <div class="grid grid-cols-5 gap-4">
        {{-- Chart: 3 cols --}}
        <div class="col-span-3 bg-white p-5 rounded-2xl border border-brand-border shadow-sm">
            <div class="flex items-center justify-between mb-3">
                <div>
                    <h3 class="text-xs font-bold text-brand-text uppercase tracking-wide">Telemetri Getaran Real-Time</h3>
                    <p class="text-[10px] text-brand-muted mt-0.5">Node A vs Node B · 60 data terakhir</p>
                </div>
                <div class="flex items-center gap-5 text-[10px] font-semibold text-brand-muted">
                    <div class="flex items-center gap-1.5">
                        <span class="w-5 h-0.5 bg-brand-nodeA rounded"></span> Node A
                    </div>
                    <div class="flex items-center gap-1.5">
                        <span class="w-5 h-0.5 bg-brand-nodeB rounded"></span> Node B
                    </div>
                    <div class="flex items-center gap-1.5">
                        <span class="w-5 border-t border-dashed border-red-400"></span> Ambang batas
                    </div>
                </div>
            </div>
            <div style="height: 200px;">
                <canvas id="vibrationChart"></canvas>
            </div>
        </div>

        {{-- Monitoring Perangkat: 2 cols --}}
        <div class="col-span-2 bg-white p-5 rounded-2xl border border-brand-border shadow-sm">
            <div class="flex items-center justify-between mb-4">
                <h3 class="text-xs font-bold text-brand-text uppercase tracking-wide">Monitoring Perangkat</h3>
                <span id="monitorOnlineBadge" class="text-[10px] font-bold px-2.5 py-1 rounded-full {{ $onlineCount === $totalNodes ? 'bg-brand-amanBg text-brand-aman' : 'bg-red-50 text-red-600' }}">
                    {{ $onlineCount }}/{{ $totalNodes }} ONLINE
                </span>
            </div>

            <div class="space-y-3">
                @foreach($nodeStatus as $i => $node)
                    <div class="flex items-start gap-3 p-3 rounded-xl {{ $node['online'] ? 'bg-gray-50' : 'bg-red-50/50' }} border border-brand-border/50">
                        <div class="w-8 h-8 rounded-lg flex items-center justify-center shrink-0 {{ $i === 0 ? 'bg-blue-100 text-blue-700' : 'bg-amber-100 text-amber-700' }}">
                            <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" d="M9 3v2m6-2v2M9 19v2m6-2v2M5 9H3m2 6H3m18-6h-2m2 6h-2M7 19h10a2 2 0 002-2V7a2 2 0 00-2-2H7a2 2 0 00-2 2v10a2 2 0 002 2zM9 9h6v6H9V9z"/></svg>
                        </div>
                        <div class="flex-1 min-w-0">
                            <div class="flex items-center justify-between">
                                <span class="text-xs font-bold text-brand-text">{{ $node['mikrokontroler'] }} {{ $node['code'] }}</span>
                                <span id="nodeOnline{{ $i }}" class="flex items-center gap-1 text-[10px] font-bold {{ $node['online'] ? 'text-brand-aman' : 'text-red-500' }}">
                                    <span class="w-1.5 h-1.5 rounded-full {{ $node['online'] ? 'bg-brand-aman animate-pulse' : 'bg-red-400' }}"></span>
                                    {{ $node['online'] ? 'Online' : 'Offline' }}
                                </span>
                            </div>
                            <div class="grid grid-cols-2 gap-x-4 gap-y-0.5 mt-1.5 text-[10px] text-brand-muted">
                                <div><span class="text-brand-text font-medium">Posisi:</span> {{ $node['posisi'] ?? '-' }}</div>
                                <div><span class="text-brand-text font-medium">Heartbeat:</span>
                                    <span id="nodeHb{{ $i }}">{{ $formatHbAge($node['heartbeat_age_seconds']) }}</span>
                                </div>
                                @foreach($node['sensors'] as $sIdx => $sensor)
                                    <div><span class="text-brand-text font-medium">Sensor {{ strtoupper(substr($sensor['jenis'], 0, 3)) }}:</span></div>
                                    <div id="nodeSensorRow_{{ $i }}_{{ $sIdx }}"><span id="nodeSensorVal_{{ $i }}_{{ $sIdx }}">{{ number_format($node['vibration_g'] ?? 0, 3, ',', '.') }} g</span> · <span id="nodeSensorStatus_{{ $i }}_{{ $sIdx }}" class="{{ $sensor['status'] === 'error' ? 'text-red-500 font-semibold' : 'text-brand-muted' }}">{{ $sensor['status'] }}</span></div>
                                @endforeach
                            </div>
                        </div>
                    </div>
                @endforeach
            </div>
        </div>
    </div>

    {{-- ═══ Row 3: Konfirmasi Warga + Perlu Ditindaklanjuti ═══ --}}
    <div class="grid grid-cols-5 gap-4">
        {{-- Konfirmasi Warga: 2 cols --}}
        <div class="col-span-2 bg-white p-5 rounded-2xl border border-brand-border shadow-sm">
            <div class="flex items-center justify-between mb-4">
                <h3 class="text-xs font-bold text-brand-text uppercase tracking-wide">Konfirmasi Warga</h3>
            </div>
            <p class="text-[10px] text-brand-muted -mt-2 mb-3">
                @if($responsWarga['waktu'])
                    Kejadian terakhir · {{ \Carbon\Carbon::parse($responsWarga['waktu'])->timezone(config('app.display_timezone'))->format('d/m H:i') }}
                @else
                    Belum ada kejadian gempa
                @endif
            </p>
            <div class="grid grid-cols-3 gap-3 text-center">
                <div class="bg-brand-amanBg rounded-xl p-3">
                    <p id="wargaAman" class="text-3xl font-bold text-brand-aman">{{ $responsWarga['aman'] }}</p>
                    <p class="text-[10px] font-semibold text-brand-aman mt-1">Aman</p>
                </div>
                <div class="bg-brand-bahayaBg rounded-xl p-3">
                    <p id="wargaBantuan" class="text-3xl font-bold text-brand-bahaya">{{ $responsWarga['butuh_bantuan'] }}</p>
                    <p class="text-[10px] font-semibold text-brand-bahaya mt-1">Butuh bantuan</p>
                </div>
                <div class="bg-gray-100 rounded-xl p-3">
                    <p id="wargaBelum" class="text-3xl font-bold text-gray-500">{{ $responsWarga['belum_merespons'] }}</p>
                    <p class="text-[10px] font-semibold text-gray-500 mt-1">Belum merespons</p>
                </div>
            </div>
        </div>

        {{-- Respons Warga Real-Time: 3 cols --}}
        <div class="col-span-3 bg-white p-5 rounded-2xl border border-brand-border shadow-sm">
            <div class="flex items-center justify-between mb-4">
                <div>
                    <h3 class="text-xs font-bold text-brand-text uppercase tracking-wide">Monitoring Respons Warga (Real-Time)</h3>
                    <p class="text-[10px] text-brand-muted mt-0.5">Laporan keselamatan & permohonan bantuan dari warga</p>
                </div>
                @if($responsWarga['butuh_bantuan'] > 0)
                    <span id="badgeButuhBantuan" class="px-2.5 py-1 rounded-full text-[10px] font-bold bg-red-100 text-red-700 animate-pulse">
                        {{ $responsWarga['butuh_bantuan'] }} BUTUH BANTUAN
                    </span>
                @else
                    <span id="badgeButuhBantuan" class="px-2.5 py-1 rounded-full text-[10px] font-bold bg-emerald-100 text-emerald-800">
                        SEMUA AMAN
                    </span>
                @endif
            </div>
            <div class="space-y-2 max-h-[170px] overflow-y-auto" id="wargaResponsList">
                @forelse($responsWarga['daftar_respons'] ?? [] as $w)
                    <div class="flex items-center justify-between p-3 rounded-xl {{ $w['status'] === 'butuh_bantuan' ? 'bg-red-50/80 border border-red-200' : 'bg-gray-50 border border-brand-border/50' }}">
                        <div>
                            <div class="flex items-center gap-2">
                                <p class="text-xs font-bold text-brand-text">{{ $w['nama'] }}</p>
                                <span class="text-[10px] text-brand-muted font-medium">({{ $w['nomor_rumah'] ?? '-' }})</span>
                            </div>
                            <p class="text-[10px] text-brand-muted mt-0.5">{{ $w['no_telepon'] }} · Lapor {{ $w['waktu'] }}</p>
                        </div>
                        <div class="flex items-center gap-2">
                            <span class="inline-flex items-center px-2.5 py-1 rounded-full text-[9px] font-bold {{ $w['status'] === 'butuh_bantuan' ? 'bg-red-600 text-white' : 'bg-brand-amanBg text-brand-aman' }}">
                                {{ $w['status_label'] }}
                            </span>
                            @if(!empty($w['no_telepon']) && $w['no_telepon'] !== '-')
                                <a href="tel:{{ $w['no_telepon'] }}" class="px-3 py-1 rounded-lg border border-brand-border text-[10px] font-semibold text-brand-text hover:bg-gray-100 transition">Hubungi</a>
                            @endif
                        </div>
                    </div>
                @empty
                    <div class="text-center py-6 text-brand-muted text-xs">
                        <p>Belum ada laporan dari warga saat ini</p>
                    </div>
                @endforelse
            </div>
        </div>
    </div>
</main>

<script>
document.addEventListener('DOMContentLoaded', () => {
(() => {
    const live = window.liveTable;
    const perangkatList = @json(collect($nodeStatus)->pluck('code')->values());
    const nodeColors = ['#2F5BEA', '#C25E0B'];
    const nodeBgColors = ['rgba(47,91,234,0.08)', 'rgba(194,94,11,0.08)'];

    // ═══ Chart Setup ═══
    const chartCtx = document.getElementById('vibrationChart').getContext('2d');
    const initialChartData = @json($chartData);

    const chartDatasets = perangkatList.map((code, i) => ({
        label: `Node ${String.fromCharCode(65 + i)} · ${code}`,
        data: (initialChartData[code] || []).map(d => d.vibration_g),
        borderColor: nodeColors[i] || '#888',
        backgroundColor: nodeBgColors[i] || 'rgba(0,0,0,0.05)',
        borderWidth: 2,
        pointRadius: 1.5,
        pointHoverRadius: 4,
        tension: 0.3,
        fill: true,
    }));

    // Threshold line
    chartDatasets.push({
        label: 'Ambang batas',
        data: Array(60).fill(0.5),
        borderColor: '#EF4444',
        borderWidth: 1,
        borderDash: [4, 4],
        pointRadius: 0,
        fill: false,
    });

    const firstNodeData = initialChartData[perangkatList[0]] || [];
    const chartLabels = firstNodeData.map(d => d.time);

    const vibrationChart = new Chart(chartCtx, {
        type: 'line',
        data: { labels: chartLabels, datasets: chartDatasets },
        options: {
            responsive: true,
            maintainAspectRatio: false,
            interaction: { mode: 'index', intersect: false },
            plugins: { legend: { display: false },
                tooltip: {
                    callbacks: {
                        label: ctx => `${ctx.dataset.label}: ${ctx.parsed.y !== null ? ctx.parsed.y.toFixed(3) + ' g' : '-'}`
                    }
                }
            },
            scales: {
                x: { display: true, grid: { display: false }, ticks: { font: { size: 8 }, maxRotation: 0, maxTicksLimit: 10 } },
                y: { display: true, grid: { color: '#f0f0f0' }, ticks: { font: { size: 9 }, callback: v => v.toFixed(2) + ' g' }, beginAtZero: true }
            }
        }
    });

    // ═══ Status style helpers ═══
    const systemStatusStyles = {
        safe: { label: 'AMAN', class: 'bg-brand-aman text-white' },
        warning: { label: 'WASPADA', class: 'bg-amber-500 text-white' },
        danger: { label: 'BAHAYA', class: 'bg-red-600 text-white' },
        test: { label: 'UJI COBA', class: 'bg-blue-600 text-white' },
        controlled: { label: 'TERKENDALI', class: 'bg-emerald-700 text-white' },
    };

    function formatHbAge(seconds) {
        if (seconds === null || seconds === undefined || seconds === '') return 'Belum ada data';
        seconds = Math.abs(parseInt(seconds, 10));
        if (isNaN(seconds)) return 'Belum ada data';
        if (seconds < 5) return 'Baru saja';
        if (seconds < 60) return seconds + ' dtk lalu';
        if (seconds < 3600) return Math.round(seconds / 60) + ' mnt lalu';
        return Math.round(seconds / 3600) + ' jam lalu';
    }

    // ═══ Update functions ═══
    function updateSummaryCards(result) {
        // System status & dots SAFE/WARNING/DANGER
        const badge = document.getElementById('systemStatusBadge');
        if (badge && result.system_status) {
            const key = result.system_status.key;
            const st = systemStatusStyles[key] || systemStatusStyles.safe;
            live.setText(badge, st.label);
            badge.className = `inline-flex items-center justify-center px-5 py-2 rounded-lg text-2xl font-black tracking-wider ${st.class}`;

            const dotSafe = document.getElementById('dotSafe');
            const labelSafe = document.getElementById('labelSafe');
            const dotWarning = document.getElementById('dotWarning');
            const labelWarning = document.getElementById('labelWarning');
            const dotDanger = document.getElementById('dotDanger');
            const labelDanger = document.getElementById('labelDanger');

            if (dotSafe) dotSafe.className = `inline-block w-2.5 h-2.5 rounded-full ${key === 'safe' ? 'bg-brand-aman' : 'bg-gray-300'}`;
            if (labelSafe) labelSafe.className = `text-[9px] font-bold ${key === 'safe' ? 'text-brand-aman' : 'text-gray-400'}`;
            if (dotWarning) dotWarning.className = `inline-block w-2.5 h-2.5 rounded-full ${key === 'warning' ? 'bg-amber-500' : 'bg-gray-300'}`;
            if (labelWarning) labelWarning.className = `text-[9px] font-bold ${key === 'warning' ? 'text-amber-600' : 'text-gray-400'}`;
            if (dotDanger) dotDanger.className = `inline-block w-2.5 h-2.5 rounded-full ${key === 'danger' ? 'bg-red-600' : 'bg-gray-300'}`;
            if (labelDanger) labelDanger.className = `text-[9px] font-bold ${key === 'danger' ? 'text-red-600' : 'text-gray-400'}`;
        }

        // Danger banner kondisional
        const dangerBanner = document.getElementById('dangerBanner');
        if (dangerBanner) {
            if (result.system_status && result.system_status.key === 'danger') {
                dangerBanner.classList.remove('hidden');
                dangerBanner.classList.add('flex');
            } else {
                dangerBanner.classList.add('hidden');
                dangerBanner.classList.remove('flex');
            }
        }

        // Node count
        const s = result.summary;
        if (s) {
            live.setText(document.getElementById('nodeOnlineCount'),
                `${s.online_count}/${s.total_nodes} Online`);

            // Peak today
            const peakEl = document.getElementById('peakToday');
            if (peakEl) live.setText(peakEl,
                s.peak_today !== null ? `${live.formatNumber(s.peak_today, 2)} g` : '- g');

            const peakTimeEl = document.getElementById('peakTodayTime');
            if (peakTimeEl) live.setText(peakTimeEl, s.peak_today_time ? s.peak_today_time + ' · uji sistem terjadwal' : 'Belum ada data hari ini');

            // Notif
            live.setText(document.getElementById('notifCount'), `${s.total_notifikasi ?? 0} notifikasi`);
            const wargaSub = document.getElementById('wargaTerdaftarSubtext');
            if (wargaSub && s.warga_terdaftar !== undefined) {
                live.setText(wargaSub, `Hari ini, ke ${s.warga_terdaftar} warga terdaftar`);
            }
        }

        // Update latest heartbeat text in card 2
        if (result.node_status && Array.isArray(result.node_status)) {
            const validAges = result.node_status.map(n => n.heartbeat_age_seconds).filter(v => v !== null && v !== undefined);
            const minAge = validAges.length > 0 ? Math.min(...validAges) : null;
            const hbInfoEl = document.getElementById('nodeHeartbeatInfo');
            if (hbInfoEl) live.setText(hbInfoEl, 'Heartbeat terakhir ' + formatHbAge(minAge));
        }

        // Sinkronisasi status countdown uji sirine di navbar
        if (window.syncUjiSirineState) {
            window.syncUjiSirineState(result.uji_sirine_aktif, result.uji_sirine_sisa_detik);
        }
    }

    function updateNodeMonitoring(nodes) {
        if (!nodes) return;
        const monBadge = document.getElementById('monitorOnlineBadge');
        const online = nodes.filter(n => n.online).length;
        const total = nodes.length;
        if (monBadge) {
            live.setText(monBadge, `${online}/${total} ONLINE`);
            monBadge.className = `text-[10px] font-bold px-2.5 py-1 rounded-full ${online === total ? 'bg-brand-amanBg text-brand-aman' : 'bg-red-50 text-red-600'}`;
        }
        nodes.forEach((n, i) => {
            const onlineEl = document.getElementById(`nodeOnline${i}`);
            if (onlineEl) {
                const dot = onlineEl.querySelector('span');
                if (dot) dot.className = `w-1.5 h-1.5 rounded-full ${n.online ? 'bg-brand-aman animate-pulse' : 'bg-red-400'}`;
                onlineEl.className = `flex items-center gap-1 text-[10px] font-bold ${n.online ? 'text-brand-aman' : 'text-red-500'}`;
                const textNode = onlineEl.lastChild;
                if (textNode && textNode.nodeType === 3) {
                    const desired = n.online ? ' Online' : ' Offline';
                    if (textNode.textContent.trim() !== desired.trim()) textNode.textContent = desired;
                }
            }
            const hbEl = document.getElementById(`nodeHb${i}`);
            if (hbEl) live.setText(hbEl, formatHbAge(n.heartbeat_age_seconds));

            // Update sensor status labels & vibration
            if (n.sensors && Array.isArray(n.sensors)) {
                n.sensors.forEach((s, sIdx) => {
                    const valEl = document.getElementById(`nodeSensorVal_${i}_${sIdx}`);
                    const stEl = document.getElementById(`nodeSensorStatus_${i}_${sIdx}`);
                    if (stEl) {
                        stEl.textContent = s.status;
                        stEl.className = s.status === 'error' ? 'text-red-500 font-semibold' : 'text-brand-muted';
                    }
                    if (valEl) {
                        const vibStr = (n.vibration_g !== null && n.vibration_g !== undefined ? Number(n.vibration_g).toLocaleString('id-ID', { minimumFractionDigits: 3, maximumFractionDigits: 3 }) : '0,000') + ' g';
                        live.setText(valEl, vibStr);
                    }
                });
            }
        });
    }

    function updateChart(chartDataNew) {
        if (!chartDataNew) return;
        perangkatList.forEach((code, i) => {
            const nodeData = chartDataNew[code] || [];
            vibrationChart.data.datasets[i].data = nodeData.map(d => d.vibration_g);
            if (i === 0) {
                vibrationChart.data.labels = nodeData.map(d => d.time);
                // Update threshold line length
                vibrationChart.data.datasets[perangkatList.length].data = Array(nodeData.length).fill(0.5);
            }
        });
        vibrationChart.update('none');
    }

    function updateWarga(rw) {
        if (!rw) return;
        live.setText(document.getElementById('wargaAman'), rw.aman);
        live.setText(document.getElementById('wargaBantuan'), rw.butuh_bantuan);
        live.setText(document.getElementById('wargaBelum'), rw.belum_merespons);
    }

    // ═══ Nyatakan Situasi Aman / Terkendali Button ═══
    const btnSituasiAman = document.getElementById('btnSituasiAman');
    if (btnSituasiAman) {
        btnSituasiAman.addEventListener('click', async (e) => {
            e.preventDefault();
            if (!confirm('Apakah Anda yakin ingin menyatakan situasi wilayah kembali aman dan terkendali?')) {
                return;
            }

            const btnText = document.getElementById('btnSituasiAmanText');
            const originalText = btnText ? btnText.textContent : 'Nyatakan Situasi Aman / Terkendali';
            if (btnText) btnText.textContent = 'Memproses...';
            btnSituasiAman.disabled = true;

            try {
                const csrfToken = document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '{{ csrf_token() }}';
                const resp = await fetch(@json(route('dashboard.situasi-aman')), {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': csrfToken
                    },
                    body: JSON.stringify({})
                });

                if (!resp.ok) {
                    throw new Error(`HTTP ${resp.status}`);
                }

                // Sembunyikan langsung banner bahaya
                const dangerBanner = document.getElementById('dangerBanner');
                if (dangerBanner) {
                    dangerBanner.classList.add('hidden');
                    dangerBanner.classList.remove('flex');
                }

                // Langsung ubah badge status ke AMAN secara optimis
                const badge = document.getElementById('systemStatusBadge');
                if (badge) {
                    badge.textContent = 'AMAN';
                    badge.className = 'inline-flex items-center justify-center px-5 py-2 rounded-lg text-2xl font-black tracking-wider bg-brand-aman text-white';
                }

                const dotSafe = document.getElementById('dotSafe');
                const labelSafe = document.getElementById('labelSafe');
                const dotDanger = document.getElementById('dotDanger');
                const labelDanger = document.getElementById('labelDanger');
                if (dotSafe) dotSafe.className = 'inline-block w-2.5 h-2.5 rounded-full bg-brand-aman';
                if (labelSafe) labelSafe.className = 'text-[9px] font-bold text-brand-aman';
                if (dotDanger) dotDanger.className = 'inline-block w-2.5 h-2.5 rounded-full bg-gray-300';
                if (labelDanger) labelDanger.className = 'text-[9px] font-bold text-gray-400';

                // Panggil ulang polling segera agar seluruh data kartu tersinkronisasi
                await pollNow();
            } catch (err) {
                console.error('Gagal menyatakan situasi aman:', err);
                alert('Gagal memperbarui status sistem. Silakan coba lagi.');
            } finally {
                if (btnText) btnText.textContent = originalText;
                btnSituasiAman.disabled = false;
            }
        });
    }

    // ═══ Live Polling ═══
    let pollTimer = null;
    const baseUrl = @json(route('dashboard.data'));

    async function pollNow() {
        try {
            const resp = await fetch(baseUrl, { headers: { Accept: 'application/json' }, cache: 'no-store' });
            if (!resp.ok) throw new Error(`HTTP ${resp.status}`);
            const result = await resp.json();

            updateSummaryCards(result);
            updateNodeMonitoring(result.node_status);
            updateChart(result.chart_data);
            updateWarga(result.respons_warga);

            live.setText(document.getElementById('liveConnectionLabel'), 'LIVE');
            const dot = document.getElementById('liveConnectionDot');
            if (dot) dot.className = 'w-2 h-2 rounded-full bg-emerald-500 animate-pulse';
        } catch (err) {
            live.setText(document.getElementById('liveConnectionLabel'), 'TERPUTUS');
            const dot = document.getElementById('liveConnectionDot');
            if (dot) dot.className = 'w-2 h-2 rounded-full bg-red-500';
            console.error('Dashboard poll error:', err);
        }
    }

    function startPolling() {
        pollNow();
        pollTimer = setInterval(pollNow, 2000);
    }

    startPolling();
})();
});
</script>
@endsection
