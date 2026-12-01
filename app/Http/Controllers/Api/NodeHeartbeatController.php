<?php

namespace App\Http\Controllers\Api;

use App\Models\Deteksi;
use App\Models\LogAlarm;
use App\Models\Perangkat;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class NodeHeartbeatController extends ApiController
{
    public function store(Request $request): JsonResponse
    {
        $token = $request->bearerToken() ?: $request->header('X-Device-Token');
        if (! $token) {
            return $this->failure('Token Node 2 wajib dikirim.', [], 401);
        }

        $device = Perangkat::query()
            ->where('posisi_node', 'Node B Diagonal 2')
            ->where('api_token', $token)
            ->first();

        if (! $device) {
            return $this->failure('Token Node 2 tidak valid.', [], 401);
        }

        $heartbeatAt = now();
        $device->forceFill([
            'status' => 'online',
            'heartbeat_terakhir' => $heartbeatAt,
        ])->save();

        // 1. Cek mode Uji Sirine langsung dari Cache (sangat cepat, tanpa query DB)
        $isUjiCoba = false;
        if (! cache()->has('situasi_terkendali')) {
            $waktuMulaiUji = cache()->get('uji_sirine_mulai');
            if ($waktuMulaiUji) {
                $elapsed = abs(now()->diffInSeconds(\Carbon\Carbon::parse($waktuMulaiUji)));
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

        // 2. Field buzzer, sirine, perintah_buzzer HANYA boleh bernilai true/1 ketika mode Uji Sirine aktif!
        $buzzer = $isUjiCoba;
        $sirine = $isUjiCoba ? 1 : 0;
        $perintahBuzzer = $isUjiCoba;

        $isBahaya = false;
        if (! $isUjiCoba && ! cache()->has('situasi_terkendali')) {
            $isBahaya = LogAlarm::where('status_alarm', 'menyala')->exists();
        }

        $statusSistem = $isBahaya ? 'BAHAYA' : ($isUjiCoba ? 'UJI_COBA' : 'AMAN');

        $responseData = [
            'kode_perangkat' => $device->kode_perangkat,
            'status' => 'online',
            'heartbeat_terakhir' => $heartbeatAt->toIso8601String(),
            'buzzer' => $buzzer,
            'sirine' => $sirine,
            'status_sistem' => $statusSistem,
            'perintah_buzzer' => $buzzer,
        ];

        return response()->json([
            'success' => true,
            'buzzer' => $buzzer,
            'sirine' => $sirine,
            'perintah_buzzer' => $buzzer,
            'status_sistem' => $statusSistem,
            'data' => $responseData,
        ], 200);
    }
}
