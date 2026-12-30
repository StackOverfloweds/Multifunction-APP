<?php

namespace App\Http\Controllers;

use Closure;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * Keadaan setiap layanan: up, degraded (hidup tetapi bermasalah), down, atau off (sengaja tidak dipakai).
 * Bot dan agennya hanya diperlihatkan kepada yang boleh membukanya.
 */
class ServiceStatusController extends Controller
{
    /** Bot memeriksa pasar setiap beberapa detik; lebih lama dari ini berarti macet. */
    private const STALE_SECONDS = 180;

    private const MODES = ['watch' => 'Mode pantau', 'paper' => 'Mode simulasi', 'live' => 'Mode uang sungguhan'];

    public function __invoke(Request $request): JsonResponse
    {
        $services = [
            $this->probe('database', 'Database', fn () => DB::select('select 1'), 'down', 'Tidak menjawab'),
            // Tanpa Redis aplikasi tetap berjalan, hanya logout yang tidak langsung mencabut token.
            $this->probe('redis', 'Sesi login (Redis)', fn () => Redis::ping(), 'degraded', 'Tidak bisa dipakai; periksa layanan dan passwordnya'),
        ];
        if ($request->user()->can('trade')) {
            array_push($services, ...$this->trading());
        }

        return response()->json(['checked_at' => now()->toIso8601ZuluString(), 'services' => $services])
            ->header('Cache-Control', 'no-store');
    }

    private function probe(string $key, string $name, Closure $try, string $state, string $note): array
    {
        try {
            $try();

            return $this->row($key, $name, 'up');
        } catch (Throwable) {
            return $this->row($key, $name, $state, $note);
        }
    }

    private function trading(): array
    {
        $bot = config('services.trading');
        $row = fn (string $state, string $note) => $this->row('bot', 'Bot trading', $state, $note);
        $agent = fn (string $state, string $note = '') => $this->row('agent', 'Agen AI', $state, $note);
        if (! $bot['url'] || ! $bot['token']) {
            return [$row('off', 'Belum dihubungkan')];
        }

        $get = fn (Pool $pool, string $path) => $pool->as($path)->withToken($bot['token'])->acceptJson()
            ->withoutRedirecting()->connectTimeout(2)->timeout(4)->get(rtrim($bot['url'], '/')."/api/v1/{$path}");
        $answers = Http::pool(fn (Pool $pool) => [$get($pool, 'status'), $get($pool, 'agent')]);
        [$status, $report] = [$answers['status'], $answers['agent']]; // bisa berupa exception

        if (! $status instanceof Response) {
            return [$row('down', 'Tidak menjawab; stop loss mungkin tidak dijaga'), $agent('down', 'Tidak diketahui karena bot tidak menjawab')];
        }
        if (! $status->successful()) {
            $why = $status->status() === 401 ? 'Token bot di server tidak cocok' : "Bot menjawab HTTP {$status->status()}";

            return [$row('degraded', $why), $agent('down', 'Tidak diketahui karena bot tidak bisa dibaca')];
        }

        $mode = self::MODES[$status->json('mode')] ?? 'Mode tidak dikenal';
        if (! $status->json('cycle.count')) {
            $first = $row('degraded', "{$mode}, baru menyala dan belum memeriksa pasar");
        } elseif (Carbon::parse($status->json('cycle.finished_at'))->lt(now()->subSeconds(self::STALE_SECONDS))) {
            $first = $row('degraded', "{$mode}, pemeriksaan pasar berhenti; stop loss mungkin tidak dijaga");
        } else {
            $first = $row('up', $mode);
        }

        if (! $report instanceof Response || ! $report->successful()) {
            return [$first, $agent('down', 'Keadaannya tidak bisa dibaca')];
        }
        if ($report->json('mode') === 'off') {
            return [$first, $agent('off', 'Dimatikan di pengaturan bot')];
        }
        $error = (string) $report->json('error');

        return [$first, $error === '' ? $agent('up') : $agent('degraded', $error)];
    }

    private function row(string $key, string $name, string $state, string $note = ''): array
    {
        return compact('key', 'name', 'state', 'note');
    }
}
