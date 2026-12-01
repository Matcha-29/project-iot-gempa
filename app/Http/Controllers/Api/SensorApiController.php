<?php

namespace App\Http\Controllers\Api;

use App\Models\Deteksi;
use App\Models\LevelGetaran;
use App\Models\LogAlarm;
use App\Models\Perangkat;
use App\Models\Sensor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class SensorApiController extends ApiController
{
    public function store(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'node1_vib' => ['required', 'boolean'],
            'node2_vib' => ['required', 'boolean'],
            'consensus' => ['required', 'boolean'],
            'node1_pure_g' => ['required', 'numeric', 'min:0', 'max:1000'],
            'node1_mag' => ['required', 'numeric', 'min:0', 'max:1000'],
            'node2_pure_g' => ['required', 'numeric', 'min:0', 'max:1000'],
            'node2_mag' => ['required', 'numeric', 'min:0', 'max:1000'],
            'node2_online' => ['required', 'boolean'],
            'timestamp' => ['sometimes', 'date'],
        ]);

        if ($validator->fails()) {
            return $this->failure('Data telemetri tidak valid.', ['errors' => $validator->errors()], 422);
        }

        $input = $validator->validated();
        $token = $request->bearerToken() ?: $request->header('X-Device-Token');
        $node1 = Perangkat::query()
            ->where('posisi_node', 'Node A Diagonal 1')
            ->where('api_token', $token)
            ->first();

        if (! $token || ! $node1) {
            return $this->failure('Token ESP32 Master tidak valid.', [], 401);
        }

        $node2 = Perangkat::query()
            ->where('id_lokasi', $node1->id_lokasi)
            ->where('posisi_node', 'Node B Diagonal 2')
            ->first();

        if (! $node2) {
            return $this->failure('Perangkat Node 2 belum terdaftar di lokasi Node 1.', [], 409);
        }

        if ($input['consensus'] && ! $input['node2_online']) {
            return $this->failure('Konsensus tidak valid karena Node 2 dilaporkan offline.', [], 422);
        }

        $threshold = config('iot.earthquake_threshold_g');
        $maxG = $input['node2_online']
            ? max((float) $input['node1_pure_g'], (float) $input['node2_pure_g'])
            : (float) $input['node1_pure_g'];
        $consensusDetected = (bool) $input['consensus'];
        $node1Triggered = (bool) $input['node1_vib'] || ((float) $input['node1_pure_g'] >= $threshold);
        $node2Triggered = (bool) $input['node2_online'] && ((bool) $input['node2_vib'] || ((float) $input['node2_pure_g'] >= $threshold));
        $triggerDetected = $consensusDetected || $node1Triggered || $node2Triggered;

        // 1. Cek mode Uji Sirine langsung dari Cache (sangat cepat, tanpa query berat)
        $isUjiCoba = false;
        if (! cache()->has('situasi_terkendali')) {
            $waktuMulaiUji = cache()->get('uji_sirine_mulai');
            if ($waktuMulaiUji) {
                $elapsed = abs(now()->diffInSeconds(Carbon::parse($waktuMulaiUji)));
                if ($elapsed >= 60) {
                    cache()->forget('uji_coba_aktif');
                    cache()->forget('uji_sirine_aktif');
                    cache()->forget('uji_sirine_mulai');
                    cache()->forget('perintah_buzzer');
                    cache()->forget('uji_sirine_deteksi_id');
                } else {
                    $isUjiCoba = true;
                }
            } elseif (cache()->has('uji_coba_aktif') || cache()->has('uji_sirine_aktif') || cache()->has('perintah_buzzer')) {
                $isUjiCoba = true;
            }
        }

        // Selama mode Uji Sirine aktif, abaikan getaran kecil akibat bunyi buzzer
        // agar tidak mencatat kejadian gempa palsu ke tabel deteksi maupun mengirim notifikasi gempa ke warga
        if ($isUjiCoba) {
            if ($maxG < ($threshold * 1.5) || ! $consensusDetected) {
                $triggerDetected = false;
                $consensusDetected = false;
                $node1Triggered = false;
                $node2Triggered = false;
            }
        }

        $capturedAt = isset($input['timestamp']) ? Carbon::parse($input['timestamp']) : now();

        $result = DB::transaction(function () use ($input, $node1, $node2, $threshold, $maxG, $consensusDetected, $node1Triggered, $node2Triggered, $triggerDetected, $capturedAt) {
            $node1Online = true;
            $node2Online = (bool) $input['node2_online'];

            foreach ([[$node1, $node1Online], [$node2, $node2Online]] as [$device, $online]) {
                if (! $online) {
                    continue;
                }

                $device->forceFill([
                    'status' => 'online',
                    'heartbeat_terakhir' => now(),
                ])->save();

                foreach (['sw420', 'akselerometer'] as $sensorType) {
                    Sensor::updateOrCreate(
                        [
                            'id_perangkat' => $device->getKey(),
                            'jenis_sensor' => $sensorType,
                        ],
                        [
                            'status' => 'normal',
                            'status_diperbarui_pada' => now(),
                            'keterangan_error' => null,
                        ],
                    );
                }
            }

            $n1_g = (float) $input['node1_pure_g'];
            $n2_g = $node2Online ? (float) $input['node2_pure_g'] : 0.0;
            $n1_vib = (bool) $input['node1_vib'];
            $n2_vib = $node2Online && (bool) $input['node2_vib'];

            if ($consensusDetected) {
                $sharedCategory = 'bahaya';
            } elseif ($n1_g >= 0.20 && $n2_g >= 0.20 && $n1_vib && $n2_vib) {
                $sharedCategory = 'waspada';
            } elseif ($n1_vib || $n2_vib || $n1_g >= 0.08 || $n2_g >= 0.08) {
                $sharedCategory = 'gangguan';
            } else {
                $sharedCategory = 'normal';
            }

            $readings = [];
            foreach ([
                [$node1, 'node1_pure_g', 'node1_mag', 'node1_vib'],
                [$node2, 'node2_pure_g', 'node2_mag', 'node2_vib'],
            ] as [$device, $gField, $magnitudeField, $vibrationField]) {
                $g = (float) $input[$gField];

                $readings[] = LevelGetaran::create([
                    'id_perangkat' => $device->getKey(),
                    'akselerasi_x' => null,
                    'akselerasi_y' => null,
                    'akselerasi_z' => null,
                    'nilai_getaran_g' => $g,
                    'nilai_magnitudo' => $input[$magnitudeField],
                    'status_sw420' => $input[$vibrationField],
                    'kategori_level' => $sharedCategory,
                    'dibuat_pada' => $capturedAt,
                ]);
            }

            $hasActiveEmergencyAlarm = LogAlarm::query()
                ->where('status_alarm', 'menyala')
                ->exists();

            $activeDetection = Deteksi::query()
                ->where(function ($query) use ($node1, $node2): void {
                    $query->whereIn('id_perangkat_a', [$node1->getKey(), $node2->getKey()])
                        ->orWhereIn('id_perangkat_b', [$node1->getKey(), $node2->getKey()]);
                })
                ->when($consensusDetected, function ($query): void {
                    $query->whereIn('jenis', ['gempa', 'gangguan_lokal']);
                }, function ($query): void {
                    // Untuk gangguan 1 node, JANGAN gabungkan ke record gempa lama yang sudah selesai guncangannya
                    $query->where('jenis', 'gangguan_lokal');
                })
                ->whereNull('berakhir_pada')
                ->latest('id_deteksi')
                ->first();

            $detection = null;
            if ($triggerDetected) {
                $triggeredNode = $node1Triggered ? $node1 : $node2;

                if ($consensusDetected) {
                    if ($activeDetection) {
                        $peakG = max((float) ($activeDetection->puncak_getaran_g ?? 0), $maxG);
                        $promotedToEarthquake = $activeDetection->jenis === 'gangguan_lokal';
                        $activeDetection->forceFill([
                            'id_perangkat_a' => $node1->getKey(),
                            'id_perangkat_b' => $node2->getKey(),
                            'waktu_node_b' => $capturedAt,
                            'status_konsensus' => true,
                            'jenis' => 'gempa',
                            'puncak_getaran_g' => $peakG,
                            'tingkat_keparahan' => $peakG >= $threshold * 2 ? 'kuat' : ($peakG >= $threshold ? 'sedang' : 'ringan'),
                            'deskripsi' => $promotedToEarthquake
                                ? 'Konsensus getaran terdeteksi oleh ESP32 Master.'
                                : $activeDetection->deskripsi,
                        ])->save();
                        $detection = $activeDetection;
                    } else {
                        $detection = Deteksi::create([
                            'id_perangkat_a' => $node1->getKey(),
                            'id_perangkat_b' => $node2->getKey(),
                            'waktu_node_a' => $capturedAt,
                            'waktu_node_b' => $capturedAt,
                            'jeda_waktu_node' => null,
                            'status_konsensus' => true,
                            'jenis' => 'gempa',
                            'tingkat_keparahan' => $maxG >= $threshold * 2 ? 'kuat' : ($maxG >= $threshold ? 'sedang' : 'ringan'),
                            'puncak_getaran_g' => $maxG,
                            'deskripsi' => 'Konsensus getaran terdeteksi oleh ESP32 Master.',
                        ]);
                    }

                    $hasActiveAlarm = LogAlarm::query()
                        ->where('id_deteksi', $detection->getKey())
                        ->where('status_alarm', 'menyala')
                        ->exists();

                    if (! $hasActiveAlarm) {
                        LogAlarm::create([
                            'id_deteksi' => $detection->getKey(),
                            'waktu_alarm' => now(),
                            'jenis_alarm' => 'sirine',
                            'status_alarm' => 'menyala',
                            'catatan' => 'Peringatan gempa dibuat otomatis dari telemetri ESP32.',
                        ]);
                    }
                } elseif (! $hasActiveEmergencyAlarm && $node1Triggered) {
                    // Gangguan lokal 1 node HANYA dicatat untuk Node A (ND-001 / Node 1) dengan cooldown 8 detik.
                    // Jika hanya Node B (ND-002 / Node 2) yang terpicu sendirian, data telemetri tetap tersimpan di level_getaran
                    // tanpa membuat baris baru di tabel deteksi.
                    $cooldownKey = 'cooldown_gangguan_' . $node1->getKey();

                    if ($activeDetection && (int) $activeDetection->id_perangkat_a === (int) $node1->getKey()) {
                        $peakG = max((float) ($activeDetection->puncak_getaran_g ?? 0), $maxG);
                        $activeDetection->forceFill([
                            'puncak_getaran_g' => $peakG,
                            'tingkat_keparahan' => $peakG >= $threshold * 2 ? 'kuat' : ($peakG >= $threshold ? 'sedang' : 'ringan'),
                        ])->save();
                        $detection = $activeDetection;
                    } elseif (! cache()->has($cooldownKey)) {
                        cache()->put($cooldownKey, true, 8);
                        $detection = Deteksi::create([
                            'id_perangkat_a' => $node1->getKey(),
                            'id_perangkat_b' => null,
                            'waktu_node_a' => $capturedAt,
                            'waktu_node_b' => null,
                            'jeda_waktu_node' => null,
                            'status_konsensus' => false,
                            'jenis' => 'gangguan_lokal',
                            'tingkat_keparahan' => $maxG >= $threshold * 2 ? 'kuat' : ($maxG >= $threshold ? 'sedang' : 'ringan'),
                            'puncak_getaran_g' => $maxG,
                            'deskripsi' => 'Gangguan lokal terdeteksi di ' . $node1->posisi_node . '. Belum ada konsensus antarperangkat.',
                        ]);
                    }
                }
            } elseif ($activeDetection) {
                $isGempa = $activeDetection->jenis === 'gempa' && $activeDetection->status_konsensus;
                $ageSeconds = abs(now()->diffInSeconds($activeDetection->waktu_node_a ?? $activeDetection->created_at));

                // Biarkan Deteksi gempa tetap aktif hingga petugas menekan "Nyatakan Situasi Aman" (pengaman stale timeout 900 detik / 15 menit)
                if (! $isGempa || $ageSeconds >= 900 || cache()->has('situasi_terkendali')) {
                    $activeDetection->forceFill(['berakhir_pada' => now()])->save();
                }
            }

            // Saat consensus === false (guncangan selesai & buzzer fisik mati), langsung tutup LogAlarm yang sedang 'menyala'
            if (! $consensusDetected) {
                $activeAlarms = LogAlarm::query()
                    ->where('status_alarm', 'menyala')
                    ->get();

                foreach ($activeAlarms as $alarm) {
                    $start = $alarm->waktu_alarm ?? $alarm->created_at ?? now();
                    $durasiDetik = max(1, (int) abs(now()->diffInSeconds($start)));
                    $alarm->forceFill([
                        'status_alarm' => 'selesai',
                        'durasi_detik' => $durasiDetik,
                        'catatan' => 'Sirine gempa selesai otomatis mengikuti berakhirnya guncangan.',
                    ])->save();
                }
            }

            return compact('readings', 'detection', 'triggerDetected', 'node1Online', 'node2Online');
        });

        // 2. Pisahkan Uji Sirine manual dari gempa asli (consensus: true)
        // Field "buzzer": true, "sirine": 1, dan "perintah_buzzer": true HANYA boleh bernilai true/1 ketika mode Uji Sirine aktif!
        $buzzer = $isUjiCoba;
        $sirine = $isUjiCoba ? 1 : 0;
        $perintahBuzzer = $isUjiCoba;

        $isBahaya = false;
        if (! $isUjiCoba && ! cache()->has('situasi_terkendali')) {
            $isBahaya = $consensusDetected
                || ($result['detection'] && $result['detection']->jenis === 'gempa')
                || LogAlarm::where('status_alarm', 'menyala')->exists();
        }

        $statusSistem = $isBahaya ? 'BAHAYA' : ($isUjiCoba ? 'UJI_COBA' : 'AMAN');

        // Payload data ringkas tanpa array readings berukuran besar (< 200 ms)
        $responseData = [
            'node1_status' => $result['node1Online'] ? 'online' : 'offline',
            'node2_status' => $result['node2Online'] ? 'online' : 'offline',
            'trigger_detected' => $result['triggerDetected'],
            'buzzer' => $buzzer,
            'sirine' => $sirine,
            'status_sistem' => $statusSistem,
            'perintah_buzzer' => $buzzer,
            'deteksi' => $result['detection'] ? [
                'id_deteksi' => $result['detection']->id_deteksi,
                'jenis' => $result['detection']->jenis,
                'status_konsensus' => (bool) $result['detection']->status_konsensus,
                'tingkat_keparahan' => $result['detection']->tingkat_keparahan,
            ] : null,
        ];

        return response()->json([
            'success' => true,
            'buzzer' => $buzzer,
            'sirine' => $sirine,
            'perintah_buzzer' => $buzzer,
            'status_sistem' => $statusSistem,
            'data' => $responseData,
        ], 201);
    }
}
