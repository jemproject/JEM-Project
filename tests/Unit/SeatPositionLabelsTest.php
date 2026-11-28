<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once JEM_TEST_ROOT . '/admin/classes/seatplanvalidator.class.php';
require_once JEM_TEST_ROOT . '/admin/classes/seatplandrawing.class.php';
require_once JEM_TEST_ROOT . '/site/classes/seatallocation.class.php';

/** Descriptive position types preserve inventory rules and accept only local SVG symbols. */
final class SeatPositionLabelsTest extends TestCase
{
    /** @return array Three positions with the same availability and different descriptive types. */
    private function positions(): array
    {
        $rows = [];
        foreach (['standard', 'wheelchair', 'child'] as $index => $type) {
            $rows[] = ['id' => $index + 1, 'key' => str_pad((string) ($index + 1), 32, '0'),
                'area' => 'area:1', 'row' => 'A', 'label' => (string) ($index + 1), 'type' => $type,
                'x' => 30 + $index * 40, 'y' => 30, 'size' => 20, 'counts_capacity' => true,
                'disabled' => false, 'reserved' => false, 'owner' => 0];
        }
        return $rows;
    }

    /** @return void A descriptive type changes neither capacity nor manual/automatic eligibility. */
    public function testDescriptiveTypesRemainSelectable(): void
    {
        $seats = $this->positions();
        $result = JemSeatPlanValidator::validate($seats, 3, ['width' => 200, 'height' => 100], true);
        self::assertSame([], $result['errors']);
        self::assertSame(3, $result['physical']);
        self::assertSame(3, $result['usable']);
        self::assertSame([1, 2, 3], JemSeatAllocation::choose($seats, ['area:1' => 3], 0, false));
        self::assertSame([2, 3], JemSeatAllocation::choose($seats, ['area:1' => 2], 0, false, [2, 3]));
    }

    /** @return void Wheelchair/child symbols survive normalisation without changing position identity. */
    public function testDescriptiveSymbolsRoundTrip(): void
    {
        $seats = $this->positions();
        $seats[1]['symbol'] = 'wheelchair';
        $seats[2]['symbol'] = 'child';
        $drawing = JemSeatPlanDrawing::normalise(['canvas' => ['width' => 200, 'height' => 100], 'seats' => $seats]);
        self::assertCount(3, $drawing['appearance']);
        self::assertSame('none', $drawing['appearance'][$seats[0]['key']]['symbol']);
        self::assertSame('wheelchair', $drawing['appearance'][$seats[1]['key']]['symbol']);
        self::assertSame('child', $drawing['appearance'][$seats[2]['key']]['symbol']);
    }

    /** @return void New icon choices do not permit executable or externally loaded symbols. */
    public function testUnknownSymbolsStayRejected(): void
    {
        foreach (['<script>alert(1)</script>', 'https://example.invalid/icon.svg', '__proto__', 'constructor', []] as $symbol) {
            $seats = $this->positions();
            $seats[0]['symbol'] = $symbol;
            try {
                JemSeatPlanDrawing::normalise(['canvas' => ['width' => 200, 'height' => 100], 'seats' => $seats]);
                self::fail('Untrusted icon accepted');
            } catch (InvalidArgumentException $error) {
                self::assertSame('Invalid seat symbol', $error->getMessage());
            }
        }
    }
}
