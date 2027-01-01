<?php

namespace App\GraphQL\Mutations;

use App\Models\User;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Pengganti halaman profil versi Blade. */
class ProfileMutator
{
    use ValidatesUsers;

    public function update($_, array $args): User
    {
        $user = $this->user();
        $data = $this->validate([
            'username' => strtolower(trim($args['username'])),
            'email' => strtolower(trim($args['email'] ?? '')) ?: null,
        ], [
            'username' => ['required', 'max:255', 'alpha_dash', Rule::unique(User::class)->ignore($user)],
            'email' => ['nullable', 'email', 'max:255', Rule::unique(User::class)->ignore($user)],
        ]);

        $user->fill($data);
        if ($user->isDirty('email')) {
            $user->email_verified_at = null;
        }
        $user->save();

        return $user;
    }

    public function password($_, array $args): array
    {
        $user = $this->user();
        $this->confirm($user, $args['currentPassword']);
        $data = $this->validate($args, [
            'password' => ['required', 'min:8'],
            'passwordConfirmation' => ['required', 'same:password'],
        ]);

        // Token lama, di perangkat mana pun, langsung tidak berlaku (User::passwordMark).
        $user->update(['password' => Hash::make($data['password'])]);

        $auth = new AuthMutator;
        $token = JWTAuth::fromUser($user);
        $auth->storeSession($token, $user);

        return $auth->buildPayload($token, $user);
    }

    public function delete($_, array $args): bool
    {
        $user = $this->user();
        $this->confirm($user, $args['password']);

        if ($user->isSuperAdmin() && User::where('role', 'super_admin')->whereNull('disabled_at')->count() < 2) {
            throw new Error('Super admin terakhir tidak bisa dihapus.');
        }

        $user->eraseFiles(DB::transaction(fn () => $user->erase()));

        return true;
    }

    private function user(): User
    {
        return auth('api')->user();
    }

    private function confirm(User $user, string $password): void
    {
        if (! Hash::check($password, $user->password)) {
            throw new Error('Password saat ini salah.');
        }
    }
}
