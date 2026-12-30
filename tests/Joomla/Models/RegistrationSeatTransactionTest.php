<?php

declare(strict_types=1);

use Joomla\Database\DatabaseFactory;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Exercise the real writer with connection-local temporary tables, never site records. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RegistrationSeatTransactionTest extends TestCase
{
    private object $db;
    private bool $history;

    /** @return void Load Joomla's driver and isolate every table used by these transactions. */
    protected function setUp(): void
    {
        $joomla = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!$joomla || getenv('JEM_TEST_TEMP_TABLES') !== '1') {
            self::markTestSkipped('Set JEM_TEST_JOOMLA_ROOT and JEM_TEST_TEMP_TABLES=1 for isolated SQL tests.');
        }
        $loader = require $joomla . '/libraries/vendor/autoload.php';
        $loader->addPsr4('Joomla\\CMS\\', $joomla . '/libraries/src');
        require_once $joomla . '/configuration.php';
        require_once JEM_TEST_ROOT . '/tests/Support/cancellation_window_methods.php';
        eval('final class JemHelper { use JemCancellationWindowFixtureMethods; }');
        \Joomla\CMS\Factory::$config = new \Joomla\Registry\Registry(['offset' => 'UTC']);
        require_once JEM_TEST_ROOT . '/site/classes/registrationtransition.class.php';
        if (is_file(JEM_TEST_ROOT . '/site/classes/registrationidentity.class.php')) {
            require_once JEM_TEST_ROOT . '/site/classes/registrationidentity.class.php';
        }
        require_once JEM_TEST_ROOT . '/site/classes/registrationservice.class.php';
        $config = new JConfig();
        $prefix = 'q2519_' . bin2hex(random_bytes(4)) . '_';
        $this->db = (new DatabaseFactory())->getDriver('mysqli', [
            'host' => $config->host, 'user' => $config->user, 'password' => $config->password,
            'database' => $config->db, 'prefix' => $prefix,
        ]);
        $this->history = method_exists(JemRegistrationService::class, 'commercialItems');
        $schema = file_get_contents(JEM_TEST_ROOT . '/admin/sql/install.mysql.utf8.sql');
        // Use this branch's schema, not the installed JEM version. No site records are read.
        // TEMPORARY tables disappear when this connection closes.
        foreach (['events', 'register', 'config', 'register_history', 'register_capacity_allocations', 'ticket_operations'] as $name) {
            if (!$this->history && !in_array($name, ['events', 'register'], true)) {
                continue;
            }
            self::assertSame(1, preg_match('/CREATE TABLE IF NOT EXISTS `#__jem_' . preg_quote($name, '/')
                . '`\s*\(.*?\)\s*ENGINE=[^;]+;/s', $schema, $matches));
            $this->db->setQuery(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $matches[0]))->execute();
        }
        if ($this->history) {
            $setting = (object) ['keyname' => 'registration_schema_ready', 'value' => '1'];
            $this->db->insertObject('#__jem_config', $setting);
        }
        $this->db->setQuery('CREATE TEMPORARY TABLE #__users (id INT PRIMARY KEY, block TINYINT, activation VARCHAR(100))')->execute();
        $this->db->setQuery("INSERT INTO #__users VALUES (15,0,''),(16,0,''),(17,0,'')")->execute();
        foreach ([7, 8] as $id) {
            $event = (object) [
                'id' => $id, 'title' => 'Capacity regression ' . $id, 'alias' => 'capacity-' . $id,
                'dates' => '2099-12-01', 'maxplaces' => 6, 'minbookeduser' => 1, 'maxbookeduser' => 5,
                'unregistra' => 1, 'published' => 1, 'waitinglist' => 1, 'event_status' => 'scheduled',
                'introtext' => '', 'fulltext' => '', 'created_by_alias' => '', 'metadata' => '{}',
            ];
            $this->db->insertObject('#__jem_events', $event);
        }
        foreach ([[41, 7, 15, 1, 0], [42, 7, 16, 4, 0], [43, 7, 17, 1, 1],
            [51, 8, 15, 1, 0], [52, 8, 16, 4, 0], [53, 8, 17, 1, 1]] as [$id, $event, $uid, $places, $waiting]) {
            $row = (object) ['id' => $id, 'event' => $event, 'uid' => $uid, 'places' => $places,
                'status' => 1, 'waiting' => $waiting, 'uregdate' => '2026-11-12 10:00:00', 'uip' => '', 'comment' => ''];
            if ($this->history) {
                $row->reference = 'JEM-' . str_pad((string) $id, 12, '0', STR_PAD_LEFT);
                $row->revision = 1;
            }
            $this->db->insertObject('#__jem_register', $row);
        }
    }

    /** @return void The central writer commits seats, area allocations and history as one revision. */
    public function testSeatAllocationAndCancellationShareRegistrationTransaction(): void
    {
        foreach (explode(';', file_get_contents(JEM_TEST_ROOT . '/admin/sql/seatplans.mysql.utf8.sql')) as $sql) {
            if (trim($sql) !== '') {
                $this->db->setQuery(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $sql))->execute();
            }
        }
        $snapshot = ['schema' => 'jem-venue-capacity/v1', 'spaces' => [[
            'code' => 'room', 'name' => 'Cinema', 'layout' => ['id' => 10, 'revision' => 1],
            'capacity_areas' => [['id' => 11, 'code' => 'general', 'name' => 'General', 'published' => 1, 'capacity' => 6]],
        ]], 'seating' => ['schema' => 'jem-event-seating/v1', 'plans' => [['plan_id' => 1]], 'reserved' => []]];
        $this->db->setQuery('UPDATE #__jem_events SET capacity_mode=\'areas\', venue_snapshot='
            . $this->db->quote(json_encode($snapshot)) . ' WHERE id=7')->execute();
        $this->db->setQuery('UPDATE #__jem_register SET places=1 WHERE id=42')->execute();
        $plan = (object) ['id' => 1, 'venue_layout_id' => 10, 'revision' => 1, 'published' => 1,
            'geometry' => '{}', 'created' => '2026-01-01 00:00:00', 'modified' => '2026-01-01 00:00:00',
            'created_by' => 1, 'modified_by' => 1];
        $this->db->insertObject('#__jem_seat_plans', $plan);
        foreach (range(1, 6) as $id) {
            $seat = (object) ['id' => $id, 'plan_id' => 1, 'area_code' => 'general',
                'seat_key' => str_pad(dechex($id), 32, '0', STR_PAD_LEFT), 'row_label' => 'A',
                'seat_label' => (string) $id, 'position_x' => 20 * $id, 'position_y' => 40];
            $this->db->insertObject('#__jem_seat_plan_seats', $seat);
        }
        foreach ([[41, 1], [42, 3]] as [$registration, $seat]) {
            $this->db->setQuery('INSERT INTO #__jem_event_seats (event_id,seat_id,register_id,registration_revision) VALUES (7,' . $seat . ',' . $registration . ',1)')->execute();
            $allocation = (object) ['register_id' => $registration, 'registration_revision' => 1, 'event_id' => 7,
                'venue_capacity_area_id' => 11, 'venue_layout_id' => 10, 'area_code' => 'general', 'quantity' => 1];
            $this->db->insertObject('#__jem_register_capacity_allocations', $allocation);
        }
        $writer = new JemRegistrationService($this->db);
        $change = ['id' => 41, 'event' => 7, 'places' => 2];
        $options = [
            'respectPlaces' => true, 'capacityAllocations' => ['area:11' => 2], 'seatSelection' => [1, 2],
        ];
        try {
            $writer->save($change, $options);
            self::fail('An extension must respect the earlier waiting request.');
        } catch (RuntimeException $error) {
            self::assertSame(JemRegistrationService::CHANGE_UNAVAILABLE, $error->getMessage());
        }
        $this->db->setQuery('UPDATE #__jem_register SET status=-1, waiting=0 WHERE id=43')->execute();
        $result = $writer->save($change, $options);
        self::assertSame(2, (int) $result->after->revision);
        self::assertContains('seat_allocations', $result->transition->changedFields);
        $audit = json_decode($this->db->setQuery('SELECT change_snapshot FROM #__jem_register_history'
            . ' WHERE registration_id=41 ORDER BY id DESC LIMIT 1')->loadResult(), true);
        self::assertCount(1, $audit['seating']['before']);
        self::assertCount(2, $audit['seating']['after']);
        try {
            $writer->save(['id' => 42, 'event' => 7, 'places' => 2], [
                'respectPlaces' => true, 'capacityAllocations' => ['area:11' => 2], 'seatSelection' => [2, 3],
            ]);
            self::fail('Occupied seat must reject the entire registration change.');
        } catch (DomainException $error) {
            self::assertSame('COM_JEM_SEATING_UNAVAILABLE', $error->getMessage());
        }
        self::assertSame(1, (int) $this->db->setQuery('SELECT revision FROM #__jem_register WHERE id=42')->loadResult());
        self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_register_history WHERE registration_id=42')->loadResult());
        $cancelled = $writer->save(['id' => 41, 'event' => 7, 'places' => 1], [
            'respectPlaces' => true, 'capacityAllocations' => ['area:11' => 1], 'seatSelection' => [2],
        ]);
        self::assertSame(3, (int) $cancelled->after->revision);
        self::assertSame([2], array_map('intval', $this->db->setQuery(
            'SELECT seat_id FROM #__jem_event_seats WHERE register_id=41')->loadColumn()));
        $entry = (object) ['operation_reference' => JemRegistrationIdentity::generateOperationReference(),
            'fingerprint' => hash('sha256', 'seat entry'), 'registration_id' => 41,
            'registration_reference' => $cancelled->after->reference, 'registration_revision' => 3,
            'event_id' => 7, 'event_title' => 'Capacity regression 7', 'action' => 'admission', 'quantity' => 1,
            'allocations' => '{"area:11":1}', 'seat_ids' => '["2"]', 'actor_user_id' => 99,
            'occurred' => '2026-11-15 12:00:00'];
        $this->db->insertObject('#__jem_ticket_operations', $entry);
        try {
            $writer->cancelByIds([41], 7, ['actorId' => 99, 'source' => 'seat-test']);
            self::fail('An admitted seat must not be released for a second customer.');
        } catch (DomainException $error) {
            self::assertSame('COM_JEM_RELOCATION_ALREADY_ENTERED', $error->getMessage());
        }
        self::assertSame(3, (int) $this->db->setQuery('SELECT revision FROM #__jem_register WHERE id=41')->loadResult());
        self::assertSame([2], array_map('intval', $this->db->setQuery(
            'SELECT seat_id FROM #__jem_event_seats WHERE register_id=41')->loadColumn()));
    }
}
