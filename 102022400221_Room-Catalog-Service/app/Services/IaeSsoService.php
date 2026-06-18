<?php

namespace App\Services;

use App\Models\User;
use Firebase\JWT\JWT;
use Firebase\JWT\JWK;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class IaeSsoService
{
    private string $baseUrl;
    private string $apiKey;
    private string $email;
    private string $password;

    public function __construct()
    {
        $this->baseUrl  = env('CENTRAL_SERVER_URL', 'https://iae-sso.virtualfri.id');
        $this->apiKey   = env('CENTRAL_TEAM_API_KEY', 'KEY-MHS-292');
        $this->email    = env('IAE_SSO_EMAIL', 'warga38@ktp.iae.id');
        $this->password = env('IAE_SSO_PASSWORD', 'KtpDigital2026!');
    }

    public function getM2MToken(): string
    {
        return Cache::remember('iae_m2m_token', 3000, function () {
            $response = Http::post("{$this->baseUrl}/api/v1/auth/token", [
                'api_key' => $this->apiKey,
            ]);

            if ($response->failed()) {
                Log::error('[IAE-SSO] M2M login gagal', ['response' => $response->body()]);
                throw new \RuntimeException('IAE SSO M2M login failed: ' . $response->body());
            }

            $token = $response->json('token') ?? $response->json('access_token');

            if (!$token) {
                Log::error('[IAE-SSO] Token tidak ditemukan di response', ['body' => $response->json()]);
                throw new \RuntimeException('IAE SSO: token tidak ada di response');
            }

            Log::info('[IAE-SSO] M2M token berhasil didapat', [
                'app_name' => $response->json('app.name'),
                'team'     => $response->json('app.team'),
            ]);

            return $token;
        });
    }

    public function getUserToken(string $email = null, string $password = null): string
    {
        $email    = $email    ?? $this->email;
        $password = $password ?? $this->password;

        return Cache::remember('iae_user_token_' . md5($email), 3000, function () use ($email, $password) {
            $response = Http::post("{$this->baseUrl}/api/v1/auth/token", [
                'email'    => $email,
                'password' => $password,
            ]);

            if ($response->failed()) {
                Log::error('[IAE-SSO] User login gagal', ['email' => $email, 'response' => $response->body()]);
                throw new \RuntimeException('IAE SSO user login failed: ' . $response->body());
            }

            $token = $response->json('token') ?? $response->json('access_token');

            if (!$token) {
                throw new \RuntimeException('IAE SSO: token tidak ada di response');
            }

            Log::info('[IAE-SSO] User token berhasil didapat', ['email' => $email]);

            return $token;
        });
    }

    public function decodeAndVerify(string $token): array
    {
        $jwks = Cache::remember('iae_jwks', 3600, function () {
            $response = Http::get("{$this->baseUrl}/api/v1/auth/jwks");

            if ($response->failed()) {
                throw new \RuntimeException('Gagal mengambil JWKS dari server SSO');
            }

            Log::info('[IAE-SSO] JWKS berhasil diambil dari server');
            return $response->json();
        });

        try {
            JWT::$leeway = 300; 
            $keys        = JWK::parseKeySet($jwks);
            $decoded     = JWT::decode($token, $keys);

            return (array) $decoded;
        } catch (\Exception $e) {
            Log::error('[IAE-SSO] JWT verification gagal', ['error' => $e->getMessage()]);
            throw new \RuntimeException('Token tidak valid: ' . $e->getMessage());
        }
    }

    public function mapUserToLocalRole(string $token): array
    {
        $payload = $this->decodeAndVerify($token);

        $tokenType = $payload['token_type'] ?? 'user';

        if ($tokenType === 'm2m') {
            $email    = ($payload['app']['client_id'] ?? 'system') . '@m2m.iae.internal';
            $name     = $payload['app']['name'] ?? 'IAE System';
            $roleLocal = 'operator';
        } else {
            $profile  = (array) ($payload['profile'] ?? []);
            $email    = $profile['email'] ?? $payload['sub'] ?? $this->email;
            $name     = $profile['name']  ?? $payload['sub'] ?? 'IAE User';
            $roleLocal = $this->resolveLocalRole($email, $tokenType);
        }

        $user = User::updateOrCreate(
            ['email' => $email],
            [
                'name'     => $name,
                'password' => bcrypt('iae-sso-' . time()),
                'role'     => $roleLocal,
            ]
        );

        Log::info('[IAE-SSO] User dipetakan ke role lokal', [
            'email'      => $email,
            'role'       => $roleLocal,
            'token_type' => $tokenType,
        ]);

        return [
            'user'       => $user,
            'payload'    => $payload,
            'token_type' => $tokenType,
        ];
    }

    private function resolveLocalRole(string $email, string $tokenType): string
    {
        if ($tokenType === 'm2m') {
            return 'operator';
        }

        return match (true) {
            str_ends_with($email, '@ktp.iae.id') => 'customer',
            str_ends_with($email, '@iae.id')     => 'admin',
            default                              => 'guest',
        };
    }
}