<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;
require_once JEM_TEST_ROOT . '/site/classes/seatassignmentpolicy.class.php';
require_once JEM_TEST_ROOT . '/site/classes/seatallocation.class.php';

final class SeatAssignmentPolicyTest extends TestCase
{
    /** @return array Physical three-by-three room with deliberately reversed/mixed labels. */
    private function room(): array
    {
        $seats = [];
        foreach ([90, 30, 60] as $y) {
            foreach ([90, 30, 60] as $x) {
                $seats[] = ['id' => count($seats) + 1, 'position_x' => $x, 'position_y' => $y,
                    'row_label' => [30 => 'Z', 60 => 'AA', 90 => '1'][$y], 'seat_label' => (string) (200 - $x),
                    'area' => 'a', 'owner' => 0, 'reserved' => false, 'disabled' => false, 'counts_capacity' => true];
            }
        }
        return $seats;
    }

    /** @return void All modes follow physical position, not labels or creation IDs. */
    public function testModesAndOrientation(): void
    {
        foreach ([['front_left', 0, 5], ['front_right', 0, 4], ['front_center', 0, 6],
            ['center_center', 0, 9], ['front_left', 180, 1]] as [$mode, $front, $id]) {
            $inventory = JemSeatAssignmentPolicy::score($this->room(), compact('mode', 'front'));
            self::assertSame([$id], JemSeatAllocation::choose($inventory, ['a' => 1], 0));
        }
    }

    /** @return void Reserved, blocked and occupied front seats are skipped; owned places never move. */
    public function testAvailabilityAndRetention(): void
    {
        $seats = $this->room();
        $seats[4]['disabled'] = true; $seats[5]['reserved'] = true; $seats[3]['owner'] = 40;
        $seats = JemSeatAssignmentPolicy::score($seats, ['mode' => 'front_left', 'front' => 0]);
        self::assertSame([8], JemSeatAllocation::choose($seats, ['a' => 1], 0));
        self::assertSame([4], JemSeatAllocation::choose($seats, ['a' => 1], 40));
        self::assertSame([6], JemSeatAllocation::choose($seats, ['a' => 1], 0, true));
    }

    /** @return void Prefer a complete row over splitting the group across a depleted favourite row. */
    public function testGroupStaysInOneRowWhenPossible(): void
    {
        $seats = $this->room(); $seats[4]['owner'] = 99;
        $seats = JemSeatAssignmentPolicy::score($seats, ['mode' => 'front_center', 'front' => 0]);
        self::assertSame([7, 8, 9], JemSeatAllocation::choose($seats, ['a' => 3], 0));
    }

    /** @return void A custom physical centre and odd/even numbering do not change neighbour calculation. */
    public function testPhysicalAnchorAndNearbyRowFallback(): void
    {
        $seats = JemSeatAssignmentPolicy::score($this->room(), ['mode' => 'center_center', 'front' => 0, 'centre' => [45, 85]]);
        self::assertSame([2, 3], JemSeatAllocation::choose($seats, ['a' => 2], 0));
        self::assertSame([1, 2, 3, 8], JemSeatAllocation::choose($seats, ['a' => 4], 0));
    }

    /** @return void Concentric rows keep the same front priority across side blocks. */
    public function testCircularRowsUseRadiusNotScreenHeight(): void
    {
        $seats = [];
        foreach ([100, 200] as $r) {
            foreach ([185, 190, 240, 245] as $angle) {
                $seats[] = ['id' => count($seats) + 1, 'area' => 'a', 'owner' => 0, 'counts_capacity' => 1,
                    'row_label' => $r === 100 ? 'Z' : 'A', 'zone' => $angle < 200 ? 'left' : 'middle',
                    'position_x' => round(300 + $r * cos(deg2rad($angle)), 2),
                    'position_y' => round(300 + $r * sin(deg2rad($angle)), 2)];
            }
        }
        $scored = JemSeatAssignmentPolicy::score($seats,
            ['mode' => 'front_center', 'front' => 180, 'rows' => 'concentric', 'centre' => [300, 300]]);
        self::assertSame([3, 4], JemSeatAllocation::choose($scored, ['a' => 2], 0));
        self::assertSame([100.0, 200.0], array_values(array_unique(array_column(array_column($scored, 'assignment_score'), 0))));
    }

    /** @return void Untrusted drawing preferences cannot introduce undefined assignment behaviour. */
    public function testInvalidModeIsRejected(): void
    {
        $this->expectException(InvalidArgumentException::class);
        JemSeatAssignmentPolicy::normalise(['mode' => 'number_order']);
    }
}
