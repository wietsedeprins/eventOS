<?php

declare(strict_types=1);

namespace EventOS\Modules\Experience\Support;

use EventOS\Modules\Events\Models\Event;
use EventOS\Shared\Exceptions\DomainRuleViolation;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Stores an image for visitor content (event logo, artist photo) the same safe way as the
 * organization logo: PNG/JPEG/WebP only, decoded and re-encoded with GD (drops metadata and
 * hidden payloads), scaled down, unguessable name under the tenant's folder.
 */
final class ExperienceImage
{
    public const DISK = 'public';

    public const MAX_SOURCE_PIXELS = 25_000_000;

    public static function store(Event $event, UploadedFile $file, string $kind, int $maxEdge): string
    {
        $info = @getimagesize($file->getRealPath());
        if ($info === false || ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) {
            throw new DomainRuleViolation('invalid_image', 'De afbeelding moet een PNG-, JPG- of WebP-bestand zijn.', 422);
        }
        [$width, $height] = $info;
        if ($width < 16 || $height < 16 || $width * $height > self::MAX_SOURCE_PIXELS) {
            throw new DomainRuleViolation('invalid_image', 'De afmetingen van de afbeelding zijn niet toegelaten.', 422);
        }
        $source = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));
        if (! $source instanceof GdImage) {
            throw new DomainRuleViolation('invalid_image', 'De afbeelding kon niet gelezen worden.', 422);
        }

        $scale = min(1, $maxEdge / max($width, $height));
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));
        $target = imagecreatetruecolor($w, $h);
        imagealphablending($target, false);
        imagesavealpha($target, true);
        imagefill($target, 0, 0, imagecolorallocatealpha($target, 0, 0, 0, 127));
        imagecopyresampled($target, $source, 0, 0, 0, 0, $w, $h, $width, $height);

        ob_start();
        $opaque = $info[2] === IMAGETYPE_JPEG;
        $opaque ? imagejpeg($target, null, 85) : imagepng($target, null, 9);
        $bytes = (string) ob_get_clean();
        imagedestroy($source);
        imagedestroy($target);

        $organizationUuid = $event->organization()->value('uuid');
        $path = "tenants/{$organizationUuid}/events/{$event->uuid}/{$kind}-".Str::lower(Str::random(32)).($opaque ? '.jpg' : '.png');
        Storage::disk(self::DISK)->put($path, $bytes, ['visibility' => 'public']);

        return $path;
    }

    public static function delete(?string $path): void
    {
        if ($path !== null) {
            Storage::disk(self::DISK)->delete($path);
        }
    }
}
