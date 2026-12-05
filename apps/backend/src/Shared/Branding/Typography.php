<?php

declare(strict_types=1);

namespace EventOS\Shared\Branding;

/**
 * The fonts a customer can choose. A curated list, never a free font name or URL: the fonts
 * are self-hosted by the portal (@fontsource, no third-party requests) and bundled into a
 * branded app at build time (docs/WHITE-LABEL.md §3). "system" uses the device's own font.
 */
final class Typography
{
    public const DEFAULT = 'system';

    /** @return array<string, array{name: string, css: string, category: string}> */
    public static function fonts(): array
    {
        return [
            'system' => ['name' => 'Systeemlettertype', 'css' => 'ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif', 'category' => 'sans-serif'],
            'inter' => ['name' => 'Inter', 'css' => '"Inter", ui-sans-serif, system-ui, sans-serif', 'category' => 'sans-serif'],
            'roboto' => ['name' => 'Roboto', 'css' => '"Roboto", ui-sans-serif, system-ui, sans-serif', 'category' => 'sans-serif'],
            'open_sans' => ['name' => 'Open Sans', 'css' => '"Open Sans", ui-sans-serif, system-ui, sans-serif', 'category' => 'sans-serif'],
            'lato' => ['name' => 'Lato', 'css' => '"Lato", ui-sans-serif, system-ui, sans-serif', 'category' => 'sans-serif'],
            'montserrat' => ['name' => 'Montserrat', 'css' => '"Montserrat", ui-sans-serif, system-ui, sans-serif', 'category' => 'sans-serif'],
            'poppins' => ['name' => 'Poppins', 'css' => '"Poppins", ui-sans-serif, system-ui, sans-serif', 'category' => 'sans-serif'],
            'merriweather' => ['name' => 'Merriweather', 'css' => '"Merriweather", ui-serif, Georgia, serif', 'category' => 'serif'],
            'playfair_display' => ['name' => 'Playfair Display', 'css' => '"Playfair Display", ui-serif, Georgia, serif', 'category' => 'serif'],
        ];
    }

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::fonts());
    }

    /** @return array{font_family: string, heading_font_family: string, body_css: string, heading_css: string} */
    public static function present(?string $body, ?string $heading): array
    {
        $fonts = self::fonts();
        $body = isset($fonts[$body ?? '']) ? $body : self::DEFAULT;
        $heading = isset($fonts[$heading ?? '']) ? $heading : $body;

        return [
            'font_family' => $body,
            'heading_font_family' => $heading,
            'body_css' => $fonts[$body]['css'],
            'heading_css' => $fonts[$heading]['css'],
        ];
    }
}
