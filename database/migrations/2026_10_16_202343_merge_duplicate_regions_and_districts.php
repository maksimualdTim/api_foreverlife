<?php

use App\Services\GeographyNames;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The legacy import loaded every region twice (once per legacy database) and
 * filed two Kazakh regions under Uzbekistan. This merges duplicates by
 * (country, normalized name) and districts by (region, normalized name),
 * re-pointing every foreign key to the surviving (oldest) row, then adds
 * case-insensitive unique indexes so duplicates cannot come back.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE districts DROP CONSTRAINT IF EXISTS districts_region_id_country_foreign');

        foreach (DB::table('regions')->orderBy('id')->get() as $region) {
            $name = GeographyNames::clean($region->name);
            $country = GeographyNames::regionCountry($region->country, $name);
            if ($name !== $region->name || $country !== $region->country) {
                DB::table('regions')->where('id', $region->id)->update(['name' => $name, 'country' => $country]);
            }
            DB::table('districts')->where('region_id', $region->id)->where('country', '!=', $country)->update(['country' => $country]);
        }
        foreach (DB::table('districts')->orderBy('id')->get(['id', 'name']) as $district) {
            $name = GeographyNames::clean($district->name);
            if ($name !== $district->name) {
                DB::table('districts')->where('id', $district->id)->update(['name' => $name]);
            }
        }

        $this->merge('regions', DB::table('regions')->orderBy('id')->get()->groupBy(fn (object $region): string => $region->country.'|'.GeographyNames::key($region->name)),
            fn (int $survivor, array $duplicates) => DB::table('districts')->whereIn('region_id', $duplicates)->update(['region_id' => $survivor]));
        $this->merge('districts', DB::table('districts')->orderBy('id')->get()->groupBy(fn (object $district): string => $district->region_id.'|'.GeographyNames::key($district->name)));

        DB::statement('ALTER TABLE districts ADD CONSTRAINT districts_region_id_country_foreign FOREIGN KEY (region_id, country) REFERENCES regions (id, country) ON DELETE RESTRICT');
        DB::statement('CREATE UNIQUE INDEX regions_country_name_unique ON regions (country, lower(name))');
        DB::statement('CREATE UNIQUE INDEX districts_region_id_name_unique ON districts (region_id, lower(name))');
    }

    /** Only the indexes are dropped: merged rows cannot be split again. */
    public function down(): void
    {
        DB::statement('DROP INDEX IF EXISTS regions_country_name_unique');
        DB::statement('DROP INDEX IF EXISTS districts_region_id_name_unique');
    }

    /**
     * @param  Collection<string, Collection<int, object>>  $groups
     * @param  (callable(int, list<int>): mixed)|null  $beforeDelete
     */
    private function merge(string $table, Collection $groups, ?callable $beforeDelete = null): void
    {
        $references = $this->singleColumnReferences($table);
        foreach ($groups as $rows) {
            if ($rows->count() < 2) {
                continue;
            }
            $survivor = (int) $rows->first()->id;
            $duplicates = $rows->skip(1)->map(fn (object $row): int => (int) $row->id)->values()->all();
            if ($beforeDelete !== null) {
                $beforeDelete($survivor, $duplicates);
            }
            foreach ($references as [$referencingTable, $column]) {
                DB::table($referencingTable)->whereIn($column, $duplicates)->update([$column => $survivor]);
            }
            DB::table($table)->whereIn('id', $duplicates)->delete();
        }
    }

    /** @return list<array{0: string, 1: string}> Every table.column holding a plain foreign key to $table. */
    private function singleColumnReferences(string $table): array
    {
        return array_map(fn (object $row): array => [$row->table_name, $row->column_name], DB::select(
            "SELECT referencing.relname AS table_name, attribute.attname AS column_name
               FROM pg_constraint foreign_key
               JOIN pg_class referencing ON referencing.oid = foreign_key.conrelid
               JOIN pg_attribute attribute ON attribute.attrelid = foreign_key.conrelid AND attribute.attnum = foreign_key.conkey[1]
              WHERE foreign_key.contype = 'f' AND foreign_key.confrelid = ?::regclass AND array_length(foreign_key.conkey, 1) = 1",
            [$table],
        ));
    }
};
