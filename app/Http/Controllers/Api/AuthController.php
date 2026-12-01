<?php

namespace App\Http\Controllers\Api;

use App\Models\Pengguna;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class AuthController extends ApiController
{
    public function login(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'identitas' => ['required_without_all:email,no_telepon', 'nullable', 'string', 'max:150'],
            'email' => ['required_without_all:identitas,no_telepon', 'nullable', 'email', 'max:150'],
            'no_telepon' => ['required_without_all:identitas,email', 'nullable', 'string', 'max:20'],
            'password' => ['required_without:kata_sandi', 'nullable', 'string', 'max:255'],
            'kata_sandi' => ['required_without:password', 'nullable', 'string', 'max:255'],
            'device_name' => ['nullable', 'string', 'max:100'],
            'fcm_token' => ['nullable', 'string', 'max:255'],
        ]);

        if ($validator->fails()) {
            return $this->failure($validator->errors()->first(), ['errors' => $validator->errors()], 422);
        }

        $input = $validator->validated();
        $identifier = $input['identitas'] ?? $input['no_telepon'] ?? $input['email'] ?? null;
        $password = $input['password'] ?? $input['kata_sandi'] ?? null;

        if (! $identifier || ! $password) {
            return $this->failure('Identitas dan kata sandi wajib diisi.', [], 422);
        }

        $pengguna = Pengguna::query()
            ->where('email', $identifier)
            ->orWhere('no_telepon', $identifier)
            ->first();

        if (! $pengguna || $pengguna->status_akun !== 'aktif' || ! $pengguna->kata_sandi) {
            return $this->failure('Email/nomor telepon atau kata sandi tidak sesuai.', [], 401);
        }

        if (! Hash::check($password, $pengguna->kata_sandi)) {
            return $this->failure('Email/nomor telepon atau kata sandi tidak sesuai.', [], 401);
        }

        $token = $pengguna->createToken($input['device_name'] ?? 'flutter-app')->plainTextToken;
        $pengguna->forceFill([
            'terakhir_masuk_pada' => now(),
            'fcm_token' => $input['fcm_token'] ?? $pengguna->fcm_token,
        ])->save();

        $userData = $pengguna->fresh()->load('lokasi');

        return response()->json([
            'success' => true,
            'message' => 'Login berhasil.',
            'token' => $token,
            'user' => $userData,
            'data' => [
                'token' => $token,
                'token_type' => 'Bearer',
                'user' => $userData,
            ],
        ], 200);
    }

    public function aktivasi(Request $request): JsonResponse
    {
        // 1. Ekstrak parameter input dengan berbagai kemungkinan nama yang dikirim Flutter
        $rawKode = (string) ($request->input('kode_aktivasi')
            ?? $request->input('kode')
            ?? $request->input('code')
            ?? $request->input('activation_code')
            ?? '');

        $rawPassword = (string) ($request->input('password')
            ?? $request->input('kata_sandi')
            ?? $request->input('password_baru')
            ?? $request->input('new_password')
            ?? '');

        $rawPasswordConfirmation = $request->input('password_confirmation')
            ?? $request->input('konfirmasi_password')
            ?? $request->input('konfirmasi_kata_sandi')
            ?? null;

        $rawPhone = $request->input('no_telepon')
            ?? $request->input('phone')
            ?? $request->input('nomor_telepon')
            ?? $request->input('telepon')
            ?? null;

        $deviceName = (string) ($request->input('device_name') ?? 'flutter-app');
        $fcmToken = $request->input('fcm_token');

        // Validasi input dasar
        if (trim($rawKode) === '') {
            return $this->failure('Kode aktivasi wajib diisi.', ['errors' => ['kode_aktivasi' => ['Kode aktivasi wajib diisi.']]], 422);
        }

        if (strlen($rawPassword) < 6) {
            return $this->failure('Kata sandi wajib diisi minimal 6 karakter.', ['errors' => ['password' => ['Kata sandi wajib diisi minimal 6 karakter.']]], 422);
        }

        if ($rawPasswordConfirmation !== null && $rawPassword !== $rawPasswordConfirmation) {
            return $this->failure('Konfirmasi kata sandi tidak cocok.', ['errors' => ['password_confirmation' => ['Konfirmasi kata sandi tidak cocok.']]], 422);
        }

        // 2. Normalisasi input kode aktivasi: hapus spasi dan ubah ke huruf kapital
        $cleanInput = strtoupper(preg_replace('/\s+/', '', $rawKode));

        // 3. Ambil seluruh pengguna yang memiliki kode aktivasi aktif
        $candidates = Pengguna::query()
            ->whereNotNull('kode_aktivasi')
            ->where('kode_aktivasi', '!=', '')
            ->get();

        $pengguna = null;

        foreach ($candidates as $candidate) {
            $stored = (string) $candidate->kode_aktivasi;
            $cleanStored = strtoupper(preg_replace('/\s+/', '', $stored));
            $matched = false;

            // Jika kode disimpan dalam format Hash (Bcrypt / Argon2)
            if (str_starts_with($stored, '$2y$') || str_starts_with($stored, '$2a$') || str_starts_with($stored, '$2b$') || str_starts_with($stored, '$argon2')) {
                if (Hash::check($rawKode, $stored) || Hash::check($cleanInput, $stored) || Hash::check(trim($rawKode), $stored)) {
                    $matched = true;
                }
            } else {
                // Jika kode disimpan plain text (contoh: RT01-XXXX)
                // a. Pencocokan langsung tanpa spasi & case-insensitive
                if ($cleanStored === $cleanInput || hash_equals($cleanStored, $cleanInput)) {
                    $matched = true;
                }
                // b. Jika pengguna memasukkan kode tanpa tanda strip (misal "RT01ABCD")
                elseif (str_replace('-', '', $cleanStored) === str_replace('-', '', $cleanInput)) {
                    $matched = true;
                }
                // c. Jika pengguna hanya memasukkan 4 karakter acak (misal "ABCD" untuk "RT01-ABCD")
                elseif (!str_contains($cleanInput, '-') && str_contains($cleanStored, '-')) {
                    $storedSuffix = substr($cleanStored, strpos($cleanStored, '-') + 1);
                    if ($storedSuffix === $cleanInput) {
                        $matched = true;
                    }
                }
            }

            if ($matched) {
                // Jika nomor telepon dikirim, verifikasi kecocokan nomor
                if (!empty($rawPhone) && !empty($candidate->no_telepon)) {
                    $cleanInputPhone = preg_replace('/^(62|0)/', '', preg_replace('/[^0-9]/', '', (string) $rawPhone));
                    $cleanStoredPhone = preg_replace('/^(62|0)/', '', preg_replace('/[^0-9]/', '', (string) $candidate->no_telepon));
                    if ($cleanInputPhone !== '' && $cleanStoredPhone !== '' && $cleanInputPhone !== $cleanStoredPhone) {
                        continue;
                    }
                }

                $pengguna = $candidate;
                break;
            }
        }

        // 4. Jika tidak ada pengguna yang cocok
        if (! $pengguna) {
            // Cek jika nomor telepon ini sebenarnya sudah aktif
            if (!empty($rawPhone)) {
                $alreadyActive = Pengguna::where('no_telepon', $rawPhone)->where('status_akun', 'aktif')->first();
                if ($alreadyActive) {
                    return $this->failure('Akun ini sudah aktif. Silakan langsung masuk menggunakan nomor telepon dan kata sandi Anda.', [], 422);
                }
            }

            return $this->failure('Kode aktivasi tidak valid atau akun sudah aktif.', [], 422);
        }

        // 5. Pengecekan masa berlaku kode aktivasi (24 jam)
        if ($pengguna->kode_kedaluwarsa_pada) {
            $expiry = Carbon::parse($pengguna->kode_kedaluwarsa_pada);
            if (Carbon::now()->gt($expiry)) {
                return $this->failure('Kode aktivasi sudah kedaluwarsa. Silakan minta kode baru ke petugas.', [], 422);
            }
        }

        // 6. Simpan kata sandi baru, aktifkan akun, dan hapus kode aktivasi
        $pengguna->forceFill([
            'kata_sandi' => Hash::make($rawPassword),
            'status_akun' => 'aktif',
            'kode_aktivasi' => null,
            'kode_kedaluwarsa_pada' => null,
            'terakhir_masuk_pada' => Carbon::now(),
            'fcm_token' => $fcmToken ?? $pengguna->fcm_token,
        ])->save();

        // 7. Terbitkan token Sanctum dan kembalikan data user lengkap
        $token = $pengguna->createToken($deviceName)->plainTextToken;
        $userData = $pengguna->fresh()->load('lokasi');

        return response()->json([
            'success' => true,
            'message' => 'Akun berhasil diaktivasi.',
            'token' => $token,
            'user' => $userData,
            'data' => [
                'token' => $token,
                'token_type' => 'Bearer',
                'user' => $userData,
            ],
        ], 200);
    }
}
