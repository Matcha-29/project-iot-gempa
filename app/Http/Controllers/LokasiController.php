<?php

namespace App\Http\Controllers;

use App\Models\LevelGetaran;
use App\Models\Lokasi;
use App\Models\Perangkat;
use Carbon\Carbon;
use Illuminate\Http\Request;

class LokasiController extends Controller
{
    public function index(Request $request)
    {
        $id = $request->query('id');
        $lokasiUtama = $id ? Lokasi::find($id) : Lokasi::first();
        if (!$lokasiUtama) {
            $lokasiUtama = Lokasi::first();
        }

        $wargaCount = 0;
        if ($lokasiUtama) {
            $wargaCount = $lokasiUtama->pengguna()->count();
        }

        // Fixed 2 node system: ND-001 and ND-002
        $node1 = Perangkat::where('kode_perangkat', 'ND-001')->first();
        $node2 = Perangkat::where('kode_perangkat', 'ND-002')->first();

        $now = Carbon::now();
        $onlineThreshold = $now->copy()->subSeconds(15);

        $checkOnline = function ($p) use ($onlineThreshold) {
            if (!$p) return false;
            $latestLog = LevelGetaran::where('id_perangkat', $p->id_perangkat)
                ->latest('dibuat_pada')->first();
            return ($p->heartbeat_terakhir && $p->heartbeat_terakhir->gte($onlineThreshold)) ||
                   ($latestLog && $latestLog->dibuat_pada && $latestLog->dibuat_pada->gte($onlineThreshold));
        };

        if ($node1) $node1->is_online = (bool) $checkOnline($node1);
        if ($node2) $node2->is_online = (bool) $checkOnline($node2);

        $onlineCount = ($node1 && $node1->is_online ? 1 : 0) + ($node2 && $node2->is_online ? 1 : 0);
        $totalNode = 2;

        return view('pages.lokasi', compact(
            'lokasiUtama',
            'wargaCount',
            'totalNode',
            'onlineCount',
            'node1',
            'node2'
        ));
    }

    public function update(Request $request, Lokasi $lokasi)
    {
        $validated = $request->validate([
            'nama_lokasi' => ['required', 'string', 'max:100'],
            'alamat' => ['required', 'string', 'max:255'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'radius_meter' => ['required', 'integer', 'min:50', 'max:5000'],
            'nomor_petugas' => ['nullable', 'string', 'max:30'],

            'lat_node1' => ['nullable', 'numeric', 'between:-90,90'],
            'lng_node1' => ['nullable', 'numeric', 'between:-180,180'],

            'lat_node2' => ['nullable', 'numeric', 'between:-90,90'],
            'lng_node2' => ['nullable', 'numeric', 'between:-180,180'],
        ]);

        $lokasi->update([
            'nama_lokasi' => $validated['nama_lokasi'],
            'alamat' => $validated['alamat'],
            'latitude' => $validated['latitude'] ?? $lokasi->latitude ?? 0,
            'longitude' => $validated['longitude'] ?? $lokasi->longitude ?? 0,
            'radius_meter' => (int) $validated['radius_meter'],
            'nomor_petugas' => $validated['nomor_petugas'] ?? null,
        ]);

        // Simpan koordinat Node 1 (ND-001) jika dikirimkan
        if (array_key_exists('lat_node1', $validated) && $validated['lat_node1'] !== null) {
            Perangkat::where('kode_perangkat', 'ND-001')->update([
                'latitude' => $validated['lat_node1'],
                'longitude' => $validated['lng_node1'] ?? null,
            ]);
        }

        // Simpan koordinat Node 2 (ND-002) jika dikirimkan
        if (array_key_exists('lat_node2', $validated) && $validated['lat_node2'] !== null) {
            Perangkat::where('kode_perangkat', 'ND-002')->update([
                'latitude' => $validated['lat_node2'],
                'longitude' => $validated['lng_node2'] ?? null,
            ]);
        }

        // Hitung otomatis titik tengah antara Node 1 & Node 2 jika koordinat pusat tidak dikirim dari form
        if (! array_key_exists('latitude', $validated) || $validated['latitude'] === null) {
            $n1 = Perangkat::where('kode_perangkat', 'ND-001')->first();
            $n2 = Perangkat::where('kode_perangkat', 'ND-002')->first();
            if ($n1?->latitude !== null && $n1?->longitude !== null && $n2?->latitude !== null && $n2?->longitude !== null) {
                $lokasi->update([
                    'latitude' => round(((float) $n1->latitude + (float) $n2->latitude) / 2, 7),
                    'longitude' => round(((float) $n1->longitude + (float) $n2->longitude) / 2, 7),
                ]);
            }
        }

        return redirect()->route('lokasi.index', ['id' => $lokasi->id_lokasi])
            ->with('success', 'Data lokasi dan koordinat node berhasil disimpan.');
    }
}
