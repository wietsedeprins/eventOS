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
            'visitor_info' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'venue' => ['sometimes', 'nullable', 'string', 'max:255'],
            'address_line' => ['sometimes', 'nullable', 'string', 'max:255'],
            'postal_code' => ['sometimes', 'nullable', 'string', 'max:16'],
            'city' => ['sometimes', 'nullable', 'string', 'max:120'],
            'country' => ['sometimes', 'nullable', 'string', 'regex:/^[A-Z]{2}$/'],
            'latitude' => ['nullable', 'numeric', 'between:-90,90', 'required_with:longitude'],
            'longitude' => ['nullable', 'numeric', 'between:-180,180', 'required_with:latitude'],
            'starts_at' => [$required, 'date'],
            'ends_at' => [$required, 'date', 'after_or_equal:starts_at'],
            'timezone' => ['sometimes', 'string', 'timezone:all'],
            'currency' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/'],
        ];
    }
}
