<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class UpdateBrandingRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('update', $this->route('organization'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $color = ['sometimes', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'];

        return [
            'display_name' => ['sometimes', 'nullable', 'string', 'max:120'],
            'primary_color' => $color,
            'accent_color' => $color,
        ];
    }

    /** @return array<string, mixed> */
    public function normalized(): array
    {
        return collect($this->validated())
            ->map(fn ($value, $key) => str_ends_with($key, '_color') ? mb_strtoupper($value) : $value)
            ->all();
    }
}
