<?php

declare(strict_types=1);

namespace EventOS\Modules\Events\Http\Requests;

use EventOS\Shared\Tenancy\TenantContext;
use Illuminate\Validation\Rule;

final class EventRules
{
    /** @return array<string, mixed> */
    public static function rules(bool $creating, ?int $ignoreId = null): array
    {
        $required = $creating ? 'required' : 'sometimes';
        $organizationId = app(TenantContext::class)->id();

        return [
            'name' => [$required, 'string', 'min:2', 'max:160'],
            'slug' => ['sometimes', 'nullable', 'string', 'min:3', 'max:60', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('events', 'slug')->where('organization_id', $organizationId)->ignore($ignoreId)],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'venue' => ['sometimes', 'nullable', 'string', 'max:255'],
            'starts_at' => [$required, 'date'],
            'ends_at' => [$required, 'date', 'after_or_equal:starts_at'],
            'timezone' => ['sometimes', 'string', 'timezone:all'],
            'currency' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/'],
        ];
    }
}
