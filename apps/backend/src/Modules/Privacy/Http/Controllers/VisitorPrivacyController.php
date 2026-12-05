<?php

declare(strict_types=1);

namespace EventOS\Modules\Privacy\Http\Controllers;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Identity\Models\Visitor;
use EventOS\Modules\Privacy\AccessLog;
use EventOS\Modules\Privacy\EraseVisitor;
use EventOS\Modules\Privacy\VisitorDataExport;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;

/** A visitor's own GDPR rights from the app (docs/GDPR.md §4). */
final class VisitorPrivacyController
{
    /** GET /visitor/me/export – a JSON download of everything held about the visitor. */
    public function export(Request $request, VisitorDataExport $export, AuditLogger $audit, AccessLog $access): JsonResponse
    {
        /** @var Visitor $visitor */
        $visitor = $request->user();
        $data = $export->build($visitor);
        $audit->record('privacy.visitor_exported', $visitor, [], false, $visitor);
        $access->record('visitor', $visitor->uuid, 'export');

        return response()->json($data, 200, [
            'Content-Disposition' => 'attachment; filename="eventos-gegevens-'.$visitor->uuid.'.json"',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** DELETE /visitor/me – erase the account; the current password confirms it. */
    public function destroy(Request $request, EraseVisitor $erase): Response
    {
        /** @var Visitor $visitor */
        $visitor = $request->user();
        $data = $request->validate(['password' => ['required', 'string', 'max:255']]);

        if (! Hash::check($data['password'], $visitor->password)) {
            throw new DomainRuleViolation('invalid_password', 'Het wachtwoord klopt niet.', 422);
        }

        $erase->handle($visitor);

        return response()->noContent();
    }
}
