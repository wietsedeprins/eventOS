<?php

declare(strict_types=1);

namespace EventOS\Shared\Media;

use EventOS\Shared\Exceptions\DomainRuleViolation;
use GdImage;
use Illuminate\Http\UploadedFile;

/**
 * Decodes an uploaded image and re-encodes it with GD: PNG, JPEG and WebP only (never SVG,
 * which can carry script), metadata and hidden payloads are dropped, the size is bounded.
 */
final class SafeImage
{
    public const MAX_SOURCE_PIXELS = 25_000_000;

    /**
     * @param  int  $maxEdge  longest side of the result
     * @param  int|null  $squareMin  require a square image of at least this many pixels (app icons)
     * @param  string|null  $flatten  #RRGGBB: paint transparency on this colour (store icons may not be transparent)
     * @return string PNG bytes
     */
    public static function png(UploadedFile $file, int $maxEdge, ?int $squareMin = null, ?string $flatten = null): string
    {
        $info = @getimagesize($file->getRealPath());

        if ($info === false || ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true)) {
            throw new DomainRuleViolation('invalid_image', 'De afbeelding moet een PNG-, JPG- of WebP-bestand zijn.', 422);
        }

        [$width, $height] = $info;

        if ($width < 16 || $height < 16 || $width * $height > self::MAX_SOURCE_PIXELS) {
            throw new DomainRuleViolation('invalid_image', 'De afmetingen van de afbeelding zijn niet toegelaten.', 422);
        }

        if ($squareMin !== null && ($width !== $height || $width < $squareMin)) {
            throw new DomainRuleViolation('invalid_image', "Een app-icoon moet vierkant zijn en minstens {$squareMin} × {$squareMin} pixels.", 422);
        }

        $source = @imagecreatefromstring((string) file_get_contents($file->getRealPath()));

        if (! $source instanceof GdImage) {
            throw new DomainRuleViolation('invalid_image', 'De afbeelding kon niet gelezen worden.', 422);
        }

        $scale = min(1, $maxEdge / max($width, $height));
        $w = max(1, (int) round($width * $scale));
        $h = max(1, (int) round($height * $scale));

        $target = imagecreatetruecolor($w, $h);
        if ($flatten !== null) {
            [$r, $g, $b] = sscanf($flatten, '#%02x%02x%02x');
            imagefill($target, 0, 0, imagecolorallocate($target, (int) $r, (int) $g, (int) $b));
            imagealphablending($target, true);
        } else {
            imagealphablending($target, false);
            imagesavealpha($target, true);
            imagefill($target, 0, 0, imagecolorallocatealpha($target, 0, 0, 0, 127));
        }
        imagecopyresampled($target, $source, 0, 0, 0, 0, $w, $h, $width, $height);

        ob_start();
        imagepng($target, null, 9);
        $png = (string) ob_get_clean();
        imagedestroy($source);
        imagedestroy($target);

        return $png;
    }
}
