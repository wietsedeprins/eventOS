<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Http\Requests;

use EventOS\Modules\Identity\Enums\RoleScope;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class InviteMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('invite', $this->route('organization'));
    }

    public function rules(): array
    {
        return [
            'email' => ['required', 'email:rfc', 'max:255'],
            'role' => ['required', 'string', Rule::exists('roles', 'key')->where('scope', RoleScope::Organization->value)],
        ];
    }
}
