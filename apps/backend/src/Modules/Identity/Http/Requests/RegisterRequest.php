<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Http\Requests;

use EventOS\Modules\Platform\PlatformSettings;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

final class RegisterRequest extends FormRequest
{
    /** Checked before validation, so a closed registration reveals nothing about existing e-mail addresses. */
    public function authorize(): bool
    {
        if (! app(PlatformSettings::class)->get('allow_registration')) {
            throw new DomainRuleViolation('registration_disabled', 'Registreren is momenteel enkel mogelijk via een uitnodiging.', 403);
        }

        return true;
    }

    protected function prepareForValidation(): void
    {
        if (is_string($this->input('email'))) {
            $this->merge(['email' => mb_strtolower(trim($this->input('email')))]);
        }
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'email' => ['required', 'email:rfc', 'max:255', Rule::unique('users', 'email')],
            'password' => ['required', 'string', 'confirmed', Password::defaults()],
            'locale' => ['sometimes', 'string', Rule::in(['nl', 'fr', 'en', 'de'])],
            'device_name' => ['sometimes', 'string', 'max:100'],
        ];
    }
}
