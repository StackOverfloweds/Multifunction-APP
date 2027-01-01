<?php

namespace App\GraphQL\Mutations;

use App\Models\User;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Validator;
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

    public function register($_, array $args): array
    {
        // Disamakan sebelum diperiksa, agar "Budi" tidak lolos saat "budi" sudah ada.
        $args['username'] = strtolower($args['username']);

        $validator = Validator::make($args, [
            'username' => ['required', 'string', 'max:255', 'alpha_dash', 'unique:users,username'],
            'email' => ['nullable', 'string', 'lowercase', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'passwordConfirmation' => ['required', 'same:password'],
        ]);

        if ($validator->fails()) {
            throw new Error($validator->errors()->first());
        }

        $user = User::create([
            'username' => $args['username'],
            'email' => $args['email'] ?? null,
            'password' => Hash::make($args['password']),
            'role' => 'user', // default role untuk pendaftar baru, sama seperti RegisteredUserController lama
        ]);

        $token = JWTAuth::fromUser($user);
        $this->storeSession($token, $user);

        return $this->buildPayload($token, $user);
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