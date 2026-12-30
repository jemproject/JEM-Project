<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

require_once JEM_TEST_ROOT . '/site/classes/eventroutes.class.php';

final class GpxRouteTest extends TestCase
{
    private const HEAD = '<gpx version="1.1" xmlns="http://www.topografix.com/GPX/1/1" creator="Unit">';

    public function testRetryRetainsOnlyEditorDataAndFileReselectionIntent(): void
    {
        $drawing = ['segments' => [[[0, 1], [2, 3]]], 'waypoints' => []];
        $changes = [
            ['id' => 4, 'title' => '', 'drawing' => json_encode($drawing + ['path' => '/private/example']), 'upload' => 1],
            ['id' => 5, 'remove' => 1],
            ['title' => 'New', 'upload' => 1, 'tmp_name' => '/private/example', 'original' => '<gpx/>'],
            ['remove_library' => 7],
        ];
        self::assertSame([
            ['id' => 4, 'title' => '', 'drawing' => json_encode($drawing)],
            ['id' => 5, 'remove' => 1],
            ['title' => 'New', 'upload' => 1],
            ['remove_library' => 7],
        ], JemEventRoutes::retryChanges(json_encode($changes)));
    }

    public function testRetryRejectsInvalidInputAndUnrelatedFiles(): void
    {
        $nested = json_encode([['drawing' => json_encode(['segments' => [[['path' => '/private/example']]]])]]);
        foreach ([$nested, null, [], '', '{}', '[]', '[null]', '[{"id":[],"title":"Other"}]',
            '[{"title":"Other","drawing":[]}]', '{', 'null', '[{"tmp_name":"/private/example"}]', '[{"drawing":"invalid"}]',
            json_encode(array_fill(0, JemEventRoutes::MAX_ROUTES * 2 + 1, ['remove_library' => 1]))] as $input) {
            self::assertSame([], JemEventRoutes::retryChanges($input));
        }
    }

    public function testDraftIsScopedToOneEventIncludingNewEvents(): void
    {
        $changes = [['id' => 3, 'remove' => 1]];
        $draft = ['event' => 12, 'changes' => $changes];
        self::assertSame($changes, JemEventRoutes::draftForEvent($draft, 12));
        self::assertSame([], JemEventRoutes::draftForEvent($draft, 13));
        self::assertSame([], JemEventRoutes::draftForEvent($draft, 0));
        self::assertSame([], JemEventRoutes::draftForEvent(null, 0));
        self::assertSame([], JemEventRoutes::draftForEvent(['event' => 0, 'changes' => null], 0));
        $draft['event'] = 0;
        self::assertSame($changes, JemEventRoutes::draftForEvent($draft, 0));
        self::assertSame([], JemEventRoutes::draftForEvent($draft, 12));
    }

    public function testImportSkipsShortSegmentsWithoutBridgingSeparateTracks(): void
    {
        $xml = self::HEAD . '<rte/><trk><trkseg/><trkseg><trkpt lat="0" lon="0"/><trkpt lat="0" lon="0.01"/></trkseg>'
            . '<trkseg><trkpt lat="30" lon="30"/></trkseg>'
            . '<trkseg><trkpt lat="45" lon="12"/><trkpt lat="45.01" lon="12"/></trkseg></trk></gpx>';
        $route = JemGpx::parse($xml);
        self::assertSame([0, 1], array_keys($route['segments']));
        self::assertEqualsWithDelta(2224, $route['metres'], 2);
    }

    public function testImportStillRequiresAUsableSegment(): void
    {
        $this->expectExceptionMessage('COM_JEM_GPX_INVALID');
        JemGpx::parse(self::HEAD . '<trk><trkseg/><trkseg><trkpt lat="0" lon="0"/></trkseg></trk></gpx>');
    }

    public function testDrawingRoundTripDoesNotBridgeSegments(): void
    {
        $segments = [[[0,0,100],[0,0.01,120]], [[45,12,900],[45.01,12,880]]];
        $waypoints = [[0,0,'Water & <rest>']];
        $xml = JemGpx::encode(compact('segments', 'waypoints'), 'A & B');
        self::assertStringContainsString('version="1.1"', $xml);
        self::assertStringContainsString('A &amp; B', $xml);
        $route = JemGpx::parse($xml);
        self::assertEquals($segments, $route['segments']);
        self::assertEquals($waypoints, $route['waypoints']);
        self::assertEqualsWithDelta(2224, $route['metres'], 2);
        self::assertFalse($route['circular']);
        self::assertEquals(['low'=>100, 'high'=>900, 'ascent'=>20, 'descent'=>20], $route['elevation']);
    }

    public function testWaypointMetadataSurvivesEditingAndExport(): void
    {
        $segments = [[[0, 0, 10], [0, 1, 25]]];
        $waypoints = [
            [0, 0, 'Summit & view', 10.25, 'Summit'],
            [0, 0.1, 'Below sea level', -3, 'Valley'],
            [0, 0.2, 'KM 1', 0, 'Flag'],
            [0, 0.3, 'Water', null, 'Drinking Water'],
            [0, 0.4, 'Legacy'],
        ];
        $xml = JemGpx::encode(compact('segments', 'waypoints'), 'Demo');
        self::assertStringContainsString('<ele>10.25</ele><name>Summit &amp; view</name><sym>Summit</sym>', $xml);
        foreach ([$xml, str_replace(['version="1.1"', 'GPX/1/1'], ['version="1.0"', 'GPX/1/0'], $xml)] as $file) {
            $route = JemGpx::parse($file);
            self::assertEquals($waypoints, $route['waypoints']);
            self::assertSame(15.0, $route['elevation']['ascent']);
        }
    }

    public function testMarkerStylePreservesOnlySupportedPresentationValues(): void
    {
        $settings = JemEventRoutes::markerSettings([
            'marker_shape' => 'compact', 'km_colour' => '#fF9812', 'km_height' => '0',
            'peak_icon' => 'Star', 'valley_icon' => 'Unsupported', 'km_icon' => ['Flag'],
            'download' => 1,
        ]);
        self::assertSame('compact', $settings['marker_shape']);
        self::assertSame('#fF9812', $settings['km_colour']);
        self::assertSame(0, $settings['km_height']);
        self::assertSame('Star', $settings['peak_icon']);
        self::assertSame('Valley', $settings['valley_icon']);
        self::assertSame('Flag', $settings['km_icon']);
        self::assertArrayNotHasKey('download', $settings);
        self::assertSame(JemEventRoutes::markerSettings([]), JemEventRoutes::markerSettings([
            'km_colour' => 'red', 'marker_shape' => 'unknown',
        ]));
    }

    public function testRoutePointsAndIncompleteElevation(): void
    {
        $doc = self::HEAD . '<rte><rtept lat="0" lon="0"/><rtept lat="0" lon="1"><ele>100</ele></rtept>'
            . '<rtept lat="0" lon="0"/></rte></gpx>';
        foreach ([$doc, str_replace(['1.1','1/1'], ['1.0','1/0'], $doc)] as $xml) {
            $result = JemGpx::parse($xml);
            self::assertTrue($result['circular']);
            self::assertNull($result['elevation']);
            self::assertCount(3, $result['segments'][0]);
        }
    }

    public static function invalidFiles(): iterable
    {
        yield 'invalid waypoint elevation' => [self::HEAD . '<wpt lat="0" lon="0"><ele>12001</ele></wpt>'
            . '<rte><rtept lat="0" lon="0"/><rtept lat="0" lon="1"/></rte></gpx>'];
        yield 'non GPX' => ['<events/>'];
        yield 'incomplete XML' => [self::HEAD . '<trk>'];
        yield 'DTD' => ['<!DOCTYPE gpx>' . self::HEAD . '</gpx>'];
        yield 'waypoint only' => [self::HEAD . '<wpt lat="10" lon="5"/></gpx>'];
        yield 'single point' => [self::HEAD . '<rte><rtept lat="3" lon="5"/></rte></gpx>'];
        yield 'out of range' => [self::HEAD . '<rte><rtept lat="91" lon="5"/><rtept lat="1" lon="4"/></rte></gpx>'];
        yield 'missing longitude' => [self::HEAD . '<rte><rtept lat="1"/><rtept lat="2" lon="3"/></rte></gpx>'];
        yield 'no distance' => [self::HEAD . '<rte>' . str_repeat('<rtept lat="1" lon="4"/>', 2) . '</rte></gpx>'];
    }

    #[DataProvider('invalidFiles')]
    public function testBadInputIsRejected(string $xml): void
    {
        $this->expectException(InvalidArgumentException::class);
        JemGpx::parse($xml);
    }

    public function testSizeLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        JemGpx::parse(str_repeat(' ', JemGpx::MAX_BYTES + 1));
    }

    public function testPointLimit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        JemGpx::parse(self::HEAD . '<rte>' . str_repeat('<rtept lat="3" lon="4"/>', JemGpx::MAX_POINTS)
            . '<rtept lat="3" lon="5"/></rte></gpx>');
    }

    public function testDownloadCannotOverrideRouteVisibility(): void
    {
        $options = ['visible'=>1, 'download'=>1, 'access'=>3, 'download_access'=>2];
        self::assertFalse(JemEventRoutes::permitted($options, [2], true));
        self::assertTrue(JemEventRoutes::permitted($options, [3], false));
        self::assertFalse(JemEventRoutes::permitted($options, [3], true));
        self::assertTrue(JemEventRoutes::permitted($options, [2,3], true));
        $options['download'] = 0;
        self::assertFalse(JemEventRoutes::permitted($options, [2,3], true));
        $options['access'] = 0;
        self::assertTrue(JemEventRoutes::permitted($options, [1], false));
        $options['visible'] = 0;
        self::assertFalse(JemEventRoutes::permitted($options, [1], false));
    }
}
