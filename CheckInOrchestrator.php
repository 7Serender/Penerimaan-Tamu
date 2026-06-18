<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Http\Client\RequestException;

/**
 * CheckInOrchestrator — dipakai di Service Reservasi
 *
 * Alur end-to-end check-in (aktivitas 1–10 dari dokumen):
 *   1. Verifikasi reservasi  (internal, di service ini)
 *   2. Update status → checked-in (internal)
 *   3. Cek & assign kamar    (HTTP ke service_kamar)
 *   4. Buat sesi tamu aktif  (HTTP ke service_tamu)
 */
class CheckInOrchestrator
{
    private string $kamarUrl;
    private string $tamuUrl;

    public function __construct()
    {
        // URL diambil dari env — sudah diset di docker-compose.yml
        $this->kamarUrl = rtrim(env('SERVICE_KAMAR_URL', 'http://service_kamar/api/v1'), '/');
        $this->tamuUrl  = rtrim(env('SERVICE_TAMU_URL',  'http://service_tamu/api/v1'),  '/');
    }

    /**
     * Jalankan seluruh alur check-in untuk satu reservasi.
     *
     * @param  array $reservation  Data reservasi yang sudah diambil dari DB
     * @return array               Ringkasan hasil check-in
     * @throws \Exception          Jika salah satu step gagal
     */
    public function execute(array $reservation): array
    {
        $reservationId = $reservation['id'];
        $roomType      = $reservation['room_type'];
        $guestName     = $reservation['guest_name'];
        $checkoutDate  = $reservation['checkout_date'];

        // ----------------------------------------------------------
        // STEP 1 — Cek kamar tersedia sesuai tipe (aktivitas 5)
        //          GET /api/v1/rooms?type={roomType}&status=available
        // ----------------------------------------------------------
        $availableRoom = $this->getAvailableRoom($roomType);

        // ----------------------------------------------------------
        // STEP 2 — Assign kamar ke tamu (aktivitas 6)
        //          POST /api/v1/rooms/{id}/assign
        // ----------------------------------------------------------
        $this->assignRoom($availableRoom['id'], $reservationId, $guestName);

        // ----------------------------------------------------------
        // STEP 3 — Update status kamar → "terisi" (aktivitas 7)
        //          PATCH /api/v1/rooms/{id}/status
        // ----------------------------------------------------------
        $this->updateRoomStatus($availableRoom['id'], 'terisi');

        // ----------------------------------------------------------
        // STEP 4 — Buat sesi tamu aktif (aktivitas 8 & 9)
        //          POST /api/v1/guest-sessions
        // ----------------------------------------------------------
        $session = $this->createGuestSession([
            'reservation_id' => $reservationId,
            'guest_name'     => $guestName,
            'room_number'    => $availableRoom['room_number'],
            'room_id'        => $availableRoom['id'],
            'checkout_date'  => $checkoutDate,
        ]);

        // ----------------------------------------------------------
        // STEP 5 — Verifikasi sesi berhasil aktif (aktivitas 10)
        // ----------------------------------------------------------
        $this->verifyGuestSession($session['id']);

        return [
            'reservation_id' => $reservationId,
            'room_number'    => $availableRoom['room_number'],
            'session_id'     => $session['id'],
            'status'         => 'checked-in',
            'message'        => 'Check-in berhasil. Tamu siap menempati kamar.',
        ];
    }

    // ------------------------------------------------------------
    // Private helpers — HTTP call ke service lain
    // ------------------------------------------------------------

    private function getAvailableRoom(string $roomType): array
    {
        $response = Http::timeout(10)
            ->get("{$this->kamarUrl}/rooms", [
                'type'   => $roomType,
                'status' => 'available',
            ]);

        $this->assertSuccess($response, 'Gagal mengambil daftar kamar tersedia');

        $rooms = $response->json('data', []);

        if (empty($rooms)) {
            throw new \Exception("Tidak ada kamar tersedia untuk tipe: {$roomType}");
        }

        return $rooms[0]; // ambil kamar pertama yang tersedia
    }

    private function assignRoom(int $roomId, int $reservationId, string $guestName): void
    {
        $response = Http::timeout(10)
            ->post("{$this->kamarUrl}/rooms/{$roomId}/assign", [
                'reservation_id' => $reservationId,
                'guest_name'     => $guestName,
            ]);

        $this->assertSuccess($response, "Gagal assign kamar ID: {$roomId}");
    }

    private function updateRoomStatus(int $roomId, string $status): void
    {
        $response = Http::timeout(10)
            ->patch("{$this->kamarUrl}/rooms/{$roomId}/status", [
                'status' => $status,
            ]);

        $this->assertSuccess($response, "Gagal update status kamar ID: {$roomId}");
    }

    private function createGuestSession(array $data): array
    {
        $response = Http::timeout(10)
            ->post("{$this->tamuUrl}/guest-sessions", $data);

        $this->assertSuccess($response, 'Gagal membuat sesi tamu');

        return $response->json('data');
    }

    private function verifyGuestSession(int $sessionId): void
    {
        $response = Http::timeout(10)
            ->get("{$this->tamuUrl}/guest-sessions/{$sessionId}");

        $this->assertSuccess($response, "Gagal verifikasi sesi tamu ID: {$sessionId}");

        $sessionStatus = $response->json('data.status');

        if ($sessionStatus !== 'active') {
            throw new \Exception("Sesi tamu tidak aktif. Status saat ini: {$sessionStatus}");
        }
    }

    private function assertSuccess($response, string $errorMessage): void
    {
        if ($response->failed()) {
            $detail = $response->json('message', $response->body());
            throw new \Exception("{$errorMessage}: {$detail}");
        }
    }
}
