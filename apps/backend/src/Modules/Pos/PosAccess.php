<?php

declare(strict_types=1);

namespace EventOS\Modules\Pos;

use EventOS\Modules\Events\Authorization\EventAccess;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Identity\Authorization\Permissions;
use EventOS\Modules\Identity\Models\User;
use EventOS\Modules\Pos\Models\Terminal;
use EventOS\Modules\Pos\Models\TerminalAssignment;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who may work a terminal.
 *
 *  - event.pos.manage: every terminal of the event (supervisors, event managers);
 *  - otherwise event.sales.create AND an active assignment to the terminal itself or to its
 *    point of sale (terminal_id null). Staff therefore only see and use the terminals they
 *    were given, and nothing else of the event's POS setup.
 */
final class PosAccess
{
    public function __construct(private readonly EventAccess $events) {}

    public function canUseTerminal(User $user, Terminal $terminal, string $permission = Permissions::EVENT_SALES_CREATE): bool
    {
        /** @var Event $event */
        $event = Event::query()->findOrFail($terminal->event_id);
        if ($this->events->allows($user, $event, Permissions::EVENT_POS_MANAGE)) {
            return true;
        }
        if (! $this->events->allows($user, $event, $permission)) {
            return false;
        }

        return TerminalAssignment::query()
            ->where('user_id', $user->id)
            ->where('point_of_sale_id', $terminal->point_of_sale_id)
            ->whereNull('revoked_at')
            ->where(fn (Builder $q) => $q->whereNull('terminal_id')->orWhere('terminal_id', $terminal->id))
            ->exists();
    }

    /**
     * Would another member be allowed to work the terminal? Evaluated from the database (not the
     * request's tenant membership): used for the staff list in the local server's signed config
     * and to verify the cashier of a synced offline sale.
     */
    public function memberMayUseTerminal(User $user, Terminal $terminal): bool
    {
        /** @var Event $event */
        $event = Event::query()->findOrFail($terminal->event_id);
        if ($this->events->memberHolds($user, $event, Permissions::EVENT_POS_MANAGE)) {
            return true;
        }
        if (! $this->events->memberHolds($user, $event, Permissions::EVENT_SALES_CREATE)) {
            return false;
        }

        return TerminalAssignment::query()
            ->where('user_id', $user->id)
            ->where('point_of_sale_id', $terminal->point_of_sale_id)
            ->whereNull('revoked_at')
            ->where(fn (Builder $q) => $q->whereNull('terminal_id')->orWhere('terminal_id', $terminal->id))
            ->exists();
    }

    /** @return Builder<Terminal> Terminals of the event the user may sell on. */
    public function terminalsFor(User $user, Event $event): Builder
    {
        $query = Terminal::query()->where('event_id', $event->id);
        if ($this->events->allows($user, $event, Permissions::EVENT_POS_MANAGE)) {
            return $query;
        }
        if (! $this->events->allows($user, $event, Permissions::EVENT_SALES_CREATE)) {
            return $query->whereRaw('1 = 0');
        }

        $assignments = TerminalAssignment::query()->where('user_id', $user->id)->where('event_id', $event->id)->whereNull('revoked_at');

        return $query->where(fn (Builder $q) => $q
            ->whereIn('id', (clone $assignments)->whereNotNull('terminal_id')->select('terminal_id'))
            ->orWhereIn('point_of_sale_id', (clone $assignments)->whereNull('terminal_id')->select('point_of_sale_id')));
    }
}
