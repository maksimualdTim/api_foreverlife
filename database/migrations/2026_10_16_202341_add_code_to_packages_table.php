<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The shop sells exactly two activity programs: PRO (program B) and ELITE
 * (program C). The first package of each program gets the code; a missing
 * program is created inactive with the program defaults and zero prices so
 * the administrator fills it in before activating it.
 */
return new class extends Migration
{
    /** @var array<string, array{program: string, name: string, pv: string, activity_periods: int}> */
    private const PROGRAMS = [
        'pro' => ['program' => 'B', 'name' => 'PRO', 'pv' => '250.00', 'activity_periods' => 8],
        'elite' => ['program' => 'C', 'name' => 'ELITE', 'pv' => '500.00', 'activity_periods' => 15],
    ];

    public function up(): void
    {
        DB::select("SELECT pg_advisory_xact_lock(hashtextextended('commerce-catalog', 0))");
        Schema::table('packages', function (Blueprint $table): void {
            $table->string('code', 16)->nullable()->unique();
        });
        DB::statement("ALTER TABLE packages ADD CONSTRAINT packages_code_check CHECK (code IS NULL OR (code = 'pro' AND program = 'B') OR (code = 'elite' AND program = 'C'))");

        foreach (self::PROGRAMS as $code => $defaults) {
            $existing = DB::table('packages')->where('program', $defaults['program'])->orderByDesc('is_active')->orderBy('id')->value('id');
            if ($existing !== null) {
                DB::table('packages')->where('id', $existing)->update(['code' => $code]);

                continue;
            }
            $slug = DB::table('packages')->where('slug', $code)->exists() ? $code.'-program' : $code;
            DB::table('packages')->insert(['code' => $code, 'slug' => $slug, 'name' => $defaults['name'], 'description' => null, 'program' => $defaults['program'],
                'prices' => json_encode(['UZ' => '0.00', 'KZ' => '0.00'], JSON_THROW_ON_ERROR), 'pv' => $defaults['pv'], 'activity_periods' => $defaults['activity_periods'],
                'is_active' => false, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** Drops the codes; packages created by up() stay as ordinary inactive packages. */
    public function down(): void
    {
        DB::statement('ALTER TABLE packages DROP CONSTRAINT IF EXISTS packages_code_check');
        Schema::table('packages', function (Blueprint $table): void {
            $table->dropUnique(['code']);
            $table->dropColumn('code');
        });
    }
};
