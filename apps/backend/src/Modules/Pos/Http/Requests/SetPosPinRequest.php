<?php

declare(strict_types=1);

namespace EventOS\Modules\Pos\Http\Requests;

use Closure;
use Illuminate\Foundation\Http\FormRequest;

final class SetPosPinRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'current_password' => ['required', 'string', 'current_password:sanctum'],
            'pin' => ['required', 'string', 'regex:/^\d{6}$/', 'confirmed', function (string $attribute, mixed $value, Closure $fail): void {
                if (is_string($value) && self::weak($value)) {
                    $fail('Kies een minder voorspelbare PIN (geen herhaalde of opeenvolgende cijfers).');
                }
            }],
        ];
    }

    public function messages(): array
    {
        return ['pin.regex' => 'De kassa-PIN bestaat uit precies 6 cijfers.'];
    }

    /** Repeated digits (111111), ascending or descending runs (123456, 987654) and pairs (121212). */
    public static function weak(string $pin): bool
    {
        if (count(array_unique(str_split($pin))) <= 2) {
            return true;
        }
        $up = $down = true;
        for ($i = 1; $i < strlen($pin); $i++) {
            $up = $up && ((int) $pin[$i] - (int) $pin[$i - 1] + 10) % 10 === 1;
            $down = $down && ((int) $pin[$i - 1] - (int) $pin[$i] + 10) % 10 === 1;
        }

        return $up || $down;
    }
}
