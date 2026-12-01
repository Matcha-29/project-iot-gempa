<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Api\ResponsWargaController;
use App\Models\Deteksi;
use App\Models\Lokasi;
use App\Models\Notifikasi;
use App\Models\Pengguna;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DeteksiController extends Controller
{
    /**
     * Serialize a Deteksi row for JSON / blade.
     */
    private function serializeDeteksi(Deteksi $item): array
    {
        $lokasiName = optional(optional($item->perangkatA)->lokasi)->nama_lokasi
            ?? optional(Lokasi::first())->nama_lokasi
            ?? '-';

        // Node label
        $nodeLabel = optional($item->perangkatA)->kode_perangkat ?? '-';
        if ($item->perangkatB) {
            $nodeLabel .= ' + ' . $item->perangkatB->kode_perangkat;
        }

        // Jeda formatted
        $jedaFormatted = null;
        if ($item->jeda_waktu_node !== null) {
            $jedaFormatted = number_format((float) $item->jeda_waktu_node, 1, ',', '.') . ' dtk';
        }

        // Konsensus label
        if ($item->jenis === 'gangguan_lokal') {
            $konsensusLabel = 'Tidak terpenuhi';
            $konsensusKey = 'tidak';
        } elseif ($item->jenis === 'uji_coba') {
            $konsensusLabel = 'Terpenuhi';
            $konsensusKey = 'terpenuhi';
        } else {
            $konsensusLabel = $item->status_konsensus ? 'Terpenuhi' : 'Tidak terpenuhi';
            $konsensusKey = $item->status_konsensus ? 'terpenuhi' : 'tidak';
        }

        // Keparahan label
        $keparahanMap = [
            'kuat' => ['label' => 'Kuat', 'key' => 'kuat'],
            'sedang' => ['label' => 'Sedang', 'key' => 'sedang'],
            'ringan' => ['label' => 'Ringan', 'key' => 'ringan'],
        ];
        $keparahan = $keparahanMap[strtolower($item->tingkat_keparahan ?? '')] ?? null;

        // Jenis label for display
        $jenisLabel = match ($item->jenis) {
            'gempa' => 'Gempa',
            'gangguan_lokal' => 'Gangguan lokal',
            'uji_coba' => 'Uji coba',
            default => ucfirst($item->jenis),
        };

        // Respons warga summary (hanya untuk kejadian gempa terkonfirmasi, bukan gangguan lokal / uji coba)
        $isGangguan = in_array($item->jenis, ['gangguan_lokal', 'gangguan'], true) || ! $item->status_konsensus;
        $responsWarga = null;
        if (! $isGangguan && $item->jenis === 'gempa' && $item->relationLoaded('responsWarga') && $item->responsWarga->count() > 0) {
            $aman = $item->responsWarga->where('status', 'aman')->count();
            $bantuan = $item->responsWarga->where('status', 'butuh_bantuan')->count();
            $belum = $item->responsWarga->whereNull('status')->count();
            $responsWarga = [
                'aman' => $aman,
                'butuh_bantuan' => $bantuan,
                'belum' => $belum,
                'total' => $item->responsWarga->count(),
                'text' => "{$aman} aman · {$bantuan} bantuan · {$belum} belum",
            ];
        }

        // Notifikasi count
        $notifCount = $item->relationLoaded('notifikasi') ? $item->notifikasi->count() : 0;

        return [
            'id' => $item->getKey(),
            'detected_at' => $item->waktu_node_a?->toIso8601String(),
            'waktu_node_a' => $item->waktu_node_a?->toIso8601String(),
            'waktu_node_b' => $item->waktu_node_b?->toIso8601String(),
            'jenis' => $item->jenis,
            'jenis_label' => $jenisLabel,
            'lokasi' => $lokasiName,
            'node_label' => $nodeLabel,
            'node_a' => optional($item->perangkatA)->kode_perangkat,
            'node_b' => optional($item->perangkatB)->kode_perangkat,
            'jeda_raw' => $item->jeda_waktu_node,
            'jeda_formatted' => $jedaFormatted,
            'konsensus_label' => $konsensusLabel,
            'konsensus_key' => $konsensusKey,
            'keparahan_label' => $keparahan['label'] ?? '-',
            'keparahan_key' => $keparahan['key'] ?? '',
            'puncak_getaran_g' => $item->puncak_getaran_g !== null ? (float) $item->puncak_getaran_g : null,
            'deskripsi' => $item->deskripsi,
            'respons_warga' => $responsWarga,
            'notifikasi_count' => $notifCount,
        ];
    }

    /**
     * Build detail data for a single deteksi event (for the detail panel).
     */
    private function buildDeteksiDetail(?Deteksi $deteksi): ?array
    {
        if (!$deteksi) {
            return null;
        }

        // Force-reload responsWarga so polling always gets freshest status
        $deteksi->load(['responsWarga.pengguna']);
        $deteksi->loadMissing(['perangkatA', 'perangkatB', 'logAlarm', 'notifikasi']);

        $lokasiRecord = optional($deteksi->perangkatA)->lokasi ?? Lokasi::first();
        $lokasi = $lokasiRecord?->nama_lokasi ?? '-';
        $radiusMeter = (int) ($lokasiRecord?->radius_meter ?? 250);

        // Build timeline steps
        $timeline = [];

        // Step 1: Node A terpicu
        $nodeACode = optional($deteksi->perangkatA)->kode_perangkat ?? 'Node A';
        $timeline[] = [
            'color' => 'blue',
            'title' => "{$nodeACode} terpicu",
            'detail' => $deteksi->waktu_node_a
                ? $deteksi->waktu_node_a->timezone(config('app.display_timezone'))->format('H:i:s.v')
                  . ($deteksi->puncak_getaran_g !== null ? ' · ' . number_format((float) $deteksi->puncak_getaran_g, 2, ',', '.') . ' g' : '')
                  . ' · SW420 aktif'
                : '-',
        ];

        // Step 2: Node B terpicu (if exists)
        if ($deteksi->perangkatB) {
            $nodeBCode = $deteksi->perangkatB->kode_perangkat;
            $nodeBDetail = $deteksi->waktu_node_b
                ? $deteksi->waktu_node_b->timezone(config('app.display_timezone'))->format('H:i:s.v')
                  . ($deteksi->puncak_getaran_g !== null ? ' · ' . number_format((float) $deteksi->puncak_getaran_g, 2, ',', '.') . ' g' : '')
                  . ($deteksi->jeda_waktu_node !== null ? ' · selisih ' . number_format((float) $deteksi->jeda_waktu_node, 1, ',', '.') . ' dtk' : '')
                : '-';
            $timeline[] = [
                'color' => 'amber',
                'title' => "{$nodeBCode} terpicu",
                'detail' => $nodeBDetail,
            ];
        }

        // Step 3: Konsensus
        if ($deteksi->status_konsensus) {
            $jedaText = $deteksi->jeda_waktu_node !== null
                ? 'Δt ' . number_format((float) $deteksi->jeda_waktu_node, 1, ',', '.') . ' dtk < 1,5 dtk'
                : '';
            $timeline[] = [
                'color' => 'green',
                'title' => 'Konsensus terpenuhi',
                'detail' => $jedaText . ($jedaText ? ' · ' : '') . 'dikonfirmasi (mode uji)',
            ];
        } else {
            $timeline[] = [
                'color' => 'gray',
                'title' => 'Konsensus tidak terpenuhi',
                'detail' => $deteksi->jenis === 'gangguan_lokal' ? 'Hanya 1 node terpicu' : 'Selisih waktu melebihi batas',
            ];
        }

        // Step 4: Sirine dan notifikasi
        $alarmCount = $deteksi->logAlarm->count();
        $notifCount = $deteksi->notifikasi->count();
        if ($alarmCount > 0 || $notifCount > 0) {
            $alarm = $deteksi->logAlarm->first();
            $alarmTime = $alarm?->waktu_alarm?->timezone(config('app.display_timezone'))->format('H:i:s');
            $durasi = $alarm?->durasi_detik;
            $timeline[] = [
                'color' => 'green',
                'title' => 'Sirine dan notifikasi',
                'detail' => ($alarmTime ?? '-') . ($durasi ? " · sirine {$durasi} detik" : '') . " · {$notifCount} notifikasi terkirim",
            ];
        }

        // Respons warga with details & GPS markers
        $totalPenggunaAktif = Pengguna::where('status_akun', 'aktif')->count();
        // Count using normalized status check for consistency
        $aman = $deteksi->responsWarga->filter(function ($r) {
            $s = strtolower(trim($r->status ?? ''));
            return ! (str_contains($s, 'bantuan') || str_contains($s, 'darurat') || str_contains($s, 'help') || str_contains($s, 'danger'));
        })->count();
        $bantuan = $deteksi->responsWarga->filter(function ($r) {
            $s = strtolower(trim($r->status ?? ''));
            return str_contains($s, 'bantuan') || str_contains($s, 'darurat') || str_contains($s, 'help') || str_contains($s, 'danger');
        })->count();
        $belum = max(0, $totalPenggunaAktif - ($aman + $bantuan));

        $listBantuan = [];
        $listSemua = [];

        foreach ($deteksi->responsWarga as $r) {
            // Normalize status for display consistency
            $normalizedStatus = strtolower(trim($r->status ?? ''));
            if (str_contains($normalizedStatus, 'bantuan') || str_contains($normalizedStatus, 'darurat')
                || str_contains($normalizedStatus, 'help') || str_contains($normalizedStatus, 'danger')) {
                $normalizedStatus = 'butuh_bantuan';
            } elseif ($normalizedStatus !== 'aman') {
                $normalizedStatus = 'aman'; // default fallback
            }

            $lat = $r->latitude !== null ? (float) $r->latitude : null;
            $lon = $r->longitude !== null ? (float) $r->longitude : null;

            if ($lat === null || $lon === null) {
                $coords = ResponsWargaController::generateRandomCoordinate();
                $lat = $coords['latitude'];
                $lon = $coords['longitude'];
                $r->update(['latitude' => $lat, 'longitude' => $lon]);
            }

            $zoneInfo = ResponsWargaController::calculateZoneStatus($lat, $lon);
            $waktuFormatted = ($r->updated_at ?? $r->created_at)?->timezone(config('app.display_timezone'))->format('H:i') ?? '-';
            $waktuFull = ($r->updated_at ?? $r->created_at)?->timezone(config('app.display_timezone'))->format('d M Y H:i:s') ?? '-';

            $itemData = [
                'id' => $r->id_respons,
                'nama' => optional($r->pengguna)->nama ?? '-',
                'nomor_rumah' => optional($r->pengguna)->nomor_rumah ?? '-',
                'no_telepon' => optional($r->pengguna)->no_telepon ?? '-',
                'status' => $normalizedStatus,
                'status_label' => $normalizedStatus === 'butuh_bantuan' ? 'Butuh Bantuan' : 'Aman',
                'waktu' => $waktuFormatted,
                'waktu_full' => $waktuFull,
                'akurasi_meter' => $r->akurasi_meter,
                'latitude' => $lat,
                'longitude' => $lon,
                'jarak_meter' => $zoneInfo['jarak_meter'],
                'dalam_zona' => $zoneInfo['dalam_zona'],
                'zona_label' => $zoneInfo['zona_label'],
                'ditangani' => $r->ditangani_pada !== null,
            ];

            $listSemua[] = $itemData;
            if ($normalizedStatus === 'butuh_bantuan') {
                $listBantuan[] = $itemData;
            }
        }

        $responsData = [
            'aman' => $aman,
            'butuh_bantuan' => $bantuan,
            'belum_merespons' => $belum,
            'total' => $deteksi->responsWarga->count(),
            'list_bantuan' => $listBantuan,
            'list_semua' => $listSemua,
        ];

        // Jenis label
        $jenisLabel = match ($deteksi->jenis) {
            'gempa' => 'Gempa',
            'gangguan_lokal' => 'Gangguan lokal',
            'uji_coba' => 'Uji coba',
            default => ucfirst($deteksi->jenis),
        };

        $node1Device = ($deteksi->perangkatA && $deteksi->perangkatA->kode_perangkat === 'ND-001')
            ? $deteksi->perangkatA
            : \App\Models\Perangkat::where('kode_perangkat', 'ND-001')->first();
        $node2Device = ($deteksi->perangkatB && $deteksi->perangkatB->kode_perangkat === 'ND-002')
            ? $deteksi->perangkatB
            : \App\Models\Perangkat::where('kode_perangkat', 'ND-002')->first();

        $nodeALat = $node1Device?->latitude !== null ? (float) $node1Device->latitude : -8.157800;
        $nodeALon = $node1Device?->longitude !== null ? (float) $node1Device->longitude : 113.722500;
        $nodeBLat = $node2Device?->latitude !== null ? (float) $node2Device->latitude : -8.159200;
        $nodeBLon = $node2Device?->longitude !== null ? (float) $node2Device->longitude : 113.724100;

        $midLat = ($nodeALat + $nodeBLat) / 2;
        $midLon = ($nodeALon + $nodeBLon) / 2;

        $centerLat = ($lokasiRecord?->latitude !== null && (float) $lokasiRecord->latitude !== 0.0)
            ? (float) $lokasiRecord->latitude
            : $midLat;
        $centerLon = ($lokasiRecord?->longitude !== null && (float) $lokasiRecord->longitude !== 0.0)
            ? (float) $lokasiRecord->longitude
            : $midLon;

        // Jika koordinat pusat terpaut > 500m dari posisi Node 1 / Node 2, gunakan titik tengah kedua node
        $distA = ResponsWargaController::calculateZoneStatus($nodeALat, $nodeALon, $centerLat, $centerLon)['jarak_meter'] ?? 0;
        $distB = ResponsWargaController::calculateZoneStatus($nodeBLat, $nodeBLon, $centerLat, $centerLon)['jarak_meter'] ?? 0;
        if ($distA > 500 || $distB > 500) {
            $centerLat = $midLat;
            $centerLon = $midLon;
        }

        return [
            'id' => $deteksi->id_deteksi,
            'jenis_label' => $jenisLabel,
            'keparahan_label' => $deteksi->tingkat_keparahan ? ucfirst($deteksi->tingkat_keparahan) : '-',
            'waktu' => $deteksi->waktu_node_a?->timezone(config('app.display_timezone'))->format('H:i'),
            'waktu_full' => $deteksi->waktu_node_a?->timezone(config('app.display_timezone'))->format('d M Y H:i:s'),
            'lokasi' => $lokasi,
            'timeline' => $timeline,
            'respons_warga' => $responsData,
            'nodes' => [
                'node_a' => [
                    'kode' => $node1Device?->kode_perangkat ?? 'ND-001',
                    'nama' => 'Node A',
                    'latitude' => $nodeALat,
                    'longitude' => $nodeALon,
                ],
                'node_b' => [
                    'kode' => $node2Device?->kode_perangkat ?? 'ND-002',
                    'nama' => 'Node B',
                    'latitude' => $nodeBLat,
                    'longitude' => $nodeBLon,
                ],
                'center' => [
                    'latitude' => $centerLat,
                    'longitude' => $centerLon,
                    'radius' => $radiusMeter,
                ],
            ],
        ];
    }

    public function index(Request $request)
    {
        $filter = $request->query('filter', '');

        $query = Deteksi::with(['perangkatA', 'perangkatB', 'responsWarga', 'notifikasi'])
            ->latest('waktu_node_a');

        if ($filter === 'gempa') {
            $query->where('jenis', 'gempa')->where('status_konsensus', true);
        } elseif ($filter === 'gangguan') {
            $query->where('jenis', 'gangguan_lokal');
        } elseif ($filter === 'uji_coba') {
            $query->where('jenis', 'uji_coba');
        }

        $deteksi = $query->paginate(10)->appends(['filter' => $filter]);

        // Detail for the first (latest) detection
        $latestForDetail = $deteksi->first();
        $deteksiDetail = $this->buildDeteksiDetail($latestForDetail);

        $lokasi = Lokasi::first();

        return view('pages.deteksi', compact('deteksi', 'filter', 'deteksiDetail', 'lokasi'));
    }

    public function latestData(Request $request): JsonResponse
    {
        $request->validate([
            'page' => ['sometimes', 'integer', 'min:1'],
            'filter' => ['sometimes', 'string', 'in:gempa,gangguan,uji_coba,'],
            'detail_id' => ['sometimes', 'integer'],
        ]);

        $filter = $request->query('filter', '');

        $query = Deteksi::with(['perangkatA', 'perangkatB', 'responsWarga', 'notifikasi'])
            ->latest('waktu_node_a');

        if ($filter === 'gempa') {
            $query->where('jenis', 'gempa')->where('status_konsensus', true);
        } elseif ($filter === 'gangguan') {
            $query->where('jenis', 'gangguan_lokal');
        } elseif ($filter === 'uji_coba') {
            $query->where('jenis', 'uji_coba');
        }

        $deteksi = $query->paginate(10);

        // Detail for specific or first item
        $detailId = $request->query('detail_id');
        $detailItem = $detailId
            ? Deteksi::with(['perangkatA', 'perangkatB', 'logAlarm', 'notifikasi', 'responsWarga.pengguna'])->find($detailId)
            : $deteksi->first();
        $deteksiDetail = $this->buildDeteksiDetail($detailItem);

        $lokasi = Lokasi::first();

        return response()->json([
            'items' => $deteksi->getCollection()->map(fn (Deteksi $item) => $this->serializeDeteksi($item))->values(),
            'detail' => $deteksiDetail,
            'radius_meter' => (int) ($lokasi?->radius_meter ?? 250),
            'pagination' => [
                'current_page' => $deteksi->currentPage(),
                'last_page' => $deteksi->lastPage(),
                'total' => $deteksi->total(),
            ],
        ]);
    }
}
