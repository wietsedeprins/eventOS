<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Database\Factories;

use EventOS\Modules\Tenancy\Enums\OrganizationStatus;
use EventOS\Modules\Tenancy\Models\Organization;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Organization> */
final class OrganizationFactory extends Factory
{
    protected $model = Organization::class;

    public function definition(): array
    {
        $name = fake()->unique()->company();

        return [
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(5)),
            'country' => 'BE',
            'default_currency' => 'EUR',
            'default_timezone' => 'Europe/Brussels',
            'default_locale' => 'nl',
        ];
    }

    /** Status is not mass-assignable; it is set explicitly after making. */
    public function status(OrganizationStatus $status): static
    {
        return $this->afterMaking(fn (Organization $o) => $o->status = $status);
    }
}
