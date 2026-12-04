<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Http\Requests;

use EventOS\Modules\Tenancy\Enums\OrganizationStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class ChangeOrganizationStatusRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'status' => ['required', Rule::enum(OrganizationStatus::class)],
            'reason' => ['required_if:status,suspended,closed', 'nullable', 'string', 'max:255'],
        ];
    }
}
