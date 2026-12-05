<?php

declare(strict_types=1);

namespace EventOS\Modules\Identity\Authorization;

use EventOS\Modules\Identity\Enums\RoleScope;

/**
 * System roles. Organization roles are assigned per membership (organization_user),
 * event roles per event assignment (event_users).
 *
 * The Platform Superadmin is not a role: it is the users.is_platform_admin flag and
 * only grants access to the separate /api/v1/admin boundary.
 */
final class SystemRoles
{
    public const ORGANIZATION_ADMIN = 'organization_admin';

    public const EVENT_MANAGER = 'event_manager';

    public const STAFF = 'staff';

    public const EVENT_EVENT_MANAGER = 'event.event_manager';

    public const EVENT_STAFF = 'event.staff';

    /** @return array<string, array{name: string, scope: RoleScope, rank: int, description: string, permissions: list<string>}> */
    public static function all(): array
    {
        return [
            self::ORGANIZATION_ADMIN => [
                'name' => 'Organisatiebeheerder',
                'scope' => RoleScope::Organization,
                'rank' => 100,
                'description' => 'Volledig beheer van de organisatie, leden en alle evenementen.',
                'permissions' => Permissions::forScope(RoleScope::Organization),
            ],
            self::EVENT_MANAGER => [
                'name' => 'Eventmanager',
                'scope' => RoleScope::Organization,
                'rank' => 50,
                'description' => 'Maakt en beheert alle evenementen van de organisatie.',
                'permissions' => [
                    Permissions::ORGANIZATION_VIEW,
                    Permissions::MEMBERS_VIEW,
                    Permissions::ROLES_VIEW,
                    Permissions::EVENTS_VIEW_ALL,
                    Permissions::EVENTS_CREATE,
                    Permissions::EVENTS_MANAGE_ALL,
                ],
            ],
            self::STAFF => [
                'name' => 'Medewerker',
                'scope' => RoleScope::Organization,
                'rank' => 10,
                'description' => 'Ziet enkel de evenementen waaraan hij of zij is toegewezen.',
                'permissions' => [
                    Permissions::ORGANIZATION_VIEW,
                ],
            ],
            self::EVENT_EVENT_MANAGER => [
                'name' => 'Eventmanager (evenement)',
                'scope' => RoleScope::Event,
                'rank' => 50,
                'description' => 'Beheert één evenement en het team ervan.',
                'permissions' => [
                    Permissions::EVENT_VIEW,
                    Permissions::EVENT_UPDATE,
                    Permissions::EVENT_CHANGE_STATUS,
                    Permissions::EVENT_MEMBERS_VIEW,
                    Permissions::EVENT_MEMBERS_MANAGE,
                    Permissions::EVENT_WALLETS_VIEW,
                    Permissions::EVENT_WALLETS_MANAGE,
                    Permissions::EVENT_WALLETS_TOPUP,
                    Permissions::EVENT_SALES_CREATE,
                    Permissions::EVENT_REFUNDS_CREATE,
                    Permissions::EVENT_FINANCE_VIEW,
                    Permissions::EVENT_CATALOG_VIEW,
                    Permissions::EVENT_CATALOG_MANAGE,
                    Permissions::EVENT_POS_MANAGE,
                    Permissions::EVENT_SALES_VIEW,
                    Permissions::EVENT_SALES_VOID,
                    Permissions::EVENT_CONTENT_MANAGE,
                ],
            ],
            self::EVENT_STAFF => [
                'name' => 'Medewerker (evenement)',
                'scope' => RoleScope::Event,
                'rank' => 10,
                'description' => 'Werkt mee aan één evenement (kassa: verkopen op toegewezen terminals en opwaarderen).',
                'permissions' => [
                    Permissions::EVENT_VIEW,
                    Permissions::EVENT_CATALOG_VIEW,
                    Permissions::EVENT_SALES_CREATE,
                    Permissions::EVENT_SALES_VOID,
                    Permissions::EVENT_WALLETS_TOPUP,
                ],
            ],
        ];
    }
}
