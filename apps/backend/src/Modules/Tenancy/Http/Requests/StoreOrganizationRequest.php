<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Http\Requests;

use EventOS\Modules\Platform\PlatformSettings;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use Illuminate\Foundation\Http\FormRequest;

final class StoreOrganizationRequest extends FormRequest
{
    /** Self-service organizations can be switched off in the platform settings. */
    public function authorize(): bool
    {
        if (! app(PlatformSettings::class)->get('allow_organization_creation')) {
            throw new DomainRuleViolation('organization_creation_disabled', 'Organisaties kunnen momenteel enkel door het platform aangemaakt worden.', 403);
        }

        return true;
    }

    public function rules(): array
    {
        return OrganizationRules::rules(creating: true);
    }
}
