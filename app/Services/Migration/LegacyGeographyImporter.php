<?php

declare(strict_types=1);

namespace App\Services\Migration;

use App\Services\GeographyNames;
use Illuminate\Support\Facades\DB;

/**
 * Imports regions (viloyat) and districts (tuman) from both legacy databases.
 * Both databases hold the same geography, so rows are matched by legacy id and
 * then by normalized name (also against the original legacy name of an
 * already imported row, so administrator renames are kept): re-importing never
 * creates duplicates and never overwrites administrator changes.
 */
final class LegacyGeographyImporter
{
    private const SOURCES = ['legacy_uz', 'legacy_kz'];

    /** @var array<string, array<int, object>> */
    private array $viloyats = [];

    /** @var array<string, array<int, object>> */
    private array $tumans = [];

    /** @return array{regions:int, districts:int, skipped:array<string>} */
    public function run(): array
    {
        $report = ['regions' => 0, 'districts' => 0, 'skipped' => []];
        foreach (self::SOURCES as $source) {
            $this->viloyats[$source] = DB::connection($source)->table('viloyat')->orderBy('id')->get()->keyBy('id')->all();
            $this->tumans[$source] = DB::connection($source)->table('tuman')->orderBy('id')->get()->keyBy('id')->all();
        }

        /** @var array<string, array{id: int, country: string, legacy_country: string}> $regions */
        $regions = [];
        foreach (self::SOURCES as $source) {
            foreach ($this->viloyats[$source] as $row) {
                $legacyCountry = strtoupper(trim((string) $row->country));
                if (! in_array($legacyCountry, ['UZ', 'KZ'], true)) {
                    $report['skipped'][] = "$source:viloyat:$row->id invalid country";

                    continue;
                }
                $name = GeographyNames::clean((string) $row->name);
                $country = GeographyNames::regionCountry($legacyCountry, $name);
                $regionId = $this->existingRegion($source, (int) $row->id, $country, $name);
                if ($regionId === null) {
                    $regionId = DB::table('regions')->insertGetId(['country' => $country, 'name' => $name, 'legacy_source' => $source, 'legacy_id' => $row->id, 'created_at' => now(), 'updated_at' => now()]);
                    $report['regions']++;
                }
                $regions[$source.':'.$row->id] = ['id' => $regionId, 'country' => (string) DB::table('regions')->where('id', $regionId)->value('country'), 'legacy_country' => $legacyCountry];
            }
        }

        foreach (self::SOURCES as $source) {
            foreach ($this->tumans[$source] as $row) {
                $legacyCountry = strtoupper(trim((string) $row->country));
                $region = $regions[$source.':'.$row->viloyat] ?? null;
                if ($region === null || $region['legacy_country'] !== $legacyCountry) {
                    $report['skipped'][] = "$source:tuman:$row->id invalid region or country";

                    continue;
                }
                $name = GeographyNames::clean((string) $row->name);
                if ($this->existingDistrict($source, (int) $row->id, $region['id'], $name) === null) {
                    DB::table('districts')->insert(['country' => $region['country'], 'region_id' => $region['id'], 'name' => $name, 'legacy_source' => $source, 'legacy_id' => $row->id, 'created_at' => now(), 'updated_at' => now()]);
                    $report['districts']++;
                }
            }
        }

        return $report;
    }

    private function existingRegion(string $source, int $legacyId, string $country, string $name): ?int
    {
        $imported = DB::table('regions')->where('legacy_source', $source)->where('legacy_id', $legacyId)->value('id');
        if ($imported !== null) {
            return (int) $imported;
        }
        foreach (DB::table('regions')->where('country', $country)->orderBy('id')->get(['id', 'name', 'legacy_source', 'legacy_id']) as $region) {
            if ($this->sameName($name, $region->name, $this->viloyats[(string) $region->legacy_source][(int) $region->legacy_id]->name ?? null)) {
                return (int) $region->id;
            }
        }

        return null;
    }

    private function existingDistrict(string $source, int $legacyId, int $regionId, string $name): ?int
    {
        $imported = DB::table('districts')->where('legacy_source', $source)->where('legacy_id', $legacyId)->value('id');
        if ($imported !== null) {
            return (int) $imported;
        }
        foreach (DB::table('districts')->where('region_id', $regionId)->orderBy('id')->get(['id', 'name', 'legacy_source', 'legacy_id']) as $district) {
            if ($this->sameName($name, $district->name, $this->tumans[(string) $district->legacy_source][(int) $district->legacy_id]->name ?? null)) {
                return (int) $district->id;
            }
        }

        return null;
    }

    /** Matches the current name or, for imported rows, the name they were imported with. */
    private function sameName(string $name, string $current, ?string $original): bool
    {
        $key = GeographyNames::key($name);

        return GeographyNames::key($current) === $key || ($original !== null && GeographyNames::key(GeographyNames::clean($original)) === $key);
    }
}
