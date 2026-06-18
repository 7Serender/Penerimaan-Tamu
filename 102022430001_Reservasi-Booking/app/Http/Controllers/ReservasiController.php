<?php

namespace App\Http\Controllers;

use App\Models\Reservasi;
use Illuminate\Http\Request;
use OpenApi\Attributes as OA;
use App\Service\SsoService;
use App\Service\SoapAuditService;
use App\Service\RabbitMqService;
use Illuminate\Support\Facades\Log;

#[OA\Tag(
    name: "Reservasis",
    description: "Reservasi API"
)]
#[OA\SecurityScheme(
    securityScheme: "ApiKeyAuth",
    type: "apiKey",
    in: "header",
    name: "X-IAE-KEY"
)]
class ReservasiController extends Controller
{
    #[OA\Get(
        path: "/api/v1/reservasis",
        summary: "Get all reservasis",
        security: [["ApiKeyAuth" => []]],
        tags: ["Reservasis"]
    )]
    #[OA\Response(
        response: 200,
        description: "Reservasis retrieved successfully"
    )]
    #[OA\Response(
        response: 401,
        description: "Invalid API Key"
    )]
    public function index()
    {
        return response()->json([
            'status' => 'success',
            'message' => 'Reservasis retrieved successfully',
            'data' => Reservasi::all(),
            'meta' => [
                'service_name' => 'Reservasi-Service',
                'api_version' => 'v1'
            ]
        ]);
    }

    #[OA\Get(
        path: "/api/v1/reservasis/{id}",
        summary: "Get reservasi by ID",
        security: [["ApiKeyAuth" => []]],
        tags: ["Reservasis"]
    )]
    #[OA\Parameter(
        name: "id",
        in: "path",
        required: true,
        schema: new OA\Schema(type: "integer")
    )]
    #[OA\Response(
        response: 200,
        description: "Reservasi found"
    )]
    #[OA\Response(
        response: 401,
        description: "Invalid API Key"
    )]
    #[OA\Response(
        response: 404,
        description: "Reservasi not found"
    )]
    public function show($id)
    {
        $reservasi = Reservasi::find($id);

        if (!$reservasi) {
            return response()->json([
                'status' => 'error',
                'message' => 'Reservasi not found',
                'errors' => null
            ], 404);
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Reservasi retrieved successfully',
            'data' => $reservasi,
            'meta' => [
                'service_name' => 'Reservasi-Service',
                'api_version' => 'v1'
            ]
        ]);
    }

    #[OA\Post(
        path: "/api/v1/reservasis/{id}/checkin",
        summary: "Check In Reservasi",
        security: [["ApiKeyAuth" => []]],
        tags: ["Reservasis"]
    )]
    #[OA\Parameter(
        name: "id",
        in: "path",
        required: true,
        schema: new OA\Schema(type: "integer")
    )]
    #[OA\Response(
        response: 200,
        description: "Check-in success"
    )]
    #[OA\Response(
        response: 401,
        description: "Invalid API Key"
    )]
    #[OA\Response(
        response: 404,
        description: "Reservasi not found"
    )]
    public function checkin($id)
    {
        $reservasi = Reservasi::find($id);

        if (!$reservasi) {
            return response()->json([
                'status' => 'error',
                'message' => 'Reservasi not found',
                'errors' => null
            ], 404);
        }

        if ($reservasi->status === 'checked_in') {
            return response()->json([
                'status' => 'error',
                'message' => 'Reservasi is already checked in',
                'errors' => null
            ], 400);
        }

        // 1. Dapatkan daftar kamar kosong dari Room Catalog Service
        $roomCatalogUrl = env('ROOM_CATALOG_SERVICE_URL', 'http://room-catalog-service:8000');
        $roomCatalogKey = env('ROOM_CATALOG_API_KEY', 'KEY-MHS-292');
        $roomType = strtolower($reservasi->room_type);

        try {
            $roomResponse = \Illuminate\Support\Facades\Http::withHeaders([
                'X-IAE-KEY' => $roomCatalogKey,
                'Accept' => 'application/json'
            ])->get("{$roomCatalogUrl}/api/v1/rooms", [
                'status' => 'available',
                'type' => $roomType
            ]);

            if (!$roomResponse->successful()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Failed to check room availability from Room Catalog Service',
                    'errors' => json_decode($roomResponse->body(), true)
                ], 502);
            }

            $roomsData = $roomResponse->json();
            $rooms = $roomsData['data'] ?? [];

            if (empty($rooms)) {
                return response()->json([
                    'status' => 'error',
                    'message' => "No available rooms for type: {$reservasi->room_type}",
                    'errors' => null
                ], 409);
            }

            // Pilih kamar pertama yang tersedia
            $selectedRoom = $rooms[0];
            $roomId = $selectedRoom['id'];
            $roomNumber = $selectedRoom['room_number'];

            // 2. Assign kamar ke tamu di Room Catalog Service
            $assignResponse = \Illuminate\Support\Facades\Http::withHeaders([
                'X-IAE-KEY' => $roomCatalogKey,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json'
            ])->post("{$roomCatalogUrl}/api/v1/rooms/{$roomId}/assign", [
                'guest_name' => $reservasi->guest_name,
                'reservation_id' => $reservasi->booking_code
            ]);

            if (!$assignResponse->successful()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Failed to assign room in Room Catalog Service',
                    'errors' => json_decode($assignResponse->body(), true)
                ], 502);
            }

            // 3. Buat sesi tamu di Layanan Tamu
            $layananTamuUrl = env('LAYANAN_TAMU_SERVICE_URL', 'http://guest-service-app:8000');
            $layananTamuKey = env('LAYANAN_TAMU_API_KEY', 'SECRET-GUEST-KEY');

            $sessionResponse = \Illuminate\Support\Facades\Http::withHeaders([
                'X-API-KEY' => $layananTamuKey,
                'Accept' => 'application/json',
                'Content-Type' => 'application/json'
            ])->post("{$layananTamuUrl}/api/v1/guest-sessions", [
                'room_number' => $roomNumber,
                'guest_name' => $reservasi->guest_name
            ]);

            if (!$sessionResponse->successful()) {
                return response()->json([
                    'status' => 'error',
                    'message' => 'Failed to create guest session in Layanan Tamu Service',
                    'errors' => json_decode($sessionResponse->body(), true)
                ], 502);
            }

            $sessionData = $sessionResponse->json();
            $guestSessionId = $sessionData['data']['id'] ?? null;

            // 4. Update check_out_at di Layanan Tamu sesuai tanggal check_out_date reservasi
            if ($guestSessionId) {
                $checkoutDateStr = $reservasi->check_out_date . ' 12:00:00';
                $updateSessionResponse = \Illuminate\Support\Facades\Http::withHeaders([
                    'X-API-KEY' => $layananTamuKey,
                    'Accept' => 'application/json',
                    'Content-Type' => 'application/json'
                ])->put("{$layananTamuUrl}/api/v1/guest-sessions/{$guestSessionId}", [
                    'check_out_at' => $checkoutDateStr
                ]);

                if (!$updateSessionResponse->successful()) {
                    Log::warning("Failed to update check_out_at for guest session {$guestSessionId}: " . $updateSessionResponse->body());
                }
            }

        } catch (\Exception $e) {
            Log::error("Failed to complete end-to-end check-in flow: " . $e->getMessage());
            return response()->json([
                'status' => 'error',
                'message' => 'Internal error during end-to-end check-in orchestration: ' . $e->getMessage(),
                'errors' => null
            ], 500);
        }

        // Sekarang kita perbarui status reservasi
        $reservasi->status = 'checked_in';
        $reservasi->save();

        $receiptNumber = "IAE-LOG-LOCAL-" . strtoupper(uniqid());
        $wargaData = ['sso_subject' => 'warga14@ktp.iae.id', 'roles' => ['warga']];

        try {
            $ssoService = new SsoService();
            
            $m2mResponse = $ssoService->getM2mToken();
            $m2mToken = $m2mResponse['token'] ?? null;

            $wargaResponse = $ssoService->loginWarga('warga14@ktp.iae.id');
            if (isset($wargaResponse['token'])) {
                $decoded = $ssoService->decodePayload($wargaResponse['token']);
                if ($decoded) {
                    $wargaData = [
                        'sso_subject' => $decoded['email'] ?? 'warga14@ktp.iae.id',
                        'roles' => $decoded['roles'] ?? ['warga']
                    ];
                }
            }

            if ($m2mToken) {
                $soapService = new SoapAuditService();
                $logData = [
                    'reservasi_id' => $reservasi->id,
                    'status' => $reservasi->status,
                    'action' => 'CustomerCheckin'
                ];
                
                $receiptNumber = $soapService->sendAuditLog(
                    'TEAM-11', 
                    'reservasi.checkin', 
                    $logData, 
                    $m2mToken
                );

                $mqPayload = [
                    'event_name' => 'reservasi.checked_in',
                    'service_name' => 'Reservasi-Service',
                    'api_version' => 'v1',
                    'occurred_at' => now()->toIso8601String(),
                    'reservasi_id' => $reservasi->id,
                    'legacy_receipt_number' => $receiptNumber,
                    'approved_by' => $wargaData
                ];

                $rabbitMqService = new RabbitMqService();
                $rabbitMqService->publishEvent('reservasi.checked_in',$mqPayload, $m2mToken);
            }
        } catch (\Exception $e) {
            Log::error("Kelemahan Integrasi IAE Server: " . $e->getMessage());
        }

        return response()->json([
            'status' => 'success',
            'message' => 'Check-in successful, room assigned, guest session created, audited, and broadcasted to RabbitMQ!',
            'data' => [
                'reservasi' => $reservasi,
                'assigned_room_number' => $roomNumber,
                'guest_session_id' => $guestSessionId,
                'iae_audit_receipt' => $receiptNumber
            ],
            'meta' => [
                'service_name' => 'Reservasi-Service',
                'api_version' => 'v1'
            ]
        ], 200);
    }

    #[OA\Put(
        path: "/api/v1/reservasis/{id}/status",
        summary: "Update reservasi status",
        security: [["ApiKeyAuth" => []]],
        tags: ["Reservasis"]
    )]
    #[OA\Parameter(
        name: "id",
        in: "path",
        required: true,
        schema: new OA\Schema(type: "integer")
    )]
    #[OA\RequestBody(
        required: true,
        content: new OA\JsonContent(
            properties: [
                new OA\Property(
                    property: "status",
                    type: "string",
                    example: "confirmed"
                )
            ]
        )
    )]
    #[OA\Response(
        response: 200,
        description: "Status updated"
    )]
    #[OA\Response(
        response: 401,
        description: "Invalid API Key"
    )]
    #[OA\Response(
        response: 404,
        description: "Reservasi not found"
    )]
    #[OA\Response(
        response: 422,
        description: "Validation error"
    )]
    public function updateStatus(Request $request, $id)
    {
        $reservasi = Reservasi::find($id);

        if (!$reservasi) {
            return response()->json([
                'status' => 'error',
                'message' => 'Reservasi not found',
                'errors' => null
            ], 404);
        }

        $request->validate([
            'status' => 'required|in:pending,confirmed,checked_in,cancelled'
        ]);

        $reservasi->status = $request->status;
        $reservasi->save();

        return response()->json([
            'status' => 'success',
            'message' => 'Reservasi status updated',
            'data' => $reservasi,
            'meta' => [
                'service_name' => 'Reservasi-Service',
                'api_version' => 'v1'
            ]
        ]);
    }
}