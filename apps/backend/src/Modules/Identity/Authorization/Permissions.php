<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Authorization;

use EventOS\Modules\Identity\Enums\RoleScope;

/**
 * Code-defined permission registry (source of truth, synced to the database).
 */
final class Permissions
{
    // Organization scope
    public const ORGANIZATION_VIEW = 'organization.view';

    public const ORGANIZATION_UPDATE = 'organization.update';

    public const MEMBERS_VIEW = 'members.view';

    public const MEMBERS_INVITE = 'members.invite';

    public const MEMBERS_UPDATE = 'members.update';

    public const MEMBERS_REMOVE = 'members.remove';

    public const ROLES_VIEW = 'roles.view';

    public const EVENTS_VIEW_ALL = 'events.view_all';

    public const EVENTS_CREATE = 'events.create';

    public const EVENTS_MANAGE_ALL = 'events.manage_all';

    public const SUBSCRIPTION_VIEW = 'subscription.view';

    public const AUDIT_VIEW = 'audit.view';

    // Event scope
    public const EVENT_VIEW = 'event.view';

    public const EVENT_UPDATE = 'event.update';

    public const EVENT_CHANGE_STATUS = 'event.change_status';

    public const EVENT_DELETE = 'event.delete';

    public const EVENT_MEMBERS_VIEW = 'event.members.view';

    public const EVENT_MEMBERS_MANAGE = 'event.members.manage';

    /** @return array<string, array{scope: RoleScope, description: string}> */
    public static function all(): array
    {
        $org = RoleScope::Organization;
        $event = RoleScope::Event;

        return [
            self::ORGANIZATION_VIEW => ['scope' => $org, 'description' => 'Organisatiegegevens bekijken'],
            self::ORGANIZATION_UPDATE => ['scope' => $org, 'description' => 'Organisatiegegevens wijzigen'],
            self::MEMBERS_VIEW => ['scope' => $org, 'description' => 'Leden bekijken'],
            self::MEMBERS_INVITE => ['scope' => $org, 'description' => 'Leden uitnodigen en uitnodigingen intrekken'],
            self::MEMBERS_UPDATE => ['scope' => $org, 'description' => 'Rol en status van leden wijzigen'],
            self::MEMBERS_REMOVE => ['scope' => $org, 'description' => 'Leden verwijderen'],
            self::ROLES_VIEW => ['scope' => $org, 'description' => 'Rollen en rechten bekijken'],
            self::EVENTS_VIEW_ALL => ['scope' => $org, 'description' => 'Alle evenementen bekijken'],
            self::EVENTS_CREATE => ['scope' => $org, 'description' => 'Evenementen aanmaken'],
            self::EVENTS_MANAGE_ALL => ['scope' => $org, 'description' => 'Alle evenementen volledig beheren'],
            self::SUBSCRIPTION_VIEW => ['scope' => $org, 'description' => 'Abonnement bekijken'],
            self::AUDIT_VIEW => ['scope' => $org, 'description' => 'Auditlog bekijken'],
            self::EVENT_VIEW => ['scope' => $event, 'description' => 'Evenement bekijken'],
            self::EVENT_UPDATE => ['scope' => $event, 'description' => 'Evenement wijzigen'],
            self::EVENT_CHANGE_STATUS => ['scope' => $event, 'description' => 'Status van evenement wijzigen'],
            self::EVENT_DELETE => ['scope' => $event, 'description' => 'Conceptevenement verwijderen'],
            self::EVENT_MEMBERS_VIEW => ['scope' => $event, 'description' => 'Teamleden van evenement bekijken'],
            self::EVENT_MEMBERS_MANAGE => ['scope' => $event, 'description' => 'Teamleden van evenement beheren'],
        ];
    }

    /** @return list<string> */
    public static function forScope(RoleScope $scope): array
    {
        return array_keys(array_filter(self::all(), fn (array $p) => $p['scope'] === $scope));
    }
}
