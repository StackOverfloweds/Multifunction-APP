<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Proyek di halaman depan, diambil dari GitHub dan terbuka untuk umum: repo milik sendiri yang diberi bintang,
 * publik maupun private. Bintang terbaru tampil lebih dulu.
 */
class PortfolioController extends Controller
{
    private const FRESH_SECONDS = 300;

    /** Bila GitHub tidak bisa dihubungi, salinan terakhir dipakai paling lama seminggu. */
    private const KEEP_SECONDS = 7 * 86400;

    private const QUERY = <<<'GRAPHQL'
        query {
          viewer {
            login name avatarUrl(size: 192) url createdAt
            publicRepositories: repositories(privacy: PUBLIC, ownerAffiliations: [OWNER]) { totalCount }
            contributionsCollection { contributionCalendar { totalContributions weeks { contributionDays { date contributionCount } } } }
            starredRepositories(ownedByViewer: true, first: 100, orderBy: {field: STARRED_AT, direction: DESC}) { nodes { ...project } }
          }
        }
        fragment project on Repository {
          name description isPrivate url homepageUrl createdAt pushedAt
          languages(first: 4, orderBy: {field: SIZE, direction: DESC}) { totalSize edges { size node { name color } } }
        }
        GRAPHQL;

    public function __invoke(): JsonResponse
    {
        $copy = Cache::get('portfolio');
        $stale = ! $copy || $copy['at'] < now()->getTimestamp() - self::FRESH_SECONDS;
        // Hanya satu pengunjung per menit yang menunggu GitHub; yang lain memakai salinan terakhir.
        if ($stale && config('services.github.token') && Cache::add('portfolio:mengambil', 1, 60)) {
            try {
                $copy = ['at' => now()->getTimestamp(), 'data' => $this->fetch()];
                Cache::put('portfolio', $copy, self::KEEP_SECONDS);
            } catch (Throwable $e) {
                Log::warning('Portofolio tidak bisa diambil dari GitHub: '.$e->getMessage());
            }
        }

        if (! $copy && config('services.github.token')) {
            return response()->json(['message' => 'Daftar proyek belum siap, coba lagi sebentar.'], 503);
        }

        return response()->json($copy['data'] ?? ['profile' => null, 'projects' => []])->header('Cache-Control', 'no-cache');
    }

    private function fetch(): array
    {
        $response = Http::withToken(config('services.github.token'))->withUserAgent('portfolio')->connectTimeout(3)->timeout(8)
            ->post('https://api.github.com/graphql', ['query' => self::QUERY]);
        $viewer = $response->json('data.viewer');
        if (! $response->successful() || ! $viewer || $response->json('errors')) {
            throw new RuntimeException("HTTP {$response->status()} ".($response->json('errors.0.message') ?? $response->json('message') ?? ''));
        }

        // Repo bernama sama dengan akunnya hanya berisi README profil, bukan proyek.
        $starred = array_filter($viewer['starredRepositories']['nodes'], fn (array $repo) => strcasecmp($repo['name'], $viewer['login']) !== 0);
        $projects = array_map($this->project(...), array_values($starred));

        return [
            'profile' => [
                'name' => $viewer['name'] ?: $viewer['login'], 'login' => $viewer['login'], 'avatar' => $viewer['avatarUrl'], 'url' => $viewer['url'],
                'since' => $viewer['createdAt'], 'public_repos' => $viewer['publicRepositories']['totalCount'],
            ],
            'activity' => $this->activity($viewer['contributionsCollection']['contributionCalendar']),
            'projects' => $projects,
        ];
    }

    /** Kontribusi setahun terakhir: satu angka per hari, berurutan sejak tanggal "from". Sama dengan yang tampil di profil GitHub. */
    private function activity(array $calendar): ?array
    {
        $days = array_merge(...array_column($calendar['weeks'], 'contributionDays'));

        return $days ? ['total' => $calendar['totalContributions'], 'from' => $days[0]['date'], 'days' => array_column($days, 'contributionCount')] : null;
    }

    private function project(array $repo): array
    {
        $home = (string) $repo['homepageUrl'];

        return [
            'name' => $repo['name'],
            'description' => trim((string) $repo['description']),
            'private' => $repo['isPrivate'],
            'url' => $repo['isPrivate'] ? null : $repo['url'],
            'homepage' => preg_match('#^https?://#i', $home) ? $home : null,
            // share: porsi dari seluruh kode repo, 0 sampai 1.
            'languages' => array_map(fn (array $edge) => [...$edge['node'], 'share' => round($edge['size'] / max(1, $repo['languages']['totalSize']), 3)], $repo['languages']['edges']),
            'created_at' => $repo['createdAt'],
            'updated_at' => $repo['pushedAt'],
        ];
    }
}
