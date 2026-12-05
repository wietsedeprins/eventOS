<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Database\Factories;

use EventOS\Modules\Identity\Enums\UserStatus;
use EventOS\Modules\Identity\Models\Visitor;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Visitor> */
final class VisitorFactory extends Factory
{
    protected $model = Visitor::class;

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
        ];
    }

    public function disabled(): static
    {
        return $this->state(['status' => UserStatus::Disabled]);
    }
}
