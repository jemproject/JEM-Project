<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once JEM_TEST_ROOT . '/admin/classes/seatplanvalidator.class.php';

/** Physical capacity and collision rules are independent of Joomla and event pricing. */
final class SeatPlanValidatorTest extends TestCase
{
    /** @return array A valid labelled position within a small plan. */
    private function seat(int $number, float $x = 20, float $y = 20): array
    {
        return ['key' => str_pad(dechex($number), 32, '0', STR_PAD_LEFT), 'row' => 'A',
            'label' => (string) $number, 'type' => 'standard', 'x' => $x, 'y' => $y];
    }

    public function testDisabledSeatsRemainPartOfPhysicalCapacity(): void
    {
        $first = $this->seat(1);
        $second = $this->seat(2, 45);
        $second['disabled'] = true;
        $result = JemSeatPlanValidator::validate([$first, $second], 2, ['width' => 200, 'height' => 100], true);
        self::assertSame([], $result['errors']);
        self::assertSame(2, $result['physical']);
        self::assertSame(1, $result['usable']);
    }

    public function testAccessiblePositionsCountAndAuxiliarySpacesDoNot(): void
    {
        $wheelchair = $this->seat(1);
        $wheelchair['type'] = 'wheelchair';
        $stroller = $this->seat(2, 50);
        $stroller['type'] = 'stroller';
        $stroller['counts_capacity'] = false;
        $result = JemSeatPlanValidator::validate([$wheelchair, $stroller], 1, ['width' => 200, 'height' => 100], true);
        self::assertSame([], $result['errors']);
        self::assertSame(1, $result['physical']);
        self::assertSame(1, $result['usable']);
        self::assertSame(1, $result['auxiliary']);
    }

    public function testIncompleteDraftIsAllowedButCannotBePublished(): void
    {
        $canvas = ['width' => 200, 'height' => 100];
        self::assertSame([], JemSeatPlanValidator::validate([$this->seat(1)], 2, $canvas)['errors']);
        $publish = JemSeatPlanValidator::validate([$this->seat(1)], 2, $canvas, true);
        self::assertSame('capacity', $publish['errors'][0]['code']);
        self::assertSame(2, $publish['errors'][0]['expected']);
        self::assertSame(1, $publish['errors'][0]['actual']);
    }

    public function testExcessSeatsCannotBeHiddenByDisablingThem(): void
    {
        $second = $this->seat(2, 50);
        $second['disabled'] = true;
        $result = JemSeatPlanValidator::validate([$this->seat(1), $second], 1, ['width' => 200, 'height' => 100]);
        self::assertSame('capacity', $result['errors'][0]['code']);
    }

    public function testDuplicateLabelsAndIdentitiesAreRejected(): void
    {
        $first = $this->seat(1);
        $second = $first;
        $second['x'] = 70;
        $second['row'] = 'a';
        $result = JemSeatPlanValidator::validate([$first, $second], 2, ['width' => 200, 'height' => 100]);
        self::assertSame(['identity', 'label'], array_column($result['errors'], 'code'));
    }

    public function testOverlappingFootprintsAreRejectedWithoutIdenticalCoordinates(): void
    {
        $result = JemSeatPlanValidator::validate([$this->seat(1, 63), $this->seat(2, 70)], 2, ['width' => 200, 'height' => 100]);
        self::assertSame('overlap', $result['errors'][0]['code']);
        self::assertSame([0, 1], $result['errors'][0]['seats']);
    }

    public function testDifferentAreasCanReuseLabelsAndCoordinates(): void
    {
        foreach (['general', 'balcony'] as $area) {
            $result = JemSeatPlanValidator::validate([$this->seat(1)], 1, ['width' => 200, 'height' => 100], true);
            self::assertSame([], $result['errors'], $area);
        }
    }

    public function testInvalidAndExecutableGeometryIsRejected(): void
    {
        foreach (['x' => INF, 'y' => [], 'row' => '<svg>', 'type' => 'script', 'size' => -1, 'disabled' => 'false'] as $key => $value) {
            $seat = $this->seat(1);
            $seat[$key] = $value;
            $result = JemSeatPlanValidator::validate([$seat], 1, ['width' => 200, 'height' => 100]);
            self::assertSame('position', $result['errors'][0]['code'], $key);
        }
    }

    public function testCanvasBoundariesIncludeTheWholeFootprint(): void
    {
        $result = JemSeatPlanValidator::validate([$this->seat(1, 198)], 1, ['width' => 200, 'height' => 100]);
        self::assertSame('position', $result['errors'][0]['code']);
    }

    public function testLargeValidSectorUsesBoundedSpatialChecks(): void
    {
        $seats = [];
        for ($row = 0; $row < 100; ++$row) {
            for ($column = 0; $column < 100; ++$column) {
                $seats[] = $this->seat($row * 100 + $column + 1, 20 + $column * 20, 20 + $row * 20);
            }
        }
        $result = JemSeatPlanValidator::validate($seats, 10000, ['width' => 2200, 'height' => 2200], true);
        self::assertSame([], $result['errors']);
        self::assertSame(10000, $result['usable']);
    }

    public function testMassInvalidOverlapHasBoundedDiagnostics(): void
    {
        $seats = [];
        for ($index = 1; $index <= 10000; ++$index) {
            $seats[] = $this->seat($index);
        }
        $result = JemSeatPlanValidator::validate($seats, 10000, ['width' => 200, 'height' => 100]);
        self::assertContains('too_many_errors', array_column($result['errors'], 'code'));
        self::assertLessThan(150, count($result['errors']));
    }
    /** @return void Thin rectangular seats use their actual dimensions at boundaries and collisions. */
    public function testRectangularFootprintsAndRotation(): void
    {
        $a = $this->seat(1, 20, 10) + ['width' => 32, 'height' => 12];
        $b = $this->seat(2, 20, 25) + ['width' => 32, 'height' => 12];
        $canvas = ['width' => 200, 'height' => 100];
        self::assertSame([], JemSeatPlanValidator::validate([$a, $b], 2, $canvas)['errors']);
        $a['angle'] = 90;
        self::assertSame('position', JemSeatPlanValidator::validate([$a], 1, $canvas)['errors'][0]['code']);
        $a['angle'] = 0;
        $a['width'] = 65;
        self::assertSame('position', JemSeatPlanValidator::validate([$a], 1, $canvas)['errors'][0]['code']);
    }

}
