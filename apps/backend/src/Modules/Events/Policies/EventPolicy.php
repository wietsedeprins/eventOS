<?php

declare(strict_types=1);

namespace EventOS\Modules\Events\Policies;

use EventOS\Modules\Events\Authorization\EventAccess;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Authorization\Permissions;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Modules\Tenancy\Policies\ChecksMembership;

final class EventPolicy
{
    use ChecksMembership;

    public function __construct(private readonly EventAccess $access) {}

    public function create(User $user, Organization $organization): bool
    {
        return $this->allowsInOrganization($user, $organization, Permissions::EVENTS_CREATE);
    }

    public function view(User $user, Event $event): bool
    {
        return $this->access->allows($user, $event, Permissions::EVENT_VIEW);
    }

    public function update(User $user, Event $event): bool
    {
        return $this->access->allows($user, $event, Permissions::EVENT_UPDATE);
    }

    public function changeStatus(User $user, Event $event): bool
    {
        return $this->access->allows($user, $event, Permissions::EVENT_CHANGE_STATUS);
    }

    public function delete(User $user, Event $event): bool
    {
        return $this->access->allows($user, $event, Permissions::EVENT_DELETE);
    }

    public function viewMembers(User $user, Event $event): bool
    {
        return $this->access->allows($user, $event, Permissions::EVENT_MEMBERS_VIEW);
    }

    public function manageMembers(User $user, Event $event): bool
    {
        return $this->access->allows($user, $event, Permissions::EVENT_MEMBERS_MANAGE);
    }

    public function viewWallets(User $user, Event $event): bool
    {
        return $this->access->allows($user, $event, Permissions::EVENT_WALLETS_VIEW);
    }

    public function manageWallets(User $user, Event $event): bool
    {
        return $this->access->allows($user, $event, Permissions::EVENT_WALLETS_MANAGE);
    }

    public function topupWallets(User $user, Event $event): bool
    {
        return $this->access->allows($user, $event, Permissions::EVENT_WALLETS_TOPUP);
    }

    public function createSales(User $user, Event $event): bool
    {
        return $this->access->allows($user, $event, Permissions::EVENT_SALES_CREATE);
    }

    public function createRefunds(User $user, Event $event): bool
    {
        return $this->access->allows($user, $event, Permissions::EVENT_REFUNDS_CREATE);
    }

    public function viewFinance(User $user, Event $event): bool
    {
        return $this->access->allows($user, $event, Permissions::EVENT_FINANCE_VIEW);
    }

    public function viewCatalog(User $user, Event $event): bool
    {
        return $this->access->allows($user, $event, Permissions::EVENT_CATALOG_VIEW);
    }

    public function manageCatalog(User $user, Event $event): bool
    {
        return $this->access->allows($user, $event, Permissions::EVENT_CATALOG_MANAGE);
    }

    public function managePos(User $user, Event $event): bool
    {
        return $this->access->allows($user, $event, Permissions::EVENT_POS_MANAGE);
    }

    public function viewSales(User $user, Event $event): bool
    {
        return $this->access->allows($user, $event, Permissions::EVENT_SALES_VIEW);
    }

    public function voidSales(User $user, Event $event): bool
    {
        return $this->access->allows($user, $event, Permissions::EVENT_SALES_VOID);
    }

    public function manageContent(User $user, Event $event): bool
    {
        return $this->access->allows($user, $event, Permissions::EVENT_CONTENT_MANAGE);
    }
}
