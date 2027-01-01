<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/** Satu permintaan GraphQL boleh memuat banyak operasi; tanpa batas, satu permintaan bisa setara ribuan. */
class LimitGraphQLBatch
{
    private const MAX = 10;

    public function handle(Request $request, Closure $next)
    {
        $operations = $request->isJson() ? $request->json()->all() : json_decode((string) $request->input('operations'), true);

        if (is_array($operations) && array_is_list($operations) && count($operations) > self::MAX) {
            return response()->json(['errors' => [['message' => 'Terlalu banyak operasi dalam satu permintaan.']]], 400);
        }

        return $next($request);
    }
}
