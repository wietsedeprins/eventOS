<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Http\Controllers;

use EventOS\Modules\Events\Http\Controllers\PublicEventController;
use EventOS\Modules\Experience\Support\ContentBundle;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The visitor app's offline content: program, artists, FAQ, info, news, contact and branding
 * of one visible event, in all its languages. Supports If-None-Match so an app that is up to
 * date gets a 304 without a body.
 */
final class PublicContentController
{
    public function __invoke(Request $request, string $event): JsonResponse|Response
    {
        $model = PublicEventController::findVisible($event);
        $bundle = ContentBundle::for($model, $request->header('If-None-Match'));
        $headers = ['ETag' => '"'.$bundle['etag'].'"', 'Cache-Control' => 'public, max-age=60, must-revalidate', 'Vary' => 'Accept-Encoding'];

        if ($bundle['body'] === null) {
            return response('', 304, $headers);
        }

        return response()->json(['data' => $bundle['body']], 200, $headers);
    }
}
