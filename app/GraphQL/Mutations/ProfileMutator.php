<?php

namespace App\GraphQL\Mutations;

use App\Models\User;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Tymon\JWTAuth\Facades\JWTAuth;

/** Pengganti halaman profil versi Blade. */
class ProfileMutator
{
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

        if ($user->isSuperAdmin() && User::where('role', 'super_admin')->count() < 2) {
            throw new Error('Super admin terakhir tidak bisa dihapus.');
        }

        $paths = DB::transaction(function () use ($user) {
            $paths = $user->files()->pluck('file_path')->all();
            foreach ($user->conversations()->get() as $conversation) {
                $conversation->messages()->delete();
                $conversation->delete();
            }
            $user->delete(); // file dan folder ikut terhapus dari database

            return $paths;
        });
        Storage::delete($paths);
        Storage::deleteDirectory("storage/temp/{$user->id}");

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

    private function validate(array $data, array $rules): array
    {
        $validator = Validator::make($data, $rules, [
            'username.required' => 'Username wajib diisi.',
            'username.alpha_dash' => 'Username hanya boleh berisi huruf, angka, - dan _.',
            'username.unique' => 'Username sudah dipakai.',
            'email.email' => 'Alamat email tidak valid.',
            'email.unique' => 'Email sudah dipakai.',
            'password.min' => 'Password minimal 8 karakter.',
            'passwordConfirmation.same' => 'Konfirmasi password tidak sama.',
        ]);
        if ($validator->fails()) {
            throw new Error($validator->errors()->first());
        }

        return $validator->validated();
    }
}
