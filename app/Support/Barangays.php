<?php

namespace App\Support;

/**
 * Barangays of Alangalang, Leyte offered as a tournament's primary venue
 * (S4.11). The 54 names are exactly as provided by the project owner.
 *
 * A primary venue is optional. Tournaments saved before this list existed
 * may hold a free-text venue; it is kept as-is (see allowedVenues()).
 */
class Barangays
{
    public const MUNICIPALITY = 'Alangalang, Leyte';

    public const ALL = [
        'ASLUM',
        'ASTORGA',
        'BATO',
        'BINONGTOAN',
        'BINOTONG',
        'BORSETH',
        'BOBONON',
        'BUENAVISTA',
        'BUGHO',
        'BURI',
        'CABADSAN',
        'CALAASAN',
        'CAMBAHANON',
        'CAMBULAO',
        'CANVERTUDES',
        'CAPIZ',
        'CAVITE',
        'COGON',
        'DAPDAP',
        'DIVISORIA',
        'EKIRAN',
        'HINAPOLON',
        'HUBANG',
        'HUPIT',
        'LANGIT',
        'LINGAYON',
        'LOURDES',
        'LUKAY',
        'MAGSAYSAY',
        'MUDBURON',
        'P. BARRANTES',
        'PEÑALOSA',
        'PEPITA',
        'SALVACION FARM',
        'SAN ANTONIO FARM',
        'SAN DIEGO',
        'SAN FRANCISCO EAST',
        'SAN FRANCISCO WEST',
        'SAN ISIDRO',
        'SAN PEDRO',
        'SANTIAGO',
        'SANTOL',
        'SAN VICENTE',
        'TABANGOHAY',
        'TOMBO',
        'VETERANOS',
        'BLUMENTRITT',
        'HOLY CHILD I',
        'HOLY CHILD II',
        'MILAGROSA',
        'SALVACION POB.',
        'SAN ANTONIO POB',
        'SAN ROQUE',
        'STO. NIÑO',
    ];

    public static function isBarangay(?string $venue): bool
    {
        return $venue !== null && in_array($venue, self::ALL, true);
    }

    /**
     * Venues a save may store: any barangay, plus the tournament's current
     * (legacy) venue unchanged, so editing never forces it to be erased.
     *
     * @return array<int, string>
     */
    public static function allowedVenues(?string $currentVenue = null): array
    {
        return filled($currentVenue) && !self::isBarangay($currentVenue)
            ? [...self::ALL, $currentVenue]
            : self::ALL;
    }

    /**
     * Display text: "BATO, Alangalang, Leyte" for a barangay; legacy
     * free-text venues are shown as stored.
     */
    public static function display(?string $venue): ?string
    {
        if (blank($venue)) {
            return null;
        }

        return self::isBarangay($venue) ? $venue . ', ' . self::MUNICIPALITY : $venue;
    }

    /**
     * Map/directions query: a bare barangay name is qualified with the
     * municipality so the map finds the right place.
     */
    public static function mapQuery(?string $venue): ?string
    {
        if (blank($venue)) {
            return null;
        }

        return self::isBarangay($venue)
            ? 'Barangay ' . $venue . ', ' . self::MUNICIPALITY . ', Philippines'
            : $venue;
    }
}
