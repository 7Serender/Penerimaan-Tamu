<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class IaeRabbitMqService
{
    private string $publishUrl;
    private string $exchange;
    private string $teamId;

    public function __construct()
    {
        $baseUrl           = env('CENTRAL_SERVER_URL', 'https://iae-sso.virtualfri.id');
        $this->publishUrl  = env('RABBITMQ_HTTP_URL', "{$baseUrl}/api/v1/messages/publish");
        $this->exchange    = env('RABBITMQ_EXCHANGE', 'iae.central.exchange');
        $this->teamId      = env('CENTRAL_TEAM_API_KEY', 'TEAM-11');
    }

    public function publish(string $token, string $eventName, array $eventData): bool
    {
        $payload = [
            'exchange'    => $this->exchange,
            'routing_key' => $eventName,
            'message'     => [
                'event'     => $eventName,
                'timestamp' => now()->toISOString(),
                'team_id'   => $this->teamId,
                'data'      => $eventData,
            ],
        ];

        Log::info('[IAE-RABBITMQ] Publishing event', [
            'event'    => $eventName,
            'exchange' => $this->exchange,
        ]);

        $response = Http::withToken($token)
            ->post($this->publishUrl, $payload);

        Log::info('[IAE-RABBITMQ] Publish result', [
            'status'   => $response->status(),
            'response' => $response->json(),
        ]);

        if ($response->failed()) {
            Log::error('[IAE-RABBITMQ] Publish gagal', [
                'status'   => $response->status(),
                'response' => $response->body(),
                'event'    => $eventName,
            ]);
            return false;
        }

        return true;
    }

    public function publishRoomCreated(string $token, array $room): bool
    {
        return $this->publish($token, 'room.created', [
            'room_id'         => $room['id'],
            'room_number'     => $room['room_number'],
            'type'            => $room['type'],
            'floor'           => $room['floor'],
            'capacity'        => $room['capacity'],
            'price_per_night' => $room['price_per_night'],
            'status'          => $room['status'] ?? 'available',
            'team_id'         => $this->teamId,
        ]);
    }

    public function publishRoomAssigned(string $token, array $room, string $guestName, string $reservationId): bool
    {
        return $this->publish($token, 'room.assigned', [
            'room_id'         => $room['id'],
            'room_number'     => $room['room_number'],
            'type'            => $room['type'],
            'price_per_night' => $room['price_per_night'],
            'guest_name'      => $guestName,
            'reservation_id'  => $reservationId,
            'assigned_at'     => now()->toISOString(),
            'team_id'         => $this->teamId,
        ]);
    }
}