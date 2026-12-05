<?php

declare(strict_types=1);

namespace EventOS\Modules\Operations\Http\Controllers;

use EventOS\Modules\Operations\Health\HealthReport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/v1/health
 *  - without token: liveness only ({"status":"ok"} or 503), for load balancers;
 *  - with header X-Health-Token: the detailed report, for monitoring. A wrong or missing token
 *    gets the liveness answer, never an error that confirms the token exists.
 * HTTP 503 when the instance is down or a check fails, so any uptime monitor can alert on it.
 */
final class HealthController
{
    public function __invoke(Request $request, HealthReport $health): JsonResponse
    {
        $token = (string) config('eventos.operations.health_token');
        $given = (string) $request->header('X-Health-Token', '');

        if ($token !== '' && $given !== '' && hash_equals($token, $given)) {
            $report = $health->detailed();

            return response()->json($report, $report['status'] === 'fail' ? 503 : 200)->header('Cache-Control', 'no-store');
        }

        $alive = $health->alive();

        return response()->json(['status' => $alive ? 'ok' : 'fail'], $alive ? 200 : 503)->header('Cache-Control', 'no-store');
    }
}
