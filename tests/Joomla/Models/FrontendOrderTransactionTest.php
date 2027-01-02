<?php
declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\CMS\User\User;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\DatabaseFactory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Real SQL and real relocation/writer services, confined to connection-local temporary tables. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class FrontendOrderTransactionTest extends TestCase
{
    private object $db;
    private object $actor;
    private object $owner;

    /** @return void Build a two-area event from this branch's installation schema. */
    protected function setUp(): void
    {
        $joomla = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!$joomla || getenv('JEM_TEST_TEMP_TABLES') !== '1') {
            self::markTestSkipped('Set JEM_TEST_JOOMLA_ROOT and JEM_TEST_TEMP_TABLES=1.');
        }
        $loader = require $joomla . '/libraries/vendor/autoload.php';
        $loader->addPsr4('Joomla\\CMS\\', $joomla . '/libraries/src');
        require_once $joomla . '/configuration.php';
        require_once JEM_TEST_ROOT . '/tests/Support/cancellation_window_methods.php';
        eval('final class JemHelper { use JemCancellationWindowFixtureMethods;
            public static function config(): object { return (object) ["showfroregistra" => 1]; }
            public static function isEventPublishedNow($event): bool { return true; }
            public static function isEventRegistrationOpen($event): bool { return true; }
            public static function getEventRegistrationWindowState($event): string { return "open"; }
        }');
        Factory::$config = new Joomla\Registry\Registry(['offset' => 'UTC']);
        require_once JEM_TEST_ROOT . '/site/classes/frontendorder.class.php';
        require_once JEM_TEST_ROOT . '/site/classes/featurepolicy.class.php';
        $config = new JConfig();
        $this->db = (new DatabaseFactory())->getDriver('mysqli', ['host' => $config->host,
            'user' => $config->user, 'password' => $config->password, 'database' => $config->db,
            'prefix' => 'qmove_' . bin2hex(random_bytes(4)) . '_']);
        $schema = file_get_contents(JEM_TEST_ROOT . '/admin/sql/install.mysql.utf8.sql');
        foreach (['events', 'register', 'config', 'register_history', 'register_capacity_allocations',
            'ticket_sales', 'ticket_operations', 'register_items', 'event_prices', 'capacity_pools', 'tax_rates'] as $name) {
            self::assertSame(1, preg_match('/CREATE TABLE IF NOT EXISTS `#__jem_' . $name . '`\s*\(.*?\)\s*ENGINE=[^;]+;/s', $schema, $matches));
            $this->db->setQuery(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $matches[0]))->execute();
        }
        $this->insert('config', ['keyname' => 'registration_schema_ready', 'value' => '1']);
        $this->insert('config', ['keyname' => 'operating_profile', 'value' => 'ticketing']);
        $snapshot = ['schema' => 'jem-venue-capacity/v1', 'country_code' => 'ES', 'spaces' => [[
            'name' => 'Hall', 'code' => 'hall', 'layout' => ['id' => 1, 'revision' => 1, 'capacity' => 20],
            'capacity_areas' => [
                ['id' => 1, 'code' => 'A', 'name' => 'Area A', 'capacity' => 10, 'published' => 1],
                ['id' => 2, 'code' => 'B', 'name' => 'Area B', 'capacity' => 10, 'published' => 1],
            ],
        ]]];
        $this->insert('events', ['id' => 7, 'title' => 'Relocation test', 'alias' => 'relocation', 'dates' => '2099-12-01',
            'unregistra' => 1, 'maxplaces' => 20, 'minbookeduser' => 1, 'maxbookeduser' => 5, 'published' => 1, 'waitinglist' => 1,
            'event_status' => 'scheduled', 'introtext' => '', 'fulltext' => '', 'created_by_alias' => '', 'metadata' => '{}',
            'capacity_mode' => 'areas', 'venue_snapshot' => json_encode($snapshot), 'registra' => 1, 'access' => 1,
            'pricing_revision' => 1, 'currency' => 'EUR', 'pricing_country_code' => 'ES']);
        $this->insert('register', ['id' => 41, 'event' => 7, 'uid' => 15, 'places' => 1, 'status' => 1,
            'waiting' => 0, 'uregdate' => '2026-11-12 10:00:00', 'uip' => '', 'comment' => '',
            'reference' => JemRegistrationIdentity::generateRegistrationReference(), 'revision' => 1]);
        $this->insert('register_capacity_allocations', ['register_id' => 41, 'registration_revision' => 1,
            'event_id' => 7, 'venue_capacity_area_id' => 1,
            'venue_layout_id' => 1, 'venue_layout_revision' => 1, 'area_code' => 'A', 'area_name' => 'Area A',
            'space_code' => 'hall', 'space_name' => 'Hall', 'quantity' => 1]);
        $this->actor = new class {
            public int $id = 99;
            public bool $finance = true;
            public bool $manage = true;
            public function authorise($permission, $asset): bool { return $permission === 'jem.tickets.pay' ? $this->finance : $this->manage; }
        };
        $this->owner = $this->createMock(User::class);
        $this->owner->id = 15;
        $this->owner->method('getAuthorisedViewLevels')->willReturn([1]);
        $this->owner->method('getAuthorisedGroups')->willReturn([2]);
        $factory = $this->createMock(UserFactoryInterface::class);
        $factory->method('loadUserById')->willReturn($this->owner);
        $container = new Joomla\DI\Container();
        $container->set(UserFactoryInterface::class, $factory, true);
        $container->set('DatabaseDriver', $this->db, true);
        $property = new ReflectionProperty(Factory::class, 'container');
        $property->setValue(null, $container);
    }

    /** @return void Add a pinned drawing only for numbered-seat regression cases. */
    private function numberedSeats(): void
    {
        foreach (explode(';', file_get_contents(JEM_TEST_ROOT . '/admin/sql/seatplans.mysql.utf8.sql')) as $sql) {
            if (trim($sql) !== '') {
                $this->db->setQuery(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $sql))->execute();
            }
        }
        $this->insert('seat_plans', ['id' => 1, 'venue_layout_id' => 1, 'revision' => 1, 'published' => 1,
            'geometry' => '{}', 'created' => '2026-01-01 00:00:00', 'modified' => '2026-01-01 00:00:00', 'created_by' => 99, 'modified_by' => 99]);
        foreach (range(1, 20) as $id) {
            $this->insert('seat_plan_seats', ['id' => $id, 'plan_id' => 1, 'area_code' => $id <= 10 ? 'A' : 'B',
                'seat_key' => str_pad(dechex($id), 32, '0', STR_PAD_LEFT), 'row_label' => '1', 'seat_label' => (string) $id,
                'position_x' => $id * 30, 'position_y' => 50]);
        }
        $snapshot = json_decode($this->db->setQuery('SELECT venue_snapshot FROM #__jem_events WHERE id=7')->loadResult(), true);
        $snapshot['seating'] = ['schema' => 'jem-event-seating/v1', 'plans' => [['layout_id' => 1, 'plan_id' => 1]], 'reserved' => []];
        $this->db->setQuery('UPDATE #__jem_events SET venue_snapshot=' . $this->db->quote(json_encode($snapshot)) . ' WHERE id=7')->execute();
        $this->insert('event_seats', ['event_id' => 7, 'seat_id' => 1, 'register_id' => 41, 'registration_revision' => 1]);
    }

    /** @return void Add valid priced admissions to the existing test reservation. */
    private function priced(): void
    {
        $this->db->setQuery("UPDATE #__jem_events SET pricing_mode='multiple' WHERE id=7")->execute();
        $this->db->setQuery("UPDATE #__jem_register SET pricing_mode='multiple', currency='EUR', subtotal_net='10.00', tax_total='0.00', grand_total='10.00' WHERE id=41")->execute();
        $this->insert('tax_rates', ['id' => 1, 'code' => 'exempt', 'name' => 'Exempt', 'tax_type' => 'exempt', 'rate' => '0.00', 'country_code' => 'ES']);
        foreach ([1 => '10.00', 2 => '15.00'] as $id => $amount) {
            $this->insert('capacity_pools', ['id' => $id, 'event_id' => 7, 'venue_capacity_area_id' => $id,
                'venue_layout_id' => 1, 'code' => 'area-' . $id, 'name' => 'Area ' . $id, 'capacity' => 10]);
            $this->insert('event_prices', ['id' => $id, 'event_id' => 7, 'capacity_pool_id' => $id,
                'code' => 'price-' . $id, 'name' => 'Price ' . $id, 'amount' => $amount, 'tax_rate_id' => 1]);
        }
        $this->insert('register_items', ['register_id' => 41, 'registration_revision' => 1, 'line_number' => 1,
            'line_kind' => 'admission', 'event_price_id' => 1, 'capacity_pool_id' => 1, 'item_code' => 'price-1', 'item_name' => 'Price 1',
            'quantity' => 1, 'currency' => 'EUR', 'unit_net' => '10.00', 'unit_gross' => '10.00', 'line_net' => '10.00',
            'line_gross' => '10.00', 'tax_type' => 'exempt', 'tax_rate' => '0.00']);
    }


    /** @return void Construct a clean first-order fixture without touching installed data. */
    private function orderFixture(): object
    {
        $this->db->setQuery('CREATE TEMPORARY TABLE #__users (id INT PRIMARY KEY, block TINYINT, activation VARCHAR(100))')->execute();
        $this->db->setQuery("INSERT INTO #__users VALUES (15,0,'')")->execute();
        $this->priced();
        $this->numberedSeats();
        foreach (['event_seats', 'register_items', 'register_capacity_allocations', 'register'] as $table) {
            $this->db->setQuery('DELETE FROM #__jem_' . $table)->execute();
        }
        return $this->db->setQuery('SELECT * FROM #__jem_events WHERE id=7')->loadObject();
    }

    /** @return void Confirmation preserves price, seat and audit data without inventing payment. */
    public function testReviewAndConfirmNumberedPricedOrder(): void
    {
        $event = $this->orderFixture();
        $service = new JemFrontendOrder($this->db);
        $review = $service->preview($event, $this->owner, ['prices' => [1 => 2], 'seats' => '[2,3]']);
        self::assertSame('20.00', $review['quote']['grand_total']);
        self::assertSame([2, 3], $review['seating']['ids']);
        self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_register')->loadResult());
        $result = $service->confirm($event, $this->owner, $review);
        self::assertStringStartsWith('RZZ' . gmdate('y') . '00007', $result->after->reference);
        self::assertSame(24, strlen($result->after->reference));
        self::assertTrue(JemRegistrationIdentity::isRegistrationReference($result->after->reference));
        self::assertSame('20.00', $result->after->grand_total);
        self::assertNull($result->after->payment_state);
        self::assertSame([2, 3], array_map('intval', $this->db->setQuery('SELECT seat_id FROM #__jem_event_seats ORDER BY seat_id')->loadColumn()));
        self::assertSame(1, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_register_history')->loadResult());
        self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_ticket_operations')->loadResult());
    }

    public function testRestrictedViewFareIsBoundToTheMarkedSeatAtConfirmation(): void
    {
        $event = $this->orderFixture();
        $key = str_pad('3', 32, '0', STR_PAD_LEFT);
        $geometry = ['areas' => ['A' => ['drawing' => ['appearance' => [$key => ['restricted_view' => true]]]]]];
        $this->db->setQuery('UPDATE #__jem_seat_plans SET geometry=' . $this->db->quote(json_encode($geometry)) . ' WHERE id=1')->execute();
        $this->insert('event_prices', ['id' => 3, 'event_id' => 7, 'capacity_pool_id' => 1,
            'code' => 'limited', 'name' => 'Restricted view', 'amount' => '5.00', 'view_rule' => 'fixed', 'tax_rate_id' => 1]);
        $service = new JemFrontendOrder($this->db);
        $input = ['prices' => [1 => 1, 3 => 1], 'seats' => '[2,3]', 'seat_prices' => '{"2":1,"3":3}'];
        $review = $service->preview($event, $this->owner, $input);
        self::assertTrue($review['seating']['after'][1]['restricted_view']);
        self::assertSame('15.00', $review['quote']['grand_total']);
        $result = $service->confirm($event, $this->owner, $review);
        self::assertSame('15.00', $result->after->grand_total);
        self::assertSame([2 => 1, 3 => 3], $service->existingOrder($event, $result->after)['seats']);
    }

    /** @return void Exact adult/child assignments survive confirmation and identify the cancelled price. */
    public function testPerSeatTariffsRemainBoundToTheirOwnPositions(): void
    {
        $event = $this->orderFixture();
        $this->insert('event_prices', ['id' => 3, 'event_id' => 7, 'capacity_pool_id' => 1,
            'code' => 'child', 'name' => 'Child', 'amount' => '5.00', 'tax_rate_id' => 1]);
        $service = new JemFrontendOrder($this->db);
        $review = $service->preview($event, $this->owner, ['prices' => [1 => 1, 3 => 1],
            'seats' => '[2,3]', 'seat_prices' => '{"2":3,"3":1}']);
        self::assertSame('15.00', $review['quote']['grand_total']);
        $result = $service->confirm($event, $this->owner, $review);
        $items = $this->db->setQuery('SELECT * FROM #__jem_register_items WHERE register_id='
            . (int) $result->after->id . ' ORDER BY line_number')->loadObjectList();
        self::assertSame([3 => 1, 2 => 3], JemSeatTariffs::mapping($items));
        self::assertSame([2 => 1], JemSeatTariffs::cancellation($items, [2]));
        self::assertSame('5.00', $items[1]->unit_gross);
    }

    /** A numbered order with an intentionally non-sequential price assignment. */
    private function mixedSeatOrder(int $reduced = 1): array
    {
        $this->db->setQuery("UPDATE #__jem_config SET value='advanced' WHERE keyname='operating_profile'")->execute();
        $event = $this->feeEvent(true);
        $this->db->setQuery("UPDATE #__jem_event_prices SET name='Standard', amount=25 WHERE id=1")->execute();
        $this->db->setQuery("UPDATE #__jem_event_prices SET name='Reduced', amount=18 WHERE id=3")->execute();
        $this->db->setQuery('CREATE TEMPORARY TABLE #__jem_cats_event_relations (itemid INT, catid INT)')->execute();
        $this->db->setQuery("ALTER TABLE #__users ADD name VARCHAR(120) DEFAULT 'Customer'")->execute();
        $order = new JemFrontendOrder($this->db);
        $prices = [1 => 1, 2 => 1, 3 => 1];
        $prices[$reduced] = 3;
        $review = $order->preview($event, $this->owner, [
            'prices' => [1 => 2, 3 => 1], 'seats' => '[1,2,3]',
            'seat_prices' => json_encode($prices, JSON_THROW_ON_ERROR),
        ]);
        $booking = $order->confirm($event, $this->owner, $review)->after;
        self::assertSame('74.00', $booking->grand_total);
        return [$event, $booking];
    }

    public static function attendeeEdits(): iterable
    {
        yield 'backend save' => [false, '', false];
        yield 'backend notes only' => [false, 'Updated notes', false];
        yield 'frontend organiser' => [true, 'Updated notes', false];
        yield 'paid order' => [false, 'Paid at the desk', true];
    }

    private function bootAttendeeEditor(): void
    {
        require_once JEM_TEST_ROOT . '/tests/Support/recurrence_source_stream.php';
        stream_wrapper_register('jemrecurrence', RecurrenceSourceStream::class);
        define('JPATH_SITE', 'jemrecurrence://site');
        define('JPATH_ADMINISTRATOR', JPATH_SITE . '/administrator');
        require_once JEM_TEST_ROOT . '/site/models/editattendee.php';
        $identity = new class {
            public static function getUser(?int $id = null): object
            {
                return $id ? Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById($id)
                    : Factory::getApplication()->getIdentity();
            }

            public static function getDispatcher(): object
            {
                return Factory::getApplication()->getDispatcher();
            }
        };
        class_alias($identity::class, 'JemFactory');
        Factory::$application = new class ($this->actor) {
            public array $invitationNotices = [];

            public function __construct(private object $actor)
            {
            }

            public function getConfig(): Joomla\Registry\Registry
            {
                return Factory::$config;
            }

            public function getIdentity(): object
            {
                return $this->actor;
            }

            public function enqueueMessage($message, $type): void
            {
                throw new RuntimeException($message);
            }

            public function getDispatcher(): object
            {
                return $this;
            }

            public function triggerEvent(string $name, array $arguments): array
            {
                if ($name === 'onJemInvitationNotification') {
                    $this->invitationNotices[] = $arguments[2];
                }
                return [$name === 'onJemInvitationNotification'];
            }
        };
    }

    /** Run the attendee models against isolated rows, with the same operator and buyer as the order. */
    #[DataProvider('attendeeEdits')]
    public function testAttendeeSaveKeepsSeatPricesAndCancellationValue(bool $frontend, string $comment, bool $paid): void
    {
        [$event, $booking] = $this->mixedSeatOrder();
        $this->bootAttendeeEditor();
        $desk = new JemTicketService($this->db);
        $before = $desk->lookup($booking->reference, 7, $this->actor);
        $references = array_column($before['seats'], 'reference', 'id');
        self::assertCount(3, array_unique(array_filter($references)));
        self::assertSame(['Reduced', 'Standard', 'Standard'], array_column($before['seats'], 'ticket_type'));
        if ($paid) {
            $desk->execute('payment', [
                'reference' => $booking->reference, 'event_id' => 7, 'version' => $before['version'],
                'operation' => JemRegistrationIdentity::generateOperationReference(),
                'amount' => '74.00', 'currency' => 'EUR', 'method' => 'cash',
            ], $this->actor);
        }
        $model = (new ReflectionClass($frontend ? JemModelEditattendee::class : JemModelAttendee::class))
            ->newInstanceWithoutConstructor();
        $model->setDatabase($this->db);
        $model->setId((int) $booking->id);
        $saved = $model->store([
            'id' => $booking->id, 'event' => 7, 'uid' => 15, 'revision' => $booking->revision,
            'status' => 1, 'places' => 3, 'comment' => $comment, 'admissions' => [1 => 2, 3 => 1],
        ]);
        self::assertIsObject($saved);
        $ticket = $desk->lookup($booking->reference, 7, $this->actor);
        self::assertSame('74.00', $ticket['total']);
        self::assertSame($references, array_column($ticket['seats'], 'reference', 'id'));
        $items = (new JemRegistrationService($this->db))->commercialItems((int) $saved->id, (int) $saved->revision);
        $removed = JemSeatTariffs::cancellation($items, [1]);
        $after = $this->reduceOrder($event, $saved, $removed, [2, 3])->after;
        self::assertSame('54.00', $after->grand_total);
        $remaining = $desk->lookup($booking->reference, 7, $this->actor);
        unset($references[1]);
        self::assertSame($references, array_column($remaining['seats'], 'reference', 'id'));
        $balance = $remaining['payment'];
        self::assertSame($paid ? 2000 : 0, $balance['refund']);
        self::assertSame($paid ? 0 : 5400, $balance['due']);
        self::assertSame(['Reduced', 'Standard', 'Standard'], array_column($ticket['seats'], 'ticket_type'));
        self::assertSame(['18.00', '25.00', '25.00'], array_column($ticket['seats'], 'price'));
        self::assertSame([2 => 1], $removed);
        self::assertSame([2 => 1, 3 => 1], (new JemFrontendOrder($this->db))->existingOrder($event, $after)['seats']);
    }

    public static function seatChanges(): iterable
    {
        yield 'move a standard seat' => [1, [1 => 2, 3 => 1], '[1,2,4]', [1 => 3, 2 => 1, 4 => 1]];
        yield 'move the reduced seat' => [1, [1 => 2, 3 => 1], '[2,3,4]', [2 => 1, 3 => 1, 4 => 3]];
        yield 'remove one standard' => [1, [1 => 1, 3 => 1], '[1,2]', [1 => 3, 2 => 1]];
        yield 'change counts on the same seats' => [1, [1 => 1, 3 => 2], '[1,2,3]', [1 => 3, 2 => 1, 3 => 3]];
        yield 'automatic reduction with the last seat reduced' => [3, [1 => 1, 3 => 1], null, [1 => 1, 3 => 3]];
        yield 'remove the reduced tariff' => [1, [1 => 2], null, [2 => 1, 3 => 1]];
        yield 'move a standard to another area' => [1, [1 => 1, 2 => 1, 3 => 1], '[1,3,12]', [1 => 3, 3 => 1, 12 => 2]];
        yield 'remove the first standard' => [2, [1 => 1, 3 => 1], '[2,3]', [2 => 3, 3 => 1]];
    }

    #[DataProvider('seatChanges')]
    public function testRelocationKeepsRetainedSeatPrices(int $reduced, array $prices, ?string $seats, array $expected): void
    {
        [$event, $booking] = $this->mixedSeatOrder($reduced);
        require_once JEM_TEST_ROOT . '/site/classes/registrationrelocation.class.php';
        $service = new JemRegistrationRelocation($this->db);
        $input = ['admissions' => $prices, 'seats' => $seats, 'reason' => 'Organiser review'];
        $review = $service->preview((int) $booking->id, $input, $this->actor);
        $result = $service->confirm((int) $booking->id, $input, $this->actor, $review['fingerprint'],
            JemRegistrationIdentity::generateOperationReference());
        $actual = (new JemFrontendOrder($this->db))->existingOrder($event, $result->after)['seats'];
        ksort($actual);
        self::assertSame($expected, $actual);
        self::assertSame(array_keys($expected), $review['seating']['ids']);
    }

    public function testBuyerExtensionKeepsSeatPricesWithoutAReplacementMap(): void
    {
        [$event, $booking] = $this->mixedSeatOrder();
        $order = new JemFrontendOrder($this->db);
        $review = $order->preview($event, $this->owner, ['prices' => [1 => 3, 3 => 1], 'seats' => '[1,2,3,4]']);
        $after = $order->confirm($event, $this->owner, $review)->after;
        self::assertSame('101.00', $after->grand_total);
        $seats = $order->existingOrder($event, $after)['seats'];
        ksort($seats);
        self::assertSame([1 => 3, 2 => 1, 3 => 1, 4 => 1], $seats);
    }

    /** @return void A forged tariff from a different area cannot be bound to the selected seat. */
    public function testPerSeatTariffMustMatchTheReviewedArea(): void
    {
        $event = $this->orderFixture();
        $this->expectException(InvalidArgumentException::class);
        (new JemFrontendOrder($this->db))->preview($event, $this->owner, ['prices' => [1 => 1, 2 => 1],
            'seats' => '[2,12]', 'seat_prices' => '{"2":2,"12":1}']);
    }

    /** @return void Additions retain old seats, original terms and independent QR references. */
    public function testConfirmedOrderCanGrowUpToItsMaximum(): void
    {
        $event = $this->orderFixture();
        $service = new JemFrontendOrder($this->db);
        $first = $service->confirm($event, $this->owner, $service->preview($event, $this->owner,
            ['prices' => [1 => 2], 'seats' => '[2,3]']));
        $codes = $this->db->setQuery('SELECT seat_id,ticket_reference FROM #__jem_event_seats ORDER BY seat_id')->loadAssocList('seat_id');
        $this->db->setQuery("UPDATE #__jem_event_prices SET amount='12.00' WHERE id=1")->execute();
        $review = $service->preview($event, $this->owner, ['prices' => [1 => 5], 'seats' => '[2,3,4,5,6]']);
        self::assertSame('50.00', $review['quote']['grand_total']);
        $extended = $service->confirm($event, $this->owner, $review);
        self::assertSame($first->after->reference, $extended->after->reference);
        self::assertSame(5, (int) $extended->after->places);
        self::assertSame($codes[2]['ticket_reference'], $this->db->setQuery('SELECT ticket_reference FROM #__jem_event_seats WHERE seat_id=2')->loadResult());
        $this->expectException(JemPricingQuoteException::class);
        $service->preview($event, $this->owner, ['prices' => [1 => 6], 'seats' => '[2,3,4,5,6,7]']);
    }

    /** @return void Taken seats reject the complete transaction, including its financial lines. */
    public function testSeatTakenAfterReviewDoesNotCreateOrder(): void
    {
        $event = $this->orderFixture();
        $service = new JemFrontendOrder($this->db);
        $review = $service->preview($event, $this->owner, ['prices' => [1 => 1], 'seats' => '[2]']);
        $this->insert('event_seats', ['event_id' => 7, 'seat_id' => 2, 'register_id' => 77, 'registration_revision' => 1]);
        try {
            $service->confirm($event, $this->owner, $review);
            self::fail('A taken seat must reject confirmation');
        } catch (DomainException $error) {
            self::assertSame('COM_JEM_SEATING_UNAVAILABLE', $error->getMessage());
        }
        self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_register')->loadResult());
        self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_register_items')->loadResult());
    }

    /** @return void A stale tariff, even without a revision increment, requires another review. */
    public function testPriceChangedAfterReviewIsRejected(): void
    {
        $event = $this->orderFixture();
        $service = new JemFrontendOrder($this->db);
        $review = $service->preview($event, $this->owner, ['prices' => [1 => 1]]);
        $this->db->setQuery("UPDATE #__jem_event_prices SET amount='12.00' WHERE id=1")->execute();
        $this->expectException(JemPricingQuoteException::class);
        $service->confirm($event, $this->owner, $review);
    }

    /** @return void Price ACLs apply both to the selector and forged quote requests. */
    public function testHiddenPriceCannotBeQuoted(): void
    {
        $event = $this->orderFixture();
        $service = new JemFrontendOrder($this->db);
        $this->db->setQuery('UPDATE #__jem_event_prices SET access_level_id=3 WHERE id=2')->execute();
        self::assertSame([1], array_map('intval', array_column($service->options(7, $this->owner), 'id')));
        $this->expectException(JemPricingQuoteException::class);
        $service->preview($event, $this->owner, ['prices' => [2 => 1]]);
    }

    /** @return void A free seat cannot bypass an active waiting request at review or confirmation. */
    public function testWaitingQueuePrecedesNewNumberedOrders(): void
    {
        $event = $this->orderFixture();
        $this->db->setQuery("INSERT INTO #__users VALUES (99,0,'')")->execute();
        $this->insert('register', ['event' => 7, 'uid' => 99, 'places' => 4, 'status' => 1,
            'waiting' => 1, 'reference' => JemRegistrationIdentity::generateRegistrationReference()]);
        $service = new JemFrontendOrder($this->db);
        $review = $service->preview($event, $this->owner, ['prices' => [1 => 1]]);
        self::assertSame('waiting_list', $review['quote']['inventory_state']);
        self::assertContains('waiting_queue', $review['quote']['inventory_reasons']);
        $result = $service->confirm($event, $this->owner, $review);
        self::assertSame(1, (int) $result->after->waiting);
        self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_event_seats')->loadResult());
    }

    /** @return void A confirmation cannot silently switch a reviewed order onto the waiting list. */
    public function testInventoryStateChangeRequiresAnotherReview(): void
    {
        $event = $this->orderFixture();
        $service = new JemFrontendOrder($this->db);
        $review = $service->preview($event, $this->owner, ['prices' => [1 => 1]]);
        $this->insert('register', ['event' => 7, 'uid' => 99, 'places' => 20, 'status' => 1,
            'waiting' => 0, 'reference' => JemRegistrationIdentity::generateRegistrationReference()]);
        $this->expectExceptionMessage('COM_JEM_ORDER_REVIEW_CHANGED');
        $service->confirm($event, $this->owner, $review);
    }

    /** @return void Initial order options show the same tax-inclusive unit amount as the review. */
    public function testSelectorAndQuoteUseSameUnitAmount(): void
    {
        $event = $this->orderFixture();
        $service = new JemFrontendOrder($this->db);
        $this->db->setQuery("UPDATE #__jem_tax_rates SET tax_type='standard',rate='21.00' WHERE id=1")->execute();
        $this->db->setQuery('UPDATE #__jem_events SET prices_include_tax=0 WHERE id=7')->execute();
        $options = $service->options(7, $this->owner);
        $review = $service->preview($event, $this->owner, ['prices' => [1 => 1]]);
        self::assertSame('12.10', $options[0]['unit_gross']);
        self::assertSame($review['quote']['lines'][0]['unit_gross'], $options[0]['unit_gross']);
    }

    /** @return void Numbered seats must match the ordered areas and quantities. */
    public function testSeatsCannotBeSubstitutedAcrossPriceAreas(): void
    {
        $event = $this->orderFixture();
        $this->expectException(InvalidArgumentException::class);
        (new JemFrontendOrder($this->db))->preview($event, $this->owner, ['prices' => [1 => 2], 'seats' => '[2,12]']);
    }

    /** @return void Expired reviews do not create an order. */
    public function testExpiredReviewIsRejected(): void
    {
        $event = $this->orderFixture();
        $service = new JemFrontendOrder($this->db);
        $review = $service->preview($event, $this->owner, ['prices' => [1 => 1]]);
        $review['created'] = time() - 901;
        $this->expectExceptionMessage('COM_JEM_ORDER_REVIEW_CHANGED');
        $service->confirm($event, $this->owner, $review);
    }

    /** @return void Existing orders cannot be overwritten by the public first-order form. */
    public function testExistingReservationIsNotOverwritten(): void
    {
        $this->priced();
        $event = $this->db->setQuery('SELECT * FROM #__jem_events WHERE id=7')->loadObject();
        $this->expectExceptionMessage('COM_JEM_ORDER_EXTENSION_ONLY');
        (new JemFrontendOrder($this->db))->preview($event, $this->owner, ['prices' => [2 => 2]]);
    }

    /** @return void A first-order form must not silently book one date of a series-only event. */
    public function testSeriesOnlyCannotBecomeSingleBooking(): void
    {
        $event = $this->orderFixture();
        $event->seriesbooking = 1;
        $event->singlebooking = 0;
        $this->expectExceptionMessage('COM_JEM_ORDER_SERIES_REQUIRED');
        (new JemFrontendOrder($this->db))->preview($event, $this->owner, ['prices' => [1 => 1]]);
    }

    /** @return void Partial cancellation releases exactly the chosen seats and retains the original prices. */
    public function testPartialPricedCancellationKeepsOtherSeatsAndHistory(): void
    {
        $event = $this->orderFixture();
        $order = new JemFrontendOrder($this->db);
        $created = $order->confirm($event, $this->owner, $order->preview($event, $this->owner,
            ['prices' => [1 => 2, 2 => 2], 'seats' => '[2,3,12,13]']));
        $this->db->setQuery("UPDATE #__jem_event_prices SET amount='999.00', published=0")->execute();
        $result = $this->reduceOrder($event, $created->after, [1 => 1, 2 => 1], [3, 13]);
        self::assertSame(2, (int) $result->after->places);
        self::assertSame('25.00', $result->after->grand_total);
        self::assertNull($result->after->payment_state);
        self::assertSame($created->after->reference, $result->after->reference);
        self::assertSame([3, 13], array_map('intval', $this->db->setQuery('SELECT seat_id FROM #__jem_event_seats ORDER BY seat_id')->loadColumn()));
        self::assertSame([2, 2, 1, 1], array_map('intval', $this->db->setQuery('SELECT quantity FROM #__jem_register_items ORDER BY registration_revision,line_number')->loadColumn()));
        self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_ticket_operations')->loadResult());
        self::assertSame(2, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_register_history')->loadResult());
    }

    /** @return void A recorded payment creates a refund balance, never a fabricated refund operation. */
    public function testPartialPaidCancellationKeepsPaymentAndMarksRefundPending(): void
    {
        $event = $this->orderFixture();
        $order = new JemFrontendOrder($this->db);
        $created = $order->confirm($event, $this->owner, $order->preview($event, $this->owner,
            ['prices' => [1 => 2], 'seats' => '[2,3]']));
        $this->insert('ticket_operations', ['operation_reference' => JemRegistrationIdentity::generateOperationReference(),
            'registration_id' => $created->after->id, 'registration_reference' => $created->after->reference,
            'event_id' => 7, 'action' => 'payment', 'amount' => '20.00', 'currency' => 'EUR', 'allocations' => '{}',
            'occurred' => '2026-11-16 10:00:00', 'actor_user_id' => 99, 'fingerprint' => str_repeat('a', 64), 'registration_revision' => 1]);
        $result = $this->reduceOrder($event, $created->after, [1 => 1], [3]);
        self::assertSame('10.00', $result->after->grand_total);
        self::assertSame('refund_pending', $result->after->payment_state);
        self::assertSame('20.00', $this->db->setQuery('SELECT amount FROM #__jem_ticket_operations')->loadResult());
        self::assertSame(1, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_ticket_operations')->loadResult());
    }

    /** @return void Quantity-only reviews lead back to the affected sector before any inventory is written. */
    public function testDeskAndPublicOrderOfferManualChoiceForSpecialSeats(): void
    {
        require_once JEM_TEST_ROOT . '/site/classes/desksale.class.php';
        $event = $this->orderFixture();
        $this->db->setQuery("UPDATE #__jem_seat_plan_seats SET seat_type='wheelchair' WHERE area_code='A' AND id>1")->execute();
        $desk = new JemDeskSale($this->db);
        $order = new JemFrontendOrder($this->db);
        $free = static fn (array $input) => $desk->freeReview($event, ['areas' => ['area:1' => 2]] + $input);
        $priced = fn (array $input) => $order->preview($event, $this->owner, ['prices' => [1 => 2]] + $input);
        foreach ([$free, $priced] as $review) {
            try {
                $review([]);
                self::fail('Special seating requires a manual choice.');
            } catch (JemManualSeatSelectionRequired $error) {
                self::assertSame('area:1', $error->area);
            }
            $result = $review(['seats' => '[1,2]']);
            self::assertSame([1, 2], $result['seats']);
            self::assertSame(['standard', 'wheelchair'], array_column($result['seating']['after'], 'seat_type'));
        }
        self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_event_seats')->loadResult());
    }

    /** @return void Guest checkout warns only when its reviewed selection includes a space without a physical seat. */
    public function testGuestWheelchairWarningFollowsTheReviewedSeats(): void
    {
        require_once JEM_TEST_ROOT . '/site/classes/guestbooking.class.php';
        $event = $this->orderFixture();
        $event->guestPriced = false;
        $this->db->setQuery("UPDATE #__jem_seat_plan_seats SET seat_type='wheelchair' WHERE id=2")->execute();
        $booking = new JemGuestBooking($this->db);
        $review = new ReflectionMethod($booking, 'withSelection');
        foreach (['[1]' => false, '[2]' => true] as $selection => $expectedWarning) {
            $pending = $review->invoke($booking, [], $event, (object) ['id' => 0],
                ['areas' => ['area:1' => 1], 'prices' => [], 'seats' => $selection]);
            self::assertSame($expectedWarning, $pending['review']['has_wheelchair_space']);
        }
    }

    /** @return void A recorded collection requires event finance rights for staff attendance changes. */
    public function testStaffPaidCancellationUsesEventFinancePermission(): void
    {
        $event = $this->orderFixture();
        $this->db->setQuery('CREATE TEMPORARY TABLE #__jem_cats_event_relations (itemid INT, catid INT)')->execute();
        $this->db->setQuery('CREATE TEMPORARY TABLE #__jem_categories (id INT, access INT, published INT)')->execute();
        $this->db->setQuery('INSERT INTO #__jem_categories VALUES (2,1,1)')->execute();
        $this->db->setQuery('INSERT INTO #__jem_cats_event_relations VALUES (7,2)')->execute();
        $order = new JemFrontendOrder($this->db);
        $booking = $order->confirm($event, $this->owner, $order->preview($event, $this->owner,
            ['prices' => [1 => 2], 'seats' => '[2,3]']))->after;
        $this->insert('ticket_operations', ['operation_reference' => JemRegistrationIdentity::generateOperationReference(),
            'registration_id' => $booking->id, 'registration_reference' => $booking->reference,
            'event_id' => 7, 'action' => 'payment', 'amount' => '20.00', 'currency' => 'EUR', 'allocations' => '{}',
            'occurred' => '2026-11-16 10:00:00', 'actor_user_id' => 99, 'fingerprint' => str_repeat('b', 64), 'registration_revision' => 1]);
        $writer = new JemRegistrationService($this->db);
        $this->actor->finance = false;
        $options = ['actorId' => $this->actor->id, 'attendeeOperator' => $this->actor];
        $writer->save((object) ['id' => $booking->id, 'event' => 7, 'comment' => 'Checked by organiser'], $options);
        foreach (['remove', 'batch'] as $action) {
            try {
                if ($action === 'remove') {
                    $writer->cancelByIds([$booking->id], 7, $options);
                } else {
                    $writer->setLogicalStatusByIds([$booking->id], 7, JemRegistrationTransition::INVITED, $options);
                }
                self::fail('A paid booking changed without the event finance permission.');
            } catch (DomainException $error) {
                self::assertSame('COM_JEM_TK_PAID_CHANGE_PERMISSION', $error->getMessage());
            }
        }
        self::assertSame(2, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_event_seats')->loadResult());
        self::assertSame(1, (int) $this->db->setQuery('SELECT status FROM #__jem_register')->loadResult());
        $this->actor->finance = true;
        $result = $writer->cancelByIds([$booking->id], 7, $options);
        self::assertSame('refund_pending', $result[0]->after->payment_state);
        self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_event_seats')->loadResult());
        self::assertSame(1, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_ticket_operations')->loadResult());
    }

    /** @return void Legacy paid flags without a collection ledger require organiser review. */
    public function testUnknownHistoricalPaymentCannotBeSilentlyReduced(): void
    {
        $event = $this->orderFixture();
        $order = new JemFrontendOrder($this->db);
        $created = $order->confirm($event, $this->owner, $order->preview($event, $this->owner,
            ['prices' => [1 => 2], 'seats' => '[2,3]']));
        $this->db->setQuery("UPDATE #__jem_register SET payment_state='paid'")->execute();
        $this->expectExceptionMessage('COM_JEM_PRICED_CANCELLATION_REVIEW');
        $this->reduceOrder($event, $created->after, [1 => 1], [3]);
    }

    /** @return void A seat from the wrong area rolls back both financial and physical changes. */
    public function testPartialCancellationCannotKeepWrongAreaSeats(): void
    {
        $event = $this->orderFixture();
        $order = new JemFrontendOrder($this->db);
        $created = $order->confirm($event, $this->owner, $order->preview($event, $this->owner,
            ['prices' => [1 => 2, 2 => 1], 'seats' => '[2,3,12]']));
        try {
            $this->reduceOrder($event, $created->after, [1 => 1], [2, 3]);
            self::fail('Wrong area accepted');
        } catch (InvalidArgumentException $error) {
            self::assertNotEmpty($error->getMessage());
        }
        self::assertSame('35.00', $this->db->setQuery('SELECT grand_total FROM #__jem_register')->loadResult());
        self::assertSame(3, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_event_seats')->loadResult());
        self::assertSame(1, (int) $this->db->setQuery('SELECT revision FROM #__jem_register')->loadResult());
    }

    /** @return void The writer still refuses a stale cancellation confirmation. */
    public function testPartialCancellationRejectsStaleRevision(): void
    {
        $event = $this->orderFixture();
        $order = new JemFrontendOrder($this->db);
        $created = $order->confirm($event, $this->owner, $order->preview($event, $this->owner,
            ['prices' => [1 => 2], 'seats' => '[2,3]']));
        $this->db->setQuery('UPDATE #__jem_register SET revision=2')->execute();
        $this->expectException(InvalidArgumentException::class);
        $this->reduceOrder($event, $created->after, [1 => 1], [3]);
    }

    /** @return void Cancelling selected seats after admission cannot rewrite the admission ledger. */
    public function testPartialCancellationAfterAdmissionIsRejected(): void
    {
        $event = $this->orderFixture();
        $order = new JemFrontendOrder($this->db);
        $created = $order->confirm($event, $this->owner, $order->preview($event, $this->owner,
            ['prices' => [1 => 2], 'seats' => '[2,3]']));
        $this->insert('ticket_operations', ['operation_reference' => JemRegistrationIdentity::generateOperationReference(),
            'registration_id' => $created->after->id, 'registration_reference' => $created->after->reference,
            'event_id' => 7, 'action' => 'admission', 'quantity' => 1, 'allocations' => '{}',
            'occurred' => '2026-11-16 10:00:00', 'actor_user_id' => 99, 'fingerprint' => str_repeat('a', 64), 'registration_revision' => 1]);
        $this->expectExceptionMessage('COM_JEM_RELOCATION_ALREADY_ENTERED');
        $this->reduceOrder($event, $created->after, [1 => 1], [3]);
    }

    /**
     * Exercise the same reviewed line/area/seat contract as the frontend model.
     * @param object $event Fixture event. @param object $before Stored order.
     * @param array $removed Quantities by line number. @param array $keptSeats Retained seat IDs.
     * @return object Persisted registration result.
     */
    private function reduceOrder(object $event, object $before, array $removed, array $keptSeats): object
    {
        require_once JEM_TEST_ROOT . '/site/classes/pricedcancellation.class.php';
        require_once JEM_TEST_ROOT . '/site/classes/registrationcancellation.class.php';
        $writer = new JemRegistrationService($this->db);
        $capacity = $writer->capacityOptions(7, (int) $before->id);
        $commercial = JemPricedCancellation::reduce($before, JemPricedCancellation::items($this->db, $before),
            array_sum($removed), $removed, [], $capacity->current);
        $change = JemRegistrationCancellation::reduce($event, $before, array_sum($removed),
            $commercial['cancelledAreas'], $capacity->current);
        $row = (object) array_merge(['id' => $before->id, 'event' => 7, 'uid' => 15,
            'places' => $change['places'], 'status' => $change['status']], $commercial['fields']);
        return $writer->saveMany([$row], ['requireExisting' => true, 'expectedRevisions' => [7 => (int) $before->revision],
            'capacityAllocationsByEvent' => [7 => $change['allocations']], 'seatSelectionByEvent' => [7 => $keptSeats],
            'commercialLinesByEvent' => [7 => $commercial['lines']], 'source' => 'site.event.registration_response', 'actorId' => 15])[0];
    }

    /** Set up the ticket desk after account verification, with an open event and no outgoing mail. */
    private function deskFixture(): JemDeskSale
    {
        require_once JEM_TEST_ROOT . '/site/classes/desksale.class.php';
        require_once JEM_TEST_ROOT . '/site/classes/invitationaccess.class.php';
        foreach ([
            'CREATE TEMPORARY TABLE #__jem_venues (id INT, age_level_id INT)',
            'CREATE TEMPORARY TABLE #__jem_age_levels (id INT, min_age INT, max_age INT)',
            'CREATE TEMPORARY TABLE #__jem_categories (id INT, access INT, published INT)',
            'CREATE TEMPORARY TABLE #__jem_cats_event_relations (itemid INT, catid INT)',
            'INSERT INTO #__jem_categories VALUES (1,1,1)',
            'INSERT INTO #__jem_cats_event_relations VALUES (7,1)',
            'CREATE TEMPORARY TABLE IF NOT EXISTS #__users (id INT PRIMARY KEY, block TINYINT, activation VARCHAR(100))',
            'ALTER TABLE #__users ADD email VARCHAR(100), ADD username VARCHAR(100)',
            "REPLACE INTO #__users VALUES (15,0,'','buyer@example.invalid','buyer')",
        ] as $statement) {
            $this->db->setQuery($statement)->execute();
        }
        $this->owner->email = 'buyer@example.invalid';
        $this->owner->block = 0;
        $this->owner->activation = '';
        return new JemDeskSale($this->db);
    }

    private function verifiedSale(JemDeskSale $desk): object
    {
        $now = gmdate('Y-m-d H:i:s');
        $reference = JemRegistrationIdentity::generateOperationReference();
        $this->insert('ticket_sales', ['operation_reference' => $reference, 'user_id' => 15,
            'actor_user_id' => 99, 'event_id' => 7, 'created' => $now, 'verified_at' => $now,
            'consumed_at' => $now, 'email_hash' => hash('sha256', $this->owner->email)]);
        return $desk->load($reference, $this->actor);
    }

    public function testFreeDeskRebookingReusesTheCancelledResponseOnce(): void
    {
        $desk = $this->deskFixture();
        $this->db->setQuery('UPDATE #__jem_register SET status=-1 WHERE id=41')->execute();
        $sale = $this->verifiedSale($desk);
        $review = $desk->preview($sale, ['areas' => ['area:1' => 2]], $this->actor);
        $saved = $desk->confirm($sale, $review['key'], $this->actor);
        self::assertSame(41, (int) $saved->id);
        self::assertSame(1, (int) $saved->status);
        self::assertSame(2, (int) $saved->places);
        self::assertSame(2, (int) $desk->confirm($sale, $review['key'], $this->actor)->revision);
        self::assertSame(['reactivated'], $this->db->setQuery('SELECT action FROM #__jem_register_history')->loadColumn());
        self::assertSame(1, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_register')->loadResult());
    }

    public function testPricedDeskRebookingUsesNewPriceAndSeatWithoutReusingPayment(): void
    {
        $event = $this->orderFixture();
        $desk = $this->deskFixture();
        $order = new JemFrontendOrder($this->db);
        $first = $order->confirm($event, $this->owner, $order->preview($event, $this->owner,
            ['prices' => [1 => 2], 'seats' => '[2,3]']));
        $this->reduceOrder($event, $first->after, [1 => 2], []);
        $this->db->setQuery("UPDATE #__jem_event_prices SET amount='12.00' WHERE id=1")->execute();
        $sale = $this->verifiedSale($desk);
        $review = $desk->preview($sale, ['prices' => [1 => 1], 'seats' => '[4]'], $this->actor);
        $saved = $desk->confirm($sale, $review['key'], $this->actor);
        self::assertSame((int) $first->after->id, (int) $saved->id);
        self::assertSame('12.00', $saved->grand_total);
        self::assertSame(3, (int) $desk->confirm($sale, $review['key'], $this->actor)->revision);
        self::assertSame([4], array_map('intval', $this->db->setQuery('SELECT seat_id FROM #__jem_event_seats')->loadColumn()));
        self::assertSame(['created', 'cancelled', 'reactivated'],
            $this->db->setQuery('SELECT action FROM #__jem_register_history ORDER BY id')->loadColumn());
        self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_ticket_operations')->loadResult());
    }

    public function testDeskRejectsIneligibleBuyersBeforeSendingACode(): void
    {
        $desk = $this->deskFixture();
        foreach (['status=1', 'status=1,waiting=1', 'status=0', "status=-1,waiting=0,invitation_key='held'",
            "status=-1,invitation_key=NULL,payment_state='refund_pending'"] as $change) {
            $this->db->setQuery('UPDATE #__jem_register SET ' . $change . ' WHERE id=41')->execute();
            try {
                $desk->begin(['event_id' => 7, 'identity' => 'buyer'], $this->actor);
                self::fail('An ineligible sale should stop before code delivery.');
            } catch (DomainException $error) {
                self::assertSame(str_contains($change, 'refund_pending')
                    ? 'COM_JEM_TK_SETTLEMENT_REVIEW' : 'COM_JEM_DESK_EXISTING', $error->getMessage());
            }
        }
        self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_ticket_sales')->loadResult());
    }

    public function testFreeDeskRebookingRejectsAChangedRevision(): void
    {
        $desk = $this->deskFixture();
        $this->db->setQuery('UPDATE #__jem_register SET status=-1 WHERE id=41')->execute();
        $sale = $this->verifiedSale($desk);
        $review = $desk->preview($sale, ['areas' => ['area:1' => 1]], $this->actor);
        $this->db->setQuery('UPDATE #__jem_register SET revision=revision+1 WHERE id=41')->execute();
        $this->expectExceptionMessage('COM_JEM_ORDER_REVIEW_CHANGED');
        $desk->confirm($sale, $review['key'], $this->actor);
    }

    public function testDeskAllowsANewSaleAndRejectsAnotherReviewAfterConfirmation(): void
    {
        $this->orderFixture();
        $desk = $this->deskFixture();
        $first = $this->verifiedSale($desk);
        $second = $this->verifiedSale($desk);
        $review = $desk->preview($first, ['prices' => [1 => 1], 'seats' => '[2]'], $this->actor);
        $other = $desk->preview($second, ['prices' => [1 => 1], 'seats' => '[4]'], $this->actor);
        $desk->confirm($first, $review['key'], $this->actor);
        try {
            $desk->confirm($second, $other['key'], $this->actor);
            self::fail('A second review must not replace the first sale.');
        } catch (DomainException $error) {
            self::assertSame('COM_JEM_ORDER_REVIEW_CHANGED', $error->getMessage());
        }
        self::assertSame([2], array_map('intval', $this->db->setQuery('SELECT seat_id FROM #__jem_event_seats')->loadColumn()));
        self::assertSame(['created'], $this->db->setQuery('SELECT action FROM #__jem_register_history')->loadColumn());
    }

    public function testDeskReviewsPriorTicketOperationsEvenWithoutAPaymentFlag(): void
    {
        $desk = $this->deskFixture();
        $this->db->setQuery('UPDATE #__jem_register SET status=-1 WHERE id=41')->execute();
        $this->insert('ticket_operations', ['operation_reference' => JemRegistrationIdentity::generateOperationReference(),
            'registration_id' => 41, 'registration_reference' => $this->db->setQuery('SELECT reference FROM #__jem_register WHERE id=41')->loadResult(),
            'event_id' => 7, 'action' => 'admission', 'quantity' => 1, 'allocations' => '{}',
            'occurred' => '2026-11-16 10:00:00', 'actor_user_id' => 99, 'fingerprint' => str_repeat('a', 64), 'registration_revision' => 1]);
        $this->expectExceptionMessage('COM_JEM_TK_SETTLEMENT_REVIEW');
        $desk->preview($this->verifiedSale($desk), ['areas' => ['area:1' => 1]], $this->actor);
    }

    public function testDeskRechecksSettlementAfterPriceReview(): void
    {
        $event = $this->orderFixture();
        $desk = $this->deskFixture();
        $order = new JemFrontendOrder($this->db);
        $first = $order->confirm($event, $this->owner, $order->preview($event, $this->owner,
            ['prices' => [1 => 1], 'seats' => '[2]']));
        $this->reduceOrder($event, $first->after, [1 => 1], []);
        $sale = $this->verifiedSale($desk);
        $review = $desk->preview($sale, ['prices' => [1 => 1], 'seats' => '[4]'], $this->actor);
        $this->db->setQuery("UPDATE #__jem_register SET payment_state='paid'")->execute();
        $this->expectExceptionMessage('COM_JEM_TK_SETTLEMENT_REVIEW');
        $desk->confirm($sale, $review['key'], $this->actor);
    }

    /** @return void A cancelled public order renews at current prices while retaining every old revision. */
    public function testCancelledOrderCanBeBookedAgainAtCurrentPrices(): void
    {
        $event = $this->orderFixture();
        $service = new JemFrontendOrder($this->db);
        $first = $service->confirm($event, $this->owner, $service->preview($event, $this->owner,
            ['prices' => [1 => 2], 'seats' => '[2,3]']));
        $this->reduceOrder($event, $first->after, [1 => 2], []);
        $this->db->setQuery("UPDATE #__jem_event_prices SET amount='12.00' WHERE id=1")->execute();
        $review = $service->preview($event, $this->owner, ['prices' => [1 => 1], 'seats' => '[4]']);
        self::assertSame('12.00', $review['quote']['grand_total']);
        $next = $service->confirm($event, $this->owner, $review);
        self::assertSame((int) $first->after->id, (int) $next->after->id);
        self::assertSame(3, (int) $next->after->revision);
        self::assertSame([4], array_map('intval', $this->db->setQuery('SELECT seat_id FROM #__jem_event_seats')->loadColumn()));
        self::assertSame('20.00', $this->db->setQuery('SELECT line_gross FROM #__jem_register_items WHERE registration_revision=1')->loadResult());
        self::assertSame(['created', 'cancelled', 'reactivated'], $this->db->setQuery('SELECT action FROM #__jem_register_history ORDER BY id')->loadColumn());
    }

    /** @return void Three committed full cancellations block both public quoting and the locked writer. */
    public function testThirdFullCancellationBlocksFurtherSelfService(): void
    {
        $event = $this->orderFixture();
        $service = new JemFrontendOrder($this->db);
        for ($cycle = 1; $cycle <= 3; $cycle++) {
            $saved = $service->confirm($event, $this->owner, $service->preview($event, $this->owner,
                ['prices' => [1 => 1], 'seats' => '[2]']));
            $cancelled = $this->reduceOrder($event, $saved->after, [1 => 1], []);
            self::assertSame($cycle, JemRegistrationRebooking::cancellations($this->db, 7, 15));
        }
        try {
            $service->preview($event, $this->owner, ['prices' => [1 => 1], 'seats' => '[2]']);
            self::fail('A fourth cycle was allowed');
        } catch (DomainException $error) {
            self::assertSame('COM_JEM_REBOOKING_LIMIT', $error->getMessage());
        }
        $desk = $this->deskFixture();
        try {
            $desk->begin(['event_id' => 7, 'identity' => 'buyer'], $this->actor);
            self::fail('The desk must respect the same limit before sending a code.');
        } catch (DomainException $error) {
            self::assertSame('COM_JEM_DESK_REBOOKING_LIMIT', $error->getMessage());
        }
        // The final writer check also protects the classic form and direct submissions.
        $this->db->setQuery("UPDATE #__jem_register SET pricing_mode='classic'")->execute();
        try {
            (new JemRegistrationService($this->db))->save((object) ['id' => $cancelled->after->id,
                'event' => 7, 'uid' => 15, 'status' => 1, 'places' => 1],
                ['actorId' => 15, 'source' => 'site.event.registration_response']);
            self::fail('The writer bypassed the limit');
        } catch (DomainException $error) {
            self::assertSame('COM_JEM_REBOOKING_LIMIT', $error->getMessage());
        }
        self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_event_seats')->loadResult());
        self::assertSame(6, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_register_history')->loadResult());
    }

    /** @return void Reducing places does not consume a full-cancellation allowance. */
    public function testPartialCancellationDoesNotCountTowardLimit(): void
    {
        $event = $this->orderFixture();
        $service = new JemFrontendOrder($this->db);
        $saved = $service->confirm($event, $this->owner, $service->preview($event, $this->owner,
            ['prices' => [1 => 2], 'seats' => '[2,3]']));
        $this->reduceOrder($event, $saved->after, [1 => 1], [3]);
        self::assertSame(0, JemRegistrationRebooking::cancellations($this->db, 7, 15));
    }

    /** @return void A negative public RSVP can change to a booking without counting as a cancellation. */
    public function testDeclinedPublicResponseCanBook(): void
    {
        $event = $this->orderFixture();
        $this->insert('register', ['id' => 41, 'event' => 7, 'uid' => 15, 'status' => -1, 'places' => 0,
            'reference' => JemRegistrationIdentity::generateRegistrationReference(), 'revision' => 1]);
        $service = new JemFrontendOrder($this->db);
        $saved = $service->confirm($event, $this->owner, $service->preview($event, $this->owner,
            ['prices' => [1 => 1], 'seats' => '[2]']));
        self::assertSame(41, (int) $saved->after->id);
        self::assertSame(1, (int) $saved->after->status);
        self::assertSame(0, JemRegistrationRebooking::cancellations($this->db, 7, 15));
    }

    /** @return void An invitation cannot be converted into a public booking by reusing a declined response. */
    public function testDeclinedInvitationNeedsOrganiser(): void
    {
        $event = $this->orderFixture();
        $this->insert('register', ['id' => 41, 'event' => 7, 'uid' => 15, 'status' => -1, 'places' => 0,
            'invitation_key' => str_repeat('a', 32), 'invitation_revoked' => 1,
            'reference' => JemRegistrationIdentity::generateRegistrationReference(), 'revision' => 1]);
        $this->expectExceptionMessage('COM_JEM_ORDER_EXISTING');
        (new JemFrontendOrder($this->db))->preview($event, $this->owner, ['prices' => [1 => 1]]);
    }

    /** @return void Another change after rebooking review cannot overwrite a newer reservation. */
    public function testRenewalRejectsChangedRegistrationRevision(): void
    {
        $event = $this->orderFixture();
        $service = new JemFrontendOrder($this->db);
        $saved = $service->confirm($event, $this->owner, $service->preview($event, $this->owner,
            ['prices' => [1 => 1], 'seats' => '[2]']));
        $this->reduceOrder($event, $saved->after, [1 => 1], []);
        $review = $service->preview($event, $this->owner, ['prices' => [1 => 1], 'seats' => '[2]']);
        $this->db->setQuery('UPDATE #__jem_register SET revision=revision+1')->execute();
        $this->expectExceptionMessage('COM_JEM_ORDER_REVIEW_CHANGED');
        $service->confirm($event, $this->owner, $review);
    }

    /** @return void Prior collected money is not silently reused after full cancellation. */
    public function testPaidCancelledOrderRequiresSettlementReview(): void
    {
        $event = $this->orderFixture();
        $service = new JemFrontendOrder($this->db);
        $saved = $service->confirm($event, $this->owner, $service->preview($event, $this->owner,
            ['prices' => [1 => 1], 'seats' => '[2]']));
        $this->reduceOrder($event, $saved->after, [1 => 1], []);
        $this->db->setQuery("UPDATE #__jem_register SET payment_state='refund_pending'")->execute();
        $this->expectExceptionMessage('COM_JEM_TK_SETTLEMENT_REVIEW');
        $service->preview($event, $this->owner, ['prices' => [1 => 1]]);
    }

    /** Set up two tax rates and a separate gross fee on a mixed order. */
    private function feeEvent(bool $numbered = false): object
    {
        $event = $this->orderFixture();
        $snapshot = json_decode($event->venue_snapshot, true);
        if (!$numbered) {
            unset($snapshot['seating']);
        }
        $this->db->setQuery("UPDATE #__jem_events SET management_fee_value=2, management_fee_tax_rate_id=1,
            management_fee_refundable=1, venue_snapshot=" . $this->db->quote(json_encode($snapshot)) . " WHERE id=7")->execute();
        $this->db->setQuery("UPDATE #__jem_tax_rates SET tax_type='standard', rate=21, code='vat21', name='VAT 21'")->execute();
        $this->insert('tax_rates', ['id' => 2, 'code' => 'vat9', 'name' => 'VAT 9', 'tax_type' => 'reduced',
            'rate' => '9.00', 'country_code' => 'ES']);
        $this->db->setQuery("UPDATE #__jem_event_prices SET name='Adult', amount=12 WHERE id=1")->execute();
        $this->insert('event_prices', ['id' => 3, 'event_id' => 7, 'capacity_pool_id' => 1,
            'code' => 'child', 'name' => 'Child', 'amount' => '6.00', 'tax_rate_id' => 2]);
        return $this->db->setQuery('SELECT * FROM #__jem_events WHERE id=7')->loadObject();
    }

    public function testMixedFeesAreSeparateFromAdmissionsAndCapacity(): void
    {
        $event = $this->feeEvent();
        $order = new JemFrontendOrder($this->db);
        $review = $order->preview($event, $this->owner, ['prices' => [1 => 2, 3 => 1]]);
        self::assertSame('36.00', $review['quote']['grand_total']);
        self::assertSame('30.00', $review['quote']['admission_gross']);
        self::assertCount(2, $review['quote']['lines']);
        $row = $order->confirm($event, $this->owner, $review)->after;
        self::assertSame(3, (int) $row->places);
        self::assertSame('6.00', $row->management_fee_gross);
        self::assertSame('4.96', $row->management_fee_net);
        self::assertSame('1.04', $row->management_fee_tax);
        self::assertSame('30.29', $row->subtotal_net);
        self::assertSame('5.71', $row->tax_total);
        $fee = $this->db->setQuery("SELECT * FROM #__jem_register_items WHERE line_kind='management_fee'")->loadObject();
        self::assertSame(3, (int) $fee->quantity);
        self::assertNull($fee->event_price_id);
        self::assertNull($fee->capacity_pool_id);
        self::assertSame('vat21', $fee->tax_code);
        self::assertSame('6.00', $fee->line_gross);
        self::assertSame(3, (int) $this->db->setQuery('SELECT SUM(quantity) FROM #__jem_register_capacity_allocations')->loadResult());
    }

    public function testFreeAdmissionWithGrossFeeIsPayableEvenWithNetAdmissionPrices(): void
    {
        $event = $this->feeEvent();
        $this->db->setQuery("UPDATE #__jem_event_prices SET amount=0")->execute();
        $this->db->setQuery("UPDATE #__jem_events SET prices_include_tax=0")->execute();
        $order = new JemFrontendOrder($this->db);
        $review = $order->preview($event, $this->owner, ['prices' => [3 => 1]]);
        self::assertSame('2.00', $review['quote']['grand_total']);
        self::assertSame('0.35', $review['quote']['management_fee_tax']);
        self::assertSame('2.00', $order->confirm($event, $this->owner, $review)->after->grand_total);
    }

    public function testFeeTermsSurviveExtensionAndPartialCancellation(): void
    {
        $event = $this->feeEvent(true);
        $order = new JemFrontendOrder($this->db);
        $first = $order->preview($event, $this->owner, ['prices' => [1 => 2], 'seats' => '[2,3]']);
        $order->confirm($event, $this->owner, $first);
        $this->db->setQuery("UPDATE #__jem_events SET management_fee_value=5, management_fee_refundable=0")->execute();
        $second = $order->preview($event, $this->owner, ['prices' => [1 => 2, 3 => 1], 'seats' => '[2,3,4]',
            'seat_prices' => '{"2":1,"3":1,"4":3}']);
        $row = $order->confirm($event, $this->owner, $second)->after;
        self::assertSame('36.00', $row->grand_total);
        $reduced = $this->reduceOrder($event, $row, [2 => 1], [2, 3])->after;
        self::assertSame('28.00', $reduced->grand_total);
        self::assertSame('4.00', $reduced->management_fee_gross);
        self::assertSame(2, (int) $reduced->places);
        self::assertSame(['4.00', '6.00', '4.00'], $this->db->setQuery(
            "SELECT line_gross FROM #__jem_register_items WHERE line_kind='management_fee' ORDER BY registration_revision"
        )->loadColumn());
    }

    public function testChangedFeeInvalidatesReviewBeforeSaving(): void
    {
        $event = $this->feeEvent();
        $order = new JemFrontendOrder($this->db);
        $review = $order->preview($event, $this->owner, ['prices' => [1 => 2]]);
        $this->db->setQuery('UPDATE #__jem_events SET management_fee_value=3')->execute();
        try {
            $order->confirm($event, $this->owner, $review);
            self::fail('A new fee requires a new review.');
        } catch (JemPricingQuoteException $error) {
            self::assertSame('quote_changed', $error->getReasonCode());
        }
        self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_register')->loadResult());
    }

    public function testInactiveOrExpiredTaxesAreExcludedFromTheSelector(): void
    {
        $event = $this->feeEvent();
        $order = new JemFrontendOrder($this->db);
        foreach (["published=0", "published=1, valid_until='2010-03-20'", "valid_until=NULL, country_code='DE'"] as $change) {
            $this->db->setQuery("UPDATE #__jem_tax_rates SET $change WHERE id=2")->execute();
            self::assertSame(['Adult', 'Price 2'], array_column($order->options(7, $this->owner), 'name'));
        }
        $this->db->setQuery('UPDATE #__jem_tax_rates SET published=0 WHERE id=1')->execute();
        self::assertSame([], $order->options(7, $this->owner));
        $this->expectException(JemPricingQuoteException::class);
        $order->preview($event, $this->owner, ['prices' => [1 => 1]]);
    }

    public static function feeRefundCases(): iterable
    {
        yield 'retain fee, paid' => [0, true];
        yield 'retain fee, outstanding' => [0, false];
        yield 'return fee, paid' => [1, true];
        yield 'return fee, outstanding' => [1, false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('feeRefundCases')]
    public function testCancellationUsesTheFeePolicyAtBooking(int $refundable, bool $paid): void
    {
        $event = $this->feeEvent();
        $this->db->setQuery("UPDATE #__jem_events SET management_fee_refundable=$refundable")->execute();
        $order = new JemFrontendOrder($this->db);
        $review = $order->preview($event, $this->owner, ['prices' => [1 => 2, 3 => 1]]);
        $row = $order->confirm($event, $this->owner, $review)->after;
        $this->deskFixture();
        $this->db->setQuery("ALTER TABLE #__users ADD name VARCHAR(120) DEFAULT 'Customer'")->execute();
        $desk = new JemTicketService($this->db);
        $ticket = $desk->lookup($row->reference, 7, $this->actor);
        self::assertSame(3600, $ticket['payment']['due']);
        if ($paid) {
            $desk->execute('payment', [
                'reference' => $row->reference, 'event_id' => 7, 'version' => $ticket['version'],
                'operation' => JemRegistrationIdentity::generateOperationReference(),
                'amount' => '36.00', 'currency' => 'EUR', 'method' => 'cash',
            ], $this->actor);
        }

        // Exercise the same projection as the buyer's cancellation review, including the payment state.
        require_once JEM_TEST_ROOT . '/tests/Support/recurrence_source_stream.php';
        stream_wrapper_register('jemrecurrence', RecurrenceSourceStream::class);
        define('JPATH_SITE', 'jemrecurrence://site');
        require_once JEM_TEST_ROOT . '/site/models/event.php';
        $model = new JemModelEvent(['dbo' => $this->db], $this->createStub(Joomla\CMS\MVC\Factory\MVCFactoryInterface::class));
        $row = $model->getUserRegistration(7, 15, true);
        $this->db->setQuery("UPDATE #__jem_events SET management_fee_refundable=1-management_fee_refundable")->execute();
        $partial = $this->reduceOrder($event, $row, [2 => 1], [])->after;
        $retain = $paid && !$refundable;
        self::assertSame($retain ? '30.00' : '28.00', $partial->grand_total);
        self::assertSame($retain ? '6.00' : '4.00', $partial->management_fee_gross);
        $balance = $desk->lookup($row->reference, 7, $this->actor)['payment'];
        self::assertSame($paid ? ($refundable ? 800 : 600) : 0, $balance['refund']);
        self::assertSame($paid ? 0 : 2800, $balance['due']);
        (new JemRegistrationService($this->db))->cancelByIds([(int) $row->id], 7, ['actorId' => 99, 'source' => 'test']);
        $cancelled = $desk->lookup($row->reference, 7, $this->actor);
        self::assertSame($paid ? ($refundable ? 3600 : 3000) : 0, $cancelled['payment']['refund']);
        self::assertSame(0, $cancelled['payment']['due']);
        self::assertSame($paid ? 3600 : 0, $cancelled['payment']['paid']);
        self::assertSame($paid ? 'refund_pending' : 'free', $cancelled['payment']['state']);
    }

    public function testWaitingFeesDoNotConsumeAdditionalPlaces(): void
    {
        $event = $this->feeEvent();
        $this->db->setQuery("UPDATE #__jem_capacity_pools SET capacity=2 WHERE id=1")->execute();
        $order = new JemFrontendOrder($this->db);
        $review = $order->preview($event, $this->owner, ['prices' => [1 => 2, 3 => 1]]);
        $row = $order->confirm($event, $this->owner, $review)->after;
        self::assertSame(1, (int) $row->waiting);
        self::assertSame(3, (int) $row->places);
        self::assertSame('36.00', $row->grand_total);
    }

    /** Use isolated invitation tables and record notifications without loading mail plugins. */
    private function invitationFixture(bool $numbered = false): JemInvitationService
    {
        $this->bootAttendeeEditor();
        $this->db->setQuery("UPDATE #__jem_config SET value='advanced' WHERE keyname='operating_profile'")->execute();
        $event = $this->feeEvent($numbered);
        if ($numbered) {
            $snapshot = json_decode($event->venue_snapshot, true, 512, JSON_THROW_ON_ERROR);
            $snapshot['seating']['reserved'] = [1, 2, 3, 4];
            $this->db->setQuery('UPDATE #__jem_events SET venue_snapshot='
                . $this->db->quote(json_encode($snapshot, JSON_THROW_ON_ERROR)) . ' WHERE id=7')->execute();
        }
        $this->deskFixture();
        $this->db->setQuery("ALTER TABLE #__users ADD name VARCHAR(120) DEFAULT 'Customer'")->execute();
        $this->db->setQuery("UPDATE #__jem_events SET reservedplaces=4 WHERE id=7")->execute();
        $this->db->setQuery("UPDATE #__jem_event_prices SET name='Standard', amount=25 WHERE id=1")->execute();
        $this->db->setQuery("UPDATE #__jem_event_prices SET name='Reduced', amount=18 WHERE id=3")->execute();
        $this->db->setQuery('CREATE TEMPORARY TABLE #__jem_notifications (registration_id INT,
            notification_type VARCHAR(64), state VARCHAR(32), cancelled_at DATETIME, modified DATETIME)')->execute();
        (new ReflectionProperty(Joomla\CMS\Plugin\PluginHelper::class, 'plugins'))->setValue(null, []);
        require_once JEM_TEST_ROOT . '/site/classes/invitationservice.class.php';
        return new JemInvitationService($this->db);
    }

    private function openInvitationFixture(string $mode): JemInvitationService
    {
        $service = $this->invitationFixture();
        if ($mode !== 'price') {
            $capacity = $mode === 'area' ? 'areas' : 'classic';
            $this->db->setQuery("UPDATE #__jem_events SET pricing_mode='classic', capacity_mode='$capacity' WHERE id=7")->execute();
            $this->db->setQuery('DELETE FROM #__jem_event_prices')->execute();
        }
        return $service;
    }

    public static function invalidOpenSelections(): iterable
    {
        foreach (['price', 'area'] as $mode) {
            yield "$mode missing" => [$mode, '', false];
            yield "$mode missing on complimentary invitation" => [$mode, '', true];
            yield "$mode unknown" => [$mode, $mode === 'price' ? 'other' : 'area:99', false];
        }
    }

    #[DataProvider('invalidOpenSelections')]
    public function testOpenInvitationRejectsInvalidSelectionBeforeWriting(string $mode, string $value, bool $free): void
    {
        $service = $this->openInvitationFixture($mode);
        $input = ['event_id' => 7, 'users' => [15], 'kind' => 'open', 'quantity' => 2,
            'free' => (int) $free, $mode => $value, 'fingerprint' => str_repeat('a', 64)];
        foreach ([false, true] as $send) {
            try {
                $service->compose($input, $this->actor, $send);
                self::fail('An invitation with no usable selection must not reach the recipient.');
            } catch (DomainException $error) {
                self::assertSame('COM_JEM_INV_SELECT_' . strtoupper($mode), $error->getMessage());
            }
        }
        foreach (['register', 'register_history', 'register_capacity_allocations', 'register_items'] as $table) {
            self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_' . $table)->loadResult());
        }
        self::assertSame([], Factory::getApplication()->invitationNotices);
    }

    public static function openSelections(): iterable
    {
        yield 'priced area comes from the ticket' => ['price', ['price' => 'price-1']];
        yield 'area only' => ['area', ['area' => 'area:1']];
        yield 'legacy numeric area' => ['area', ['area' => '1']];
        yield 'ordinary event' => ['classic', []];
    }

    #[DataProvider('openSelections')]
    public function testOpenInvitationDefersAllocationUntilAcceptance(string $mode, array $selection): void
    {
        $service = $this->openInvitationFixture($mode);
        $input = ['event_id' => 7, 'users' => [15], 'kind' => 'open', 'quantity' => 2] + $selection;
        $review = $service->compose($input, $this->actor);
        $service->compose($input + ['fingerprint' => $review['fingerprint']], $this->actor, true);
        $pending = $this->db->setQuery('SELECT * FROM #__jem_register WHERE event=7')->loadObject();
        self::assertSame(0, (int) $pending->status);
        self::assertSame(0, (int) $pending->reserved_assigned);
        self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_register_capacity_allocations')->loadResult());
        self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_register_items')->loadResult());
        $confirmed = $service->respondOwned((int) $pending->id, $this->owner, true);
        self::assertSame(1, (int) $confirmed[0]->status);
        self::assertSame(2, (int) $confirmed[0]->places);
        self::assertSame(['invitation', 'accepted'], Factory::getApplication()->invitationNotices);
    }

    private function addInvitationOccurrence(): object
    {
        $event = $this->db->setQuery('SELECT * FROM #__jem_events WHERE id=7')->loadObject();
        $event->id = 8;
        $event->dates = '2099-12-02';
        $event->recurrence_first_id = 7;
        $this->db->insertObject('#__jem_events', $event);
        $this->db->setQuery('INSERT INTO #__jem_cats_event_relations VALUES (8,1)')->execute();
        return $event;
    }

    public function testOpenInvitationRechecksEverySeriesDateBeforeSending(): void
    {
        $service = $this->openInvitationFixture('price');
        $this->addInvitationOccurrence();
        $this->insert('event_prices', ['id' => 4, 'event_id' => 8, 'code' => 'price-1',
            'name' => 'Standard', 'amount' => '25.00', 'tax_rate_id' => 1]);
        $input = ['event_id' => 7, 'scope' => 'series', 'users' => [15], 'kind' => 'open', 'price' => 'price-1'];
        $preview = $service->compose($input, $this->actor);
        self::assertSame(2, $preview['dates']);
        $this->db->setQuery('UPDATE #__jem_event_prices SET published=0 WHERE event_id=8')->execute();
        try {
            $service->compose($input + ['fingerprint' => $preview['fingerprint']], $this->actor, true);
            self::fail('A withdrawn price on the second date must stop the complete invitation.');
        } catch (DomainException $error) {
            self::assertSame('COM_JEM_INV_SELECT_PRICE', $error->getMessage());
        }
        self::assertSame([], Factory::getApplication()->invitationNotices);
        self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_register')->loadResult());
    }

    public function testOpenInvitationPropagatesOnlyToDatesWithTheSelectedArea(): void
    {
        $service = $this->openInvitationFixture('area');
        $input = ['event_id' => 7, 'scope' => 'series', 'users' => [15], 'kind' => 'open', 'area' => 'area:1'];
        $preview = $service->compose($input, $this->actor);
        $service->compose($input + ['fingerprint' => $preview['fingerprint']], $this->actor, true);
        $target = $this->addInvitationOccurrence();
        $snapshot = json_decode($target->venue_snapshot, true);
        foreach ([0, 1] as $published) {
            $snapshot['spaces'][0]['capacity_areas'][0]['published'] = $published;
            $this->db->transactionStart();
            $this->db->setQuery('UPDATE #__jem_events SET venue_snapshot=' . $this->db->quote(json_encode($snapshot))
                . ' WHERE id=8')->execute();
            $service->propagate(7, 8);
            $this->db->transactionCommit();
            self::assertSame($published, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_register WHERE event=8')->loadResult());
            self::assertCount(1 + $published, Factory::getApplication()->invitationNotices);
            self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_register_capacity_allocations')->loadResult());
        }
    }

    public function testOpenInvitationCannotResendAWithdrawnAreaButCanBeRevoked(): void
    {
        $service = $this->openInvitationFixture('area');
        $input = ['event_id' => 7, 'users' => [15], 'kind' => 'open', 'area' => 'area:1'];
        $preview = $service->compose($input, $this->actor);
        $service->compose($input + ['fingerprint' => $preview['fingerprint']], $this->actor, true);
        $row = $this->db->setQuery('SELECT * FROM #__jem_register WHERE event=7')->loadObject();
        $snapshot = json_decode($this->db->setQuery('SELECT venue_snapshot FROM #__jem_events WHERE id=7')->loadResult(), true);
        $snapshot['spaces'][0]['capacity_areas'][0]['published'] = 0;
        $this->db->setQuery('UPDATE #__jem_events SET venue_snapshot=' . $this->db->quote(json_encode($snapshot)))->execute();
        try {
            $service->manage((int) $row->id, $this->actor, false);
            self::fail('A withdrawn area must not be sent again.');
        } catch (DomainException $error) {
            self::assertSame('COM_JEM_INV_SELECT_AREA', $error->getMessage());
        }
        self::assertSame(['invitation'], Factory::getApplication()->invitationNotices);
        self::assertSame($row->invitation_token_hash, $this->db->setQuery('SELECT invitation_token_hash FROM #__jem_register')->loadResult());
        $service->manage((int) $row->id, $this->actor, true);
        self::assertSame(1, (int) $this->db->setQuery('SELECT invitation_revoked FROM #__jem_register')->loadResult());
    }

    private function acceptedInvitation(string $kind, bool $free, bool $numbered = false): object
    {
        $invitations = $this->invitationFixture($numbered);
        $input = ['event_id' => 7, 'users' => [15], 'quantity' => 2, 'price' => 'price-1',
            'kind' => $kind, 'free' => (int) $free];
        $preview = $invitations->compose($input, $this->actor);
        $invitations->compose($input + ['fingerprint' => $preview['fingerprint']], $this->actor, true);
        $id = (int) $this->db->setQuery('SELECT id FROM #__jem_register WHERE event=7 AND uid=15')->loadResult();
        $review = $invitations->respondOwned($id, $this->owner, true, true);
        $rows = $invitations->respondOwned($id, $this->owner, true, false, JemInvitationService::responseFingerprint($review));
        self::assertSame($free ? '0.00' : '54.00', $rows[0]->grand_total);
        return $rows[0];
    }

    public static function invitationEdits(): iterable
    {
        yield 'guaranteed mixed' => ['reserved', true, [1 => 1, 3 => 1], '0.00'];
        yield 'open mixed' => ['open', true, [1 => 1, 3 => 1], '0.00'];
        yield 'replace both' => ['reserved', true, [3 => 2], '0.00'];
        yield 'unchanged' => ['reserved', true, [1 => 2], '0.00'];
        yield 'regular priced invitation' => ['reserved', false, [1 => 1, 3 => 1], '47.00'];
        yield 'open priced invitation' => ['open', false, [3 => 2], '40.00'];
        yield 'numbered seats' => ['reserved', true, [1 => 1, 3 => 1], '0.00', true];
    }

    private function editInvitation(object $booking, array $prices, bool $frontend = false): object|false
    {
        $model = (new ReflectionClass($frontend ? JemModelEditattendee::class : JemModelAttendee::class))
            ->newInstanceWithoutConstructor();
        $model->setDatabase($this->db);
        $model->setId((int) $booking->id);
        $result = $model->store([
            'id' => $booking->id, 'event' => 7, 'uid' => 15, 'revision' => $booking->revision,
            'status' => 1, 'places' => array_sum($prices), 'admissions' => $prices,
        ]);
        if ($result === false) {
            self::assertSame('COM_JEM_ATTENDEE_INVITATION_FIXED', $model->getError());
        }
        return $result;
    }

    #[DataProvider('invitationEdits')]
    public function testInvitationTicketChanges(
        string $kind,
        bool $free,
        array $prices,
        string $total,
        bool $numbered = false
    ): void {
        $booking = $this->acceptedInvitation($kind, $free, $numbered);
        $saved = $this->editInvitation($booking, $prices);
        self::assertIsObject($saved);
        $ticket = (new JemTicketService($this->db))->lookup($booking->reference, 7, $this->actor);
        self::assertSame($total, $ticket['total']);
        self::assertSame(JemTicketPolicy::cents($total), $ticket['payment']['due']);
        self::assertSame(0, $ticket['payment']['refund']);
        self::assertSame($total, $saved->grand_total);
        self::assertSame($booking->reference, $saved->reference);
        self::assertSame(2, (int) $saved->places);
        self::assertSame($kind, $saved->invitation_kind);
        self::assertSame($free, (bool) $saved->invitation_free);
        self::assertSame($free ? '0.00' : '4.00', $saved->management_fee_gross);
        if ($numbered) {
            self::assertSame(['Standard', 'Reduced'], array_column($ticket['seats'], 'ticket_type'));
            self::assertSame(['0.00', '0.00'], array_column($ticket['seats'], 'price'));
        }
        if ($free) {
            self::assertSame('free', $ticket['payment']['state']);
            self::assertSame('free', $saved->payment_state);
            self::assertSame('0.00', $saved->tax_total);
            $items = (new JemRegistrationService($this->db))->commercialItems((int) $saved->id, (int) $saved->revision);
            self::assertCount(count($prices), $items);
            foreach ($items as $item) {
                self::assertSame($prices[(int) $item->event_price_id], (int) $item->quantity);
                self::assertSame('0.00', $item->line_gross);
                $snapshot = json_decode($item->condition_snapshot, true, 512, JSON_THROW_ON_ERROR);
                self::assertSame((int) $item->event_price_id === 1 ? '25.00' : '18.00',
                    $snapshot['conditions']['invitation_original_unit_gross']);
            }
        }
    }

    public function testComplimentaryInvitationKeepsItsOriginalPricesAfterMultipleEdits(): void
    {
        $booking = $this->acceptedInvitation('reserved', true);
        $this->db->setQuery('UPDATE #__jem_event_prices SET amount=30 WHERE id=1')->execute();
        foreach ([[1 => 1, 3 => 1], [1 => 1, 3 => 1], [3 => 2]] as $prices) {
            $booking = $this->editInvitation($booking, $prices);
            self::assertIsObject($booking);
            self::assertSame('0.00', $booking->grand_total);
            $items = (new JemRegistrationService($this->db))->commercialItems((int) $booking->id, (int) $booking->revision);
            foreach ($items as $item) {
                $snapshot = json_decode($item->condition_snapshot, true, 512, JSON_THROW_ON_ERROR);
                self::assertSame((int) $item->event_price_id === 1 ? '25.00' : '18.00',
                    $snapshot['conditions']['invitation_original_unit_gross']);
            }
            $this->db->setQuery('UPDATE #__jem_event_prices SET amount=22 WHERE id=3')->execute();
        }
    }

    public function testComplimentaryInvitationCannotExceedTheInvitedQuantity(): void
    {
        $booking = $this->acceptedInvitation('reserved', true);
        $service = new JemPricedRegistrationService($this->db);
        $context = JemPricingQuoteContext::fromIdentity($this->owner, 1, (int) $booking->id);
        $selection = [['event_price_id' => 3, 'quantity' => 3]];
        try {
            $quote = $service->quote(7, $selection, $context);
            $service->confirm(7, $selection, $context, $quote['quote_fingerprint'],
                JemRegistrationIdentity::generateOperationReference(), [], ['expectedRevision' => $booking->revision]);
            self::fail('A two-place invitation must not provide a third ticket.');
        } catch (DomainException $error) {
            self::assertSame('COM_JEM_INV_QUANTITY_FIXED', $error->getMessage());
        }
        $stored = $this->db->setQuery('SELECT * FROM #__jem_register WHERE event=7 AND uid=15')->loadObject();
        self::assertSame(2, (int) $stored->places);
        self::assertSame((int) $booking->revision, (int) $stored->revision);
    }

    public function testComplimentaryInvitationFrontendStillRequiresTheAgreedSelection(): void
    {
        $booking = $this->acceptedInvitation('reserved', true);
        define('JPATH_BASE', getenv('JEM_TEST_JOOMLA_ROOT'));
        Factory::$language = $this->createStub(Joomla\CMS\Language\Language::class);
        Factory::$language->method('_')->willReturnArgument(0);
        self::assertFalse($this->editInvitation($booking, [1 => 1, 3 => 1], true));
        $saved = $this->editInvitation($booking, [1 => 2], true);
        self::assertSame('0.00', $saved->grand_total);
    }

    public function testComplimentaryInvitationWaivesFeeToo(): void
    {
        require_once JEM_TEST_ROOT . '/site/classes/invitationpolicy.class.php';
        $event = $this->feeEvent();
        $review = (new JemFrontendOrder($this->db))->preview($event, $this->owner, ['prices' => [1 => 1]]);
        $free = JemInvitationPolicy::complimentary($review['quote']);
        self::assertSame('0.00', $free['grand_total']);
        self::assertSame('0.00', $free['management_fee_gross']);
        self::assertSame([], $free['tax_summary']);
        self::assertCount(1, (new JemPricedRegistrationService($this->db))->quoteItems($free));
    }

    /** @param string $table Test table suffix. @param array $data Fixture values. @return void */
    private function insert(string $table, array $data): void
    {
        $row = (object) $data;
        $this->db->insertObject('#__jem_' . $table, $row);
    }
}
