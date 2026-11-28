<?php
declare(strict_types=1);

use Joomla\CMS\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Exercise current promotion SQL, registration-window policy and recorded notifications. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WaitingListEligibilityBoundaryTest extends TestCase
{
    private ?WaitingStartDriver $db = null;

    /** @return void Load only Joomla libraries and create an isolated SQL database. */
    protected function setUp(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!is_file($root . '/libraries/vendor/autoload.php') || !extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires Joomla libraries and PDO SQLite; no installed site is changed.');
        }
        require_once $root . '/libraries/vendor/autoload.php';
        require_once JEM_TEST_ROOT . '/tests/Support/waiting_start_environment.php';
        $this->db = Factory::$db = new WaitingStartDriver(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 't_']);
        foreach ([
            'CREATE TABLE #__jem_events (id INT PRIMARY KEY,maxplaces INT,waitinglist INT,reservedplaces INT,event_status TEXT,attribs TEXT,pricing_mode TEXT,capacity_mode TEXT,venue_snapshot TEXT,dates TEXT,times TEXT,start_utc TEXT,timezone_mode TEXT,timezone TEXT,locid INT,registra INT,registra_from TEXT,registra_until TEXT,published INT,publish_up TEXT,publish_down TEXT)',
            'CREATE TABLE #__jem_register (id INT PRIMARY KEY,event INT,uid INT,status INT,waiting INT,places INT,uregdate TEXT,revision INT,reserved_assigned INT DEFAULT 0)',
            "CREATE TABLE #__users (id INT PRIMARY KEY,block INT DEFAULT 0,activation TEXT DEFAULT '')",
            'INSERT INTO #__users (id) VALUES (101),(102)',
            "INSERT INTO #__jem_register VALUES (1,1,101,1,1,1,'2026-11-01',1,0),(2,1,102,1,1,1,'2026-11-02',1,0)",
        ] as $sql) {
            $this->db->setQuery($sql)->execute();
        }
    }

    /** @return void Release the transient database. */
    protected function tearDown(): void
    {
        $this->db?->disconnect();
    }

    /** @return iterable<string,array{array,array,string}> Registration gates and global overrides. */
    public static function windows(): iterable
    {
        yield 'event open' => [[], [1], ''];
        yield 'global off' => [['global' => 0], [], 'registration_window_closed'];
        yield 'event off' => [['registra' => 0], [], 'registration_window_closed'];
        yield 'not started' => [['registra' => 2, 'from' => 3600], [], 'registration_window_closed'];
        yield 'deadline expired' => [['registra' => 2, 'until' => -3600], [], 'registration_window_closed'];
        yield 'deadline now' => [['registra' => 2, 'until' => 0], [], 'registration_window_closed'];
        yield 'opening now' => [['registra' => 2, 'from' => 0], [1], ''];
        yield 'timed open' => [['registra' => 2, 'from' => -3600, 'until' => 3600], [1], ''];
        yield 'global yes overrides event no' => [['global' => 1, 'registra' => 0], [1], ''];
        yield 'global yes overrides deadline' => [['global' => 1, 'registra' => 2, 'until' => -3600], [1], ''];
        yield 'global invalid' => [['global' => 99], [], 'registration_window_closed'];
        yield 'open date timed legacy' => [['open_date' => true, 'registra' => 2, 'until' => -3600], [1], ''];
        yield 'open date global off' => [['open_date' => true, 'global' => 0], [], 'registration_window_closed'];
        yield 'manual global off' => [['mode' => 'manual', 'global' => 0], [1], ''];
        yield 'manual deadline expired' => [['mode' => 'manual', 'registra' => 2, 'until' => -3600], [1], ''];
        yield 'unpublished precedence' => [['published' => 0, 'global' => 0], [], 'event_not_published'];
        yield 'started precedence' => [['start' => -3600], [], 'event_started'];
        yield 'cancelled precedence' => [['status' => 'cancelled'], [], 'event_cancelled'];
        yield 'postponed precedence' => [['status' => 'postponed'], [], 'event_postponed'];
    }

    /** @return iterable<string,array{array,array,string}> Active owners, preserved history and queue order. */
    public static function owners(): iterable
    {
        foreach (['strict', 'fill'] as $strategy) {
            foreach ([
                'active' => [[], [1]],
                'blocked first' => [['block' => 1], [2]],
                'unverified first' => [['activation' => 'pending-token'], [2]],
                'legacy activation zero' => [['activation' => '0'], [1]],
                'empty activation' => [['activation' => ''], [1]],
                'trimmed legacy zero' => [['activation' => ' 0 '], [1]],
                'null activation' => [['activation' => null], [1]],
                'deleted first' => [['deleted' => true], [2]],
                'legacy guest first' => [['guest' => true], [1]],
                'blocked alone' => [['block' => 1, 'alone' => true], []],
                'unverified alone' => [['activation' => 'pending-token', 'alone' => true], []],
                'manual blocked' => [['mode' => 'manual', 'block' => 1], [1]],
                'manual unverified' => [['mode' => 'manual', 'activation' => 'pending-token'], [1]],
            ] as $name => [$case, $expected]) {
                yield $strategy . ' ' . $name => [$case + ['strategy' => $strategy], $expected, $expected ? '' : 'nothing_to_promote'];
            }
        }
    }

    /**
     * @param array $case Isolated event/account configuration.
     * @param array $expected Promoted registration IDs.
     * @param string $reason Expected skip reason.
     * @return void Verify queue rows, counts and notification dispatches.
     */
    #[DataProvider('windows')]
    #[DataProvider('owners')]
    public function testEligibility(array $case, array $expected, string $reason): void
    {
        $now = time();
        $start = $now + ($case['start'] ?? 7200);
        $event = (object) ['id' => 1, 'maxplaces' => 1, 'waitinglist' => 1, 'reservedplaces' => 0,
            'event_status' => $case['status'] ?? 'scheduled', 'attribs' => '{}', 'pricing_mode' => 'classic',
            'capacity_mode' => 'classic', 'venue_snapshot' => '{}', 'dates' => empty($case['open_date']) ? gmdate('Y-m-d', $start) : null,
            'times' => gmdate('H:i:s', $start), 'start_utc' => gmdate('Y-m-d H:i:s', $start),
            'timezone_mode' => 'joomla', 'timezone' => '', 'locid' => 0, 'registra' => $case['registra'] ?? 1,
            'registra_from' => isset($case['from']) ? gmdate('Y-m-d H:i:s', $now + $case['from']) : null,
            'registra_until' => isset($case['until']) ? gmdate('Y-m-d H:i:s', $now + $case['until']) : null,
            'published' => $case['published'] ?? 1, 'publish_up' => null, 'publish_down' => null];
        $this->db->insertObject('#__jem_events', $event);
        $owner = (object) ['id' => 101, 'block' => $case['block'] ?? 0,
            'activation' => array_key_exists('activation', $case) ? $case['activation'] : ''];
        $this->db->updateObject('#__users', $owner, 'id', true);
        if (!empty($case['deleted'])) {
            $this->db->setQuery('DELETE FROM #__users WHERE id=101')->execute();
        }
        if (!empty($case['guest'])) {
            $this->db->setQuery('UPDATE #__jem_register SET uid=0 WHERE id=1')->execute();
        }
        if (!empty($case['alone'])) {
            $this->db->setQuery('DELETE FROM #__jem_register WHERE id=2')->execute();
        }
        JemHelper::$settings = (object) ['waitinglist_strategy' => $case['strategy'] ?? 'strict',
            'waitinglist_automatic' => 1, 'showfroregistra' => $case['global'] ?? 2];
        $before = $this->db->setQuery('SELECT * FROM #__jem_register ORDER BY id')->loadAssocList();
        $result = JemWaitingListPromotion::promote(1, ['mode' => $case['mode'] ?? 'automatic',
            'registrationIds' => [1], 'actorId' => 100]);
        self::assertTrue($result->success, $result->reason);
        self::assertSame($reason, $result->reason);
        self::assertSame($expected, $result->promotedIds);
        $after = $this->db->setQuery('SELECT * FROM #__jem_register ORDER BY id')->loadAssocList();
        self::assertCount(count($before), $after, 'Never delete ineligible queue records.');
        foreach ($after as $i => $row) {
            $original = $before[$i];
            if (in_array((int) $row['id'], $expected, true)) {
                self::assertSame(0, (int) $row['waiting']);
                unset($row['waiting'], $original['waiting']);
            }
            self::assertSame($original, $row, 'Preserve identity, quantities and historical data.');
        }
        self::assertSame(count($before) - count($expected), $result->waitingAfter);
        self::assertSame(1 - count($expected), $result->availableAfter);
        self::assertCount(count($expected), array_filter(JemFactory::$notifications,
            static fn ($call) => $call[0] === 'onUserOnOffWaitinglist'));
    }
}
