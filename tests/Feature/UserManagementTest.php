<?php

namespace Tests\Feature;

use App\Models\FileStorage;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

class UserManagementTest extends GraphQLTestCase
{
    private const LIST = 'query ($s: String, $r: UserRole) { users(search: $s, role: $r) { total data { id username role disabled filesCount manageable } } }';

    private const CREATE = 'mutation ($u: String!, $e: String, $r: UserRole!, $p: String!, $m: String) { createUser(username: $u, email: $e, role: $r, password: $p, myPassword: $m) { id username email role disabled filesCount manageable } }';

    private const UPDATE = 'mutation ($id: ID!, $u: String!, $e: String, $r: UserRole!, $m: String) { updateUser(id: $id, username: $u, email: $e, role: $r, myPassword: $m) { username role } }';

    private const RESET = 'mutation ($id: ID!, $p: String!, $m: String) { resetUserPassword(id: $id, password: $p, myPassword: $m) { id } }';

    private const ACTIVE = 'mutation ($id: ID!, $a: Boolean!) { setUserActive(id: $id, active: $a) { disabled } }';

    private const DELETE = 'mutation ($id: ID!, $p: String!) { deleteUser(id: $id, password: $p) }';

    private const LOGIN = 'mutation ($u: String!, $p: String!) { login(username: $u, password: $p) { token } }';

    private const DENIED = 'Anda tidak berhak mengubah akun ini.';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.trading.username' => 'pemilik', 'app.debug' => false]);
    }

    /** Semua cara mengubah akun $id, masing-masing harus ditolak dengan pesan $message. */
    private function assertUntouchable(User $target, array $headers, string $message): void
    {
        $before = $target->fresh()->getAttributes();
        foreach ([
            [self::UPDATE, ['u' => 'diambil', 'r' => 'USER']],
            [self::RESET, ['p' => 'sandi-baru-1']],
            [self::ACTIVE, ['a' => false]],
            [self::DELETE, ['p' => 'password']],
        ] as [$query, $variables]) {
            $this->ask($query, ['id' => $target->id] + $variables, $headers)->assertGraphQLErrorMessage($message);
        }
        $this->assertSame($before, $target->fresh()->getAttributes());
    }

    public function test_guest_and_ordinary_user_are_refused(): void
    {
        $target = User::factory()->create();
        $this->ask(self::LIST)->assertGraphQLErrorMessage('Unauthenticated.');
        $this->ask(self::DELETE, ['id' => $target->id, 'p' => 'password'])->assertGraphQLErrorMessage('Unauthenticated.');

        [, $headers] = $this->login();
        $this->ask(self::LIST, [], $headers)->assertGraphQLErrorMessage('Anda tidak berhak mengelola pengguna.');
        $this->ask(self::CREATE, ['u' => 'baru', 'r' => 'USER', 'p' => 'sandi-baru-1'], $headers)
            ->assertGraphQLErrorMessage('Anda tidak berhak memberikan peran ini.');
        $this->assertUntouchable($target, $headers, self::DENIED);
    }

    public function test_list_can_be_searched_and_filtered(): void
    {
        [$admin, $headers] = $this->login('admin', 'kepala');
        User::factory()->create(['username' => 'budi', 'email' => 'satu@example.com']);
        User::factory()->create(['username' => 'ani', 'email' => 'dua@example.com', 'disabled_at' => now()]);
        User::factory()->create(['username' => 'bos', 'role' => 'super_admin']);

        $rows = collect($this->ask(self::LIST, [], $headers)->assertGraphQLErrorFree()->json('data.users.data'))->keyBy('username');
        $this->assertSame(['ani', 'bos', 'budi', 'kepala'], $rows->keys()->all());
        $this->assertSame(['ani' => true, 'bos' => false, 'budi' => true, 'kepala' => false], $rows->map->manageable->all());
        $this->assertTrue($rows['ani']['disabled']);
        $this->assertSame(0, $rows['budi']['filesCount']);

        $this->ask(self::LIST, ['s' => 'BUDI'], $headers)->assertJsonPath('data.users.total', 1);
        $this->ask(self::LIST, ['s' => 'dua@'], $headers)->assertJsonPath('data.users.data.0.username', 'ani');
        $this->ask(self::LIST, ['r' => 'SUPER_ADMIN'], $headers)->assertJsonPath('data.users.data.0.username', 'bos');
    }

    public function test_admin_manages_only_ordinary_users(): void
    {
        [, $headers] = $this->login('admin');
        foreach (['ADMIN', 'SUPER_ADMIN'] as $role) {
            $this->ask(self::CREATE, ['u' => 'baru', 'r' => $role, 'p' => 'sandi-baru-1'], $headers)
                ->assertGraphQLErrorMessage('Anda tidak berhak memberikan peran ini.');
        }
        $id = $this->ask(self::CREATE, ['u' => 'Baru', 'e' => 'Baru@Example.com', 'r' => 'USER', 'p' => 'sandi-baru-1'], $headers)
            ->assertGraphQLErrorFree()->assertJsonPath('data.createUser.username', 'baru')
            ->assertJsonPath('data.createUser.email', 'baru@example.com')->json('data.createUser.id');
        $this->ask(self::LOGIN, ['u' => 'baru', 'p' => 'sandi-baru-1'])->assertGraphQLErrorFree();

        $this->ask(self::UPDATE, ['id' => $id, 'u' => 'baru', 'r' => 'ADMIN'], $headers)
            ->assertGraphQLErrorMessage('Anda tidak berhak memberikan peran ini.');
        $this->ask(self::UPDATE, ['id' => $id, 'u' => 'lain', 'r' => 'USER'], $headers)->assertJsonPath('data.updateUser.username', 'lain');

        $this->assertUntouchable(User::factory()->create(['role' => 'admin']), $headers, self::DENIED);
        $this->assertUntouchable(User::factory()->create(['role' => 'super_admin']), $headers, self::DENIED);
    }

    public function test_super_admin_changes_roles_and_they_apply_at_once(): void
    {
        [, $headers] = $this->login('super_admin');
        [$user, $theirs] = $this->login('user', 'budi');
        $this->ask(self::UPDATE, ['id' => $user->id, 'u' => 'budi', 'r' => 'ADMIN', 'm' => 'password'], $headers)->assertJsonPath('data.updateUser.role', 'ADMIN');
        $this->ask(self::LIST, [], $theirs)->assertGraphQLErrorFree();
        $this->ask(self::UPDATE, ['id' => $user->id, 'u' => 'budi', 'r' => 'USER', 'm' => 'password'], $headers)->assertGraphQLErrorFree();
        $this->ask(self::LIST, [], $theirs)->assertGraphQLErrorMessage('Anda tidak berhak mengelola pengguna.');
    }

    public function test_nobody_changes_their_own_account_here(): void
    {
        [$me, $headers] = $this->login('super_admin');
        $this->assertUntouchable($me, $headers, 'Ubah akun Anda sendiri lewat halaman Profil.');
    }

    public function test_trading_owner_cannot_be_taken_over(): void
    {
        $owner = User::factory()->create(['username' => 'pemilik', 'role' => 'super_admin']);
        [, $headers] = $this->login('super_admin');
        $this->assertUntouchable($owner, $headers, self::DENIED);
    }

    public function test_bad_input_has_readable_messages(): void
    {
        [, $headers] = $this->login('super_admin');
        $budi = User::factory()->create(['username' => 'budi', 'email' => 'budi@example.com']);
        $ani = User::factory()->create();
        $new = ['u' => 'baru', 'r' => 'USER', 'p' => 'sandi-baru-1'];
        $this->ask(self::CREATE, ['u' => 'BUDI'] + $new, $headers)->assertGraphQLErrorMessage('Username sudah dipakai.');
        $this->ask(self::CREATE, ['e' => 'BUDI@example.com'] + $new, $headers)->assertGraphQLErrorMessage('Email sudah dipakai.');
        $this->ask(self::CREATE, ['p' => 'pendek'] + $new, $headers)->assertGraphQLErrorMessage('Password minimal 8 karakter.');
        $this->ask(self::UPDATE, ['id' => $ani->id, 'u' => 'budi', 'r' => 'USER'], $headers)->assertGraphQLErrorMessage('Username sudah dipakai.');
        $this->ask(self::UPDATE, ['id' => $budi->id, 'u' => 'budi', 'e' => 'budi@example.com', 'r' => 'USER'], $headers)->assertGraphQLErrorFree();
        $this->ask(self::ACTIVE, ['id' => 'bukan-uuid', 'a' => false], $headers)->assertGraphQLErrorMessage('Pengguna tidak ditemukan.');
    }

    public function test_reset_password_ends_their_sessions(): void
    {
        [, $headers] = $this->login('admin');
        [$user, $theirs] = $this->login('user', 'budi');
        $this->ask(self::RESET, ['id' => $user->id, 'p' => 'pendek'], $headers)->assertGraphQLErrorMessage('Password minimal 8 karakter.');
        $this->ask(self::RESET, ['id' => $user->id, 'p' => 'sandi-baru-1', 'm' => 'password'], $headers)->assertGraphQLErrorFree();
        $this->ask('{ me { id } }', [], $theirs)->assertStatus(401);
        $this->ask(self::LOGIN, ['u' => 'budi', 'p' => 'password'])->assertGraphQLErrorMessage('Username atau password salah.');
        $this->ask(self::LOGIN, ['u' => 'budi', 'p' => 'sandi-baru-1'])->assertGraphQLErrorFree();
    }

    public function test_a_stolen_session_cannot_take_over_accounts(): void
    {
        [, $headers] = $this->login('super_admin');
        $user = User::factory()->create(['username' => 'budi']);
        $steps = [
            [self::RESET, ['id' => $user->id, 'p' => 'sandi-baru-1']],
            [self::UPDATE, ['id' => $user->id, 'u' => 'budi', 'r' => 'SUPER_ADMIN']],
            [self::CREATE, ['u' => 'penyusup', 'r' => 'ADMIN', 'p' => 'sandi-baru-1']],
        ];
        $before = $user->fresh()->getAttributes();
        foreach ($steps as [$query, $variables]) {
            $this->ask($query, $variables, $headers)->assertGraphQLErrorMessage('Password Anda salah.');
            $this->ask($query, $variables + ['m' => 'salah'], $headers)->assertGraphQLErrorMessage('Password Anda salah.');
        }
        for ($i = 0; $i < 4; $i++) {
            $this->ask(self::DELETE, ['id' => $user->id, 'p' => 'salah'], $headers)->assertGraphQLErrorMessage('Password Anda salah.');
        }
        // Setelah 10 kali salah, password yang benar pun harus menunggu.
        $this->ask(self::DELETE, ['id' => $user->id, 'p' => 'password'], $headers)
            ->assertGraphQLErrorMessage('Terlalu banyak percobaan. Tunggu satu menit.');
        $this->assertSame($before, $user->fresh()->getAttributes());
        $this->assertSame(2, User::count());
    }

    public function test_disabled_account_is_locked_out_until_enabled(): void
    {
        [, $headers] = $this->login('admin');
        [$user, $theirs] = $this->login('user', 'budi');
        $this->ask(self::ACTIVE, ['id' => $user->id, 'a' => false], $headers)->assertJsonPath('data.setUserActive.disabled', true);

        $this->ask('{ me { id } }', [], $theirs)->assertStatus(401);
        $this->ask('mutation { refreshToken { token } }', [], $theirs)->assertStatus(401);
        $this->forgetSession();
        $this->getJson('/api/server-metrics', $theirs)->assertStatus(401);
        $this->ask(self::LOGIN, ['u' => 'budi', 'p' => 'password'])->assertGraphQLErrorMessage('Akun ini dinonaktifkan. Hubungi admin.');
        // Password yang salah tidak membocorkan bahwa akunnya nonaktif.
        $this->ask(self::LOGIN, ['u' => 'budi', 'p' => 'salah'])->assertGraphQLErrorMessage('Username atau password salah.');
        // Login yang ditolak tidak boleh meninggalkan pengguna aktif untuk perintah lain di permintaan yang sama.
        $both = $this->ask('mutation { login(username: "budi", password: "password") { token } startConversation { id } }');
        $this->assertNull($both->json('data.login'));
        $this->assertDatabaseCount('agent_conversations', 0);

        $this->ask(self::ACTIVE, ['id' => $user->id, 'a' => true], $headers)->assertJsonPath('data.setUserActive.disabled', false);
        $this->ask(self::LOGIN, ['u' => 'budi', 'p' => 'password'])->assertGraphQLErrorFree();
    }

    public function test_disabled_super_admin_does_not_count_as_a_spare(): void
    {
        User::factory()->create(['role' => 'super_admin', 'disabled_at' => now()]);
        [$me, $headers] = $this->login('super_admin');
        $this->ask('mutation { deleteAccount(password: "password") }', [], $headers)
            ->assertGraphQLErrorMessage('Super admin terakhir tidak bisa dihapus.');
        $this->assertNotNull($me->fresh());
    }

    public function test_delete_needs_my_password_and_removes_only_their_data(): void
    {
        Storage::fake();
        [$admin, $headers] = $this->login('admin');
        [$user, $theirs] = $this->login('user');
        foreach ([$admin, $user] as $owner) {
            Storage::put("uploads/{$owner->id}", 'isi');
            FileStorage::create(['user_id' => $owner->id, 'original_name' => 'a', 'file_path' => "uploads/{$owner->id}",
                'mime_type' => 'text/plain', 'file_size' => 3, 'storage_node' => 'node-1']);
        }
        $this->ask('mutation { startConversation { id } }', [], $theirs)->assertGraphQLErrorFree();

        $this->ask(self::DELETE, ['id' => $user->id, 'p' => 'salah'], $headers)->assertGraphQLErrorMessage('Password Anda salah.');
        $this->assertNotNull($user->fresh());
        $this->ask(self::DELETE, ['id' => $user->id, 'p' => 'password'], $headers)->assertJsonPath('data.deleteUser', true);

        $this->assertNull($user->fresh());
        $this->assertDatabaseCount('agent_conversations', 0);
        $this->assertSame([$admin->id], FileStorage::pluck('user_id')->all());
        Storage::assertMissing("uploads/{$user->id}");
        Storage::assertExists("uploads/{$admin->id}");
        $this->ask('{ me { id } }', [], $theirs)->assertJsonPath('data.me', null);
    }
}
