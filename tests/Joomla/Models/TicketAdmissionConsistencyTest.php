<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Actual reservation writers and ticket queries; SQLite cannot test MySQL row locks. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class TicketAdmissionConsistencyTest extends TestCase
{
    private object $db;

    /** @return void Use installed Joomla libraries, an in-memory database and synthetic bookings. */
    protected function setUp(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!is_file($root . '/libraries/vendor/autoload.php') || !extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires JEM_TEST_JOOMLA_ROOT and PDO SQLite.');
        }
        $loader = require $root . '/libraries/vendor/autoload.php';
        $loader->addPsr4('Joomla\\CMS\\', $root . '/libraries/src');
        $container = new Joomla\DI\Container();
        $container->set('config', new Joomla\Registry\Registry(['offset' => 'Europe/Madrid']));
        Joomla\CMS\Factory::$config = $container->get('config');
        Joomla\CMS\Factory::$application = new class {
            public string $client = 'administrator';
            /** @param string $name Requested client. @return bool Trusted application context. */
            public function isClient(string $name): bool { return $name === $this->client; }
            /** @return object Isolated Joomla timezone configuration. */
            public function getConfig(): object { return Joomla\CMS\Factory::$config; }
        };
        $container->set(Joomla\CMS\User\UserFactoryInterface::class, new class {
            /** @param int $id Synthetic active booking holder. @return object Public access fixture. */
            public function loadUserById(int $id): object
            {
                return new class ($id) {
                    public int $block = 0;
                    public string $activation = '';
                    /** @param int $id Identity. */
                    public function __construct(public int $id) {}
                    /** @return array Public viewing level. */
                    public function getAuthorisedViewLevels(): array { return [1]; }
                };
            }
        });
        (new ReflectionProperty(Joomla\CMS\Factory::class, 'container'))->setValue(null, $container);
        require_once JEM_TEST_ROOT . '/site/classes/registrationservice.class.php';
        require_once JEM_TEST_ROOT . '/site/classes/ticketservice.class.php';
        // Execute the actual helper class without bootstrapping an installed site's components.
        require_once JEM_TEST_ROOT . '/site/classes/eventschedule.class.php';
        $helper = file_get_contents(JEM_TEST_ROOT . '/site/helpers/helper.php');
        eval('use Joomla\\CMS\\Factory;' . substr($helper, strpos($helper, 'class JemHelper')));
        $this->db = new class (['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 't_']) extends Joomla\Database\Sqlite\SqliteDriver {
            /** @return bool Availability of the actual driver used by this fixture. */
            public static function isSupported() { return extension_loaded('pdo_sqlite'); }
            /** @param mixed $text Value. @param bool $extra Compatibility flag. @return string SQL literal body. */
            public function escape($text, $extra = false)
            {
                $this->connect();
                return substr($this->connection->quote((string) $text), 1, -1);
            }
            /** @param mixed $query SQL. @param int $offset Offset. @param int $limit Limit. @return static */
            public function setQuery($query, $offset = 0, $limit = 0)
            {
                return parent::setQuery(str_replace([' FOR UPDATE', 'GREATEST('], ['', 'MAX('], (string) $query), $offset, $limit);
            }
        };
        $container->set('DatabaseDriver', $this->db);
        // Use current column names; MySQL engines, indices and locks are outside this fixture.
        $install = file_get_contents(JEM_TEST_ROOT . '/admin/sql/install.mysql.utf8.sql');
        foreach (['events', 'register', 'register_items', 'register_capacity_allocations', 'register_history', 'ticket_operations', 'config'] as $name) {
            preg_match('/CREATE TABLE IF NOT EXISTS `#__jem_' . $name . '` \((.*?)\) ENGINE=/s', $install, $table);
            self::assertNotEmpty($table, 'Missing source table ' . $name);
            preg_match_all('/^\s*`([^`]+)`\s+([a-z]+)[^\r\n]*/mi', $table[1], $columns, PREG_SET_ORDER);
            $definitions = array_map(static fn (array $column): string => '`' . $column[1] . '` '
                . ($column[1] === 'id' ? 'INTEGER PRIMARY KEY' : (str_contains($column[2], 'int') ? 'INTEGER' : 'TEXT')), $columns);
            $this->db->setQuery('CREATE TABLE t_jem_' . $name . ' (' . implode(',', $definitions) . ')')->execute();
        }
        $this->db->setQuery("INSERT INTO t_jem_config(keyname,value) VALUES('registration_schema_ready','1')")->execute();
        $this->db->setQuery('CREATE TABLE t_jem_categories (id INTEGER, published INTEGER, access INTEGER)')->execute();
        $this->db->setQuery('CREATE TABLE t_jem_cats_event_relations (catid INTEGER, itemid INTEGER)')->execute();
        $this->db->setQuery('INSERT INTO t_jem_categories VALUES(1,1,1)')->execute();
        $this->db->setQuery('INSERT INTO t_jem_cats_event_relations VALUES(1,1)')->execute();
        $this->insert('#__jem_events', (object) ['id' => 1, 'title' => 'Admission regression',
            'published' => 1, 'access' => 1, 'event_status' => 'scheduled', 'pricing_mode' => 'classic', 'capacity_mode' => 'classic',
            'dates' => '2099-01-01', 'times' => '10:00:00', 'unregistra' => 1,
            'timezone_mode' => 'custom', 'timezone' => 'Europe/Madrid',
            'maxplaces' => 6, 'reservedplaces' => 0, 'waitinglist' => 1, 'minbookeduser' => 1, 'maxbookeduser' => 6]);
    }

    /** @param string $table Table. @param object $row Fixture value. @return void */
    private function insert(string $table, object $row): void
    {
        $this->db->insertObject($table, $row);
    }

    /** @param int $id Booking. @param bool $paid Priced booking with a receipt. @param int $entered Used places. @param int $places Quantity. @return object Stored booking. */
    private function booking(int $id, bool $paid, int $entered, int $places = 2): object
    {
        $row = (object) ['id' => $id, 'event' => 1, 'uid' => 100 + $id, 'places' => $places, 'status' => 1, 'waiting' => 0,
            'reference' => JemRegistrationIdentity::generateRegistrationReference(), 'revision' => 1,
            'pricing_mode' => $paid ? 'multiple' : 'classic', 'currency' => $paid ? 'EUR' : '',
            'grand_total' => $paid ? number_format($places * 24.5, 2, '.', '') : null,
            'payment_state' => $paid ? 'paid' : 'free', 'comment' => 'original'];
        $this->insert('#__jem_register', $row);
        if ($paid) {
            $this->line($id, 1, 0, 'Adult', $places);
            $this->insert('#__jem_ticket_operations', (object) ['registration_id' => $id,
                'registration_reference' => $row->reference, 'action' => 'payment', 'quantity' => 0,
                'amount' => $row->grand_total, 'currency' => 'EUR', 'occurred' => '2026-11-26 09:00:00',
                'actor_user_id' => 99, 'method' => 'cash']);
        }
        for ($i = 0; $i < $entered; ++$i) {
            $this->insert('#__jem_ticket_operations', (object) ['registration_id' => $id,
                'registration_reference' => $row->reference, 'action' => 'admission', 'quantity' => 1,
                'amount' => '0.00', 'currency' => $row->currency, 'allocations' => '{"pool:0":1}', 'seat_ids' => '[]',
                'occurred' => '2026-11-26 09:00:00', 'actor_user_id' => 99, 'method' => '']);
        }
        return $row;
    }

    /** @param int $id Booking. @param int $revision Revision. @param int $pool Cupo. @param string $name Label. @param int $quantity Places. @param string $kind Line kind. @return void */
    private function line(int $id, int $revision, int $pool, string $name, int $quantity, string $kind = 'admission'): void
    {
        $this->insert('#__jem_register_items', (object) ['register_id' => $id, 'registration_revision' => $revision,
            'line_number' => 1, 'capacity_pool_id' => $pool, 'item_name' => $name, 'quantity' => $quantity, 'line_kind' => $kind]);
    }

    /** @return array Database state that must survive a rejected operation unchanged. */
    private function snapshot(): array
    {
        $result = [];
        foreach (['events', 'register', 'register_items', 'register_capacity_allocations', 'register_history', 'ticket_operations'] as $table) {
            $result[$table] = $this->db->setQuery('SELECT * FROM t_jem_' . $table . ' ORDER BY id')->loadAssocList();
        }
        return $result;
    }

    /** @return iterable<string,array> Shared writers and active/non-active transitions. */
    public static function rejectedChanges(): iterable
    {
        foreach ([false, true] as $paid) {
            foreach (['single', 'batch', 'cancel', 'across_events'] as $route) {
                foreach ([-1, 0, 2] as $status) {
                    if ($route === 'cancel' && $status !== -1) { continue; }
                    yield ($paid ? 'paid' : 'free') . '-' . $route . '-' . $status => [$paid, $route, $status];
                }
            }
        }
    }

    /** @param bool $paid Receipt present. @param string $route Writer. @param int $status Target status. @return void */
    #[DataProvider('rejectedChanges')]
    public function testUsedPlacesCannotBeReleased(bool $paid, string $route, int $status): void
    {
        $this->booking(1, $paid, 2);
        $before = $this->snapshot();
        $service = new JemRegistrationService($this->db);
        $options = ['actorId' => 99, 'source' => 'administrator.attendees.batch', 'respectPlaces' => true];
        try {
            if ($route === 'single') {
                $change = (object) ['id' => 1, 'event' => 1];
                JemRegistrationTransition::applyLogicalStatus($change, $status);
                $service->save($change, $options);
            } elseif ($route === 'cancel') {
                $service->cancelByIds([1], 1, $options);
            } elseif ($route === 'across_events') {
                $service->setLogicalStatusAcrossEvents([1], $status, $options);
            } else {
                $service->setLogicalStatusByIds([1], 1, $status, $options);
            }
            self::fail('An admitted booking was changed.');
        } catch (DomainException $error) {
            self::assertSame('COM_JEM_TK_ADMITTED_LOCKED', $error->getMessage());
        }
        self::assertSame($before, $this->snapshot(), 'Booking, capacity, prices, payment and history must not change.');
    }

    /** @return void A later invalid row rolls back an earlier valid cancellation in the batch. */
    public function testRejectedBatchRollsBackEarlierCancellation(): void
    {
        $this->booking(1, true, 0);
        $this->booking(2, true, 2);
        $before = $this->snapshot();
        try {
            (new JemRegistrationService($this->db))->cancelByIds([1, 2], 1, ['actorId' => 99]);
            self::fail('The whole batch must fail.');
        } catch (DomainException $error) {
            self::assertSame('COM_JEM_TK_ADMITTED_LOCKED', $error->getMessage());
        }
        self::assertSame($before, $this->snapshot());
    }

    /** @return void Recorded payment without admission does not prevent administrative cancellation. */
    public function testPaidUnusedBookingCanBeCancelled(): void
    {
        $row = $this->booking(1, true, 0);
        (new JemRegistrationService($this->db))->cancelByIds([1], 1, ['actorId' => 99]);
        $stored = $this->db->setQuery('SELECT * FROM #__jem_register WHERE id=1')->loadObject();
        self::assertSame(-1, (int) $stored->status);
        self::assertSame('refund_pending', $stored->payment_state);
        self::assertSame($row->reference, $stored->reference);
        self::assertSame(1, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_register_history')->loadResult());
        self::assertSame('49.00', $this->db->setQuery("SELECT amount FROM #__jem_ticket_operations WHERE action='payment'")->loadResult());
    }

    /** @return void Notes remain editable after admission without rewriting entry/payment evidence. */
    public function testCommentRemainsEditableAfterAdmission(): void
    {
        $this->booking(1, true, 2);
        $before = $this->snapshot()['ticket_operations'];
        $result = (new JemRegistrationService($this->db))->save((object) ['id' => 1, 'event' => 1, 'comment' => 'note'], ['actorId' => 99]);
        self::assertSame('note', $result->after->comment);
        self::assertSame('paid', $result->after->payment_state);
        self::assertSame(2, (int) $result->after->places);
        self::assertSame($before, $this->snapshot()['ticket_operations']);
    }

    /** @return void The shared writer also rejects a quantity reduction below actual admissions. */
    public function testReductionPreservesUsedPlaces(): void
    {
        $this->booking(1, false, 2, 3);
        $before = $this->snapshot();
        try {
            (new JemRegistrationService($this->db))->save((object) ['id' => 1, 'event' => 1, 'places' => 1], ['actorId' => 99]);
            self::fail('A used place was released.');
        } catch (DomainException $error) {
            self::assertSame('COM_JEM_TK_ADMITTED_LOCKED', $error->getMessage());
        }
        self::assertSame($before, $this->snapshot());
        $result = (new JemRegistrationService($this->db))->save((object) ['id' => 1, 'event' => 1, 'places' => 2], ['actorId' => 99]);
        self::assertSame(2, (int) $result->after->places);
    }

    /** @return void Mixed tariffs share capacity but retain readable quantities/names; other revisions and fees stay out. */
    public function testMixedPricePoolLabelsPreserveCapacityIdentity(): void
    {
        $row = $this->booking(1, true, 0, 1);
        $this->line(1, 1, 0, 'Child', 1);
        $this->line(1, 1, 0, 'Child', 1);
        $this->line(1, 1, 8, 'Balcony', 2);
        $this->line(1, 1, 0, 'Booking fee', 1, 'charge');
        $this->line(1, 2, 0, 'Different revision', 10);
        $this->line(2, 1, 0, 'Different booking', 10);
        $pools = (new ReflectionMethod(JemTicketService::class, 'pools'))->invoke(new JemTicketService($this->db), $row);
        self::assertSame(['pool:0', 'pool:8'], array_keys($pools));
        self::assertSame(3, $pools['pool:0']['quantity']);
        self::assertSame('1× Adult, 2× Child', $pools['pool:0']['name']);
        self::assertSame(['name' => 'Balcony', 'quantity' => 2], $pools['pool:8']);
    }

    /** @return void Physical areas remain the authoritative admission pools when present. */
    public function testPhysicalAreaLabelRemainsUnchanged(): void
    {
        $row = $this->booking(1, true, 0);
        $this->insert('#__jem_register_capacity_allocations', (object) ['register_id' => 1,
            'registration_revision' => 1, 'venue_capacity_area_id' => 4, 'venue_layout_id' => 3,
            'space_name' => 'Hall', 'area_name' => 'Balcony', 'quantity' => 2]);
        $pools = (new ReflectionMethod(JemTicketService::class, 'pools'))->invoke(new JemTicketService($this->db), $row);
        self::assertSame(['area:4' => ['name' => 'Hall / Balcony', 'quantity' => 2]], $pools);
    }

    /** @return iterable<string,array> Deadlines are offsets from now, avoiding dates that expire in CI. */
    public static function cancellationWindows(): iterable
    {
        yield 'disabled' => [0, 7200, 0, false];
        yield 'before-start-no-explicit-limit' => [1, 7200, 0, true];
        yield 'started-no-explicit-limit' => [1, -7200, 0, false];
        yield 'before-explicit-limit' => [2, 7200, 3600, true];
        yield 'expired-explicit-limit' => [2, 7200, -3600, false];
        yield 'empty-limit-uses-default-before-cutoff' => [2, 7200, 0, true];
        yield 'empty-limit-uses-default-after-cutoff' => [2, 1800, 0, false];
        yield 'default-inside-last-hour' => [1, 1800, 0, false];
        yield 'expired-start-and-limit' => [2, -7200, -3600, false];
        yield 'backend-explicit-limit-after-event-start' => [2, -7200, 3600, true];
        yield 'ignore-stale-limit-in-unlimited-mode' => [1, -7200, 3600, false];
    }

    /** @param int $mode Cancellation mode. @param int $start Start offset. @param int $limit Limit offset. @param bool $allowed Expected result. @return void */
    #[DataProvider('cancellationWindows')]
    public function testAdministratorCancellationRespectsWindow(int $mode, int $start, int $limit, bool $allowed): void
    {
        $row = $this->booking(1, true, 0);
        $now = time();
        $event = (object) ['id' => 1, 'dates' => gmdate('Y-m-d', $now + $start),
            'start_utc' => gmdate('Y-m-d H:i:s', $now + $start), 'unregistra' => $mode,
            'unregistra_until' => $limit ? gmdate('Y-m-d H:i:s', $now + $limit) : null];
        $this->db->updateObject('#__jem_events', $event, 'id', true);
        $before = $this->snapshot();
        try {
            (new JemRegistrationService($this->db))->setLogicalStatusByIds([1], 1, -1,
                ['actorId' => 99, 'source' => 'administrator.attendees.batch', 'forced' => true]);
            self::assertTrue($allowed, 'An administrator must not bypass the cancellation window.');
            $stored = $this->db->setQuery('SELECT * FROM #__jem_register WHERE id=1')->loadObject();
            self::assertSame('refund_pending', $stored->payment_state);
            self::assertSame($row->reference, $stored->reference);
        } catch (DomainException $error) {
            self::assertFalse($allowed);
            self::assertSame('COM_JEM_ERROR_ANNULATION_NOT_ALLOWED', $error->getMessage());
            self::assertSame($before, $this->snapshot());
        }
    }

    /** @return void Quantity changes and waiting-list cancellation cannot bypass a closed window. */
    public function testClosedWindowRejectsPartialAndWaitingCancellation(): void
    {
        $this->booking(1, false, 0, 3);
        $this->booking(2, false, 0);
        $this->db->setQuery('UPDATE #__jem_register SET waiting=1 WHERE id=2')->execute();
        $this->db->setQuery("UPDATE #__jem_events SET unregistra=2,unregistra_until='2000-01-01 00:00:00'")->execute();
        $before = $this->snapshot();
        $service = new JemRegistrationService($this->db);
        foreach ([['id' => 1, 'places' => 2], ['id' => 2, 'status' => -1, 'waiting' => 0]] as $change) {
            try {
                $service->save((object) (['event' => 1] + $change), ['actorId' => 99]);
                self::fail('A closed-window cancellation succeeded.');
            } catch (DomainException $error) {
                self::assertSame('COM_JEM_ERROR_ANNULATION_NOT_ALLOWED', $error->getMessage());
            }
            self::assertSame($before, $this->snapshot());
        }
        $result = $service->save((object) ['id' => 1, 'event' => 1, 'comment' => 'historical note'], ['actorId' => 99]);
        self::assertSame('historical note', $result->after->comment);
    }

    /** @return void Legacy dates without cached UTC use the configured event/Joomla timezone. */
    public function testCancellationWindowUsesRealTimezoneFallback(): void
    {
        $event = (object) ['dates' => '2026-07-15', 'times' => '12:00:00', 'timezone_mode' => 'joomla', 'unregistra' => 1];
        $start = (new DateTimeImmutable('2026-07-15 10:00:00', new DateTimeZone('UTC')))->getTimestamp();
        self::assertTrue(JemHelper::isEventUnregistrationOpen($event, $start - 3601));
        self::assertFalse(JemHelper::isEventUnregistrationOpen($event, $start - 3600));
        self::assertFalse(JemHelper::isEventUnregistrationOpen($event, $start));
        $event->timezone_mode = 'custom';
        $event->timezone = 'America/New_York';
        $start = (new DateTimeImmutable('2026-07-15 16:00:00', new DateTimeZone('UTC')))->getTimestamp();
        self::assertTrue(JemHelper::isEventUnregistrationOpen($event, $start - 3601));
        self::assertFalse(JemHelper::isEventUnregistrationOpen($event, $start - 3600));
        self::assertFalse(JemHelper::isEventUnregistrationOpen($event, $start));
    }

    /** @return void A caller-supplied source/forced flag cannot turn a frontend cancellation into backend access. */
    public function testFrontendCannotUseBackendExtendedDeadline(): void
    {
        $this->booking(1, true, 0);
        Joomla\CMS\Factory::$application->client = 'site';
        $this->db->setQuery("UPDATE #__jem_events SET dates='2000-01-01',start_utc='2000-01-01 10:00:00',"
            . "unregistra=2,unregistra_until='2099-01-01 00:00:00'")->execute();
        $before = $this->snapshot();
        try {
            (new JemRegistrationService($this->db))->cancelByIds([1], 1,
                ['actorId' => 99, 'source' => 'administrator.attendees.batch', 'forced' => true]);
            self::fail('A frontend caller used the backend exception.');
        } catch (DomainException $error) {
            self::assertSame('COM_JEM_ERROR_ANNULATION_NOT_ALLOWED', $error->getMessage());
        }
        self::assertSame($before, $this->snapshot());
    }

    /** @return void Extending a backend cancellation deadline never permits releasing used places. */
    public function testBackendExtendedDeadlineDoesNotOverrideAdmission(): void
    {
        $this->booking(1, true, 2);
        $this->db->setQuery("UPDATE #__jem_events SET dates='2000-01-01',start_utc='2000-01-01 10:00:00',"
            . "unregistra=2,unregistra_until='2099-01-01 00:00:00'")->execute();
        $before = $this->snapshot();
        try {
            (new JemRegistrationService($this->db))->cancelByIds([1], 1, ['actorId' => 99]);
            self::fail('A used place was released through an extended deadline.');
        } catch (DomainException $error) {
            self::assertSame('COM_JEM_TK_ADMITTED_LOCKED', $error->getMessage());
        }
        self::assertSame($before, $this->snapshot());
    }
}
