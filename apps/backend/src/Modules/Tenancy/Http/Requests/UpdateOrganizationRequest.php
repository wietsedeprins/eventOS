<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Http\Requests;

use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateOrganizationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('organization'));
    }

    public function rules(): array
    {
        /** @var Organization $organization */
        $organization = $this->route('organization');

        return OrganizationRules::rules(creating: false, ignoreId: $organization->id);
    }
}
