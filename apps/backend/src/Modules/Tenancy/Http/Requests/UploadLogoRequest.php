<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Gate;

final class UploadLogoRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Gate::allows('update', $this->route('organization'));
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        // The real check is done by decoding the image (StoreOrganizationLogo); this is a first filter.
        return ['logo' => ['required', 'file', 'max:2048', 'mimes:png,jpg,jpeg,webp', 'mimetypes:image/png,image/jpeg,image/webp']];
    }
}
