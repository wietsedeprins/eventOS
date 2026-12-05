<?php

declare(strict_types=1);

namespace EventOS\Modules\Edge\Http\Controllers\Edge;

use EventOS\Modules\Edge\Actions\ManageEnrollment;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** POST /edge/enroll — a local server exchanges its one-time code and CSR for a certificate and token. */
final class EnrollmentController
{
    public function __invoke(Request $request, ManageEnrollment $enrollment): JsonResponse
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:32'],
            'csr' => ['required', 'string', 'max:8192'],
            'hostnames' => ['required', 'array', 'min:1', 'max:10'],
            'hostnames.*' => ['required', 'string', 'max:253'],
            'software_version' => ['nullable', 'string', 'max:32'],
        ]);

        return response()->json(['data' => $enrollment->enrollServer($data['code'], $data['csr'], array_values(array_map('strtolower', $data['hostnames'])), $data['software_version'] ?? null)], 201);
    }
}
