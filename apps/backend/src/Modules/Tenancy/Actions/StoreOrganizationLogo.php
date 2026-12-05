<?php

declare(strict_types=1);

namespace EventOS\Modules\Tenancy\Actions;

use EventOS\Modules\Tenancy\Models\Branding;
use EventOS\Modules\Tenancy\Models\Organization;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Stores an organization logo safely:
 *  - only PNG, JPEG and WebP (never SVG: it can carry script),
 *  - decoded and re-encoded with GD, which drops metadata and any payload hidden in the file,
 *  - scaled down to at most MAX_EDGE pixels,
 *  - written under tenants/{organization uuid}/ with an unguessable name (also a cache-buster).
 */
final class StoreOrganizationLogo
{
    public const MAX_EDGE = 512;

    public const MAX_SOURCE_PIXELS = 25_000_000;

    public function handle(Organization $organization, Branding $branding, UploadedFile $file): string
    {
        $info = @getimagesize($file->getRealPath());

        if ($info === false || ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) {
            throw new DomainRuleViolation('invalid_image', 'Het logo moet een PNG-, JPG- of WebP-afbeelding zijn.', 422);
        }

        [$width, $height] = $info;

        if ($width < 16 || $height < 16 || $width * $height > self::MAX_SOURCE_PIXELS) {
            throw new DomainRuleViolation('invalid_image', 'De afmetingen van het logo zijn niet toegelaten.', 422);
        }

        $source = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));

        if (! $source instanceof GdImage) {
            throw new DomainRuleViolation('invalid_image', 'De afbeelding kon niet gelezen worden.', 422);
        }

        $scale = min(1, self::MAX_EDGE / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        $target = imagecreatetruecolor($targetWidth, $targetHeight);
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagefill($target, 0, 0, imagecolorallocatealpha($target, 0, 0, 0, 127));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        ob_start();
        imagepng($target, null, 9);
        $png = (string) ob_get_clean();
        imagedestroy($source);
        imagedestroy($target);

        $path = "tenants/{$organization->uuid}/branding/logo-".Str::lower(Str::random(32)).'.png';
        $disk = Storage::disk(Branding::LOGO_DISK);
        $disk->put($path, $png, ['visibility' => 'public']);

        $previous = $branding->logo_path;
        $branding->forceFill(['logo_path' => $path, 'logo_updated_at' => now()])->save();

        if ($previous !== null && $previous !== $path) {
            $disk->delete($previous);
        }

        return $path;
    }
}
