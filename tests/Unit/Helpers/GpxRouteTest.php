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
