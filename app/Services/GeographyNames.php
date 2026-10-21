<?php

declare(strict_types=1);

namespace App\Services;

/**
 * Name rules shared by the geography merge migration, the legacy importer and
 * the admin forms: duplicates are detected on a normalized name, and known
 * legacy mistakes (typos, Kazakh regions filed under Uzbekistan) are fixed.
 */
final class GeographyNames
{
    /** @var array<string, string> */
    public const TYPOS = [
        'Namangan viloyatii' => 'Namangan viloyati',
        'Buxoro viloyat' => 'Buxoro viloyati',
        'Qashqadaryo viloyat' => 'Qashqadaryo viloyati',
    ];

    /** Kazakh regions that the legacy Uzbek database stored with country UZ. */
    public const KAZAKH_REGION_PREFIXES = ['Абайская область', 'Акмолинская область'];

    /** Comparison key: case, spacing and apostrophe variants are ignored. */
    public static function key(string $name): string
    {
        $name = preg_replace('/\s+/u', ' ', trim($name)) ?? $name;
        $name = preg_replace("/[‘’ʻʼ`´']/u", "'", $name) ?? $name;

        return mb_strtolower($name);
    }

    /** Trims, collapses spaces and fixes known typos. */
    public static function clean(string $name): string
    {
        $name = preg_replace('/\s+/u', ' ', trim($name)) ?? trim($name);

        return self::TYPOS[$name] ?? $name;
    }

    /** The country a region belongs to, correcting known misfiled regions. */
    public static function regionCountry(string $country, string $name): string
    {
        foreach (self::KAZAKH_REGION_PREFIXES as $prefix) {
            if (str_starts_with(self::clean($name), $prefix)) {
                return 'KZ';
            }
        }

        return $country;
    }
}
