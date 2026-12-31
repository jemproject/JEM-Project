<?php
declare(strict_types=1);
use PHPUnit\Framework\TestCase;
require_once JEM_TEST_ROOT . '/site/classes/seattariffs.class.php';

final class SeatTariffsTest extends TestCase
{
    /** @return array Two admissions in one physical area, priced independently. */
    private function lines(): array
    {
        return [(object) ['line_kind'=>'admission','event_price_id'=>10,'capacity_pool_id'=>2,'quantity'=>1,
            'line_number'=>1,'condition_snapshot'=>'{"conditions":{"min_quantity":1}}'],
            (object) ['line_kind'=>'admission','event_price_id'=>11,'capacity_pool_id'=>2,'quantity'=>1,
            'line_number'=>2,'condition_snapshot'=>'{"conditions":{"min_quantity":1}}']];
    }
    /** @return void Reversed seat numbers never swap the attendee's explicit tariff. */
    public function testExactAssociationSurvivesReviewAndPartialCancellation(): void
    {
        $lines=JemSeatTariffs::bind($this->lines(),[['id'=>4,'area'=>'area:7'],['id'=>9,'area'=>'area:7']],
            [2=>'area:7'],[4=>11,9=>10]);
        self::assertSame([9=>10,4=>11],JemSeatTariffs::mapping($lines));
        self::assertSame([2=>1],JemSeatTariffs::cancellation($lines,['4']));
        self::assertSame(1,json_decode($lines[0]->condition_snapshot,true)['conditions']['min_quantity']);
        $remaining=JemSeatTariffs::bind([$lines[0]],[['id'=>9,'area'=>'area:7']],[2=>'area:7']);
        self::assertSame([9=>10],JemSeatTariffs::mapping($remaining));
    }
    public function testRevisedQuoteFiltersMovedSeatsBeforeLimitingTariffQuantity(): void
    {
        $items = $this->lines();
        $items[0]->previous_seat_ids = [4, 9];
        $items[1]->previous_seat_ids = [12];
        $positions = [['id' => 1, 'area' => 'area:7'], ['id' => 9, 'area' => 'area:7']];
        $bound = JemSeatTariffs::bind($items, $positions, [2 => 'area:7']);

        self::assertSame([9 => 10, 1 => 11], JemSeatTariffs::mapping($bound));
        self::assertSame([2 => 1], JemSeatTariffs::cancellation($bound, [1]));
        self::assertSame(1, json_decode($bound[0]->condition_snapshot, true)['conditions']['min_quantity']);
        self::assertObjectNotHasProperty('previous_seat_ids', $bound[0]);
        self::assertSame([4, 9], $items[0]->previous_seat_ids);
    }

    public function testExplicitReviewedSelectionTakesPriorityOverPriorSeatAssignments(): void
    {
        $items = $this->lines();
        $items[0]->previous_seat_ids = [9];
        $items[1]->previous_seat_ids = [4];
        $positions = [['id' => 4, 'area' => 'area:7'], ['id' => 9, 'area' => 'area:7']];
        $bound = JemSeatTariffs::bind($items, $positions, [2 => 'area:7'], [4 => 10, 9 => 11]);

        self::assertSame([4 => 10, 9 => 11], JemSeatTariffs::mapping($bound));
        self::assertObjectNotHasProperty('previous_seat_ids', $bound[1]);
    }

    public function testStoredCancellationCannotDiscardAnExtraRetainedSeat(): void
    {
        $items = $this->lines();
        $items[0]->condition_snapshot = '{"seat_ids":[4,9]}';
        $positions = [['id' => 4, 'area' => 'area:7'], ['id' => 9, 'area' => 'area:7']];
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('COM_JEM_ORDER_SEAT_TARIFF_INVALID');
        JemSeatTariffs::bind($items, $positions, [2 => 'area:7']);
    }

    /** A mixed order retains the per-seat adjustment when it is partially cancelled. */
    public function testRestrictedFareFollowsTheSeatAcrossAMixedOrder(): void
    {
        $items = $this->lines();
        $items[1]->condition_snapshot = '{"conditions":{"restricted_view_only":true}}';
        $positions = [['id' => 4, 'area' => 'area:7'], ['id' => 9, 'area' => 'area:7', 'restricted_view' => true]];
        $lines = JemSeatTariffs::bind($items, $positions, [2 => 'area:7'], [4 => 10, 9 => 11]);
        self::assertSame([4 => 10, 9 => 11], JemSeatTariffs::mapping($lines));
        self::assertSame([2 => 1], JemSeatTariffs::cancellation($lines, [9]));
        $this->expectException(InvalidArgumentException::class);
        JemSeatTariffs::bind($items, $positions, [2 => 'area:7'], [9 => 10, 4 => 11]);
    }

    /** @return void A price from another area is rejected despite an otherwise valid total. */
    public function testWrongAreaCannotBeCharged(): void
    {
        $this->expectException(InvalidArgumentException::class);
        JemSeatTariffs::bind($this->lines(),[['id'=>4,'area'=>'area:7'],['id'=>9,'area'=>'area:8']],
            [2=>'area:7'],[4=>11,9=>10]);
    }
    /** @return void A missing or duplicated assignment cannot silently change quoted quantities. */
    public function testWrongTariffQuantitiesCannotBeCharged(): void
    {
        $this->expectException(InvalidArgumentException::class);
        JemSeatTariffs::bind($this->lines(),[['id'=>4,'area'=>'area:7'],['id'=>9,'area'=>'area:7']],
            [2=>'area:7'],[4=>10,9=>10]);
    }
    /** @return void Previously generated snapshots retain their existing supported cancellation path. */
    public function testLegacySnapshotsHaveNoInventedSeatPrice(): void
    {
        self::assertNull(JemSeatTariffs::cancellation($this->lines(),[4]));
        self::assertSame([4=>11],JemSeatTariffs::parse('{"4":11}'));
        $this->expectException(InvalidArgumentException::class);
        JemSeatTariffs::parse('{"4":"11xyz"}');
    }
}
