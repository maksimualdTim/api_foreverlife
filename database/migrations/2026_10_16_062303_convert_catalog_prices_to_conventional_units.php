<?php

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        DB::select("SELECT pg_advisory_xact_lock(hashtextextended('commerce-catalog', 0))");
        $settings = DB::table('payment_settings')->where('id', 1)->sharedLock()->first();
        $rates = ['UZ' => (string) $settings->usd_uzs_rate, 'KZ' => (string) $settings->usd_kzt_rate];
        foreach ($rates as $rate) {
            if (BigDecimal::of($rate)->isLessThanOrEqualTo('0')) {
                throw new RuntimeException('Positive regional rates are required to convert existing catalog prices.');
            }
        }
        Schema::table('product_regions', fn (Blueprint $table) => $table->jsonb('legacy_currency_price')->nullable());
        Schema::table('packages', fn (Blueprint $table) => $table->jsonb('legacy_currency_prices')->nullable());
        DB::table('product_regions')->orderBy('id')->chunkById(500, function ($rows) use ($rates): void {
            foreach ($rows as $row) {
                $rate = $rates[$row->region === 'kk' ? 'KZ' : 'UZ'];
                DB::table('product_regions')->where('id', $row->id)->update(['price' => $this->units($row->price, $rate), 'legacy_currency_price' => json_encode(['price' => $row->price, 'rate' => $rate], JSON_THROW_ON_ERROR)]);
            }
        });
        DB::table('packages')->orderBy('id')->chunkById(500, function ($rows) use ($rates): void {
            foreach ($rows as $row) {
                $prices = json_decode($row->prices, true, flags: JSON_THROW_ON_ERROR);
                $originals = [];
                foreach ($prices as $market => &$price) {
                    $originals[$market] = ['price' => $price, 'rate' => $rates[$market]];
                    $price = $this->units($price, $rates[$market]);
                }
                unset($price);
                DB::table('packages')->where('id', $row->id)->update(['prices' => json_encode($prices, JSON_THROW_ON_ERROR), 'legacy_currency_prices' => json_encode($originals, JSON_THROW_ON_ERROR)]);
            }
        });
    }

    public function down(): void
    {
        DB::select("SELECT pg_advisory_xact_lock(hashtextextended('commerce-catalog', 0))");
        $settings = DB::table('payment_settings')->where('id', 1)->sharedLock()->first();
        $rates = ['UZ' => (string) $settings->usd_uzs_rate, 'KZ' => (string) $settings->usd_kzt_rate];
        foreach (DB::table('product_regions')->orderBy('id')->lazyById(500) as $row) {
            $original = json_decode($row->legacy_currency_price ?? 'null', true, flags: JSON_THROW_ON_ERROR);
            $rate = $original['rate'] ?? $rates[$row->region === 'kk' ? 'KZ' : 'UZ'];
            $price = $original !== null && BigDecimal::of($row->price)->compareTo($this->units($original['price'], $rate)) === 0
                ? $original['price'] : (string) BigDecimal::of($row->price)->multipliedBy($rate)->toScale(2, RoundingMode::HalfUp);
            DB::table('product_regions')->where('id', $row->id)->update(['price' => $price]);
        }
        foreach (DB::table('packages')->orderBy('id')->lazyById(500) as $row) {
            $originals = json_decode($row->legacy_currency_prices ?? 'null', true, flags: JSON_THROW_ON_ERROR);
            $prices = json_decode($row->prices, true, flags: JSON_THROW_ON_ERROR);
            foreach ($prices as $market => &$price) {
                $original = $originals[$market] ?? null;
                $rate = $original['rate'] ?? $rates[$market];
                $price = $original !== null && BigDecimal::of($price)->compareTo($this->units($original['price'], $rate)) === 0
                    ? $original['price'] : (string) BigDecimal::of($price)->multipliedBy($rate)->toScale(2, RoundingMode::HalfUp);
            }
            unset($price);
            DB::table('packages')->where('id', $row->id)->update(['prices' => json_encode($prices, JSON_THROW_ON_ERROR)]);
        }
        Schema::table('product_regions', fn (Blueprint $table) => $table->dropColumn('legacy_currency_price'));
        Schema::table('packages', fn (Blueprint $table) => $table->dropColumn('legacy_currency_prices'));
    }

    private function units(string $price, string $rate): string
    {
        return (string) BigDecimal::of($price)->dividedBy($rate, 2, RoundingMode::HalfUp);
    }
};
