<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Http\Requests;

use EventOS\Shared\Branding\Typography;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

final class UpdateBrandingRequest extends FormRequest
{
    public const LOCALES = ['nl', 'en', 'fr', 'de'];

    public function authorize(): bool
    {
        return Gate::allows('update', $this->route('organization'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $color = ['sometimes', 'string', 'regex:/^#[0-9A-Fa-f]{6}$/'];
        // Plain text: no line breaks or angle brackets in header-like fields.
        $line = 'regex:/^[^\r\n<>]*$/';

        return [
            'display_name' => ['sometimes', 'nullable', 'string', 'max:120', $line],
            'primary_color' => $color,
            'accent_color' => $color,
            'font_family' => ['sometimes', Rule::in(Typography::keys())],
            'heading_font_family' => ['sometimes', 'nullable', Rule::in(Typography::keys())],
            'welcome_title' => ['sometimes', 'nullable', 'array:'.implode(',', self::LOCALES)],
            'welcome_title.*' => ['nullable', 'string', 'max:80', $line],
            'welcome_text' => ['sometimes', 'nullable', 'array:'.implode(',', self::LOCALES)],
            'welcome_text.*' => ['nullable', 'string', 'max:500'],
            'email_sender_name' => ['sometimes', 'nullable', 'string', 'max:80', $line],
            'email_reply_to' => ['sometimes', 'nullable', 'email:rfc', 'max:160'],
            'email_footer' => ['sometimes', 'nullable', 'string', 'max:500'],
        ];
    }

    /** @return array<string, mixed> */
    public function normalized(): array
    {
        return collect($this->validated())
            ->map(function ($value, string $key) {
                if (str_ends_with($key, '_color')) {
                    return mb_strtoupper($value);
                }
                if (in_array($key, ['welcome_title', 'welcome_text'], true)) {
                    $clean = array_filter(array_map(fn ($v) => is_string($v) ? trim($v) : null, $value ?? []), fn ($v) => $v !== null && $v !== '');

                    return $clean === [] ? null : $clean;
                }

                return is_string($value) ? (trim($value) === '' ? null : trim($value)) : $value;
            })
            ->all();
    }
}
