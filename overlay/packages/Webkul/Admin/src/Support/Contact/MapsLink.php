<?php

namespace Webkul\Admin\Support\Contact;

/**
 * "Open in Maps" links for one place, by its saved coordinates (the address
 * text only when there are none). Used by partials/maps-button.blade.php:
 *
 *   geo     Android: the phone's own "Open with" chooser (Google Maps, Waze, ...)
 *   apple   iPhone menu: Apple Maps
 *   google  iPhone menu + computers: Google Maps (app if installed, else the web)
 *   waze    iPhone menu: Waze (app if installed, else the web)
 *
 * All of them only show the place as a pin; navigation is started by hand.
 */
final class MapsLink
{
    /** @return array{geo: string, apple: string, google: string, waze: string, exact: bool}|null  null when there is nothing to go to */
    public static function for(mixed $lat, mixed $lon, ?string $address = null, ?string $label = null): ?array
    {
        $address = trim((string) $address);
        $label = trim(preg_replace('/[()]/', '', (string) $label)) ?: $address;

        if (is_numeric($lat) && is_numeric($lon) && ((float) $lat !== 0.0 || (float) $lon !== 0.0)) {
            $point = sprintf('%.6F,%.6F', (float) $lat, (float) $lon);

            return [
                'geo' => "geo:{$point}?q={$point}".($label !== '' ? '('.rawurlencode($label).')' : ''),
                'apple' => "https://maps.apple.com/?ll={$point}&q=".rawurlencode($label !== '' ? $label : $point),
                'google' => "https://www.google.com/maps/search/?api=1&query={$point}",
                'waze' => "https://waze.com/ul?ll={$point}",
                'exact' => true,
            ];
        }

        if ($address === '') {
            return null;
        }

        return self::search($address, false);
    }

    /**
     * An area, not a point: a ZIP code (e.g. "77494, USA"). Google Maps
     * outlines a searched ZIP code in red; Apple Maps shows the area.
     */
    public static function area(string $area): ?array
    {
        $area = trim($area);

        return $area === '' ? null : self::search($area, false) + ['area' => true];
    }

    private static function search(string $text, bool $exact): array
    {
        $query = rawurlencode($text);

        return [
            'geo' => "geo:0,0?q={$query}",
            'apple' => "https://maps.apple.com/?q={$query}",
            'google' => "https://www.google.com/maps/search/?api=1&query={$query}",
            'waze' => "https://waze.com/ul?q={$query}",
            'exact' => $exact,
        ];
    }
}
