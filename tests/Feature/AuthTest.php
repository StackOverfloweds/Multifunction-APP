<?php

namespace Tests\Feature;

use App\Models\User;

class AuthTest extends GraphQLTestCase
{
    private const REGISTER = 'mutation ($u: String!, $p: String!) { register(username: $u, password: $p, passwordConfirmation: $p) { token user { username role } } }';

    public function test_register_then_me(): void
    {
        $data = $this->ask(self::REGISTER, ['u' => 'Budi', 'p' => 'rahasia123'])->assertGraphQLErrorFree()->json('data.register');
        $this->assertSame(['username' => 'budi', 'role' => 'USER'], $data['user']);

        $this->ask('{ me { username } }', [], ['Authorization' => "Bearer {$data['token']}"])
            ->assertJsonPath('data.me.username', 'budi');
    }

    public function test_username_is_unique_regardless_of_case(): void
    {
        User::factory()->create(['username' => 'budi']);
        $this->ask(self::REGISTER, ['u' => 'BUDI', 'p' => 'rahasia123'])->assertJsonPath('data.register', null);
        $this->assertSame(1, User::count());
    }

    public function test_wrong_password_has_a_readable_message(): void
    {
        config(['app.debug' => false]);
        User::factory()->create(['username' => 'budi']);
        $this->ask('mutation { login(username: "budi", password: "salah") { token } }')
            ->assertGraphQLErrorMessage('Username atau password salah.');
    }

    public function test_login_is_throttled(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->ask('mutation { login(username: "x", password: "y") { token } }');
        }
        $message = $this->ask('mutation { login(username: "x", password: "y") { token } }')->json('errors.0.message');
        $this->assertStringContainsString('Rate limit', $message);
    }

    public function test_logout_ends_the_session(): void
    {
        [, $headers] = $this->login();
        $this->ask('mutation { logout }', [], $headers)->assertJsonPath('data.logout', true);
        $this->assertNotNull($this->ask('{ me { id } }', [], $headers)->json('errors'));
    }

    public function test_refresh_gives_a_working_token(): void
    {
        [$user, $headers] = $this->login();
        $token = $this->ask('mutation { refreshToken { token } }', [], $headers)->assertGraphQLErrorFree()->json('data.refreshToken.token');
        $this->assertNotSame($headers['Authorization'], "Bearer {$token}");
        $this->ask('{ me { id } }', [], ['Authorization' => "Bearer {$token}"])->assertJsonPath('data.me.id', $user->id);
        // Permintaan yang masih berjalan dengan token lama tidak langsung ditolak.
        $this->ask('{ me { id } }', [], $headers)->assertJsonPath('data.me.id', $user->id);
    }

    public function test_guest_is_rejected(): void
    {
        $this->ask('{ files { total } }')->assertGraphQLErrorMessage('Unauthenticated.');
        $this->get('/api/server-metrics')->assertStatus(401)->assertJson(['message' => 'Unauthenticated.']);
    }
}
