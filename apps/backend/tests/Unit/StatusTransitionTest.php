<?php

namespace Tests\Unit;

use EventOS\Modules\Events\Enums\EventStatus;
use EventOS\Modules\Tenancy\Enums\OrganizationStatus;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class StatusTransitionTest extends TestCase
{
    public static function organizationTransitions(): array
    {
        return [
            ['pending', 'active', true], ['pending', 'closed', true], ['pending', 'suspended', false],
            ['active', 'suspended', true], ['active', 'closed', true], ['active', 'pending', false],
            ['suspended', 'active', true], ['suspended', 'closed', true], ['suspended', 'pending', false],
            ['closed', 'active', false], ['closed', 'pending', false], ['closed', 'suspended', false],
        ];
    }

    #[DataProvider('organizationTransitions')]
    public function test_organization_transitions(string $from, string $to, bool $allowed): void
    {
        $this->assertSame($allowed, OrganizationStatus::from($from)->canTransitionTo(OrganizationStatus::from($to)));
    }

    public function test_only_pending_and_active_organizations_allow_writes(): void
    {
        $this->assertSame(
            ['pending', 'active'],
            array_values(array_map(fn ($s) => $s->value, array_filter(OrganizationStatus::cases(), fn ($s) => $s->allowsWrites()))),
        );
    }

    public static function eventTransitions(): array
    {
        return [
            ['draft', 'published', true], ['draft', 'cancelled', true], ['draft', 'live', false], ['draft', 'archived', true],
            ['published', 'archived', false], ['live', 'archived', false],
            ['published', 'draft', true], ['published', 'live', true], ['published', 'cancelled', true],
            ['live', 'closed', true], ['live', 'draft', false], ['live', 'cancelled', false],
            ['closed', 'archived', true], ['closed', 'live', false],
            ['cancelled', 'archived', true], ['cancelled', 'draft', false],
            ['archived', 'draft', false],
        ];
    }

    #[DataProvider('eventTransitions')]
    public function test_event_transitions(string $from, string $to, bool $allowed): void
    {
        $this->assertSame($allowed, EventStatus::from($from)->canTransitionTo(EventStatus::from($to)));
    }

    public function test_no_status_can_transition_to_itself(): void
    {
        foreach (EventStatus::cases() as $status) {
            $this->assertFalse($status->canTransitionTo($status));
        }
        foreach (OrganizationStatus::cases() as $status) {
            $this->assertFalse($status->canTransitionTo($status));
        }
    }
}
