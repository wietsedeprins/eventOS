<?php

declare(strict_types=1);

namespace EventOS\Modules\Platform\Http\Controllers;

use EventOS\Modules\Platform\PlatformSettings;
use Illuminate\Http\JsonResponse;

/** GET /platform – public, non-sensitive settings the SPAs need before login. */
final class PlatformInfoController
{
    public function __invoke(PlatformSettings $settings): JsonResponse
    {
        return response()->json(['data' => $settings->publicValues()]);
    }
}
