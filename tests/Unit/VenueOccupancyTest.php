<?php
/**
 * @package JEM
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once JEM_TEST_ROOT . '/admin/classes/venueoccupancy.class.php';

final class VenueOccupancyTest extends TestCase
{
    public function testBothDirectionsOfEveryOverlapPolicyCombination(): void
    {
        foreach ([[[], [], true], [[1], [], true], [[1], [2], false], [[1, 2], [2, 3], true]] as [$a, $b, $shared]) {
            foreach ([false, true] as $allow) {
                foreach ([false, true] as $first) {
                    foreach ([false, true] as $second) {
                        $left = ['id' => 1, 'locid' => 7, 'rooms' => $a, 'registration' => $first];
                        $right = ['id' => 2, 'locid' => 7, 'rooms' => $b, 'registration' => $second];
                        $expected = !$shared ? 'free' : ($allow && !$first && !$second ? 'warn' : 'block');
                        self::assertSame($expected, JemVenueOccupancy::decision($left, $right, $allow));
                        self::assertSame($expected, JemVenueOccupancy::decision($right, $left, $allow));
                    }
                }
            }
        }
    }

    public function testProgrammeAndLifecycle(): void
    {
        $event = ['id' => 1, 'locid' => 8, 'registration' => true];
        $child = ['id' => 2, 'parent_event_id' => 1, 'locid' => 8];
        $other = ['id' => 3, 'locid' => 8];
        self::assertSame('free', JemVenueOccupancy::decision($event, $event, false));
        self::assertSame('free', JemVenueOccupancy::decision($event, $child, false));
        self::assertSame('free', JemVenueOccupancy::decision($child, $event, false));
        self::assertSame('block', JemVenueOccupancy::decision($child, $other + ['parent_event_id' => 1], false));
        self::assertSame('block', JemVenueOccupancy::decision($event, $other, true));
        self::assertSame('free', JemVenueOccupancy::decision($event, ['locid' => 9] + $other, false));
        self::assertSame('free', JemVenueOccupancy::decision($event, $other + ['published' => -2], false));
        self::assertSame('free', JemVenueOccupancy::decision($event, $other + ['event_status' => 'cancelled'], false));
        self::assertSame('block', JemVenueOccupancy::decision($event, $other + ['published' => 0], false));
    }

    public function testLegacyRoomSnapshotsAndExplicitRemoval(): void
    {
        $event = ['venue_snapshot' => '{"spaces":[{"id":"7"},{"id":8}]}'];
        self::assertSame([7, 8], JemVenueOccupancy::rooms($event));
        self::assertSame([], JemVenueOccupancy::rooms($event, ['assignments' => []]));
        self::assertSame([3], JemVenueOccupancy::rooms($event, ['assignments' => [['venue_space_id' => 3]]]));
    }
}
