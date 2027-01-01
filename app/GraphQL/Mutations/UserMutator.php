<?php

namespace App\GraphQL\Mutations;

use App\Models\User;
use Closure;
use GraphQL\Error\Error;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Mengelola akun orang lain. Akun sendiri diubah lewat ProfileMutator. */
class UserMutator
{
    use ValidatesUsers;

    public function create($_, array $args): User
    {
        $actor = auth('api')->user();
        $this->mayGrant($actor, $args['role']);
        if ($args['role'] !== 'user') {
            $this->confirm($args);
        }
        $data = $this->validate($this->clean($args), $this->rules() + ['password' => ['required', 'min:8']]);

        $user = User::create(['password' => Hash::make($data['password']), 'role' => $args['role']] + $data);
        $this->note($actor, 'dibuat', $user);

        return $user;
    }

    public function update($_, array $args): User
    {
        return $this->change($args['id'], 'diubah', function (User $user, User $actor) use ($args) {
            $this->mayGrant($actor, $args['role']);
            if ($args['role'] !== $user->role) {
                $this->confirm($args);
            }
            $user->fill($this->validate($this->clean($args), $this->rules($user)) + ['role' => $args['role']]);
            if ($user->isDirty('email')) {
                $user->email_verified_at = null;
            }
            $user->save();
        });
    }

    /** Sesi lama pengguna itu langsung berakhir (User::passwordMark). */
    public function password($_, array $args): User
    {
        $data = $this->validate($args, ['password' => ['required', 'min:8']]);

        return $this->change($args['id'], 'diganti password-nya', function (User $user) use ($args, $data) {
            $this->confirm($args);
            $user->update(['password' => Hash::make($data['password'])]);
        });
    }

    public function active($_, array $args): User
    {
        return $this->change($args['id'], $args['active'] ? 'diaktifkan' : 'dinonaktifkan',
            fn (User $user) => $user->forceFill(['disabled_at' => $args['active'] ? null : now()])->save());
    }

    public function delete($_, array $args): bool
    {
        $paths = [];
        $user = $this->change($args['id'], 'dihapus', function (User $user) use ($args, &$paths) {
            $this->confirm(['myPassword' => $args['password']]);
            $paths = $user->erase();
        });
        $user->eraseFiles($paths);

        return true;
    }

    /** Hak diperiksa ulang pada data yang terkunci, agar dua perubahan bersamaan tidak saling melewati. */
    private function change(string $id, string $what, Closure $action): User
    {
        [$user, $actor] = DB::transaction(function () use ($id, $action) {
            $me = auth('api')->id();
            $rows = Str::isUuid($id) ? User::whereIn('id', [$me, $id])->orderBy('id')->lockForUpdate()->get()->keyBy('id') : collect();
            $user = $rows->get(strtolower($id)) ?? throw new Error('Pengguna tidak ditemukan.');
            $actor = $rows->get($me);
            if (! $actor?->canManage($user)) {
                throw new Error($actor?->is($user) ? 'Ubah akun Anda sendiri lewat halaman Profil.' : 'Anda tidak berhak mengubah akun ini.');
            }
            $action($user, $actor);

            return [$user, $actor];
        });
        $this->note($actor, $what, $user);

        return $user;
    }

    /** Sesi admin yang dicuri saja tidak cukup untuk mengambil alih akun atau membuat admin baru. */
    private function confirm(array $args): void
    {
        $me = auth('api')->user();
        $key = "password-admin:{$me->id}";
        if (RateLimiter::tooManyAttempts($key, 10)) {
            throw new Error('Terlalu banyak percobaan. Tunggu satu menit.');
        }
        if (! Hash::check($args['myPassword'] ?? '', $me->password)) {
            RateLimiter::hit($key);
            throw new Error('Password Anda salah.');
        }
    }

    private function mayGrant(User $actor, string $role): void
    {
        if (! $actor->managesUsers() || ($role !== 'user' && ! $actor->isSuperAdmin())) {
            throw new Error('Anda tidak berhak memberikan peran ini.');
        }
    }

    private function clean(array $args): array
    {
        return [
            'username' => strtolower(trim($args['username'])),
            'email' => strtolower(trim($args['email'] ?? '')) ?: null,
        ] + $args;
    }

    private function rules(?User $user = null): array
    {
        return [
            'username' => ['required', 'max:255', 'alpha_dash', Rule::unique(User::class)->ignore($user)],
            'email' => ['nullable', 'email', 'max:255', Rule::unique(User::class)->ignore($user)],
        ];
    }

    private function note(User $actor, string $what, User $user): void
    {
        Log::info("Akun {$user->username} {$what} oleh {$actor->username}.", ['akun' => $user->id, 'oleh' => $actor->id]);
    }
}
