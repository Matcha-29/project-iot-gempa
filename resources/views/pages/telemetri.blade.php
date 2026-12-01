@extends('layouts.app', ['title' => 'Telemetri - Sistem Deteksi Gempa IoT'])

@section('main-content')
    @include('components.navbar', ['title' => 'Telemetri Sensor', 'subtitle' => 'Log audit data getaran mentah berdampingan Node 1 dan Node 2 per slot 5 detik'])

    <main class="p-8 space-y-6">
        {{-- ═══ Side-by-Side Table ═══ --}}
        <div class="bg-white p-6 rounded-2xl border border-brand-border shadow-sm">
            <div class="flex items-center justify-between mb-4">
                <div>
                    <h3 class="text-xs font-bold text-brand-text uppercase tracking-wide">Log Getaran Berdampingan · Slot 5 Detik</h3>
                    <p class="text-[11px] text-brand-muted mt-0.5">Perbandingan data mentah akselerometer & sensor getaran kedua node secara berdampingan</p>
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs font-mono">
                    <thead>
                        <tr class="border-b text-brand-muted">
                            <th class="py-3" rowspan="2">Waktu</th>
                            <th class="text-center border-l border-blue-100 bg-blue-50/30 px-2" colspan="3">Node 1 (ND-001)</th>
                            <th class="text-center border-l border-amber-100 bg-amber-50/30 px-2" colspan="3">Node 2 (ND-002)</th>
                            <th class="text-center border-l px-2" rowspan="2">Kategori</th>
                        </tr>
                        <tr class="border-b text-brand-muted text-[10px]">
                            <th class="py-2 border-l border-blue-100 bg-blue-50/30 px-2">Getaran</th>
                            <th class="bg-blue-50/30 px-2">Magnitudo</th>
                            <th class="bg-blue-50/30 px-2">SW420</th>
                            <th class="border-l border-amber-100 bg-amber-50/30 px-2">Getaran</th>
                            <th class="bg-amber-50/30 px-2">Magnitudo</th>
                            <th class="bg-amber-50/30 px-2">SW420</th>
                        </tr>
                    </thead>
                    <tbody id="telemetryRows" class="divide-y">
                        @forelse($telemetri as $idx => $row)
                            @php
                                $cat = $row->kategori_gabungan ?? 'Normal';
                                $catKey = strtolower($cat);
                                $catClass = match($catKey) {
                                    'bahaya' => 'bg-red-100 text-red-800',
                                    'waspada' => 'bg-amber-100 text-amber-800',
                                    'gangguan' => 'bg-amber-100 text-amber-800',
                                    default => 'bg-emerald-100 text-emerald-800',
                                };
                            @endphp
                            <tr data-row-idx="{{ $idx }}">
                                <td class="py-2.5">{{ $row->waktu_display }}</td>
                                {{-- Node 1 --}}
                                <td class="border-l border-blue-100 bg-blue-50/20 px-2">{{ $row->getaran_n1 !== null ? number_format($row->getaran_n1, 3, ',', '.') . ' g' : '-' }}</td>
                                <td class="bg-blue-50/20 px-2">{{ $row->magnitudo_n1 !== null ? number_format($row->magnitudo_n1, 2, ',', '.') . ' M' : '-' }}</td>
                                <td class="bg-blue-50/20 px-2">
                                    <span class="status-pill px-2 py-0.5 text-[9px] font-bold {{ $row->sw420_n1 ? 'bg-red-100 text-red-800' : 'bg-gray-100 text-gray-600' }}">
                                        {{ $row->sw420_n1 ? 'Aktif' : 'Mati' }}
                                    </span>
                                </td>
                                {{-- Node 2 --}}
                                <td class="border-l border-amber-100 bg-amber-50/20 px-2">{{ $row->getaran_n2 !== null ? number_format($row->getaran_n2, 3, ',', '.') . ' g' : '-' }}</td>
                                <td class="bg-amber-50/20 px-2">{{ $row->magnitudo_n2 !== null ? number_format($row->magnitudo_n2, 2, ',', '.') . ' M' : '-' }}</td>
                                <td class="bg-amber-50/20 px-2">
                                    <span class="status-pill px-2 py-0.5 text-[9px] font-bold {{ $row->sw420_n2 ? 'bg-red-100 text-red-800' : 'bg-gray-100 text-gray-600' }}">
                                        {{ $row->sw420_n2 ? 'Aktif' : 'Mati' }}
                                    </span>
                                </td>
                                {{-- Kategori --}}
                                <td class="border-l px-2 text-center">
                                    <span class="status-pill px-2 py-0.5 text-[9px] font-bold {{ $catClass }}">{{ $cat }}</span>
                                </td>
                            </tr>
                        @empty
                            <tr data-empty-row>
                                <td colspan="8" class="py-8 text-center text-brand-muted">Belum ada data telemetri</td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>

            {{-- Navigasi Pagination --}}
            <div class="mt-4">
                {{ $telemetri->links() }}
            </div>
        </div>
    </main>

    <script>
        document.addEventListener('DOMContentLoaded', () => {
            (() => {
                const dataUrl = @json(route('telemetri.data'));
                const dateFormatter = new Intl.DateTimeFormat('id-ID', {
                    day: '2-digit', month: 'short', year: 'numeric',
                    hour: '2-digit', minute: '2-digit', second: '2-digit',
                    timeZone: @json(config('app.display_timezone', 'Asia/Jakarta'))
                });

                // Cek parameter page di URL
                const urlParams = new URLSearchParams(window.location.search);
                const currentPage = parseInt(urlParams.get('page') || '1', 10);

                // ═══ Helpers ═══
                function fmt(v, d = 3) {
                    if (v === null || v === undefined) return '-';
                    return Number(v).toLocaleString('id-ID', { minimumFractionDigits: d, maximumFractionDigits: d });
                }

                function catStyle(cat) {
                    const k = (cat || 'normal').toLowerCase();
                    if (k === 'bahaya') return { cls: 'bg-red-100 text-red-800' };
                    if (k === 'waspada' || k === 'gangguan') return { cls: 'bg-amber-100 text-amber-800' };
                    return { cls: 'bg-emerald-100 text-emerald-800' };
                }

                function sw420Badge(active) {
                    return active
                        ? '<span class="status-pill px-2 py-0.5 text-[9px] font-bold bg-red-100 text-red-800">Aktif</span>'
                        : '<span class="status-pill px-2 py-0.5 text-[9px] font-bold bg-gray-100 text-gray-600">Mati</span>';
                }

                // ═══ Update Table ═══
                function renderRows(items) {
                    const tbody = document.getElementById('telemetryRows');
                    if (!tbody) return;

                    if (!items || !items.length) {
                        if (!tbody.querySelector('[data-empty-row]')) {
                            tbody.innerHTML = '<tr data-empty-row><td colspan="8" class="py-8 text-center text-brand-muted">Belum ada data telemetri</td></tr>';
                        }
                        return;
                    }

                    let html = '';
                    items.forEach((row, idx) => {
                        const waktu = row.waktu_slot ? new Date(row.waktu_slot) : null;
                        const waktuStr = waktu && !isNaN(waktu.getTime()) ? dateFormatter.format(waktu) : '-';
                        const cs = catStyle(row.kategori_gabungan);

                        html += `<tr data-row-idx="${idx}">
                            <td class="py-2.5">${waktuStr}</td>
                            <td class="border-l border-blue-100 bg-blue-50/20 px-2">${row.getaran_n1 !== null ? fmt(row.getaran_n1) + ' g' : '-'}</td>
                            <td class="bg-blue-50/20 px-2">${row.magnitudo_n1 !== null ? fmt(row.magnitudo_n1, 2) + ' M' : '-'}</td>
                            <td class="bg-blue-50/20 px-2">${sw420Badge(row.sw420_n1)}</td>
                            <td class="border-l border-amber-100 bg-amber-50/20 px-2">${row.getaran_n2 !== null ? fmt(row.getaran_n2) + ' g' : '-'}</td>
                            <td class="bg-amber-50/20 px-2">${row.magnitudo_n2 !== null ? fmt(row.magnitudo_n2, 2) + ' M' : '-'}</td>
                            <td class="bg-amber-50/20 px-2">${sw420Badge(row.sw420_n2)}</td>
                            <td class="border-l px-2 text-center"><span class="status-pill px-2 py-0.5 text-[9px] font-bold ${cs.cls}">${row.kategori_gabungan}</span></td>
                        </tr>`;
                    });
                    tbody.innerHTML = html;
                }

                // ═══ Live Poll ═══
                window.liveTable.poll(dataUrl, result => {
                    // Pastikan indikator status di navbar berubah menjadi LIVE dengan titik hijau
                    const label = document.getElementById('liveConnectionLabel');
                    const dot = document.getElementById('liveConnectionDot');
                    if (label && label.textContent !== 'LIVE') label.textContent = 'LIVE';
                    if (dot && dot.className !== 'w-2 h-2 rounded-full bg-emerald-500 animate-pulse') {
                        dot.className = 'w-2 h-2 rounded-full bg-emerald-500 animate-pulse';
                    }

                    try {
                        // Perbarui baris tabel HANYA jika berada di halaman 1
                        if (currentPage === 1 && result && result.items) {
                            renderRows(result.items);
                        }
                    } catch (err) {
                        console.error('Telemetri UI update error:', err);
                    }
                }, currentPage);
            })();
        });
    </script>
@endsection
