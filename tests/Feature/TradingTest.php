<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;

class TradingTest extends GraphQLTestCase
{
    private const API = '/api/trading/api/v1/';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.trading' => ['url' => 'http://bot.test/', 'token' => 'token-bot', 'control' => false]]);
        Http::preventStrayRequests();
    }

    private function hit(string $method, string $path, array $headers, array $body = [])
    {
        $this->forgetSession();

        return $this->json($method, self::API.$path, $body, $headers);
    }

    public function test_super_admin_reads_with_the_server_token(): void
    {
        Http::fake(['bot.test/*' => Http::response(['mode' => 'paper', 'pairs' => []])]);
        [, $headers] = $this->login('super_admin');
        $this->hit('GET', 'candles?pair=btc_idr', $headers)->assertOk()->assertExactJson(['mode' => 'paper', 'pairs' => []]);
        Http::assertSent(fn ($r) => $r->url() === 'http://bot.test/api/v1/candles?pair=btc_idr' && $r->hasHeader('Authorization', 'Bearer token-bot'));
    }

    public function test_others_are_rejected(): void
    {
        foreach (['user', 'admin'] as $role) {
            [, $headers] = $this->login($role);
            $this->hit('GET', 'status', $headers)->assertForbidden();
        }
        $this->hit('GET', 'status', [])->assertUnauthorized();
        Http::assertNothingSent();
    }

    public function test_control_is_off_by_default_and_never_starts_live(): void
    {
        Http::fake(['bot.test/*' => Http::response(['mode' => 'watch'])]);
        [, $headers] = $this->login('super_admin');
        $this->hit('POST', 'mode', $headers, ['mode' => 'watch'])->assertForbidden();
        $this->hit('POST', 'entries/pause', $headers)->assertForbidden();
        Http::assertNothingSent();

        config(['services.trading.control' => true]);
        $this->hit('POST', 'mode', $headers, ['mode' => 'live', 'confirm' => 'x'])->assertForbidden();
        Http::assertNothingSent();
        $this->hit('POST', 'mode', $headers, ['mode' => 'watch'])->assertOk();
        Http::assertSent(fn ($r) => $r->data() === ['mode' => 'watch']);
    }

    public function test_unknown_paths_and_bot_failures(): void
    {
        [, $headers] = $this->login('super_admin');
        foreach (['rahasia', 'status/x', 'entries/pause'] as $path) {
            $this->hit('GET', $path, $headers)->assertNotFound();
        }
        Http::fake(['bot.test/api/v1/status' => Http::response(['error' => 'token'], 401), 'bot.test/api/v1/scan' => Http::failedConnection()]);
        $this->hit('GET', 'status', $headers)->assertStatus(502); // bukan 401: sesi pengguna masih sah
        $this->hit('GET', 'scan', $headers)->assertStatus(502);
        config(['services.trading.url' => null]);
        $this->hit('GET', 'status', $headers)->assertStatus(503);
    }

    public function test_server_metrics(): void
    {
        [, $headers] = $this->login();
        $this->forgetSession();
        $this->getJson('/api/server-metrics', $headers)->assertOk()
            ->assertJsonStructure(['cpu_percent', 'ram_used', 'ram_total', 'disk_used', 'disk_total', 'cpu_temp', 'uptime_seconds']);
    }
}
