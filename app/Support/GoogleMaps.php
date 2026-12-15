<?php

namespace App\Support;

/**
 * Builds Google Maps URLs for a free-text venue.
 *
 * Only the Maps Embed API (iframe) and plain maps links are used — no
 * JavaScript API, Places, or geocoding.
 */
class GoogleMaps
{
    /**
     * Placeholder venue values that should not be shown on a map.
     */
    private const PLACEHOLDERS = ['tba', 'tbd', 'to be announced', 'n/a', 'na', 'none'];

    /**
     * Return a cleaned venue string, or null when it is empty or a placeholder.
     */
    public static function usableVenue(?string $venue): ?string
    {
        $venue = trim(preg_replace('/\s+/', ' ', (string) $venue));

        if ($venue === '' || in_array(strtolower($venue), self::PLACEHOLDERS, true)) {
            return null;
        }

        return $venue;
    }

    /**
     * The configured Embed API key, or null when not configured.
     */
    public static function embedKey(): ?string
    {
        $key = config('services.google_maps.embed_key');

        return is_string($key) && trim($key) !== '' ? trim($key) : null;
    }

    /**
     * Embed iframe URL for the venue, or null when no key or usable venue.
     */
    public static function embedUrl(?string $venue): ?string
    {
        $venue = self::usableVenue($venue);
        $key = self::embedKey();

        if ($venue === null || $key === null) {
            return null;
        }

        return 'https://www.google.com/maps/embed/v1/place?'.http_build_query([
            'key' => $key,
            'q' => $venue,
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * Whether both values are numeric and within latitude/longitude ranges.
     */
    public static function validCoordinates(mixed $latitude, mixed $longitude): bool
    {
        return is_numeric($latitude)
            && is_numeric($longitude)
            && (float) $latitude >= -90 && (float) $latitude <= 90
            && (float) $longitude >= -180 && (float) $longitude <= 180;
    }

    public const SHORT_LINK_ERROR = 'Short maps.app.goo.gl links cannot be read. Open the link, then copy the full URL from the browser\'s address bar, or long-press the court in Google Maps and copy the coordinates.';

    public const PIN_ERROR = 'Could not read a location from the map pin. Paste a Google Maps link that contains the coordinates, or type them as "latitude, longitude" (for example 11.2041, 124.8504).';

    /**
     * Coordinates from a pasted map pin: "lat, lng", or a Google Maps URL
     * with !3dLAT!4dLNG (exact place pin), @lat,lng, ?q=/query=/ll=/
     * destination=lat,lng, or /search/ or /place/ lat,lng. Null when none can
     * be read or they are out of range. Short links are not fetched.
     *
     * @return array{0: float, 1: float}|null
     */
    public static function parsePin(?string $input): ?array
    {
        $input = trim((string) $input);

        if ($input === '') {
            return null;
        }

        $number = '(-?\d{1,3}(?:\.\d+)?)';
        $decoded = urldecode($input);
        $patterns = [
            '/^'.$number.'\s*,\s*'.$number.'$/',
            '/!3d'.$number.'!4d'.$number.'/',
            '/[?&](?:q|query|ll|destination|center|daddr)=(?:loc:)?'.$number.'\s*,\s*'.$number.'/',
            '/\/(?:search|place|dir\/[^\/]*)\/'.$number.'\s*,\s*\+?'.$number.'/',
            '/@'.$number.','.$number.'/',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $decoded, $match) && self::validCoordinates($match[1], $match[2])) {
                return [(float) $match[1], (float) $match[2]];
            }
        }

        return null;
    }

    public static function isShortLink(?string $input): bool
    {
        return (bool) preg_match('#^(https?://)?(maps\.app\.goo\.gl|goo\.gl/maps)/#i', trim((string) $input));
    }

    /**
     * Plain decimal string for a coordinate (max 7 places, no trailing zeros,
     * never scientific notation).
     */
    public static function formatCoordinate(float $value): string
    {
        $formatted = rtrim(rtrim(number_format($value, 7, '.', ''), '0'), '.');

        return $formatted === '-0' ? '0' : $formatted;
    }

    /**
     * Google Maps directions link to exact coordinates (no API key needed),
     * e.g. https://www.google.com/maps/dir/?api=1&destination=14.5995,120.9842
     */
    public static function coordinateDirectionsUrl(mixed $latitude, mixed $longitude): ?string
    {
        if (! self::validCoordinates($latitude, $longitude)) {
            return null;
        }

        return 'https://www.google.com/maps/dir/?api=1&destination='
            .self::formatCoordinate((float) $latitude).','
            .self::formatCoordinate((float) $longitude);
    }

    /**
     * Google Maps directions link (no API key needed): to the exact
     * coordinates when valid, otherwise to the venue text, otherwise null.
     * Opened in a new tab, it starts the Google Maps app on phones.
     */
    public static function directionsUrl(?string $venue, mixed $latitude = null, mixed $longitude = null): ?string
    {
        if ($coordinates = self::coordinateDirectionsUrl($latitude, $longitude)) {
            return $coordinates;
        }

        $venue = self::usableVenue($venue);

        if ($venue === null) {
            return null;
        }

        return 'https://www.google.com/maps/dir/?'.http_build_query([
            'api' => 1,
            'destination' => $venue,
        ], '', '&', PHP_QUERY_RFC3986);
    }
}
