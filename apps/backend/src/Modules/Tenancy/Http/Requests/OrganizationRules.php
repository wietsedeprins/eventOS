<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Http\Requests;

use Illuminate\Validation\Rule;

final class OrganizationRules
{
    public const LOCALES = ['nl', 'fr', 'en', 'de'];

    /** @return array<string, mixed> */
    public static function rules(bool $creating, ?int $ignoreId = null): array
    {
        $required = $creating ? 'required' : 'sometimes';

        return [
            'name' => [$required, 'string', 'min:2', 'max:120'],
            'slug' => ['sometimes', 'nullable', 'string', 'min:3', 'max:50', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('organizations', 'slug')->ignore($ignoreId)],
            'legal_name' => ['sometimes', 'nullable', 'string', 'max:160'],
            'vat_number' => ['sometimes', 'nullable', 'string', 'max:32', 'regex:/^[A-Z]{2}[A-Z0-9]{2,14}$/'],
            'country' => [$required, 'string', 'regex:/^[A-Z]{2}$/'],
            'default_currency' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/'],
            'default_timezone' => ['sometimes', 'string', 'timezone:all'],
            'default_locale' => ['sometimes', 'string', Rule::in(self::LOCALES)],
        ];
    }
}
