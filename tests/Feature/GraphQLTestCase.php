<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Nuwave\Lighthouse\Testing\MakesGraphQLRequests;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

abstract class GraphQLTestCase extends TestCase
{
    use MakesGraphQLRequests, RefreshDatabase;

    /** Membuat pengguna lewat login sungguhan dan mengembalikan header-nya. */
    protected function login(string $role = 'user', ?string $username = null): array
    {
        $user = User::factory()->create(array_filter(['role' => $role, 'username' => $username]));
        $token = $this->graphQL('mutation ($u: String!) { login(username: $u, password: "password") { token } }', ['u' => $user->username])
            ->assertGraphQLErrorFree()->json('data.login.token');
        $this->forgetSession();

        return [$user, ['Authorization' => "Bearer {$token}"]];
    }

    /** Setiap permintaan test memakai aplikasi yang sama, jadi sisa login harus dilupakan. */
    protected function forgetSession(): void
    {
        $this->app['auth']->forgetGuards();
        JWTAuth::unsetToken();
        $this->app['tymon.jwt']->unsetToken();
    }

    protected function ask(string $query, array $variables = [], array $headers = [])
    {
        $this->forgetSession();

        return $this->graphQL($query, $variables, [], $headers);
    }
}
