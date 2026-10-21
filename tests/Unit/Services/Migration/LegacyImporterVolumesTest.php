<?php

declare(strict_types=1);

namespace Tests\Unit\Services\Migration;

use App\Services\Migration\LegacyImporter;
use App\Services\Migration\LegacySource;
use Brick\Math\BigDecimal;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

final class LegacyImporterVolumesTest extends TestCase
{
    public function test_uz_branch_totals_include_half_forever_plus_but_keep_za_separate(): void
    {
        $users = [
            $this->user(10, 1000, 2000, 3000),
            $this->user(20, 2000, 4000, 0, 1),
            $this->user(30, 3000, 0, 0, 2),
            $this->user(40, 4000, 0, 0, 1),
        ];

        $nodes = $this->buildAndCalculate(
            market: 'UZ',
            users: $users,
            without: [20 => BigDecimal::of('40'), 30 => BigDecimal::of('60'), 40 => BigDecimal::of('25')],
            foreverPlus: [20 => BigDecimal::of('40'), 30 => BigDecimal::of('100'), 40 => BigDecimal::of('10')],
        );

        self::assertSame('65', (string) $nodes[1000]['left_without_upgrade_volume']);
        self::assertSame('60', (string) $nodes[1000]['right_without_upgrade_volume']);
        self::assertSame(0, $nodes[1000]['left_upgrade_volume']->compareTo(BigDecimal::of('225')));
        self::assertSame(0, $nodes[1000]['right_upgrade_volume']->compareTo(BigDecimal::of('250')));
        self::assertSame(0, $nodes[1000]['forever_plus_credit']->compareTo(BigDecimal::of('0')));
    }

    public function test_kz_correction_is_added_once_to_own_upgrade_volume(): void
    {
        $users = [
            $this->user(10, 1000, 2000, 3000),
            $this->user(20, 2000, 0, 0, 3),
            $this->user(30, 3000, 0, 0, 2),
        ];

        $nodes = $this->buildAndCalculate(
            market: 'KZ',
            users: $users,
            without: [20 => BigDecimal::of('15'), 30 => BigDecimal::of('25')],
            corrections: [20 => BigDecimal::of('460')],
        );

        self::assertSame('860', (string) $nodes[1000]['left_upgrade_volume']);
        self::assertSame('200', (string) $nodes[1000]['right_upgrade_volume']);
        self::assertSame('15', (string) $nodes[1000]['left_without_upgrade_volume']);
        self::assertSame('25', (string) $nodes[1000]['right_without_upgrade_volume']);
        self::assertSame('460', (string) $nodes[2000]['kz_correction_volume']);
    }

    /** @return array<string, mixed> */
    private function user(int $id, int $key, int $left, int $right, int $vip = 0): array
    {
        return [
            'id' => $id,
            'key' => $key,
            'group' => 1,
            'left_key' => $left,
            'right_key' => $right,
            'vip_id' => $vip,
            'paid_left_without_upgrade' => BigDecimal::of('0'),
            'paid_right_without_upgrade' => BigDecimal::of('0'),
        ];
    }

    /** @return array<int, array<string, mixed>> */
    private function buildAndCalculate(
        string $market,
        array $users,
        array $without,
        array $corrections = [],
        array $foreverPlus = [],
    ): array {
        $reflection = new ReflectionClass(LegacyImporter::class);
        /** @var LegacyImporter $importer */
        $importer = $reflection->newInstanceWithoutConstructor();
        $source = new LegacySource(market: $market, connection: 'unused');
        $mapping = [];
        foreach ($users as $user) {
            $mapping[$user['key']] = $user['id'];
        }
        $packages = [
            1 => ['volume' => BigDecimal::of('100')],
            2 => ['volume' => BigDecimal::of('200')],
            3 => ['volume' => BigDecimal::of('400')],
        ];

        $nodes = $reflection->getMethod('buildTree')->invoke(
            $importer,
            $source,
            $users,
            $mapping,
            $packages,
            $without,
            $corrections,
            $foreverPlus,
        );

        $reflection->getMethod('calculateVolumes')->invokeArgs($importer, [$source, &$nodes]);

        return $nodes;
    }
}
