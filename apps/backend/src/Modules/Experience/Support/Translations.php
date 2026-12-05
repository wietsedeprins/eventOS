<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Support;

use Closure;
use EventOS\Modules\Experience\Models\EventExperience;

/**
 * Translatable text: a JSON object per locale, e.g. {"nl": "Inkom", "en": "Entrance"}.
 * Only the locales the event offers are accepted; the default locale is required for
 * required fields. The visitor app falls back to the default locale.
 */
final class Translations
{
    /**
     * Validation rules for one translatable field.
     *
     * @return list<mixed>
     */
    public static function rules(EventExperience $settings, bool $required, int $max): array
    {
        return [
            $required ? 'required' : 'nullable',
            'array',
            function (string $attribute, mixed $value, Closure $fail) use ($settings, $required, $max): void {
                if (! is_array($value)) {
                    return;
                }
                foreach ($value as $locale => $text) {
                    if (! in_array($locale, $settings->locales, true)) {
                        $fail("{$attribute}: taal '{$locale}' is niet ingeschakeld voor dit evenement.");

                        return;
                    }
                    if ($text !== null && (! is_string($text) || mb_strlen($text) > $max)) {
                        $fail("{$attribute}.{$locale}: maximaal {$max} tekens tekst.");

                        return;
                    }
                }
                $default = $value[$settings->default_locale] ?? null;
                if ($required && (! is_string($default) || trim($default) === '')) {
                    $fail("{$attribute}: de tekst in de standaardtaal ({$settings->default_locale}) is verplicht.");
                }
            },
        ];
    }

    /**
     * Trimmed, without empty translations; null when nothing is left.
     *
     * @param  array<string, mixed>|null  $value
     * @return array<string, string>|null
     */
    public static function clean(?array $value): ?array
    {
        if ($value === null) {
            return null;
        }
        $out = [];
        foreach ($value as $locale => $text) {
            if (is_string($text) && trim($text) !== '') {
                $out[(string) $locale] = trim(str_replace("\r\n", "\n", $text));
            }
        }

        return $out === [] ? null : $out;
    }

    /**
     * One translation, with fallback to the default locale and then any locale.
     *
     * @param  array<string, string>|null  $value
     */
    public static function pick(?array $value, string $locale, string $default): ?string
    {
        if ($value === null || $value === []) {
            return null;
        }

        return $value[$locale] ?? $value[$default] ?? reset($value);
    }
}
