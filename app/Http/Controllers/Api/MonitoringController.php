<?php

namespace App\Http\Controllers\Api;

use App\Models\Deteksi;
use App\Models\LevelGetaran;
use App\Models\LogAlarm;
use App\Models\Lokasi;
use App\Models\Pengguna;
use App\Models\Perangkat;
use App\Models\ResponsWarga;
use App\Services\DeviceHeartbeat;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MonitoringController extends ApiController
{
    public function statusWilayah(Request $request): JsonResponse
    {
        DeviceHeartbeat::expireStaleDevices();

        $node1 = Perangkat::query()
            ->where('kode_perangkat', 'ND-001')
            ->orWhere('posisi_node', 'like', '%Node A%')
            ->with('lokasi')
            ->first();

        $node2 = Perangkat::query()
            ->where('kode_perangkat', 'ND-002')
            ->orWhere('posisi_node', 'like', '%Node B%')
            ->with('lokasi')
            ->first();

        $latestLog1 = $node1
            ? LevelGetaran::query()->where('id_perangkat', $node1->getKey())->orderByDesc('id_level')->first()
            : null;

        $latestLog2 = $node2
            ? LevelGetaran::query()->where('id_perangkat', $node2->getKey())->orderByDesc('id_level')->first()
            : null;

        $deviceIds = collect([$node1?->getKey(), $node2?->getKey()])
            ->filter()
            ->all();

        $latestDetection = $deviceIds !== []
            ? Deteksi::query()
                ->where(function ($query) use ($deviceIds): void {
                    $query->whereIn('id_perangkat_a', $deviceIds)
                        ->orWhereIn('id_perangkat_b', $deviceIds);
                })
                ->latest('id_deteksi')
                ->first()
            : Deteksi::query()->latest('id_deteksi')->first();

        $node1Online = $node1 && strtolower((string) $node1->status) === 'online';
        $node2Online = $node2 && strtolower((string) $node2->status) === 'online';

        $node1Status = $node1Online ? 'online' : 'offline';
        $node2Status = $node2Online ? 'online' : 'offline';

        $situasiTerkendali = cache()->get('situasi_terkendali') ?? cache()->get('situasi_terkendali_pada');
        $situasiTerkendaliPada = cache()->get('situasi_terkendali_pada')
            ?? (is_array($situasiTerkendali) ? ($situasiTerkendali['waktu_selesai'] ?? null) : null);
        $terkendaliCutoff = $situasiTerkendaliPada ? Carbon::parse($situasiTerkendaliPada) : null;
        $freshCutoff = now()->subSeconds(15);

        $recentVibA = (bool) ($latestLog1?->status_sw420 ?? false)
            && $latestLog1?->dibuat_pada !== null
            && $latestLog1->dibuat_pada->gte($freshCutoff)
            && ($terkendaliCutoff === null || $latestLog1->dibuat_pada->gt($terkendaliCutoff));

        $recentVibB = (bool) ($latestLog2?->status_sw420 ?? false)
            && $latestLog2?->dibuat_pada !== null
            && $latestLog2->dibuat_pada->gte($freshCutoff)
            && ($terkendaliCutoff === null || $latestLog2->dibuat_pada->gt($terkendaliCutoff));

        // 1. Cek bahaya nyata: hanya kejadian gempa konsensus yang BELUM ditutup/diselesaikan admin (berakhir_pada IS NULL)
        // Jangan pernah menandai kejadian lama yang sudah ditutup atau kejadian gangguan_lokal (1 node) sebagai darurat aktif.
        $activeEarthquake = Deteksi::query()
            ->where('jenis', 'gempa')
            ->where('status_konsensus', true)
            ->whereNull('berakhir_pada')
            ->latest('id_deteksi')
            ->first();

        $latestAlarmMenyala = LogAlarm::query()
            ->where('status_alarm', 'menyala')
            ->where(function ($query) use ($terkendaliCutoff): void {
                $query->whereHas('deteksi', function ($deteksiQuery): void {
                    $deteksiQuery->where('jenis', 'gempa')
                        ->where('status_konsensus', true)
                        ->whereNull('berakhir_pada');
                })->orWhere(function ($q) use ($terkendaliCutoff): void {
                    $q->whereNull('id_deteksi');
                    if ($terkendaliCutoff !== null) {
                        $q->where('waktu_alarm', '>', $terkendaliCutoff);
                    }
                });
            })
            ->latest('id_log')
            ->first();

        $isLiveConsensus = ($recentVibA && $recentVibB);

        $isBahaya = ($activeEarthquake !== null)
            || ($latestAlarmMenyala !== null)
            || $isLiveConsensus;

        $maxMagnitude = collect([
            $latestLog1?->nilai_magnitudo,
            $latestLog2?->nilai_magnitudo,
            $activeEarthquake?->magnitudo,
        ])->filter(fn ($v) => $v !== null && is_numeric($v))->max();

        $maxG = collect([
            $latestLog1?->nilai_getaran_g,
            $latestLog2?->nilai_getaran_g,
            $activeEarthquake?->puncak_getaran_g,
        ])->filter(fn ($v) => $v !== null && is_numeric($v))->max();

        // 2. Cek mode uji coba sirine (60 detik)
        $ujiCobaCache = cache()->get('uji_coba_aktif');
        $ujiSirineAktif = (bool) cache()->get('uji_sirine_aktif', false);
        $waktuMulaiUji = cache()->get('uji_sirine_mulai');

        $isUjiCoba = false;
        $ujiEventId = null;

        if ($situasiTerkendali === null && ! $isBahaya) {
            if ($waktuMulaiUji && abs(now()->diffInSeconds(Carbon::parse($waktuMulaiUji))) >= 60) {
                cache()->forget('uji_coba_aktif');
                cache()->forget('uji_sirine_aktif');
                cache()->forget('uji_sirine_mulai');
                cache()->forget('perintah_buzzer');
                cache()->forget('uji_sirine_deteksi_id');

                LogAlarm::where('status_alarm', 'uji_coba')
                    ->where('waktu_alarm', '<', now()->subSeconds(60))
                    ->update(['status_alarm' => 'selesai']);

                Deteksi::where('jenis', 'uji_coba')
                    ->whereNull('berakhir_pada')
                    ->where('waktu_node_a', '<', now()->subSeconds(60))
                    ->update(['berakhir_pada' => now()]);

                $isUjiCoba = false;
            } elseif (is_array($ujiCobaCache) && ! empty($ujiCobaCache['aktif'])) {
                $isUjiCoba = true;
                $ujiEventId = $ujiCobaCache['event_id'] ?? ('uji-' . ($ujiCobaCache['deteksi_id'] ?? 'auto'));
                $waktuMulaiUji = $ujiCobaCache['mulai_pada'] ?? $waktuMulaiUji;
            } elseif ($ujiSirineAktif) {
                $isUjiCoba = true;
                $detId = cache()->get('uji_sirine_deteksi_id', 'manual');
                $ujiEventId = 'uji-' . $detId;
            } else {
                // Cek apakah ada log alarm uji coba dalam 60 detik terakhir
                $recentUjiLog = LogAlarm::where('status_alarm', 'uji_coba')
                    ->where('waktu_alarm', '>=', now()->subSeconds(60))
                    ->latest('id_log')
                    ->first();
                if ($recentUjiLog) {
                    $isUjiCoba = true;
                    $ujiEventId = 'uji-' . $recentUjiLog->id_deteksi . '-' . $recentUjiLog->id_log;
                    $waktuMulaiUji = $recentUjiLog->waktu_alarm?->toIso8601String() ?? now()->toIso8601String();
                } else {
                    // Jika sudah lewat 60 detik, otomatis tutup log uji coba dan deteksi uji coba
                    LogAlarm::where('status_alarm', 'uji_coba')
                        ->where('waktu_alarm', '<', now()->subSeconds(60))
                        ->update(['status_alarm' => 'selesai']);

                    Deteksi::where('jenis', 'uji_coba')
                        ->whereNull('berakhir_pada')
                        ->where('waktu_node_a', '<', now()->subSeconds(60))
                        ->update(['berakhir_pada' => now()]);
                }
            }
        }

        // Heartbeat terakhir dari kedua node
        $terakhirDiperbarui = collect([$node1?->heartbeat_terakhir, $node2?->heartbeat_terakhir])
            ->filter()
            ->max()?->toIso8601String() ?? now()->toIso8601String();

        $activeGangguan = Deteksi::query()
            ->whereIn('jenis', ['gangguan_lokal', 'gangguan'])
            ->whereNull('berakhir_pada')
            ->latest('id_deteksi')
            ->first();

        $isSingleNodeActive = ($activeGangguan !== null) || ($recentVibA !== $recentVibB);

        // 3. Tentukan status wilayah, flag darurat eksplisit, dan event_id / deteksi_id
        $isEmergencyActive = (bool) $isBahaya;
        $activeDeteksiId = null;

        if ($isBahaya) {
            $statusWilayah = 'bahaya';
            $statusDarurat = 'darurat';
            $kategori = 'Bahaya';
            $activeDeteksiId = $activeEarthquake?->id_deteksi ?? $latestAlarmMenyala?->id_deteksi;
            $eventId = 'gempa-' . ($activeDeteksiId ?? now()->format('YmdHis'));
        } elseif ($isUjiCoba) {
            $statusWilayah = 'uji_coba';
            $statusDarurat = 'uji_coba';
            $kategori = 'Uji Coba';
            $eventId = $ujiEventId ?? ('uji-' . now()->format('YmdHis'));
        } elseif (! $node1Online && ! $node2Online) {
            $statusWilayah = 'offline';
            $statusDarurat = 'offline';
            $kategori = 'Offline';
            $eventId = null;
        } elseif ($isSingleNodeActive) {
            $statusWilayah = 'gangguan';
            $statusDarurat = 'gangguan';
            $kategori = 'Gangguan Lokal';
            $eventId = 'gangguan-' . ($activeGangguan?->id_deteksi ?? now()->format('YmdHis'));
        } else {
            $statusWilayah = 'aman';
            $statusDarurat = 'aman';
            $kategori = 'Aman';
            $eventId = null;
        }

        // 4. Ambil data lokasi terbaru, koordinat pusat, dan radius_meter
        $lokasi = $node1?->lokasi ?? $node2?->lokasi ?? Lokasi::first();
        $namaLokasi = $lokasi?->nama_lokasi ?? 'Pos Monitoring Polije';
        $alamatLokasi = $lokasi?->alamat ?? '';
        $noTeleponPetugas = $lokasi?->nomor_petugas ?? '08123456789';
        $radiusMeter = (int) ($lokasi?->radius_meter ?? 300);

        $nodeALat = $node1?->latitude !== null ? (float) $node1->latitude : -8.157800;
        $nodeALon = $node1?->longitude !== null ? (float) $node1->longitude : 113.722500;
        $nodeBLat = $node2?->latitude !== null ? (float) $node2->latitude : -8.159200;
        $nodeBLon = $node2?->longitude !== null ? (float) $node2->longitude : 113.724100;

        $centerLat = ($lokasi?->latitude !== null && (float) $lokasi->latitude !== 0.0)
            ? (float) $lokasi->latitude
            : (($nodeALat + $nodeBLat) / 2);
        $centerLon = ($lokasi?->longitude !== null && (float) $lokasi->longitude !== 0.0)
            ? (float) $lokasi->longitude
            : (($nodeALon + $nodeBLon) / 2);

        // 5. Cek status respons warga saat ini khusus untuk deteksi_id yang aktif
        $pengguna = $request->user('sanctum') ?? auth('sanctum')->user() ?? $request->user();
        if (! $pengguna && $request->filled('id_pengguna')) {
            $pengguna = Pengguna::find((int) $request->input('id_pengguna'));
        }

        $statusResponsWarga = 'belum_merespons';
        if ($isEmergencyActive && $activeDeteksiId !== null && $pengguna) {
            $existingResponse = ResponsWarga::query()
                ->where('id_deteksi', $activeDeteksiId)
                ->where('id_pengguna', $pengguna->getKey())
                ->first();

            if ($existingResponse) {
                $respLower = strtolower(trim((string) $existingResponse->status));
                if (str_contains($respLower, 'bantuan') || str_contains($respLower, 'darurat')) {
                    $statusResponsWarga = 'butuh_bantuan';
                } elseif ($respLower === 'aman') {
                    $statusResponsWarga = 'aman';
                }
            }
        }

        $responseData = [
            'is_emergency_active' => $isEmergencyActive,
            'status_darurat' => $statusDarurat,
            'status_wilayah' => $statusWilayah,
            'deteksi_id' => $activeDeteksiId,
            'event_id' => $eventId,
            'status_respons_warga' => $statusResponsWarga,
            'status' => strtoupper(str_replace('_', ' ', $statusWilayah)),
            'kategori' => $kategori,
            'kategori_label' => $kategori,
            'nama_lokasi' => $namaLokasi,
            'alamat_lokasi' => $alamatLokasi,
            'no_telepon_petugas' => $noTeleponPetugas,
            'latitude' => $centerLat,
            'longitude' => $centerLon,
            'koordinat_pusat' => [
                'latitude' => $centerLat,
                'longitude' => $centerLon,
            ],
            'radius_meter' => $radiusMeter,
            'node1_status' => $node1Status,
            'node2_status' => $node2Status,
            'node_a' => $node1Status,
            'node_b' => $node2Status,
            'getaran' => (float) ($maxG ?? 0.0),
            'nilai_getaran_g' => (float) ($maxG ?? 0.0),
            'max_g' => (float) ($maxG ?? 0.0),
            'magnitudo' => (float) ($maxMagnitude ?? 0.0),
            'max_magnitude' => (float) ($maxMagnitude ?? 0.0),
            'alarm_aktif' => (bool) ($isEmergencyActive && $latestAlarmMenyala !== null),
            'uji_coba_aktif' => (bool) $isUjiCoba,
            'waktu_mulai_uji' => $isUjiCoba ? $waktuMulaiUji : null,
            'terakhir_diperbarui' => $terakhirDiperbarui,
            'ringkasan_kejadian' => $situasiTerkendali,
            'log_alarm' => $isEmergencyActive ? $latestAlarmMenyala : ($isUjiCoba ? LogAlarm::where('status_alarm', 'uji_coba')->latest('id_log')->first() : null),
            'deteksi_terakhir' => $isEmergencyActive ? ($activeEarthquake ?? $latestDetection) : $latestDetection,
            'lokasi' => $lokasi ? [
                ...$lokasi->toArray(),
                'latitude' => $centerLat,
                'longitude' => $centerLon,
                'radius_meter' => $radiusMeter,
            ] : [
                'nama_lokasi' => $namaLokasi,
                'alamat' => $alamatLokasi,
                'latitude' => $centerLat,
                'longitude' => $centerLon,
                'radius_meter' => $radiusMeter,
                'nomor_petugas' => $noTeleponPetugas,
            ],
        ];

        return response()->json([
            'success' => true,
            'message' => 'Status wilayah berhasil diambil: ' . $statusWilayah,
            'is_emergency_active' => $isEmergencyActive,
            'status_darurat' => $statusDarurat,
            'status_wilayah' => $statusWilayah,
            'deteksi_id' => $activeDeteksiId,
            'event_id' => $eventId,
            'status_respons_warga' => $statusResponsWarga,
            'radius_meter' => $radiusMeter,
            'status' => strtoupper(str_replace('_', ' ', $statusWilayah)),
            'kategori' => $kategori,
            ...$responseData,
            'data' => $responseData,
        ], 200);
    }

    public function riwayatGempa(Request $request): JsonResponse
    {
        $perPage = (int) $request->input('per_page', 20);
        if ($perPage < 1 || $perPage > 100) {
            $perPage = 20;
        }

        $riwayat = Deteksi::query()
            ->with(['perangkatA:id_perangkat,kode_perangkat,posisi_node', 'perangkatB:id_perangkat,kode_perangkat,posisi_node'])
            ->orderByDesc('id_deteksi')
            ->paginate($perPage);

        $items = collect($riwayat->items())->map(function (Deteksi $deteksi) {
            $hasA = (bool) $deteksi->id_perangkat_a;
            $hasB = (bool) $deteksi->id_perangkat_b;
            $isConsensus = (bool) $deteksi->status_konsensus;

            $nodeTerpicu = 'Node A & B';
            if ($isConsensus || ($hasA && $hasB)) {
                $nodeTerpicu = 'Node A & B';
            } elseif ($hasA && ! $hasB) {
                $posisi = $deteksi->perangkatA?->posisi_node;
                $nodeTerpicu = ($posisi && str_contains($posisi, 'Node B')) ? 'Node B' : 'Node A';
            } elseif (! $hasA && $hasB) {
                $posisi = $deteksi->perangkatB?->posisi_node;
                $nodeTerpicu = ($posisi && str_contains($posisi, 'Node A')) ? 'Node A' : 'Node B';
            }

            $jenisLower = strtolower((string) $deteksi->jenis);
            $kategori = match ($jenisLower) {
                'gempa' => 'Gempa',
                'uji_coba' => 'Uji coba',
                'gangguan_lokal', 'gangguan' => 'Gangguan',
                'terkendali', 'pulih' => 'Pulih',
                'selesai' => 'Selesai',
                default => 'Info',
            };

            $sumberKejadian = ($isConsensus || ($hasA && $hasB))
                ? 'Konsensus 2 Node'
                : '1 Node (Gangguan Lokal)';

            $data = $deteksi->toArray();
            $data['node_terpicu'] = $nodeTerpicu;
            $data['kategori'] = $kategori;
            $data['jenis'] = $jenisLower;
            $data['sumber_kejadian'] = $sumberKejadian;
            $data['sumber'] = $sumberKejadian;

            return $data;
        });

        return response()->json([
            'success' => true,
            'message' => 'Riwayat gempa berhasil diambil.',
            'items' => $items,
            'data' => $items,
            'pagination' => [
                'current_page' => $riwayat->currentPage(),
                'per_page' => $riwayat->perPage(),
                'last_page' => $riwayat->lastPage(),
                'total' => $riwayat->total(),
            ],
        ], 200);
    }
}
