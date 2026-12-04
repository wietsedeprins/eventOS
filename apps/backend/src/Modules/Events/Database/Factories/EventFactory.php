<?php

declare(strict_types=1);

namespace EventOS\Modules\Events\Database\Factories;

use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Events\Models\Event;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/** @extends Factory<Event> */
final class EventFactory extends Factory
{
    protected $model = Event::class;

    public function definition(): array
    {
        $name = fake()->unique()->words(3, true).' Festival';
        $start = fake()->dateTimeBetween('+1 month', '+6 months');

        return [
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::lower(Str::random(4)),
            'venue' => fake()->city(),
            'starts_at' => $start,
            'ends_at' => (clone $start)->modify('+2 days'),
            'timezone' => 'Europe/Brussels',
            'currency' => 'EUR',
        ];
    }

    /** Status is not mass-assignable; it is set explicitly after making. */
    public function status(EventStatus $status): static
    {
        return $this->afterMaking(fn (Event $e) => $e->status = $status);
    }
}
