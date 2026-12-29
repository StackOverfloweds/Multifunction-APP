<?php

namespace App\Http\Controllers;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\Response;

/**
 * Meneruskan permintaan ke API bot safe-mode. Token bot hanya diketahui server ini,
 * dan pengguna cukup login ke aplikasi.
 */
class TradingController extends Controller
{
    private const READ = ['status', 'candles', 'ticks', 'events', 'equity', 'trace', 'account',
        'recommendation', 'scan', 'agent', 'outlook', 'trades', 'mode'];

    private const CONTROL = ['mode', 'entries/pause', 'entries/resume'];

    public function __invoke(Request $request, string $path): Response
    {
        $write = $request->isMethod('POST');
        if (! in_array($path, $write ? self::CONTROL : self::READ, true)) {
            return $this->fail(404, 'Tidak ditemukan.');
        }
        $bot = config('services.trading');
        if (! $bot['url'] || ! $bot['token']) {
            return $this->fail(503, 'Bot trading belum dihubungkan di server.');
        }
        if ($write && ! $bot['control']) {
            return $this->fail(403, 'Bot hanya bisa dipantau dari aplikasi ini.');
        }
        if ($write && $request->input('mode') === 'live') {
            return $this->fail(403, 'Mode uang sungguhan tidak bisa dinyalakan dari aplikasi ini.');
        }

        try {
            $client = Http::withToken($bot['token'])->acceptJson()->withoutRedirecting()->connectTimeout(3)->timeout(7);
            $url = rtrim($bot['url'], '/')."/api/v1/{$path}";
            $answer = $write
                ? $client->post($url, $path === 'mode' ? ['mode' => (string) $request->input('mode')] : (object) [])
                : $client->get($url, $request->query());
        } catch (ConnectionException) {
            return $this->fail(502, 'Bot trading tidak menjawab.');
        }
        // 401 di sini berarti token server yang salah, bukan sesi pengguna yang habis.
        if ($answer->status() === 401 || $answer->redirect()) {
            return $this->fail(502, 'Token bot di server tidak cocok.');
        }

        return response($answer->body(), $answer->status())
            ->withHeaders(['Content-Type' => 'application/json', 'Cache-Control' => 'no-store']);
    }

    private function fail(int $status, string $message): Response
    {
        return response()->json(['error' => $message], $status);
    }
}
