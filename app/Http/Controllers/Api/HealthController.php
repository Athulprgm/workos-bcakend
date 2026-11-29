<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Public health check endpoint for uptime monitors and deployment verification.
 */
class HealthController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $startedAt = hrtime(true);
        $databaseOk = true;

        try {
            DB::select('select 1');
        } catch (Throwable) {
            $databaseOk = false;
        }

        $latencyMs = round((hrtime(true) - $startedAt) / 1_000_000, 2);

        return response()->json([
            'status' => $databaseOk ? 'healthy' : 'unhealthy',
            'app' => config('app.name', 'WorkOS API'),
            'environment' => app()->environment(),
            'timestamp' => now()->toIso8601String(),
            'checks' => [
                'database' => [
                    'status' => $databaseOk ? 'ok' : 'error',
                    'latency_ms' => $latencyMs,
                ],
            ],
        ], $databaseOk ? 200 : 503);
    }
}
