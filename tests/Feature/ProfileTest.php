<?php

namespace Tests\Feature;

use App\Models\FileStorage;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

class ProfileTest extends GraphQLTestCase
{
    private const UPDATE = 'mutation ($u: String!, $e: String) { updateProfile(username: $u, email: $e) { username email } }';

    private const PASSWORD = 'mutation ($c: String!, $p: String!, $k: String!) { updatePassword(currentPassword: $c, password: $p, passwordConfirmation: $k) { token } }';

    private const DELETE = 'mutation ($p: String!) { deleteAccount(password: $p) }';

    public function test_profile_can_be_changed(): void
    {
        [, $headers] = $this->login();
        $this->ask(self::UPDATE, ['u' => 'Budi_Baru', 'e' => 'Budi@Example.com'], $headers)
            ->assertJsonPath('data.updateProfile', ['username' => 'budi_baru', 'email' => 'budi@example.com']);
        $this->ask(self::UPDATE, ['u' => 'budi_baru', 'e' => ''], $headers)->assertJsonPath('data.updateProfile.email', null);
    }

    public function test_username_of_someone_else_is_refused(): void
    {
        User::factory()->create(['username' => 'ani']);
        [$user, $headers] = $this->login();
        $this->ask(self::UPDATE, ['u' => 'ANI'], $headers)->assertGraphQLErrorMessage('Username sudah dipakai.');
        $this->assertSame($user->username, $user->fresh()->username);
    }

    public function test_changing_password_ends_other_sessions(): void
    {
        [$user, $headers] = $this->login();
        $this->ask(self::PASSWORD, ['c' => 'salah', 'p' => 'sandi-baru-1', 'k' => 'sandi-baru-1'], $headers)
            ->assertGraphQLErrorMessage('Password saat ini salah.');
        $this->ask(self::PASSWORD, ['c' => 'password', 'p' => 'sandi-baru-1', 'k' => 'beda'], $headers)
            ->assertGraphQLErrorMessage('Konfirmasi password tidak sama.');

        $token = $this->ask(self::PASSWORD, ['c' => 'password', 'p' => 'sandi-baru-1', 'k' => 'sandi-baru-1'], $headers)
            ->assertGraphQLErrorFree()->json('data.updatePassword.token');

        $this->ask('{ me { id } }', [], $headers)->assertStatus(401);
        $this->forgetSession();
        $this->getJson('/api/server-metrics', $headers)->assertStatus(401);
        $new = ['Authorization' => "Bearer {$token}"];
        $this->ask('{ me { id } }', [], $new)->assertJsonPath('data.me.id', $user->id);
        // Pembaruan sesi setelahnya tetap berlaku.
        $next = $this->ask('mutation { refreshToken { token } }', [], $new)->json('data.refreshToken.token');
        $this->ask('{ me { id } }', [], ['Authorization' => "Bearer {$next}"])->assertJsonPath('data.me.id', $user->id);
    }

    public function test_deleting_account_removes_only_its_own_data(): void
    {
        Storage::fake();
        $other = User::factory()->create();
        [$user, $headers] = $this->login();
        foreach ([$user, $other] as $owner) {
            Storage::put("uploads/{$owner->id}", 'isi');
            FileStorage::create(['user_id' => $owner->id, 'original_name' => 'a', 'file_path' => "uploads/{$owner->id}",
                'mime_type' => 'text/plain', 'file_size' => 3, 'storage_node' => 'node-1']);
        }
        $this->ask('mutation { startConversation { id } }', [], $headers);

        $this->ask(self::DELETE, ['p' => 'salah'], $headers)->assertGraphQLErrorMessage('Password saat ini salah.');
        $this->ask(self::DELETE, ['p' => 'password'], $headers)->assertJsonPath('data.deleteAccount', true);

        $this->assertNull($user->fresh());
        $this->assertDatabaseCount('agent_conversations', 0);
        $this->assertSame([$other->id], FileStorage::pluck('user_id')->all());
        Storage::assertMissing("uploads/{$user->id}");
        Storage::assertExists("uploads/{$other->id}");
    }

    public function test_last_super_admin_cannot_be_deleted(): void
    {
        [$user, $headers] = $this->login('super_admin');
        $this->ask(self::DELETE, ['p' => 'password'], $headers)->assertGraphQLErrorMessage('Super admin terakhir tidak bisa dihapus.');
        $this->assertNotNull($user->fresh());
    }
}
