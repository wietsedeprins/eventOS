<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Http\Controllers;

use EventOS\Modules\Audit\AuditLogger;
use EventOS\Modules\Events\Models\Event;
use EventOS\Modules\Experience\Models\EventExperience;
use EventOS\Modules\Identity\Models\User;
use Illuminate\Http\Request;

/** Shared plumbing of the organizer content controllers. */
abstract class ExperienceController
{
    public function __construct(protected readonly AuditLogger $audit) {}

    protected function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }

    protected function settings(Event $event): EventExperience
    {
        return EventExperience::for($event);
    }

    /**
     * Find a content item of this event by uuid (404 otherwise, also across tenants).
     *
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  class-string<T>  $model
     * @return T
     */
    protected function find(string $model, Event $event, string $uuid)
    {
        return $model::query()->where('event_id', $event->id)->where('uuid', $uuid)->firstOrFail();
    }
}
