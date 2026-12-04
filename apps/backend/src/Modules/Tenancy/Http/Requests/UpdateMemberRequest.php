<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Http\Requests;

use EventOS\Modules\Identity\Enums\RoleScope;
use EventOS\Modules\Tenancy\Enums\MembershipStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('update', $this->route('member'));
    }

    public function rules(): array
    {
        return [
            'role' => ['sometimes', 'string', Rule::exists('roles', 'key')->where('scope', RoleScope::Organization->value)],
            'status' => ['sometimes', Rule::enum(MembershipStatus::class)],
        ];
    }
}
