<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Database\Factories;

use EventOS\Modules\Identity\Enums\UserStatus;
use EventOS\Modules\Identity\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<User> */
final class UserFactory extends Factory
{
    protected $model = User::class;

    public const PASSWORD = 'correct-horse-battery-staple';

    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => self::PASSWORD,
            'locale' => 'nl',
            'status' => UserStatus::Active,
            'is_platform_admin' => false,
        ];
    }

    public function platformAdmin(): static
    {
        return $this->state(['is_platform_admin' => true]);
    }

    public function disabled(): static
    {
        return $this->state(['status' => UserStatus::Disabled]);
    }
}
