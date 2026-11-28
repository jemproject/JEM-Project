<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once JEM_TEST_ROOT . '/admin/classes/seatplandrawing.class.php';
require_once JEM_TEST_ROOT . '/admin/classes/seatplanvalidator.class.php';

/** Visual metadata round trips independently of admission inventory and seat identity. */
final class SeatPlanDrawingTest extends TestCase
{
    /** @return array One known seat and an empty visual document. */
    private function document(): array
    {
        return ['canvas' => ['width' => 400, 'height' => 300], 'drawing' => [], 'seats' => [
            ['key' => str_repeat('a', 32), 'row' => 'A', 'label' => '1', 'type' => 'standard',
                'x' => 100, 'y' => 100, 'size' => 16, 'angle' => 30, 'fill' => '#FFCC00', 'stroke' => '#123456'],
        ]];
    }

    public function testColourAndAngleDoNotChangeSeatIdentityOrCapacity(): void
    {
        $document = $this->document();
        $drawing = JemSeatPlanDrawing::normalise($document);
        self::assertSame(['angle' => 30.0, 'fill' => '#ffcc00', 'stroke' => '#123456', 'zone' => '', 'symbol' => 'none', 'width' => 16.0, 'height' => 16.0], $drawing['appearance'][str_repeat('a', 32)]);
        $result = JemSeatPlanValidator::validate($document['seats'], 1, $document['canvas'], true);
        self::assertSame([], $result['errors']);
        self::assertSame(1, $result['physical']);
    }

    public function testQuadraticOutlineFloorAndScreenRoundTrip(): void
    {
        $document = $this->document();
        $document['drawing'] = ['floor' => -1, 'floor_label' => 'Lower circle', 'outline' => [
            ['x' => 10, 'y' => 10, 'cx' => 150, 'cy' => 30], ['x' => 300, 'y' => 10],
            ['x' => 300, 'y' => 280], ['x' => 10, 'y' => 280],
        ], 'objects' => [
            ['key' => str_repeat('b', 32), 'kind' => 'screen', 'label' => 'Screen', 'x' => 150, 'y' => 40,
                'width' => 200, 'height' => 30, 'angle' => 0],
        ]];
        $drawing = JemSeatPlanDrawing::normalise($document);
        self::assertSame(-1, $drawing['floor']);
        self::assertSame(150.0, $drawing['outline'][0]['cx']);
        self::assertSame('screen', $drawing['objects'][0]['kind']);
        self::assertArrayNotHasKey('counts_capacity', $drawing['objects'][0]);
        $copy = json_decode(json_encode($drawing, JSON_THROW_ON_ERROR), true, 32, JSON_THROW_ON_ERROR);
        $document['drawing'] = $copy;
        self::assertSame($drawing, JemSeatPlanDrawing::normalise($document));
    }

    public function testInvalidVisualInputsAreRejected(): void
    {
        foreach ([
            ['floor' => 1.5], ['floor' => 1000], ['floor_label' => '<script>'],
            ['outline' => [['x' => 1, 'y' => 2]]],
            ['outline' => [['x' => 1, 'y' => 2, 'cx' => INF, 'cy' => 2], ['x' => 10, 'y' => 2], ['x' => 1, 'y' => 20]]],
            ['objects' => [['key' => str_repeat('a', 32), 'kind' => 'script']]],
        ] as $drawing) {
            $document = $this->document();
            $document['drawing'] = $drawing;
            try {
                JemSeatPlanDrawing::normalise($document);
                self::fail('Invalid visual metadata accepted');
            } catch (InvalidArgumentException $error) {
                self::assertNotSame('', $error->getMessage());
            }
        }
    }

    /** @return void Zones survive editing without creating another capacity or identity. */
    public function testZoneRoundTripsAndRejectsMarkup(): void
    {
        $document = $this->document();
        $document['seats'][0]['zone'] = 'Block 2';
        $drawing = JemSeatPlanDrawing::normalise($document);
        self::assertSame('Block 2', $drawing['appearance'][str_repeat('a', 32)]['zone']);
        self::assertSame(1, JemSeatPlanValidator::validate($document['seats'], 1, $document['canvas'], true)['physical']);
        $document['seats'][0]['zone'] = '<img src=x>';
        $this->expectException(InvalidArgumentException::class);
        JemSeatPlanDrawing::normalise($document);
    }

    public function testCssPayloadCannotBeStoredAsColour(): void
    {
        $document = $this->document();
        $document['seats'][0]['fill'] = 'url(https://example.invalid/tracking)';
        $this->expectException(InvalidArgumentException::class);
        JemSeatPlanDrawing::normalise($document);
    }

    public function testRotationUsesActualFootprintAtTheCanvasBoundary(): void
    {
        $document = $this->document();
        $document['seats'][0]['x'] = 8;
        $result = JemSeatPlanValidator::validate($document['seats'], 1, $document['canvas']);
        self::assertSame('position', $result['errors'][0]['code']);
        $document['seats'][0]['angle'] = 0;
        self::assertSame([], JemSeatPlanValidator::validate($document['seats'], 1, $document['canvas'])['errors']);
    }

    public function testRotatedFootprintsAreCheckedWithoutBoundingBoxFalsePositives(): void
    {
        $a = $this->document()['seats'][0];
        $a['angle'] = 45;
        $b = $a;
        $b['key'] = str_repeat('b', 32);
        $b['label'] = '2';
        $b['x'] = 117;
        $b['y'] = 117;
        $canvas = ['width' => 400, 'height' => 300];
        self::assertSame([], JemSeatPlanValidator::validate([$a, $b], 2, $canvas)['errors']);
        $b['y'] = 100;
        self::assertContains('overlap', array_column(JemSeatPlanValidator::validate([$a, $b], 2, $canvas)['errors'], 'code'));
    }
    /** @return void Decorative geometry and seat icons round trip without creating inventory. */
    public function testShapePaletteAndRectangularSeatAppearance(): void
    {
        $document = $this->document();
        $document['seats'][0] += ['symbol' => 'armchair', 'width' => 28, 'height' => 20];
        foreach (['rectangle', 'ellipse', 'line', 'stairs'] as $index => $kind) {
            $document['drawing']['objects'][] = ['key' => str_pad(dechex($index + 1), 32, '0', STR_PAD_LEFT),
                'kind' => $kind, 'label' => 'Room furniture', 'x' => 200, 'y' => 200, 'width' => 80, 'height' => 20];
        }
        $drawing = JemSeatPlanDrawing::normalise($document);
        self::assertCount(4, $drawing['objects']);
        self::assertSame('armchair', $drawing['appearance'][str_repeat('a', 32)]['symbol']);
        self::assertSame(28.0, $drawing['appearance'][str_repeat('a', 32)]['width']);
        self::assertSame(1, JemSeatPlanValidator::validate($document['seats'], 1, $document['canvas'])['physical']);
    }

    /** @return void Pinned backgrounds cannot resolve URLs, scripts or paths outside venue media. */
    public function testUnsafeBackgroundsAreRejected(): void
    {
        foreach (['https://example.org/a.png', 'images/jem/venues/../private.png',
            'images/jem/venues/a.svg', 'configuration.php', null, ['image.png']] as $path) {
            self::assertSame('', JemSeatPlanDrawing::backgroundUrl($path));
        }
    }

}
