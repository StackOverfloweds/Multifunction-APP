<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use RuntimeException;

class ServiceStatusTest extends GraphQLTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config(['services.trading' => ['url' => 'http://bot.test/', 'token' => 'token-bot', 'control' => false, 'username' => 'bryan']]);
        Http::preventStrayRequests();
    }

    /** @return array<string, string> state per layanan */
    private function states(array $headers): array
    {
        $this->forgetSession();

        return collect($this->getJson('/api/services', $headers)->assertOk()->json('services'))->pluck('state', 'key')->all();
    }

    private function bot(mixed $status, mixed $agent): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory);
        Http::preventStrayRequests();
        Http::fake(['bot.test/api/v1/status' => $status, 'bot.test/api/v1/agent' => $agent]);
    }

    private function botStatus(int $age = 5, int $count = 3): array
    {
        return ['mode' => 'live', 'cycle' => ['count' => $count, 'finished_at' => now()->subSeconds($age)->toIso8601ZuluString()]];
    }

    public function test_bot_is_hidden_from_others(): void
    {
        $this->getJson('/api/services')->assertUnauthorized();
        [, $headers] = $this->login('super_admin');
        $this->assertSame(['database' => 'up', 'redis' => 'up'], $this->states($headers));
        Http::assertNothingSent();
    }

    public function test_bot_and_agent_states(): void
    {
        [, $headers] = $this->login('super_admin', 'bryan');
        $agent = ['mode' => 'decide', 'error' => ''];
        foreach ([
            'sehat' => [$this->botStatus(), $agent, 'up', 'up'],
            'macet' => [$this->botStatus(600), $agent, 'degraded', 'up'],
            'baru menyala' => [$this->botStatus(0, 0), $agent, 'degraded', 'up'],
            'agen mati' => [$this->botStatus(), ['mode' => 'decide', 'error' => 'Layanan agen tidak menjawab'], 'up', 'degraded'],
            'agen dimatikan' => [$this->botStatus(), ['mode' => 'off', 'error' => ''], 'up', 'off'],
        ] as $name => [$status, $report, $bot, $ai]) {
            $this->bot(Http::response($status), Http::response($report));
            $got = $this->states($headers);
            $this->assertSame([$bot, $ai], [$got['bot'], $got['agent']], $name);
        }
        Http::assertSent(fn ($r) => $r->hasHeader('Authorization', 'Bearer token-bot'));

        $this->bot(Http::failedConnection(), Http::failedConnection());
        $this->assertSame(['down', 'down'], array_values(array_slice($this->states($headers), 2)));
        $this->bot(Http::response(['error' => 'token'], 401), Http::response([], 401));
        $this->assertSame('degraded', $this->states($headers)['bot']);
        config(['services.trading.url' => null]);
        $this->assertSame('off', $this->states($headers)['bot']);
    }

    public function test_redis_failure_is_reported(): void
    {
        [, $headers] = $this->login();
        Redis::shouldReceive('exists')->andThrow(new RuntimeException('NOAUTH'));
        Redis::shouldReceive('ping')->andThrow(new RuntimeException('NOAUTH'));
        $this->assertSame(['database' => 'up', 'redis' => 'degraded'], $this->states($headers));
    }
}
