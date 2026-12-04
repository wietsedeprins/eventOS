<?php

declare(strict_types=1);

namespace EventOS\Modules\Events\Http\Requests;

use EventOS\Modules\Events\Models\Event;
use Illuminate\Foundation\Http\FormRequest;

final class StoreEventRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()->can('create', [Event::class, $this->route('organization')]);
    }

    public function rules(): array
    {
        return EventRules::rules(creating: true);
    }
}
