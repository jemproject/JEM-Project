<?php
declare(strict_types=1);

use Joomla\CMS\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Actual promotion/timezone code with SQL records; no real site, SMTP or concurrency claim. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WaitingListStartBoundaryTest extends TestCase
{
    private ?WaitingStartDriver $db = null;

    /** @return void Load Joomla libraries only, then create disposable SQLite records. */
    protected function setUp(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!is_file($root . '/libraries/vendor/autoload.php') || !extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Set JEM_TEST_JOOMLA_ROOT to read Joomla libraries; PDO SQLite is required.');
        }
        require_once $root . '/libraries/vendor/autoload.php';
        require_once JEM_TEST_ROOT . '/tests/Support/waiting_start_environment.php';
        $this->db = Factory::$db = new WaitingStartDriver(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 't_']);
        foreach ([
            'CREATE TABLE #__jem_events (id INT PRIMARY KEY,maxplaces INT,waitinglist INT,reservedplaces INT,event_status TEXT,attribs TEXT,pricing_mode TEXT,capacity_mode TEXT,venue_snapshot TEXT,dates TEXT,times TEXT,start_utc TEXT,timezone_mode TEXT,timezone TEXT,locid INT,registra INT,registra_from TEXT,registra_until TEXT,published INT DEFAULT 1,publish_up TEXT,publish_down TEXT)',
            'CREATE TABLE #__jem_venues (id INT PRIMARY KEY,timezone TEXT)',
            'CREATE TABLE #__jem_register (id INT PRIMARY KEY,event INT,uid INT,status INT,waiting INT,places INT,uregdate TEXT,revision INT,reserved_assigned INT DEFAULT 0)',
            'CREATE TABLE #__users (id INT PRIMARY KEY,block INT DEFAULT 0,activation TEXT DEFAULT NULL)',
            'CREATE TABLE #__jem_register_items (register_id INT,registration_revision INT,line_number INT,line_kind TEXT,quantity INT,capacity_pool_id INT,event_price_id INT)',
            'CREATE TABLE #__jem_capacity_pools (id INT,event_id INT,capacity INT)',
            'CREATE TABLE #__jem_event_prices (id INT,event_id INT,quota INT)',
            'INSERT INTO #__users (id) VALUES (100),(101),(102)',
            "INSERT INTO #__jem_register VALUES (1,1,100,1,0,1,'2026-11-01',1,0),(2,1,101,1,1,1,'2026-11-02',1,0)",
            "INSERT INTO #__jem_register_items VALUES (1,1,1,'admission',1,1,1),(2,1,1,'admission',1,1,1)",
            'INSERT INTO #__jem_capacity_pools VALUES (1,1,2)',
            'INSERT INTO #__jem_event_prices VALUES (1,1,2)',
        ] as $sql) {
            $this->db->setQuery($sql)->execute();
        }
    }

    /** @return void Release only the transient database. */
    protected function tearDown(): void
    {
        $this->db?->disconnect();
    }

    /** @return iterable<string, array{array, bool, string}> Date boundaries and adjacent guards in both branches. */
    public static function scenarios(): iterable
    {
        yield 'future' => [[], true, ''];
        yield 'past event save' => [['delta' => -86400], false, 'event_started'];
        yield 'past capacity release' => [['delta' => -86400, 'release' => true], false, 'event_started'];
        yield 'started one minute ago' => [['delta' => -60], false, 'event_started'];
        yield 'start boundary' => [['delta' => 0], false, 'event_started'];
        yield 'manual past' => [['delta' => -86400, 'mode' => 'manual'], true, ''];
        yield 'open date' => [['open' => true], true, ''];
        yield 'date only past' => [['delta' => -86400, 'date_only' => true], false, 'event_started'];
        yield 'date only future' => [['delta' => 86400, 'date_only' => true], true, ''];
        yield 'custom Tokyo past without UTC' => [['delta' => -3600, 'tz' => 'Asia/Tokyo', 'timezone_mode' => 'custom', 'cache' => false], false, 'event_started'];
        yield 'custom New York future without UTC' => [['tz' => 'America/New_York', 'timezone_mode' => 'custom', 'cache' => false], true, ''];
        yield 'venue Tokyo past without UTC' => [['delta' => -3600, 'tz' => 'Asia/Tokyo', 'timezone_mode' => 'venue', 'cache' => false], false, 'event_started'];
        yield 'venue New York future without UTC' => [['tz' => 'America/New_York', 'timezone_mode' => 'venue', 'cache' => false], true, ''];
        yield 'venue Tokyo past UTC' => [['delta' => -3600, 'tz' => 'Asia/Tokyo', 'timezone_mode' => 'venue'], false, 'event_started'];
        yield 'Joomla Madrid past without UTC' => [['delta' => -3600, 'tz' => 'Europe/Madrid', 'offset' => 'Europe/Madrid', 'cache' => false], false, 'event_started'];
        yield 'Joomla Madrid future without UTC' => [['tz' => 'Europe/Madrid', 'offset' => 'Europe/Madrid', 'cache' => false], true, ''];
        yield 'cancelled' => [['event_status' => 'cancelled'], false, 'event_cancelled'];
        yield 'postponed' => [['event_status' => 'postponed'], false, 'event_postponed'];
        yield 'automatic disabled' => [['automatic' => 0], false, 'automatic_disabled'];
        yield 'waiting list closed' => [['waitinglist' => 0], false, 'waiting_list_unavailable'];
        yield 'earlier registration deadline' => [['registra' => 2, 'closed_registration' => true], true, ''];
        yield 'full future event' => [['capacity' => 1], false, 'nothing_to_promote'];
        if (is_file(JEM_TEST_ROOT . '/site/classes/pricedregistration.class.php')) {
            yield 'priced future' => [['priced' => true], true, ''];
            yield 'priced past' => [['priced' => true, 'delta' => -86400], false, 'event_started'];
        }
    }

    /**
     * @param array $case Event/clock configuration, relative to the current instant.
     * @param bool $promotes Whether the existing waiting attendee should be confirmed.
     * @param string $reason Expected successful promotion or skip reason.
     * @return void Verify persisted queue state and absence of notifications when promotion is stopped.
     */
    #[DataProvider('scenarios')]
    public function testPromotionStartBoundary(array $case, bool $promotes, string $reason): void
    {
        $now = time();
        $start = (new DateTimeImmutable('@' . ($now + ($case['delta'] ?? 3600))))
            ->setTimezone(new DateTimeZone($case['tz'] ?? 'UTC'));
        Factory::$offset = $case['offset'] ?? 'UTC';
        $venue = (object) ['id' => 9, 'timezone' => $case['tz'] ?? 'UTC'];
        $this->db->insertObject('#__jem_venues', $venue);
        $event = (object) [
            'id' => 1, 'maxplaces' => $case['capacity'] ?? 2, 'waitinglist' => $case['waitinglist'] ?? 1,
            'reservedplaces' => 0, 'event_status' => $case['event_status'] ?? 'scheduled', 'attribs' => '{}',
            'pricing_mode' => !empty($case['priced']) ? 'single' : 'classic', 'capacity_mode' => 'classic',
            'venue_snapshot' => '{}', 'locid' => 9, 'dates' => !empty($case['open']) ? null : $start->format('Y-m-d'),
            'times' => !empty($case['date_only']) ? null : $start->format('H:i:s'),
            'start_utc' => ($case['cache'] ?? true) && empty($case['date_only']) ? gmdate('Y-m-d H:i:s', $now + ($case['delta'] ?? 3600)) : null,
            'timezone_mode' => $case['timezone_mode'] ?? 'joomla',
            'timezone' => ($case['timezone_mode'] ?? '') === 'custom' ? $case['tz'] : '',
            'registra' => $case['registra'] ?? 1,
            'registra_until' => !empty($case['closed_registration']) ? gmdate('Y-m-d H:i:s', $now - 3600) : null,
        ];
        $this->db->insertObject('#__jem_events', $event);
        if (!empty($case['release'])) {
            $this->db->setQuery("INSERT INTO #__jem_register VALUES (3,1,102,1,0,1,'2026-11-03',1,0)")->execute();
            $this->db->setQuery('UPDATE #__jem_register SET status=-1 WHERE id=3')->execute();
        }
        JemHelper::$settings = (object) ['showfroregistra' => 1, 'waitinglist_strategy' => 'strict', 'waitinglist_automatic' => $case['automatic'] ?? 1];
        $before = $this->db->setQuery('SELECT * FROM #__jem_register ORDER BY id')->loadAssocList();
        $result = JemWaitingListPromotion::promote(1, [
            'mode' => $case['mode'] ?? 'automatic', 'registrationIds' => [2], 'actorId' => 100,
            'source' => !empty($case['release']) ? 'administrator.attendees.status' : 'administrator.event.save',
        ]);
        self::assertTrue($result->success, $result->reason);
        self::assertSame($reason, $result->reason);
        self::assertSame($promotes ? [2] : [], $result->promotedIds);
        self::assertSame($promotes ? 0 : 1, (int) $this->db->setQuery('SELECT waiting FROM #__jem_register WHERE id=2')->loadResult());
        $messages = array_filter(JemFactory::$notifications, static fn ($call) => $call[0] === 'onUserOnOffWaitinglist');
        self::assertCount($promotes ? 1 : 0, $messages);
        if (!$promotes) {
            self::assertSame($before, $this->db->setQuery('SELECT * FROM #__jem_register ORDER BY id')->loadAssocList());
            self::assertSame([], JemFactory::$notifications, 'No notification or audit operation should be dispatched.');
        }
        if ($reason === 'event_started') {
            self::assertTrue($result->skipped);
            self::assertSame(1, $result->waitingAfter);
            self::assertSame(1, $result->availableAfter);
        }
    }
}
