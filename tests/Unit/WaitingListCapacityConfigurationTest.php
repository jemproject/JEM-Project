<?php
declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Execute capacity detection, SQL status reads and promotion rejection using disposable records. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WaitingListCapacityConfigurationTest extends TestCase
{
    private ?WaitingCapacityDriver $db = null;
    private const MESSAGE_KEY = 'COM_JEM_EVENT_PRICING_ERROR_EXACT_CAPACITY';

    /** @return void Read Joomla libraries only; use an in-memory database, never configuration.php. */
    protected function setUp(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!is_file($root . '/libraries/vendor/autoload.php') || !extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Set JEM_TEST_JOOMLA_ROOT to read Joomla libraries; PDO SQLite is required.');
        }
        require_once $root . '/libraries/vendor/autoload.php';
        require_once JEM_TEST_ROOT . '/tests/Support/waiting_capacity_environment.php';
        $this->db = Factory::$db = new WaitingCapacityDriver(['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 't_']);
        foreach ([
            'CREATE TABLE #__jem_events (id INT PRIMARY KEY,maxplaces INT,waitinglist INT,reservedplaces INT,pricing_mode TEXT,capacity_mode TEXT,venue_snapshot TEXT,event_status TEXT,attribs TEXT,dates TEXT,times TEXT,start_utc TEXT,timezone_mode TEXT,timezone TEXT,locid INT,registra INT DEFAULT 1,registra_from TEXT,registra_until TEXT,published INT DEFAULT 1,publish_up TEXT,publish_down TEXT)',
            'CREATE TABLE #__jem_register (id INT PRIMARY KEY,event INT,uid INT,status INT,waiting INT,places INT,uregdate TEXT)',
            "INSERT INTO #__jem_register VALUES (1,1,101,1,1,2,'2026-11-01'),(2,1,102,1,0,1,'2026-11-02')",
        ] as $sql) {
            $this->db->setQuery($sql)->execute();
        }
    }

    /** @return void Release only the transient database connection. */
    protected function tearDown(): void
    {
        $this->db?->disconnect();
    }

    /** @return iterable<string, array{array, string}> Invalid modes in automatic and manual promotion. */
    public static function invalidModes(): iterable
    {
        foreach ([
            'single' => ['pricing_mode' => 'single'],
            'multiple' => ['pricing_mode' => 'multiple'],
            'priced alias' => ['pricing_mode' => 'priced'],
            'configured' => ['capacity_mode' => 'configured'],
            'areas' => ['capacity_mode' => 'areas'],
            'numbered' => ['venue_snapshot' => '{"seating":{"plan_id":4}}'],
            'negative finite' => ['pricing_mode' => 'single', 'maxplaces' => -2],
            'closed queue' => ['capacity_mode' => 'areas', 'waitinglist' => 0],
        ] as $name => $fields) {
            foreach (['manual', 'automatic'] as $mode) {
                yield $name . ' ' . $mode => [$fields, $mode];
            }
        }
    }

    /**
     * @param array $fields Stored inconsistent configuration.
     * @param string $mode Promotion request mode.
     * @return void Reject before any writer/notification, retain all reservations and report a correction.
     */
    #[DataProvider('invalidModes')]
    public function testInvalidCapacityCannotSilentlySkipOrPromote(array $fields, string $mode): void
    {
        $this->insertEvent($fields);
        $before = $this->db->setQuery('SELECT * FROM #__jem_register ORDER BY id')->loadAssocList();
        $status = JemWaitingListPromotion::availability(1);
        self::assertSame(self::MESSAGE_KEY, $status->configurationError);
        self::assertSame(1, $status->waitingBefore);
        $result = JemWaitingListPromotion::promote(1, ['mode' => $mode, 'registrationIds' => [1], 'force' => true]);
        self::assertFalse($result->success);
        self::assertFalse($result->skipped);
        self::assertSame('invalid_capacity_configuration', $result->reason);
        self::assertSame([], $result->promotedIds);
        self::assertFalse($result->notified);
        self::assertSame($before, $this->db->setQuery('SELECT * FROM #__jem_register ORDER BY id')->loadAssocList());
    }

    /** @return iterable<string, array{array}> Supported zero classic and positive finite configurations. */
    public static function validModes(): iterable
    {
        yield 'classic zero' => [[]];
        yield 'classic empty snapshot' => [['venue_snapshot' => '{"seating":[]}']];
        yield 'classic malformed snapshot' => [['venue_snapshot' => 'bad JSON']];
        yield 'finite single' => [['maxplaces' => 12, 'pricing_mode' => 'single']];
        yield 'finite multiple' => [['maxplaces' => 12, 'pricing_mode' => 'multiple']];
        yield 'finite configured' => [['maxplaces' => 12, 'capacity_mode' => 'configured']];
        yield 'finite areas' => [['maxplaces' => 12, 'capacity_mode' => 'areas']];
        yield 'finite numbered' => [['maxplaces' => 12, 'venue_snapshot' => '{"seating":{"plan_id":4}}']];
    }

    /** @param array $fields Supported event fields. @return void Preserve the existing automatic/manual policy. */
    #[DataProvider('validModes')]
    public function testValidCapacityHasNoWarningAndKeepsPromotionPolicy(array $fields): void
    {
        $event = $this->insertEvent($fields + ['attribs' => '{"waitinglist_promotion":"manual"}']);
        self::assertFalse(JemWaitingListPromotion::hasInvalidCapacityConfiguration($event));
        self::assertSame('', JemWaitingListPromotion::availability(1)->configurationError);
        $result = JemWaitingListPromotion::promote(1);
        self::assertTrue($result->success);
        self::assertSame('automatic_disabled', $result->reason);
        self::assertSame([], $result->promotedIds);
    }

    /** @return void This change deliberately does not implement the classic unlimited-promotion proposal. */
    public function testClassicUnlimitedManualBehaviourIsUnchanged(): void
    {
        $this->insertEvent([]);
        $result = JemWaitingListPromotion::promote(1, ['mode' => 'manual', 'registrationIds' => [1]]);
        self::assertTrue($result->success);
        self::assertTrue($result->skipped);
        self::assertSame('waiting_list_unavailable', $result->reason);
    }

    /** @return iterable<string, array{array, string}> Guards that still take precedence over promotion. */
    public static function priorGuards(): iterable
    {
        yield 'cancelled' => [['event_status' => 'cancelled'], 'event_cancelled'];
        yield 'postponed' => [['event_status' => 'postponed'], 'event_postponed'];
        yield 'automatic disabled' => [['attribs' => '{"waitinglist_promotion":"manual"}'], 'automatic_disabled'];
    }

    /** @param array $fields State overrides. @param string $reason Original skip reason. @return void Preserve prior guards and still expose the warning on the management page. */
    #[DataProvider('priorGuards')]
    public function testPriorGuardsRemainInForce(array $fields, string $reason): void
    {
        $this->insertEvent($fields + ['pricing_mode' => 'single']);
        $result = JemWaitingListPromotion::promote(1);
        self::assertTrue($result->success);
        self::assertTrue($result->skipped);
        self::assertSame($reason, $result->reason);
        self::assertSame([], $result->promotedIds);
        self::assertSame(self::MESSAGE_KEY, JemWaitingListPromotion::availability(1)->configurationError);
    }

    /** @return void Translated controller feedback provides correction instructions in both client catalogues. */
    public function testBackendErrorMappingAndBothEnglishCatalogues(): void
    {
        $admin = parse_ini_file(JEM_TEST_ROOT . '/admin/language/en-GB/com_jem.ini', false, INI_SCANNER_RAW);
        $site = parse_ini_file(JEM_TEST_ROOT . '/site/language/en-GB/com_jem.ini', false, INI_SCANNER_RAW);
        self::assertSame($admin[self::MESSAGE_KEY], $site[self::MESSAGE_KEY]);
        self::assertStringContainsString('Edit the event', $admin[self::MESSAGE_KEY]);
        self::assertStringContainsString('save and try again', $admin[self::MESSAGE_KEY]);
        Text::$strings = $admin;
        require_once JEM_TEST_ROOT . '/admin/controllers/attendees.php';
        $method = new ReflectionMethod(JemControllerAttendees::class, 'promotionErrorMessage');
        self::assertSame($admin[self::MESSAGE_KEY], $method->invoke(null, 'invalid_capacity_configuration'));
    }

    /** @return void Accept decoded snapshots without warning for an unrelated or absent seating field. */
    public function testDecodedSnapshotAndMissingEvent(): void
    {
        self::assertTrue(JemWaitingListPromotion::hasInvalidCapacityConfiguration((object) ['maxplaces' => 0, 'venue_snapshot' => ['seating' => ['plan_id' => 4]]]));
        self::assertFalse(JemWaitingListPromotion::hasInvalidCapacityConfiguration((object) ['maxplaces' => 0]));
        self::assertSame('', JemWaitingListPromotion::availability(999)->configurationError);
        self::assertSame('event_not_found', JemWaitingListPromotion::promote(999)->reason);
    }

    /** @return iterable<string, array{string, bool}> Both clients and both authorised management screens. */
    public static function warningViews(): iterable
    {
        foreach (['admin/views/event', 'site/views/editevent', 'admin/views/attendees', 'site/views/attendees'] as $view) {
            yield $view . ' invalid' => [$view, true];
            yield $view . ' valid' => [$view, false];
        }
    }

    /**
     * @param string $view Source view directory.
     * @param bool $invalid Whether to supply an inconsistent event capacity.
     * @return void Execute the actual warning block with real status reads and a controlled message queue.
     */
    #[DataProvider('warningViews')]
    public function testManagementWarningBlocks(string $view, bool $invalid): void
    {
        $event = $this->insertEvent(['pricing_mode' => 'single', 'maxplaces' => $invalid ? 0 : 12]);
        Text::$strings = parse_ini_file(JEM_TEST_ROOT . '/site/language/en-GB/com_jem.ini', false, INI_SCANNER_RAW);
        $source = file_get_contents(JEM_TEST_ROOT . '/' . $view . '/view.html.php');
        $attendees = str_ends_with($view, '/attendees');
        $pattern = $attendees
            ? '/        if \(\$this->waitingListStatus->configurationError !== \'\'\) \{.*?\n        \}/s'
            : '/        if \(!empty\([^\n]+JemWaitingListPromotion::hasInvalidCapacityConfiguration\([^\n]+\) \{.*?\n        \}/s';
        self::assertSame(1, preg_match($pattern, $source, $match));
        $body = $match[0];
        if ($attendees) {
            $body = '$this->waitingListStatus = JemWaitingListPromotion::availability((int) $event->id);' . $body;
        }
        $runner = eval('use Joomla\\CMS\\Factory; use Joomla\\CMS\\Language\\Text; return function ($event) { $app = Factory::getApplication(); $item = $this->item;' . $body . '};');
        $context = new class ($event) {
            public object $waitingListStatus;
            public function __construct(public object $item) {}
        };
        $runner->call($context, $event);
        self::assertSame($invalid ? [[Text::$strings[self::MESSAGE_KEY], 'warning']] : [], Factory::$messages);
    }

    /** @param array $fields Event overrides. @return object Persisted synthetic event. */
    private function insertEvent(array $fields): object
    {
        $event = (object) ($fields + ['id' => 1, 'maxplaces' => 0, 'waitinglist' => 1, 'reservedplaces' => 0,
            'pricing_mode' => 'classic', 'capacity_mode' => 'classic', 'venue_snapshot' => '{}',
            'event_status' => 'scheduled', 'attribs' => '{}']);
        $this->db->insertObject('#__jem_events', $event);
        return $event;
    }
}
