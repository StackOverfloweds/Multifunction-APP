<?php

namespace App\GraphQL\Mutations;

use App\Models\User;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\Redis;
use Tymon\JWTAuth\Facades\JWTAuth;

class AuthMutator
{
    protected function redisTtlSeconds(): int
    {
        return (int) config('jwt.ttl', 60) * 60;
    }

    public function buildPayload(string $token, User $user): array
    {
        return [
            'token' => $token,
            'tokenType' => 'Bearer',
            'expiresIn' => $this->redisTtlSeconds(),
            'user' => $user,
        ];
    }

    /**
     * Simpan metadata sesi ke Redis supaya token bisa di-revoke kapan pun
     * (mis. saat logout, atau paksa logout dari device lain).
     */
    public function storeSession(string $token, User $user): void
    {
        $payload = JWTAuth::setToken($token)->getPayload();
        $jti = $payload->get('jti');

        // Redis mati tidak boleh menggagalkan login; EnsureSessionActive juga meloloskannya.
        rescue(fn () => Redis::setex(
            "session:user:{$user->id}:{$jti}",
            $this->redisTtlSeconds(),
            json_encode([
                'user_id' => $user->id,
                'issued_at' => now()->toIso8601String(),
            ])
        ));
    }

    public function register(): never
    {
        throw new Error('Pendaftaran ditutup. Minta admin membuatkan akun.');
    }

    public function login($_, array $args): array
    {
        $credentials = [
            'username' => strtolower($args['username']),
            'password' => $args['password'],
        ];

        /** @var \Tymon\JWTAuth\JWTGuard $guard */
        $guard = auth('api');

        if (! $guard->validate($credentials)) {
            throw new Error('Username atau password salah.');
        }

        /** @var User $user */
        $user = $guard->getLastAttempted();
        if ($user->isDisabled()) {
            throw new Error('Akun ini dinonaktifkan. Hubungi admin.');
        }
        $token = $guard->login($user);
        $this->storeSession($token, $user);

        return $this->buildPayload($token, $user);
    }

    public function refresh(): array
    {
        $oldToken = JWTAuth::getToken();
        $oldPayload = JWTAuth::setToken($oldToken)->getPayload();
        $oldJti = $oldPayload->get('jti');

        /** @var User $user */
        $user = auth('api')->user();

        // Bukan JWTAuth::refresh(), karena itu membuang claim milik aplikasi (lihat User::getJWTCustomClaims).
        $newToken = JWTAuth::fromUser($user);
        JWTAuth::manager()->invalidate($oldToken);

        // Permintaan lain yang masih memakai token lama diberi waktu untuk selesai.
        rescue(fn () => Redis::expire("session:user:{$user->id}:{$oldJti}", (int) config('jwt.blacklist_grace_period')));
        $this->storeSession($newToken, $user);

        return $this->buildPayload($newToken, $user);
    }

    public function logout(): bool
    {
        $token = JWTAuth::getToken();
        $payload = JWTAuth::setToken($token)->getPayload();
        $jti = $payload->get('jti');
        $userId = $payload->get('sub');

        rescue(fn () => Redis::del("session:user:{$userId}:{$jti}"));
        JWTAuth::manager()->invalidate($token, true); // selamanya, tanpa masa tenggang

        return true;
    }
}