<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;

/** Kondisi server tempat aplikasi berjalan. Nilai yang tidak bisa dibaca dikirim sebagai null. */
class ServerMetricsController extends Controller
{
    public function __invoke(): JsonResponse
    {
        [$ramUsed, $ramTotal] = $this->ram();
        $diskTotal = disk_total_space(base_path());
        $temp = @file_get_contents('/sys/class/thermal/thermal_zone0/temp');
        $uptime = @file_get_contents('/proc/uptime');

        return response()->json([
            'cpu_percent' => $this->cpu(),
            'ram_used' => $ramUsed,
            'ram_total' => $ramTotal,
            'disk_used' => $diskTotal - disk_free_space(base_path()),
            'disk_total' => $diskTotal,
            'cpu_temp' => $temp === false ? null : round((int) $temp / 1000, 1),
            'uptime_seconds' => $uptime === false ? null : (int) $uptime,
        ]);
    }

    /** Pemakaian CPU selama 0,1 detik. */
    private function cpu(): ?float
    {
        $read = function (): ?array {
            $line = @file('/proc/stat')[0] ?? null;

            return $line ? array_map('intval', array_slice(preg_split('/\s+/', trim($line)), 1, 8)) : null;
        };
        $a = $read();
        usleep(100_000);
        $b = $read();
        if (! $a || ! $b || ($total = array_sum($b) - array_sum($a)) <= 0) {
            return null;
        }
        $idle = ($b[3] + $b[4]) - ($a[3] + $a[4]); // idle dan iowait

        return round(100 * ($total - $idle) / $total, 1);
    }

    /** @return array{?int, ?int} terpakai dan total, dalam byte */
    private function ram(): array
    {
        $info = @file_get_contents('/proc/meminfo') ?: '';
        if (! preg_match('/MemTotal:\s+(\d+)/', $info, $total) || ! preg_match('/MemAvailable:\s+(\d+)/', $info, $free)) {
            return [null, null];
        }

        return [($total[1] - $free[1]) * 1024, $total[1] * 1024];
    }
}
