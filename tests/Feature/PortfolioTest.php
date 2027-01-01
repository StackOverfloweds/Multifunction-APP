<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class PortfolioTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        config(['services.github.token' => 'token-uji']);
        Http::preventStrayRequests();
    }

    private function repo(string $name, string $created, bool $private = false, string $home = ''): array
    {
        return ['name' => $name, 'description' => " tentang {$name} ", 'isPrivate' => $private, 'url' => "https://github.com/saya/{$name}",
            'homepageUrl' => $home, 'createdAt' => $created, 'pushedAt' => '2027-01-01T00:00:00Z',
            'languages' => ['totalSize' => 400, 'edges' => [['size' => 300, 'node' => ['name' => 'Go', 'color' => '#00ADD8']]]]];
    }

    private function answer(array $starred): array
    {
        return ['data' => ['viewer' => ['login' => 'saya', 'name' => null, 'avatarUrl' => 'https://a/b.png', 'url' => 'https://github.com/saya',
            'createdAt' => '2023-06-10T00:00:00Z', 'publicRepositories' => ['totalCount' => 28], 'contributionsCollection' => ['contributionCalendar' => [
                'totalContributions' => 7, 'weeks' => [['contributionDays' => [['date' => '2026-01-03', 'contributionCount' => 2]]], ['contributionDays' => [['date' => '2026-01-04', 'contributionCount' => 5]]]]]],
            'starredRepositories' => ['nodes' => $starred]]]];
    }

    public function test_shows_starred_repos_without_linking_private_code(): void
    {
        Http::fake(['api.github.com/*' => Http::response($this->answer([
            $this->repo('andalan', '2024-06-01T00:00:00Z', true),
            $this->repo('Saya', '2024-01-01T00:00:00Z'),
            $this->repo('lama', '2026-01-01T00:00:00Z', home: 'https://contoh.test'),
            $this->repo('aneh', '2023-01-01T00:00:00Z', home: 'javascript:alert(1)'),
        ]))]);

        $response = $this->getJson('/api/portfolio')->assertOk()->assertJsonPath('profile.name', 'saya');
        $this->assertSame(['andalan', 'lama', 'aneh'], array_column($response->json('projects'), 'name'));
        $response->assertJsonPath('projects.0.private', true)->assertJsonPath('projects.0.url', null)
            ->assertJsonPath('projects.1.url', 'https://github.com/saya/lama')->assertJsonPath('projects.1.homepage', 'https://contoh.test')
            ->assertJsonPath('projects.1.languages', [['name' => 'Go', 'color' => '#00ADD8', 'share' => 0.75]])
            ->assertJsonPath('profile.public_repos', 28)->assertJsonPath('activity', ['total' => 7, 'from' => '2026-01-03', 'days' => [2, 5]])
            ->assertJsonPath('projects.1.description', 'tentang lama')->assertJsonPath('projects.2.homepage', null);
        // Hanya repo milik sendiri yang diminta; bintang pada repo orang lain tidak ikut.
        Http::assertSent(fn ($request) => str_contains($request['query'], 'starredRepositories(ownedByViewer: true'));
        $this->assertStringNotContainsString('saya/andalan', $response->getContent());
        $this->assertStringNotContainsString('token-uji', $response->getContent());
    }

    public function test_github_is_asked_rarely_and_changes_are_followed(): void
    {
        Http::fakeSequence()->push($this->answer([$this->repo('satu', '2024-01-01T00:00:00Z')]))
            ->push($this->answer([$this->repo('dua', '2024-01-01T00:00:00Z')]));
        $this->getJson('/api/portfolio')->assertJsonPath('projects.0.name', 'satu');
        $this->getJson('/api/portfolio')->assertJsonPath('projects.0.name', 'satu');
        Http::assertSentCount(1);
        $this->travel(6)->minutes();
        $this->getJson('/api/portfolio')->assertJsonPath('projects.0.name', 'dua');
    }

    public function test_last_copy_is_used_while_github_fails_but_not_forever(): void
    {
        Http::fakeSequence()->push($this->answer([$this->repo('satu', '2024-01-01T00:00:00Z')]))->whenEmpty(Http::response(['message' => 'Bad credentials'], 401));
        $this->getJson('/api/portfolio')->assertJsonPath('projects.0.name', 'satu');
        $this->travel(1)->days();
        $this->getJson('/api/portfolio')->assertOk()->assertJsonPath('projects.0.name', 'satu');
        $this->travel(7)->days();
        $this->getJson('/api/portfolio')->assertStatus(503);
        $sent = Http::recorded()->count();
        $this->getJson('/api/portfolio')->assertStatus(503);
        Http::assertSentCount($sent); // kegagalan pun paling banyak ditanyakan semenit sekali
    }

    public function test_without_token_the_page_still_works(): void
    {
        config(['services.github.token' => null]);
        $this->getJson('/api/portfolio')->assertOk()->assertExactJson(['profile' => null, 'projects' => []]);
        Http::assertNothingSent();
    }
}
