<?php
declare(strict_types=1);

use Joomla\CMS\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Publication policy and event-start composition with real promotion code and isolated SQL records. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WaitingListPublicationBoundaryTest extends TestCase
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
            'CREATE TABLE #__jem_events (id INT PRIMARY KEY,maxplaces INT,waitinglist INT,reservedplaces INT,event_status TEXT,attribs TEXT,pricing_mode TEXT,capacity_mode TEXT,venue_snapshot TEXT,dates TEXT,times TEXT,start_utc TEXT,timezone_mode TEXT,timezone TEXT,locid INT,registra INT,registra_from TEXT,registra_until TEXT,published INT,publish_up TEXT,publish_down TEXT,access INT)',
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

    /** @return iterable<string, array{array, bool, string}> Publication boundaries and adjacent guards in both branches. */
    public static function scenarios(): iterable
    {
        yield 'published future' => [[], true, ''];
        yield 'unpublished' => [['published' => 0], false, 'event_not_published'];
        yield 'archived' => [['published' => 2], false, 'event_not_published'];
        yield 'trashed' => [['published' => -2], false, 'event_not_published'];
        yield 'future publication' => [['up_delta' => 3600], false, 'event_not_published'];
        yield 'expired publication' => [['down_delta' => -3600], false, 'event_not_published'];
        yield 'publication starts now' => [['up_delta' => 0], true, ''];
        yield 'publication ends now' => [['down_delta' => 0], false, 'event_not_published'];
        yield 'active window' => [['up_delta' => -3600, 'down_delta' => 3600], true, ''];
        yield 'legacy zero dates' => [['zero_dates' => true], true, ''];
        yield 'unpublished manual' => [['published' => 0, 'mode' => 'manual'], false, 'event_not_published'];
        yield 'archived manual' => [['published' => 2, 'mode' => 'manual'], false, 'event_not_published'];
        yield 'trashed manual' => [['published' => -2, 'mode' => 'manual'], false, 'event_not_published'];
        yield 'future publication manual' => [['up_delta' => 3600, 'mode' => 'manual'], false, 'event_not_published'];
        yield 'expired publication manual' => [['down_delta' => -3600, 'mode' => 'manual'], false, 'event_not_published'];
        yield 'restricted access published' => [['access' => 3], true, ''];
        yield 'cancelled takes priority' => [['event_status' => 'cancelled', 'published' => 0], false, 'event_cancelled'];
        yield 'postponed takes priority' => [['event_status' => 'postponed', 'published' => 0], false, 'event_postponed'];
        yield 'started published' => [['delta' => -3600], false, 'event_started'];
        yield 'started unpublished' => [['delta' => -3600, 'published' => 0], false, 'event_started'];
        yield 'open unpublished' => [['open' => true, 'published' => 0], false, 'event_not_published'];
        yield 'open published' => [['open' => true], true, ''];
        yield 'future venue New York missing UTC' => [['tz' => 'America/New_York', 'timezone_mode' => 'venue', 'cache' => false], true, ''];
        yield 'started venue Tokyo missing UTC' => [['delta' => -3600, 'tz' => 'Asia/Tokyo', 'timezone_mode' => 'venue', 'cache' => false], false, 'event_started'];
        yield 'publication UTC independent of event Tokyo' => [['tz' => 'Asia/Tokyo', 'timezone_mode' => 'custom', 'up_delta' => 1800], false, 'event_not_published'];
        yield 'publication UTC independent of Joomla New York' => [['offset' => 'America/New_York', 'down_delta' => -1800], false, 'event_not_published'];
        yield 'automatic disabled' => [['automatic' => 0], false, 'automatic_disabled'];
        yield 'waiting list closed' => [['waitinglist' => 0], false, 'waiting_list_unavailable'];
        yield 'earlier registration deadline' => [['registra' => 2, 'closed_registration' => true], true, ''];
        yield 'unpublished after place release' => [['published' => 0, 'release' => true], false, 'event_not_published'];
        if (is_file(JEM_TEST_ROOT . '/site/classes/pricedregistration.class.php')) {
            yield 'priced published' => [['priced' => true], true, ''];
            yield 'priced unpublished' => [['priced' => true, 'published' => 0], false, 'event_not_published'];
        }
    }

    /**
     * @param array $case Event/clock configuration, relative to the current instant.
     * @param bool $promotes Whether the existing waiting attendee should be confirmed.
     * @param string $reason Expected successful promotion or skip reason.
     * @return void Verify persisted queue state and absence of notifications when promotion is stopped.
     */
    #[DataProvider('scenarios')]
    public function testPromotionPublicationBoundary(array $case, bool $promotes, string $reason): void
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
            'published' => $case['published'] ?? 1, 'access' => $case['access'] ?? 1,
            'publish_up' => !empty($case['zero_dates']) ? '0000-00-00 00:00:00' : (isset($case['up_delta']) ? gmdate('Y-m-d H:i:s', $now + $case['up_delta']) : null),
            'publish_down' => !empty($case['zero_dates']) ? '0000-00-00 00:00:00' : (isset($case['down_delta']) ? gmdate('Y-m-d H:i:s', $now + $case['down_delta']) : null),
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
        $manualRefusal = ($case['mode'] ?? 'automatic') === 'manual' && $reason === 'event_not_published';
        self::assertSame(!$manualRefusal, $result->success, $result->reason);
        self::assertSame($reason, $result->reason);
        self::assertSame($promotes ? [2] : [], $result->promotedIds);
        self::assertSame($promotes ? 0 : 1, (int) $this->db->setQuery('SELECT waiting FROM #__jem_register WHERE id=2')->loadResult());
        $messages = array_filter(JemFactory::$notifications, static fn ($call) => $call[0] === 'onUserOnOffWaitinglist');
        self::assertCount($promotes ? 1 : 0, $messages);
        if (!$promotes) {
            self::assertSame($before, $this->db->setQuery('SELECT * FROM #__jem_register ORDER BY id')->loadAssocList());
            self::assertSame([], JemFactory::$notifications, 'No notification or audit operation should be dispatched.');
        }
        if (in_array($reason, ['event_started', 'event_not_published'], true)) {
            self::assertTrue($result->skipped);
            self::assertSame(1, $result->waitingAfter);
            self::assertSame(1, $result->availableAfter);
        }
        if ($reason === 'event_not_published') {
            // Restoring publication allows the same waiting row to be considered on the next reconciliation.
            $this->db->setQuery('UPDATE #__jem_events SET published=1,publish_up=NULL,publish_down=NULL WHERE id=1')->execute();
            $retry = JemWaitingListPromotion::promote(1, ['mode' => 'automatic', 'actorId' => 100]);
            self::assertTrue($retry->success);
            self::assertSame([2], $retry->promotedIds);
            self::assertSame(0, (int) $this->db->setQuery('SELECT waiting FROM #__jem_register WHERE id=2')->loadResult());
            self::assertCount(1, array_filter(JemFactory::$notifications, static fn ($call) => $call[0] === 'onUserOnOffWaitinglist'));
        }
    }
}
