<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Support\Facades\DB;

trait LegacyFixtures
{
    private function configureLegacyFixtures(): void
    {
        foreach (['legacy_uz', 'legacy_kz'] as $name) {
            config(["database.connections.$name" => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
            DB::purge($name);
            $db = DB::connection($name);
            $db->statement('CREATE TABLE users (id INTEGER PRIMARY KEY, `key` TEXT, `group` INTEGER DEFAULT 1, username TEXT, userfam TEXT, login TEXT, password TEXT, ban INTEGER DEFAULT 1, ref TEXT DEFAULT 0, reg_date INTEGER, sum TEXT DEFAULT 0, gift_balance TEXT DEFAULT 0, wallet TEXT DEFAULT 0, ong_w TEXT DEFAULT 0, vip_int INTEGER DEFAULT 0, chap TEXT DEFAULT 0, ong TEXT DEFAULT 0, chap_w TEXT DEFAULT 0, vip TEXT DEFAULT 0)');
            $db->statement('CREATE TABLE za (id INTEGER PRIMARY KEY, `user` INTEGER, `sum` TEXT, hi TEXT)');
            $db->statement('CREATE TABLE st (id INTEGER PRIMARY KEY, `user` INTEGER, ank INTEGER DEFAULT 0, nimaga INTEGER DEFAULT 0, ak INTEGER DEFAULT 1, name TEXT, `sum` TEXT, time TEXT)');
            $db->statement('CREATE TABLE forever_plus_orders (id INTEGER PRIMARY KEY, user_id INTEGER, subtotal TEXT, status TEXT, volume_included INTEGER)');
            $db->statement('CREATE TABLE forever_plus_volume_adjustments (id INTEGER PRIMARY KEY, user_id INTEGER, amount TEXT)');
            $db->statement('CREATE TABLE bolimlarga (id INTEGER PRIMARY KEY, name TEXT, sum TEXT)');
            $db->statement('CREATE TABLE user_rank_history (id INTEGER PRIMARY KEY, user_id INTEGER, rank INTEGER, awarded_at INTEGER)');
            $db->statement('CREATE TABLE summs (id INTEGER PRIMARY KEY, `key` TEXT, user INTEGER, user_key TEXT, curs TEXT, odd_sum TEXT, ank INTEGER DEFAULT 0, karta TEXT, sum TEXT, st INTEGER, ak INTEGER, cp_tenant TEXT, cp_user_id INTEGER, cp_name_cached TEXT, description TEXT, time INTEGER)');
        }
    }

    private function legacyUser(string $market, array $attributes = []): void
    {
        $attributes['vip_int'] ??= (int) ($attributes['vip'] ?? 0);
        DB::connection('legacy_'.strtolower($market))->table('users')->insert(array_replace([
            'id' => 1, 'key' => '100', 'username' => 'Test', 'userfam' => 'Partner',
            'login' => '998901234567', 'password' => md5('password'), 'reg_date' => 1700000000,
        ], $attributes));
    }

    private function legacyTransaction(string $market, array $attributes = []): void
    {
        DB::connection('legacy_'.strtolower($market))->table('summs')->insert(array_replace([
            'id' => 1, 'key' => '100', 'user' => 1, 'user_key' => '100', 'sum' => '12.34',
            'st' => 2, 'ak' => 1, 'time' => 1700000000,
        ], $attributes));
    }
}
