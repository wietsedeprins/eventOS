<?php

declare(strict_types=1);

namespace EventOS\Modules\Events\Http\Requests;

use EventOS\Modules\Events\Models\Event;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Foundation\Http\FormRequest;

final class UpdateEventRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var Event $event */
        $event = $this->route('event');

        if (! $this->user()->can('update', $event)) {
            return false;
        }

        // A locked event is refused before any input validation.
        if (! $event->status->isEditable()) {
            throw new DomainRuleViolation('event_locked', "Een evenement met status '{$event->status->value}' kan niet meer gewijzigd worden.");
        }

        return true;
    }

    public function rules(): array
    {
        /** @var Event $event */
        $event = $this->route('event');
        $rules = EventRules::rules(creating: false, ignoreId: $event->id);

        // Partial updates must still respect starts_at <= ends_at against the stored values.
        $rules['ends_at'] = ['sometimes', 'date', 'after_or_equal:'.($this->input('starts_at') ?? $event->starts_at->toIso8601String())];
        $rules['starts_at'] = ['sometimes', 'date', 'before_or_equal:'.($this->input('ends_at') ?? $event->ends_at->toIso8601String())];

        return $rules;
    }
}
