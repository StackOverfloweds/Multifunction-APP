<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;

use Attribute;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;
use Laravel\Ai\Concerns\HasConversations;
use Tymon\JWTAuth\Contracts\JWTSubject;

#[Fillable(['username','email', 'password','role'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements JWTSubject
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable, HasUuids, HasConversations;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'disabled_at' => 'datetime',
            'password' => 'hashed',
        ];
    }

    /**
     * Helper Checkers untuk Role User
     */

     public function isSuperAdmin(): bool
     {
        return $this->role === 'super_admin';
     }
     /** Boleh membuka dan mengendalikan bot trading. */
     public function canTrade(): bool
     {
        $allowed = (string) config('services.trading.username');

        return $allowed !== '' && $this->isSuperAdmin() && $this->username === strtolower($allowed);
     }
     public function isAdmin(): bool
     {
        return $this->role === 'admin';
     }
     public function isUser(): bool
     {
        return $this->role === 'user';
     }

    public function isDisabled(): bool
    {
        return $this->disabled_at !== null;
    }

    /** Boleh membuka halaman kelola pengguna. */
    public function managesUsers(): bool
    {
        return ! $this->isDisabled() && ($this->isSuperAdmin() || $this->isAdmin());
    }

    /**
     * Super admin mengelola semua akun, admin hanya akun berperan user. Akun sendiri diubah lewat Profil,
     * dan akun pemilik trading tidak bisa diambil alih siapa pun karena mengendalikan uang sungguhan.
     */
    public function canManage(User $user): bool
    {
        return $this->managesUsers() && ! $this->is($user) && ! $user->canTrade()
            && ($this->isSuperAdmin() || $user->isUser());
    }

    /** Menghapus akun dan semua datanya dari database; panggil di dalam transaksi, lalu eraseFiles() sesudahnya. */
    public function erase(): array
    {
        $paths = $this->files()->pluck('file_path')->all();
        foreach ($this->conversations()->get() as $conversation) {
            $conversation->messages()->delete();
            $conversation->delete();
        }
        $this->delete(); // file dan folder ikut terhapus dari database

        return $paths;
    }

    public function eraseFiles(array $paths): void
    {
        Storage::delete($paths);
        Storage::deleteDirectory("storage/temp/{$this->id}");
    }

    public function files () {
        return $this->hasMany(FileStorage::class);
    }

    public function folders()
    {
        return $this->hasMany(Folder::class);
    }

    /*
    |--------------------------------------------------------------------------
    | JWTSubject (tymon/jwt-auth)
    |--------------------------------------------------------------------------
    | Ditambahkan supaya guard "api" (driver jwt) bisa dipakai. getJWTCustomClaims()
    | menyisipkan role & username langsung ke payload token, supaya resolver
    | GraphQL bisa cek akses tanpa query ulang ke DB tiap request kalau perlu.
    | Untuk aksi sensitif (delete, dsb) tetap query ulang $user->role dari DB
    | (lihat resolver), supaya perubahan role langsung berlaku tanpa menunggu
    | token lama expired.
    */

    /** Berubah setiap password berganti, sehingga token lama tidak berlaku lagi. */
    public function passwordMark(): string
    {
        return substr(hash_hmac('sha256', (string) $this->password, config('app.key')), 0, 16);
    }

    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    public function getJWTCustomClaims()
    {
        return [
            'role' => $this->role,
            'username' => $this->username,
            'pwd' => $this->passwordMark(),
        ];
    }
}