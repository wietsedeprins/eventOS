<?php

declare(strict_types=1);

namespace EventOS\Modules\Platform;

use EventOS\Modules\Identity\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Platform-wide settings, managed in the Platform Admin. The set of keys, their defaults
 * and their validation live in code; the database only stores overrides.
 */
final class PlatformSettings
{
    private const CACHE_KEY = 'platform:settings';

    /** @return array<string, array{default: mixed, rules: list<string>, public: bool}> */
    public static function definitions(): array
    {
        return [
            'platform_name' => ['default' => 'EventOS', 'rules' => ['string', 'min:2', 'max:60'], 'public' => true],
            'support_email' => ['default' => null, 'rules' => ['nullable', 'email:rfc', 'max:255'], 'public' => true],
            'allow_registration' => ['default' => true, 'rules' => ['boolean'], 'public' => true],
            'allow_organization_creation' => ['default' => true, 'rules' => ['boolean'], 'public' => true],
            'announcement' => ['default' => null, 'rules' => ['nullable', 'string', 'max:280'], 'public' => true],
        ];
    }

    /** @return array<string, mixed> */
    public function all(): array
    {
        $stored = Cache::rememberForever(self::CACHE_KEY, fn () => DB::table('platform_settings')
            ->pluck('value', 'key')
            ->map(fn ($v) => json_decode((string) $v, true))
            ->all());

        $values = [];
        foreach (self::definitions() as $key => $definition) {
            $values[$key] = array_key_exists($key, $stored) ? $stored[$key] : $definition['default'];
        }

        return $values;
    }

    /** @return array<string, mixed> */
    public function publicValues(): array
    {
        return array_intersect_key($this->all(), array_filter(self::definitions(), fn ($d) => $d['public']));
    }

    public function get(string $key): mixed
    {
        return $this->all()[$key] ?? null;
    }

    /**
     * @param  array<string, mixed>  $values  already validated
     * @return array<string, array{from: mixed, to: mixed}> the effective changes
     */
    public function update(array $values, ?User $by): array
    {
        $current = $this->all();
        $changes = [];

        foreach ($values as $key => $value) {
            if (! array_key_exists($key, self::definitions()) || $current[$key] === $value) {
                continue;
            }

            DB::table('platform_settings')->upsert(
                [['key' => $key, 'value' => json_encode($value), 'updated_by_user_id' => $by?->id, 'updated_at' => now()]],
                ['key'],
                ['value', 'updated_by_user_id', 'updated_at'],
            );
            $changes[$key] = ['from' => $current[$key], 'to' => $value];
        }

        Cache::forget(self::CACHE_KEY);

        return $changes;
    }
}
