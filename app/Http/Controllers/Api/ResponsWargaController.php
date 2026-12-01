<?php

namespace App\Http\Controllers\Api;

use App\Models\Deteksi;
use App\Models\Lokasi;
use App\Models\Pengguna;
use App\Models\ResponsWarga;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class ResponsWargaController extends ApiController
{
    public static function generateRandomCoordinate(float $centerLat = -8.158500, float $centerLon = 113.723300, int $minRadius = 50, int $maxRadius = 400): array
    {
        $radiusMeters = mt_rand($minRadius, $maxRadius);
        $angle = (mt_rand(0, 3600) / 3600.0) * 2 * M_PI;
        // 1 degree latitude ~ 111,320m
        $deltaLat = ($radiusMeters * cos($angle)) / 111320.0;
        $deltaLon = ($radiusMeters * sin($angle)) / (111320.0 * cos(deg2rad($centerLat)));

        return [
            'latitude' => round($centerLat + $deltaLat, 7),
            'longitude' => round($centerLon + $deltaLon, 7),
        ];
    }

    public static function calculateZoneStatus(?float $lat, ?float $lon, ?float $centerLat = null, ?float $centerLon = null, ?int $radiusMeter = null): array
    {
        if ($lat === null || $lon === null) {
            return [
                'jarak_meter' => null,
                'dalam_zona' => false,
                'zona_label' => 'Koordinat tidak tersedia',
                'radius_meter' => $radiusMeter ?? 300,
            ];
        }

        if ($centerLat === null || $centerLon === null || $radiusMeter === null) {
            $lokasi = Lokasi::first();
            if ($centerLat === null) {
                $centerLat = ($lokasi?->latitude !== null && (float) $lokasi->latitude !== 0.0)
                    ? (float) $lokasi->latitude
                    : -8.158500;
            }
            if ($centerLon === null) {
                $centerLon = ($lokasi?->longitude !== null && (float) $lokasi->longitude !== 0.0)
                    ? (float) $lokasi->longitude
                    : 113.723300;
            }
            if ($radiusMeter === null) {
                $radiusMeter = (int) ($lokasi?->radius_meter ?? 300);
            }
        }

        $earthRadius = 6371000; // in meters
        $dLat = deg2rad($centerLat - $lat);
        $dLon = deg2rad($centerLon - $lon);
        $a = sin($dLat / 2) * sin($dLat / 2) +
            cos(deg2rad($lat)) * cos(deg2rad($centerLat)) *
            sin($dLon / 2) * sin($dLon / 2);
        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));
        $distance = round($earthRadius * $c, 1);

        $dalamZona = $distance <= (float) $radiusMeter;
        $zonaLabel = $dalamZona
            ? 'Dalam Area Pantau'
            : 'Di Luar Area Pantau (' . ($distance >= 1000 ? round($distance / 1000, 1) . ' km' : round($distance) . ' m') . ')';

        return [
            'jarak_meter' => $distance,
            'dalam_zona' => $dalamZona,
            'zona_label' => $zonaLabel,
            'radius_meter' => $radiusMeter,
        ];
    }

    public function store(Request $request): JsonResponse
    {
        // ── Resolve flexible input aliases ──
        $merged = $request->all();

        // id_pengguna aliases: pengguna_id, user_id
        if (! isset($merged['id_pengguna'])) {
            $merged['id_pengguna'] = $request->input('pengguna_id')
                ?? $request->input('user_id');
        }

        // id_deteksi aliases: deteksi_id, log_deteksi_id
        if (! isset($merged['id_deteksi'])) {
            $merged['id_deteksi'] = $request->input('deteksi_id')
                ?? $request->input('log_deteksi_id');
        }

        // status aliases: status_respons, status_laporan
        if (! isset($merged['status']) && ! isset($merged['status_respons'])) {
            $merged['status'] = $request->input('status_laporan');
        }

        $validator = Validator::make($merged, [
            'id_pengguna' => ['nullable', 'integer', 'exists:pengguna,id_pengguna'],
            'status_respons' => ['required_without:status', 'nullable', 'string'],
            'status' => ['required_without:status_respons', 'nullable', 'string'],
            'id_deteksi' => ['sometimes', 'nullable', 'integer', 'exists:deteksi,id_deteksi'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'akurasi_meter' => ['nullable', 'numeric', 'min:0'],
        ]);

        if ($validator->fails()) {
            return $this->failure($validator->errors()->first(), ['errors' => $validator->errors()], 422);
        }

        $input = $validator->validated();

        // ── Normalize status: bantuan/darurat/help/danger → butuh_bantuan ──
        $rawStatus = trim((string) ($input['status_respons'] ?? $input['status'] ?? 'aman'));
        $statusLower = strtolower($rawStatus);
        $statusDb = (str_contains($statusLower, 'bantuan')
            || str_contains($statusLower, 'darurat')
            || str_contains($statusLower, 'help')
            || str_contains($statusLower, 'danger'))
            ? 'butuh_bantuan'
            : 'aman';
        $statusDisplay = $statusDb === 'butuh_bantuan' ? 'BUTUH_BANTUAN' : 'AMAN';

        $pengguna = $request->user('sanctum') ?? auth('sanctum')->user() ?? $request->user();
        if (! $pengguna && ! empty($input['id_pengguna'])) {
            $pengguna = Pengguna::find($input['id_pengguna']);
        }

        if (! $pengguna || $pengguna->status_akun !== 'aktif') {
            return $this->failure('Respons hanya dapat dikirim oleh akun warga aktif.', [], 403);
        }

        if (isset($input['id_deteksi'])) {
            $deteksi = Deteksi::query()
                ->whereKey($input['id_deteksi'])
                ->where('jenis', 'gempa')
                ->where('status_konsensus', true)
                ->first();
        } else {
            $baseEarthquakeQuery = fn () => Deteksi::query()
                ->where('jenis', 'gempa')
                ->where('status_konsensus', true);

            $deteksi = $baseEarthquakeQuery()
                ->whereNull('berakhir_pada')
                ->whereHas('perangkatA', fn ($query) => $query->where('id_lokasi', $pengguna->id_lokasi))
                ->latest('id_deteksi')
                ->first()
                ?? $baseEarthquakeQuery()
                    ->whereNull('berakhir_pada')
                    ->latest('id_deteksi')
                    ->first()
                ?? $baseEarthquakeQuery()
                    ->whereHas('perangkatA', fn ($query) => $query->where('id_lokasi', $pengguna->id_lokasi))
                    ->latest('id_deteksi')
                    ->first()
                ?? $baseEarthquakeQuery()
                    ->latest('id_deteksi')
                    ->first();
        }

        if (! $deteksi) {
            return $this->failure('Tidak ada kejadian gempa terkonfirmasi yang aktif untuk ditautkan.', [], 422);
        }

        // ── Coordinate handling: preserve existing if update has no coords ──
        $lat = isset($input['latitude']) ? (float) $input['latitude'] : null;
        $lon = isset($input['longitude']) ? (float) $input['longitude'] : null;

        $penggunaKey = $pengguna->getKey();
        $deteksiKey = $deteksi->getKey();

        if ($lat === null || $lon === null) {
            // Check if there's an existing record with coordinates
            $existing = ResponsWarga::where('id_pengguna', $penggunaKey)
                ->where('id_deteksi', $deteksiKey)
                ->first();

            if ($existing && $existing->latitude !== null && $existing->longitude !== null) {
                // Preserve existing coordinates on status update
                $lat = (float) $existing->latitude;
                $lon = (float) $existing->longitude;
            } else {
                // Generate random demo coordinates
                $coords = self::generateRandomCoordinate();
                $lat = $coords['latitude'];
                $lon = $coords['longitude'];
            }
        }

        $lokasi = $deteksi->perangkatA?->lokasi ?? $pengguna->lokasi ?? Lokasi::first();
        $centerLat = ($lokasi?->latitude !== null && (float) $lokasi->latitude !== 0.0)
            ? (float) $lokasi->latitude
            : -8.158500;
        $centerLon = ($lokasi?->longitude !== null && (float) $lokasi->longitude !== 0.0)
            ? (float) $lokasi->longitude
            : 113.723300;
        $radiusMeter = (int) ($lokasi?->radius_meter ?? 300);

        $zoneInfo = self::calculateZoneStatus($lat, $lon, $centerLat, $centerLon, $radiusMeter);

        $respons = ResponsWarga::updateOrCreate(
            [
                'id_pengguna' => $penggunaKey,
                'id_deteksi' => $deteksiKey,
            ],
            [
                'status' => $statusDb,
                'latitude' => $lat,
                'longitude' => $lon,
                'akurasi_meter' => $input['akurasi_meter'] ?? 10.0,
            ],
        );

        $waktuLapor = $respons->updated_at ?? $respons->created_at ?? now();

        return response()->json([
            'success' => true,
            'message' => 'Respons warga berhasil disimpan: ' . $statusDisplay,
            'data' => [
                'respons' => $respons->fresh()->load('pengguna'),
                'status' => $statusDisplay,
                'status_respons' => $statusDisplay,
                'status_db' => $statusDb,
                'nama' => $pengguna->nama,
                'nama_warga' => $pengguna->nama,
                'nomor_rumah' => $pengguna->nomor_rumah,
                'no_telepon' => $pengguna->no_telepon,
                'waktu_lapor' => $waktuLapor->toIso8601String(),
                'deteksi_id' => $deteksiKey,
                'latitude' => (float) $lat,
                'longitude' => (float) $lon,
                'jarak_meter' => $zoneInfo['jarak_meter'],
                'radius_meter' => $zoneInfo['radius_meter'],
                'dalam_zona' => $zoneInfo['dalam_zona'],
                'zona_label' => $zoneInfo['zona_label'],
            ],
        ], 201);
    }
}
