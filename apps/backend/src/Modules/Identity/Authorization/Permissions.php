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

    public const FINANCE_VIEW = 'finance.view';

    // Event scope
    public const EVENT_VIEW = 'event.view';

    public const EVENT_UPDATE = 'event.update';

    public const EVENT_CHANGE_STATUS = 'event.change_status';

    public const EVENT_DELETE = 'event.delete';

    public const EVENT_MEMBERS_VIEW = 'event.members.view';

    public const EVENT_MEMBERS_MANAGE = 'event.members.manage';

    public const EVENT_WALLETS_VIEW = 'event.wallets.view';

    public const EVENT_WALLETS_MANAGE = 'event.wallets.manage';

    public const EVENT_WALLETS_TOPUP = 'event.wallets.topup';

    public const EVENT_SALES_CREATE = 'event.sales.create';

    public const EVENT_REFUNDS_CREATE = 'event.refunds.create';

    public const EVENT_FINANCE_VIEW = 'event.finance.view';

    public const EVENT_CATALOG_VIEW = 'event.catalog.view';

    public const EVENT_CATALOG_MANAGE = 'event.catalog.manage';

    public const EVENT_POS_MANAGE = 'event.pos.manage';

    public const EVENT_SALES_VIEW = 'event.sales.view';

    public const EVENT_SALES_VOID = 'event.sales.void';

    public const EVENT_CONTENT_MANAGE = 'event.content.manage';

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
            self::FINANCE_VIEW => ['scope' => $org, 'description' => 'Financiële reconciliatie bekijken en uitvoeren'],
            self::EVENT_VIEW => ['scope' => $event, 'description' => 'Evenement bekijken'],
            self::EVENT_UPDATE => ['scope' => $event, 'description' => 'Evenement wijzigen'],
            self::EVENT_CHANGE_STATUS => ['scope' => $event, 'description' => 'Status van evenement wijzigen'],
            self::EVENT_DELETE => ['scope' => $event, 'description' => 'Conceptevenement verwijderen'],
            self::EVENT_MEMBERS_VIEW => ['scope' => $event, 'description' => 'Teamleden van evenement bekijken'],
            self::EVENT_MEMBERS_MANAGE => ['scope' => $event, 'description' => 'Teamleden van evenement beheren'],
            self::EVENT_WALLETS_VIEW => ['scope' => $event, 'description' => 'Wallets en transacties bekijken'],
            self::EVENT_WALLETS_MANAGE => ['scope' => $event, 'description' => 'Wallets blokkeren en deblokkeren'],
            self::EVENT_WALLETS_TOPUP => ['scope' => $event, 'description' => 'Wallets opwaarderen aan de kassa (cash/kaart)'],
            self::EVENT_SALES_CREATE => ['scope' => $event, 'description' => 'Verkopen registreren op een toegewezen terminal'],
            self::EVENT_REFUNDS_CREATE => ['scope' => $event, 'description' => 'Aankopen terugdraaien en saldo terugbetalen'],
            self::EVENT_FINANCE_VIEW => ['scope' => $event, 'description' => 'Financieel rapport van evenement bekijken'],
            self::EVENT_CATALOG_VIEW => ['scope' => $event, 'description' => 'Productcatalogus bekijken'],
            self::EVENT_CATALOG_MANAGE => ['scope' => $event, 'description' => 'Categorieën, producten en prijzen beheren'],
            self::EVENT_POS_MANAGE => ['scope' => $event, 'description' => 'Verkooppunten, terminals en kassatoewijzingen beheren'],
            self::EVENT_SALES_VIEW => ['scope' => $event, 'description' => 'Alle verkopen van het evenement bekijken'],
            self::EVENT_SALES_VOID => ['scope' => $event, 'description' => 'Eigen recente verkoop annuleren'],
            self::EVENT_CONTENT_MANAGE => ['scope' => $event, 'description' => 'Programma, info, nieuws en pushmeldingen van de bezoekersapp beheren'],
        ];
    }

    /** @return list<string> */
    public static function forScope(RoleScope $scope): array
    {
        return array_keys(array_filter(self::all(), fn (array $p) => $p['scope'] === $scope));
    }
}
