<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class AdminStoreOrganizationRequest extends FormRequest
{
    public function rules(): array
    {
        return OrganizationRules::rules(creating: true) + [
            'owner_email' => ['required', 'email:rfc', 'max:255'],
        ];
    }
}
