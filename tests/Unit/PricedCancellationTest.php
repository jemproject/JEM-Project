<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once JEM_TEST_ROOT . '/site/classes/pricedcancellation.class.php';

/** Original commercial terms remain authoritative when an owner reduces a reservation. */
final class PricedCancellationTest extends TestCase
{
    /** @return object Four admissions including tax, with no monetary adjustment. */
    private function booking(): object
    {
        return (object) ['places' => 4, 'currency' => 'EUR', 'subtotal_net' => '33.06',
            'tax_total' => '6.94', 'grand_total' => '40.00'];
    }

    /** @return array Two adult and two student tickets sharing an area. */
    private function items(): array
    {
        $result = [];
        foreach ([1 => ['Adult', '12.00'], 2 => ['Student', '8.00']] as $number => [$name, $amount]) {
            $tax = JemTaxCalculator::calculate(JemMoney::fromDecimal($amount, 'EUR'), new JemTaxPolicy('standard', '21.00', true), 2);
            $result[] = (object) ['line_kind' => 'admission', 'line_number' => $number, 'quantity' => 2,
                'item_name' => $name, 'currency' => 'EUR', 'cancellation_area' => 'area:1',
                'price_includes_tax' => 1, 'unit_net' => $tax->unitNet->decimal(), 'unit_gross' => $amount,
                'tax_type' => 'standard', 'tax_rate' => '21.00', 'line_net' => $tax->lineNet->decimal(),
                'line_tax' => $tax->lineTax->decimal(), 'line_gross' => $tax->lineGross->decimal()];
        }
        return $result;
    }

    /** @return void Cancelling a student ticket keeps its own saved amount and immutable old lines. */
    public function testMixedTariffsUseSelectedTicketAndOriginalTax(): void
    {
        $items = $this->items();
        $result = JemPricedCancellation::reduce($this->booking(), $items, 1, [2 => 1], [], ['area:1' => 4]);
        self::assertSame('32.00', $result['fields']['grand_total']);
        self::assertSame([2, 1], array_column($result['lines'], 'quantity'));
        self::assertSame([2, 2], array_column($items, 'quantity'));
        self::assertSame(['area:1' => 1], $result['cancelledAreas']);
        self::assertSame(['Student: 1'], $result['labels']);
    }

    /** @return void No physical venue is required for a priced online event. */
    public function testNonPhysicalOrderCanBeReduced(): void
    {
        $items = $this->items();
        foreach ($items as $item) { $item->cancellation_area = ''; }
        $result = JemPricedCancellation::reduce($this->booking(), $items, 2, [1 => 1, 2 => 1], [], []);
        self::assertSame('20.00', $result['fields']['grand_total']);
        self::assertSame([], $result['cancelledAreas']);
    }

    /** @return void Full cancellation keeps the original commercial snapshot for history. */
    public function testFullCancellationPreservesHistory(): void
    {
        $items = $this->items();
        $result = JemPricedCancellation::reduce($this->booking(), $items, 4, [1 => 2, 2 => 2], [], ['area:1' => 4]);
        self::assertSame([], $result['fields']);
        self::assertSame($items, $result['lines']);
    }

    /** @return void A saved group-tariff minimum cannot be bypassed by reducing its quantity. */
    public function testOriginalMinimumIsPreserved(): void
    {
        $items = $this->items();
        $items[0]->condition_snapshot = '{"conditions":{"min_quantity":2}}';
        $this->expectExceptionMessage('COM_JEM_PRICED_CANCELLATION_REVIEW');
        JemPricedCancellation::reduce($this->booking(), $items, 1, [1 => 1], [], ['area:1' => 4]);
    }

    /** @return iterable<string, array> Tampered, ambiguous or inconsistent requests. */
    public static function invalid(): iterable
    {
        yield 'ambiguous tariff' => [[], [], 1];
        yield 'other ticket' => [[3 => 1], [], 1];
        yield 'too many of tariff' => [[2 => 3], [], 3];
        yield 'wrong total' => [[2 => 1], [], 2];
        yield 'fraction' => [[2 => '1.5'], [], 1];
        yield 'negative' => [[2 => -1], [], 1];
        yield 'wrong seats area' => [[2 => 1], ['area:2' => 1], 1];
        yield 'wrong seats count' => [[2 => 1], ['area:1' => 2], 1];
    }

    /** @param array $items Selected ticket quantities. @param array $areas Seat reductions. @param int $total Requested total. @return void */
    #[DataProvider('invalid')]
    public function testInvalidSelectionCannotChangeAnOrder(array $items, array $areas, int $total): void
    {
        $this->expectException(InvalidArgumentException::class);
        JemPricedCancellation::reduce($this->booking(), $this->items(), $total, $items, $areas, ['area:1' => 4]);
    }
}
