<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

final class InvitationTokenRequest extends FormRequest
{
    public function rules(): array
    {
        return ['token' => ['required', 'string', 'size:64']];
    }
}
