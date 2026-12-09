<?php
defined('_JEXEC') || define('_JEXEC', 1);
require_once JEM_TEST_ROOT . '/site/classes/seatallocation.class.php';

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SeatAllocationTest extends TestCase
{
    /** @return void Cancelling a concrete position preserves the other owned seat identities. */
    public function testExactCancellationRetainsOtherSeats(): void
    {
        $owned = [['id' => 11, 'area' => 'area:1'], ['id' => 12, 'area' => 'area:1'], ['id' => 20, 'area' => 'area:2']];
        self::assertSame([12, 20], JemSeatAllocation::retainAfterCancellation($owned, ['11'], ['area:1' => 1]));
        self::assertSame([], JemSeatAllocation::retainAfterCancellation($owned, [11, 12, 20], ['area:1' => 2, 'area:2' => 1]));
    }

    /** @return void A foreign, duplicated or malformed ID cannot release another seat. */
    #[DataProvider('invalidCancellationSelections')]
    public function testInvalidCancellationSeatIsRejected(array $ids, array $areas): void
    {
        $this->expectException(InvalidArgumentException::class);
        JemSeatAllocation::retainAfterCancellation([['id' => 11, 'area' => 'area:1']], $ids, $areas);
    }

    /** @return array Invalid seat choices and mismatched cancellation totals. */
    public static function invalidCancellationSelections(): array
    {
        return [[[12], ['area:1' => 1]], [[11, 11], ['area:1' => 2]], [['11x'], ['area:1' => 1]],
            [[11], ['area:2' => 1]], [[], ['area:1' => 1]], [[true], ['area:1' => 1]]];
    }

    /** Build mixed capacity positions without database dependencies. */
    private function inventory(): array
    {
        $rows = [];
        foreach (range(1, 8) as $id) {
            $rows[] = ['id' => $id, 'area' => $id < 6 ? 'area:1' : 'area:2',
                'disabled' => $id === 4, 'counts_capacity' => $id !== 5,
                'reserved' => $id === 3, 'owner' => $id === 7 ? 9 : 0];
        }

        return $rows;
    }

    public function testRestrictedViewRequiresExplicitSelection(): void
    {
        $inventory = $this->inventory();
        $inventory[0]['restricted_view'] = true;
        self::assertSame([2], JemSeatAllocation::choose($inventory, ['area:1' => 1], 0));
        self::assertSame([1], JemSeatAllocation::choose($inventory, ['area:1' => 1], 0, false, [1]));
        $this->expectException(JemManualSeatSelectionRequired::class);
        JemSeatAllocation::choose($inventory, ['area:1' => 2], 0);
    }

    public function testAutomaticSelectionSkipsDisabledAuxiliaryReservedAndOtherOwners(): void
    {
        self::assertSame([1, 2, 6, 8], JemSeatAllocation::choose($this->inventory(), ['area:1' => 2, 'area:2' => 2], 0));
        self::assertSame([3], JemSeatAllocation::choose($this->inventory(), ['area:1' => 1], 0, true));
    }

    /** @param string $type Special seat type selected by a person. @return void */
    #[DataProvider('specialSeatTypes')]
    public function testSpecialSeatsRequireAnExplicitChoiceAndCanBeRetained(string $type): void
    {
        $positions = array_slice($this->inventory(), 0, 2);
        $positions[0]['seat_type'] = $type;
        $positions[1]['seat_type'] = 'standard';
        self::assertSame([2], JemSeatAllocation::choose($positions, ['area:1' => 1], 0));
        self::assertSame([1], JemSeatAllocation::choose($positions, ['area:1' => 1], 0, false, [1]));
        $positions[0]['owner'] = 7;
        self::assertSame([1, 2], JemSeatAllocation::choose($positions, ['area:1' => 2], 7));
        $positions[0]['owner'] = 0;
        $this->expectExceptionMessage('COM_JEM_SEATING_MANUAL_REQUIRED');
        JemSeatAllocation::choose($positions, ['area:1' => 2], 0);
    }

    /** @return void A second, genuinely full area prevents offering a plan that cannot fit the booking. */
    public function testFullAreaTakesPriorityOverManualFallback(): void
    {
        $positions = $this->inventory();
        $positions[0]['seat_type'] = 'child';
        $this->expectExceptionMessage('COM_JEM_SEATING_UNAVAILABLE');
        JemSeatAllocation::choose($positions, ['area:1' => 2, 'area:2' => 4], 0);
    }

    /** @return array Seat types excluded from new automatic assignments. */
    public static function specialSeatTypes(): array
    {
        return [['wheelchair'], ['companion'], ['child'], ['stroller']];
    }

    public function testExistingPlacesAreRetainedBeforeFreeSeats(): void
    {
        self::assertSame([7], JemSeatAllocation::choose($this->inventory(), ['area:2' => 1], 9));
        self::assertSame([6, 7], JemSeatAllocation::choose($this->inventory(), ['area:2' => 2], 9));
    }

    public function testCannotMoveExistingSeatWithoutReviewedOperation(): void
    {
        $this->expectExceptionMessage('COM_JEM_SEATING_MOVE_REQUIRES_REVIEW');
        JemSeatAllocation::choose($this->inventory(), ['area:2' => 1], 9, false, [6]);
    }

    public function testReviewedMoveAndFullCancellation(): void
    {
        self::assertSame([6], JemSeatAllocation::choose($this->inventory(), ['area:2' => 1], 9, false, [6], true));
        self::assertSame([], JemSeatAllocation::choose($this->inventory(), [], 9));
    }

    public function testPartialCancellationMayChooseWhichOwnedSeatRemains(): void
    {
        $rows = $this->inventory();
        $rows[5]['owner'] = 9;
        self::assertSame([7], JemSeatAllocation::choose($rows, ['area:2' => 1], 9, false, [7]));
    }

    public function testCannotCompensateUnavailableAreaWithOtherArea(): void
    {
        $this->expectExceptionMessage('COM_JEM_SEATING_UNAVAILABLE');
        JemSeatAllocation::choose($this->inventory(), ['area:1' => 3], 0);
    }

    public function testExplicitAreaMismatchIsRejected(): void
    {
        $this->expectExceptionMessage('COM_JEM_SEATING_AREA_QUANTITY');
        JemSeatAllocation::choose($this->inventory(), ['area:1' => 1], 0, false, [6]);
    }

    #[DataProvider('unavailableSeats')]
    public function testUnavailableExplicitSeatIsNeverReplaced(int $id): void
    {
        $this->expectExceptionMessage('COM_JEM_SEATING_UNAVAILABLE');
        JemSeatAllocation::choose($this->inventory(), ['area:1' => 1], 0, false, [$id]);
    }

    public static function unavailableSeats(): array
    {
        return [[3], [4], [5], [7]];
    }

    #[DataProvider('invalidSelections')]
    public function testRejectsMalformedUnknownOrDuplicateIds(array $selection): void
    {
        $this->expectException(InvalidArgumentException::class);
        JemSeatAllocation::choose($this->inventory(), ['area:1' => 1], 0, false, $selection);
    }

    public static function invalidSelections(): array
    {
        return [[[1, 1]], [[99]], [['2xyz']], [[true]], [[1.5]], [['0']], [['01']], [[[]]]];
    }
}
