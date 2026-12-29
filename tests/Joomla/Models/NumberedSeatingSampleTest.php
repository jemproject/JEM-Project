<?php
declare(strict_types=1);

use Joomla\Database\DatabaseFactory;
use Joomla\Database\DatabaseDriver;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;

/** Execute the complete bundled SQL on connection-local tables, never on live JEM data. */
final class NumberedSeatingSampleTest extends TestCase
{
    /** @return void Sample diagrams, snapshot references, capacities and prices agree after import. */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testCompleteSampleImportsWithUsableNumberedSeats(): void
    {
        $joomla = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!$joomla || getenv('JEM_TEST_TEMP_TABLES') !== '1') {
            self::markTestSkipped('Local Joomla and temporary-table opt-in required.');
        }
        $loader = require $joomla . '/libraries/vendor/autoload.php';
        $loader->addPsr4('Joomla\\CMS\\', $joomla . '/libraries/src');
        require_once $joomla . '/configuration.php';
        require_once JEM_TEST_ROOT . '/site/classes/eventseating.class.php';
        require_once JEM_TEST_ROOT . '/admin/classes/seatplanvalidator.class.php';
        require_once JEM_TEST_ROOT . '/admin/classes/seatplandrawing.class.php';
        $config = new JConfig();
        $db = (new DatabaseFactory())->getDriver('mysqli', ['host' => $config->host,
            'user' => $config->user, 'password' => $config->password, 'database' => $config->db,
            'prefix' => 'qsample_' . bin2hex(random_bytes(4)) . '_']);
        $schema = file_get_contents(JEM_TEST_ROOT . '/admin/sql/install.mysql.utf8.sql');
        preg_match_all('/CREATE TABLE IF NOT EXISTS `#__jem_[a-z_]+`\s*\(.*?\)\s*ENGINE=[^;]+;/s', $schema, $tables);
        self::assertGreaterThan(20, count($tables[0]));
        foreach ($tables[0] as $table) {
            $db->setQuery(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $table))->execute();
        }
        $sql = file_get_contents(JEM_TEST_ROOT . '/admin/assets/sampledata.sql');
        foreach (DatabaseDriver::splitSql($sql) as $query) {
            if (trim($query) !== '') {
                $db->setQuery($query)->execute();
            }
        }
        $service = new JemEventSeating($db);
        foreach ([25 => [40, 38, 0, ['8.00']], 26 => [3086, 3085, 31, ['15.00', '20.00', '30.00']]] as $id => $expected) {
            $event = $db->setQuery('SELECT * FROM #__jem_events WHERE id=' . $id)->loadObject();
            self::assertSame('profile', $event->venue_allocation_mode);
            self::assertSame($id === 25 ? 'Europe/Rome' : 'Europe/Madrid', $event->timezone);
            self::assertSame('custom', $event->timezone_mode);
            $snapshot = json_decode($event->venue_snapshot, true, 512, JSON_THROW_ON_ERROR);
            $inventory = $service->inventory($id, $snapshot);
            self::assertCount($expected[0], $inventory);
            self::assertSame($expected[1], (int) $event->maxplaces);
            self::assertCount($expected[2], $snapshot['seating']['reserved']);
            self::assertSame($expected[1], count(array_filter($inventory, static fn ($seat) => !$seat['disabled'] && $seat['counts_capacity'])));
            self::assertSame($expected[1], (int) $db->setQuery('SELECT SUM(capacity) FROM #__jem_capacity_pools WHERE event_id=' . $id)->loadResult());
            $prices = $db->setQuery('SELECT amount FROM #__jem_event_prices WHERE is_default=1 AND event_id=' . $id . ' ORDER BY amount')->loadColumn();
            self::assertSame($expected[3], $prices);
            foreach ($snapshot['seating']['reserved'] as $seatId) {
                self::assertContains($seatId, array_column($inventory, 'id'));
            }
            $venue = $db->setQuery('SELECT * FROM #__jem_venues WHERE id=' . (int) $event->locid)->loadObject();
            self::assertSame($id === 25 ? 'IT' : 'ES', $venue->country);
            self::assertSame($venue->country, $snapshot['country_code']);
            self::assertSame($venue->country, $event->pricing_country_code);
            self::assertNotEmpty($venue->latitude);
            self::assertNotEmpty($venue->longitude);
            self::assertSame($expected[2], (int) $event->reservedplaces);
            if ($id === 25) {
                foreach (['A', 'B', 'C', 'D'] as $row) {
                    $seats = array_values(array_filter($inventory, static fn ($seat) => $seat['row_label'] === $row));
                    usort($seats, static fn ($a, $b) => $a['position_x'] <=> $b['position_x']);
                    self::assertSame(['9','7','5','3','1','2','4','6','8','10'], array_column($seats, 'seat_label'));
                }
            } else {
                self::assertSame(12, (int) $db->setQuery('SELECT COUNT(*) FROM #__jem_event_prices WHERE event_id=26')->loadResult());
                self::assertSame(3, (int) $db->setQuery("SELECT COUNT(*) FROM #__jem_event_prices WHERE event_id=26 AND name='Club Teatro (-50%)' AND published=0")->loadResult());
                self::assertSame('seats', json_decode($event->attribs, true)['ticket_qr_mode']);
                $frontRow = array_column(array_filter($inventory, static fn ($seat) => $seat['area_code'] === 'central' && $seat['row_label'] === 'A'), 'id');
                self::assertSame($frontRow, $snapshot['seating']['reserved']);
                self::assertCount(14, array_unique(array_column($inventory, 'zone')));
                $central = $service->sector($id, $snapshot, 'area:5');
                self::assertCount(1260, $central['seats']);
                self::assertSame(['Left block', 'Right block'], array_values(array_unique(array_column($central['seats'], 'zone'))));
                self::assertCount(31, array_filter($central['seats'], static fn ($seat) => $seat['state'] === 'reserved' && !$seat['selectable']));
            }
            // Sample import must preserve remapped drawing keys and local media paths.
            require_once JEM_TEST_ROOT . '/admin/classes/sampledatafiles.php';
            $archive = new ZipArchive();
            self::assertTrue($archive->open(JEM_TEST_ROOT . '/admin/assets/sampledata.zip'));
            foreach ($snapshot['seating']['plans'] as $plan) {
                $geometry = json_decode($db->setQuery('SELECT geometry FROM #__jem_seat_plans WHERE id=' . (int) $plan['plan_id'])->loadResult(), true);
                foreach ($geometry['areas'] as $code => $drawing) {
                    $background = $drawing['background'];
                    self::assertNotFalse($archive->locateName(JemSampleDataFiles::MEDIA_COPIES[$background] ?? $background));
                    $keys = $db->setQuery('SELECT seat_key FROM #__jem_seat_plan_seats WHERE plan_id=' . (int) $plan['plan_id']
                        . ' AND area_code=' . $db->quote($code))->loadColumn();
                    $positions = $db->setQuery('SELECT seat_key AS `key`, row_label AS `row`, seat_label AS label, position_x AS x, position_y AS y, seat_size AS size, seat_type AS type, disabled, counts_capacity FROM #__jem_seat_plan_seats WHERE plan_id=' . (int) $plan['plan_id'] . ' AND area_code=' . $db->quote($code))->loadAssocList();
                    foreach ($positions as &$position) {
                        $position += $drawing['drawing']['appearance'][$position['key']];
                    }
                    unset($position);
                    $canvas = ['width' => $drawing['width'], 'height' => $drawing['height']];
                    $validation = JemSeatPlanValidator::validate($positions, count($positions), $canvas, true);
                    self::assertSame([], $validation['errors'], 'No overlaps or invalid positions: ' . $code);
                    $normal = JemSeatPlanDrawing::normalise(['canvas' => $canvas, 'seats' => $positions, 'drawing' => $drawing['drawing']]);
                    self::assertCount(count($positions), $normal['appearance']);
                    foreach ($keys as $key) {
                        self::assertSame('armchair', $drawing['drawing']['appearance'][$key]['symbol']);
                    }
                }
            }
            self::assertNotFalse($archive->locateName('images/jem/events/' . $event->image_path . '/' . $event->datimage));
            self::assertNotFalse($archive->locateName('images/jem/venues/' . $venue->image_path . '/' . $venue->locimage));
            $archive->close();
            self::assertSame(1, (int) $db->setQuery('SELECT COUNT(*) FROM #__jem_event_space_layouts WHERE event_id=' . $id)->loadResult());
        }
        self::assertSame(0, (int) $db->setQuery('SELECT COUNT(*) FROM #__jem_event_seats')->loadResult());
        self::assertSame(0, (int) $db->setQuery('SELECT COUNT(*) FROM #__jem_register WHERE event IN (25,26)')->loadResult());
        self::assertSame(0, (int) $db->setQuery('SELECT COUNT(*) FROM #__jem_ticket_operations')->loadResult());
    }
}
