<?php

declare(strict_types=1);

namespace EventOS\Modules\Platform\Http\Controllers\Admin;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Platform\PlatformSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class AdminSettingsController
{
    public function show(PlatformSettings $settings): JsonResponse
    {
        return response()->json(['data' => $settings->all()]);
    }

    public function update(Request $request, PlatformSettings $settings, AuditLogger $audit): JsonResponse
    {
        $rules = [];
        foreach (PlatformSettings::definitions() as $key => $definition) {
            $rules[$key] = ['sometimes', ...$definition['rules']];
        }

        $data = $request->validate($rules);

        // Booleans are stored with their real type, not as "1"/"true"; empty strings become null.
        foreach ($data as $key => $value) {
            if (in_array('boolean', PlatformSettings::definitions()[$key]['rules'], true)) {
                $data[$key] = filter_var($value, FILTER_VALIDATE_BOOL);
            }
        }

        DB::transaction(function () use ($settings, $data, $request, $audit): void {
            $changes = $settings->update($data, $request->user());

            if ($changes !== []) {
                $audit->record('platform.settings_updated', null, $changes, false);
            }
        });

        return response()->json(['data' => $settings->all()]);
    }
}
