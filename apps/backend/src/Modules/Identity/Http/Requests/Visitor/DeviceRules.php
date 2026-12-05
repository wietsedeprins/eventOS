<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Http\Requests\Visitor;

use Illuminate\Validation\Rule;

/** Information about the app installation that signs in (stored as a VisitorDevice). */
final class DeviceRules
{
    /** @return array<string, mixed> */
    public static function rules(): array
    {
        return [
            'device' => ['sometimes', 'array'],
            'device.name' => ['sometimes', 'nullable', 'string', 'max:100'],
            'device.platform' => ['sometimes', 'nullable', 'string', Rule::in(['ios', 'android', 'other'])],
            'device.app_version' => ['sometimes', 'nullable', 'string', 'max:32'],
        ];
    }
}
