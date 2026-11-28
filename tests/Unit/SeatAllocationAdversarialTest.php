<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once JEM_TEST_ROOT . '/site/classes/seatallocation.class.php';
require_once JEM_TEST_ROOT . '/site/classes/seattariffs.class.php';

/** Deterministic hostile inventories, independent of seat numbers or graphical order. */
final class SeatAllocationAdversarialTest extends TestCase
{
    /** @return void Mixed inventories must preserve per-area quotas, ownership and reserved-seat separation. */
    public function testThreeHundredMixedInventories(): void
    {
        $random = new Random\Randomizer(new Random\Engine\Mt19937(20261118));
        for ($case = 0; $case < 300; ++$case) {
            $reserved = $case % 2 === 0;
            $inventory = $usable = $wanted = [];
            foreach (range(1, 60) as $id) {
                $area = 'area:' . (1 + ($id % 3));
                $seat = ['id' => $id, 'area' => $area,
                    'disabled' => $random->getInt(0, 5) === 0,
                    'counts_capacity' => $random->getInt(0, 9) !== 0,
                    'reserved' => $random->getInt(0, 3) === 0,
                    'owner' => $random->getInt(0, 4) === 0 ? 99 : 0];
                $inventory[$id] = $seat;
                if (!$seat['disabled'] && $seat['counts_capacity'] && !$seat['owner'] && $seat['reserved'] === $reserved) {
                    $usable[$area][] = $id;
                }
            }
            foreach (['area:1', 'area:2', 'area:3'] as $area) {
                $quantity = $random->getInt(0, count($usable[$area] ?? []));
                if ($quantity > 0) {
                    $wanted[$area] = $quantity;
                }
            }
            $chosen = JemSeatAllocation::choose(array_values($inventory), $wanted, 0, $reserved);
            self::assertCount(array_sum($wanted), $chosen, 'Case ' . $case);
            self::assertSame($chosen, array_values(array_unique($chosen)));
            $counts = [];
            foreach ($chosen as $id) {
                $seat = $inventory[$id];
                self::assertContains($id, $usable[$seat['area']]);
                $counts[$seat['area']] = ($counts[$seat['area']] ?? 0) + 1;
            }
            ksort($counts);
            self::assertSame($wanted, $counts);
            if ($chosen) {
                // Inventory can change after a preview; exact seats may not be silently replaced.
                $inventory[$chosen[0]]['owner'] = 99;
                try {
                    JemSeatAllocation::choose(array_values($inventory), $wanted, 0, $reserved, $chosen);
                    self::fail('Case ' . $case . ': an occupied seat was accepted');
                } catch (DomainException $error) {
                    self::assertSame('COM_JEM_SEATING_UNAVAILABLE', $error->getMessage());
                }
            }
        }
    }

    /** @return void Hostile ID values must not be coerced to a different physical seat or tariff. */
    public function testMalformedSeatAndTariffIdentifiers(): void
    {
        foreach ([true, false, null, 1.5, 0, -1, '01', '1x', '1e0', '+1', ' 1', '1 ', [], ['id' => 1], str_repeat('9', 80)] as $id) {
            try {
                JemSeatAllocation::choose([['id' => 1, 'area' => 'area:1', 'counts_capacity' => true]], ['area:1' => 1], 0, false, [$id]);
                self::fail('Malformed seat accepted: ' . json_encode($id));
            } catch (InvalidArgumentException $error) {
                self::assertNotEmpty($error->getMessage());
            }
            try {
                JemSeatTariffs::parse(json_encode(['1' => $id], JSON_THROW_ON_ERROR));
                self::fail('Malformed price accepted: ' . json_encode($id));
            } catch (InvalidArgumentException $error) {
                self::assertNotEmpty($error->getMessage());
            }
        }
    }
}
