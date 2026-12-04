<?php

declare(strict_types=1);

namespace EventOS\Modules\Events\Http\Requests;

use EventOS\Modules\Identity\Enums\RoleScope;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreEventMemberRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('manageMembers', $this->route('event'));
    }

    public function rules(): array
    {
        return [
            'user' => ['required', 'uuid'],
            'role' => ['required', 'string', Rule::exists('roles', 'key')->where('scope', RoleScope::Event->value)],
        ];
    }
}
