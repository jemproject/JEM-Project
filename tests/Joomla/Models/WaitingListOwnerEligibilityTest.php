<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Run the current promotion service, registration writer and price selector against disposable SQL tables. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class WaitingListOwnerEligibilityTest extends TestCase
{
    private ?mysqli $server = null;
    private ?WaitingOwnerDriver $db = null;
    private string $database = '';
    private bool $priced = false;

    /**
     * @return void Create an isolated database using source install schemas and synthetic accounts.
     */
    protected function setUp(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (getenv('JEM_TEST_WRITABLE') !== '1' || !is_file($root . '/libraries/vendor/autoload.php')) {
            self::markTestSkipped('Set JEM_TEST_WRITABLE=1 and JEM_TEST_JOOMLA_ROOT for disposable SQL tests.');
        }
        require_once $root . '/libraries/vendor/autoload.php';
        require_once $root . '/configuration.php';
        require_once JEM_TEST_ROOT . '/tests/Support/waiting_list_owner_environment.php';
        define('JPATH_SITE', sys_get_temp_dir() . '/jem-wait-owner-unused');
        $config = new JConfig();
        self::assertContains($config->host, ['localhost', '127.0.0.1'], 'Local SQL server required.');
        $this->server = new mysqli($config->host, $config->user, $config->password);
        $this->database = 'jem_wait_owner_' . bin2hex(random_bytes(8));
        $this->server->query('CREATE DATABASE ' . $this->database . ' CHARACTER SET utf8mb4');
        $this->db = new WaitingOwnerDriver(['host' => $config->host, 'user' => $config->user,
            'password' => $config->password, 'database' => $this->database, 'prefix' => 't_']);
        Factory::$db = $this->db;
        $this->priced = is_file(JEM_TEST_ROOT . '/site/classes/pricedregistration.class.php');
        $tables = ['jem_events', 'jem_register'];
        if ($this->priced) {
            $tables = array_merge($tables, ['jem_register_history', 'jem_register_items',
                'jem_register_capacity_allocations', 'jem_event_prices', 'jem_capacity_pools', 'jem_ticket_operations']);
            require_once JEM_TEST_ROOT . '/site/classes/pricedregistration.class.php';
        }
        require_once JEM_TEST_ROOT . '/site/classes/registrationtransition.class.php';
        require_once JEM_TEST_ROOT . '/site/classes/waitinglistpromotion.class.php';
        $install = file_get_contents(JEM_TEST_ROOT . '/admin/sql/install.mysql.utf8.sql');
        foreach ($tables as $table) {
            self::assertSame(1, preg_match('/CREATE TABLE IF NOT EXISTS `#__' . $table . '`.*?;/s', $install, $match));
            $this->sql($match[0]);
        }
        $this->sql('CREATE TABLE #__users (id INT PRIMARY KEY, block INT DEFAULT 0, activation VARCHAR(100) DEFAULT \'\') ENGINE=InnoDB');
        $this->sql('INSERT INTO #__users (id) VALUES (100),(101)');
        $event = (object) ['id' => 1, 'title' => 'Owner test', 'introtext' => '', 'fulltext' => '',
            'maxplaces' => 1, 'waitinglist' => 1, 'maxbookeduser' => 10, 'metadata' => '{}', 'attribs' => '{}',
            'created_by_alias' => '', 'published' => 1, 'registra' => 1];
        $this->db->insertObject('#__jem_events', $event);
    }

    /**
     * @return void Drop only this test's random database, including after a failed assertion.
     */
    protected function tearDown(): void
    {
        if ($this->db) {
            $this->db->failSql = '';
            $this->db->disconnect();
        }
        if ($this->server && preg_match('/^jem_wait_owner_[a-f0-9]{16}$/D', $this->database)) {
            $this->server->query('DROP DATABASE ' . $this->database);
            $this->server->close();
        }
    }

    /** @return iterable<string, array{string, int, bool}> Explicit and legacy promotion modes. */
    public static function eventModes(): iterable
    {
        yield 'event automatic overrides global manual' => ['automatic', 0, true];
        yield 'event manual overrides global automatic' => ['manual', 1, false];
        yield 'legacy global automatic' => ['', 1, true];
        yield 'legacy global manual' => ['', 0, false];
    }

    /**
     * @param string $mode Stored event override, empty for a legacy event.
     * @param int $global Global automatic setting.
     * @param bool $expected Whether the registration should be promoted.
     * @return void Verify the writer uses the event mode read inside the transaction.
     */
    #[DataProvider('eventModes')]
    public function testPerEventAutomaticMode(string $mode, int $global, bool $expected): void
    {
        JemHelper::$automatic = $global;
        $attribs = $mode !== '' ? json_encode(['waitinglist_promotion' => $mode]) : '{}';
        $this->sql('UPDATE #__jem_events SET attribs=' . $this->db->quote($attribs) . ' WHERE id=1');
        $this->registration(1, 100);
        $result = $this->promote(['notify' => false]);
        self::assertTrue($result->success, $result->reason);
        self::assertSame($expected ? [1] : [], $result->promotedIds);
        self::assertSame($expected ? 0 : 1, $this->waiting(1));
        if (!$expected) {
            self::assertSame('automatic_disabled', $result->reason);
            self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_register_history')->loadResult());
            $manual = $this->promote(['mode' => 'manual', 'registrationIds' => [1], 'notify' => false]);
            self::assertTrue($manual->success, $manual->reason);
            self::assertSame([1], $manual->promotedIds);
        }
    }

    /**
     * @return iterable<string, array{string, int}> Queue strategy and orphan request size.
     */
    public static function strategies(): iterable
    {
        foreach (['strict', 'fill'] as $strategy) {
            foreach ([1, 3] as $places) {
                yield $strategy . ' orphan places ' . $places => [$strategy, $places];
            }
        }
    }

    /**
     * @param string $strategy Queue policy.
     * @param int $places Orphan request.
     * @return void
     */
    #[DataProvider('strategies')]
    public function testAutomaticPromotionSkipsOrphansAndKeepsStoredCounts(string $strategy, int $places): void
    {
        JemHelper::$strategy = $strategy;
        $this->registration(1, 999, $places);
        $this->registration(2, 100);
        $result = $this->promote(['notify' => true]);
        self::assertTrue($result->success, $result->reason);
        self::assertSame([2], $result->promotedIds);
        self::assertSame(2, $result->waitingBefore);
        self::assertSame(1, $result->waitingAfter);
        self::assertSame(1, $this->waiting(1));
        self::assertSame(0, $this->waiting(2));
        self::assertSame(1, JemWaitingListPromotion::availability(1)->waitingAfter);
        self::assertCount(1, $this->db->ownerQueries);
        self::assertSame('onUserOnOffWaitinglist', JemFactory::$notifications[0][0]);
        self::assertSame([2], JemFactory::$notifications[0][1]);
        foreach (JemFactory::$notifications as $notification) {
            self::assertSame(0, $notification[2], 'Notifications must occur after commit.');
        }
        if ($this->priced) {
            self::assertSame([2], array_map('intval', $this->db->setQuery('SELECT registration_id FROM #__jem_register_history')->loadColumn()));
        }
    }

    /**
     * @return iterable<string, array{array, bool}> Manual selections and force flag.
     */
    public static function manualSelections(): iterable
    {
        yield 'missing account' => [[1], false];
        yield 'mixed selection' => [[1, 2], false];
        yield 'forced missing account' => [[1], true];
        yield 'forced mixed selection' => [[1, 2], true];
    }

    /**
     * @param array $ids Selected rows.
     * @param bool $force Capacity override.
     * @return void
     */
    #[DataProvider('manualSelections')]
    public function testManualSelectionIsRejectedAtomically(array $ids, bool $force): void
    {
        $this->registration(1, 999);
        $this->registration(2, 100);
        $result = $this->promote(['mode' => 'manual', 'registrationIds' => $ids, 'force' => $force, 'notify' => true]);
        self::assertFalse($result->success);
        self::assertSame('selected_user_missing', $result->reason);
        self::assertSame([], $result->promotedIds);
        self::assertSame(1, $this->waiting(1));
        self::assertSame(1, $this->waiting(2));
        self::assertSame([], JemFactory::$notifications);
    }

    /**
     * @return void A manual valid selection remains possible while an older orphan stays waiting.
     */
    public function testManualValidSelectionPreservesOrphanAndCounts(): void
    {
        $this->registration(1, 999);
        $this->registration(2, 100);
        $result = $this->promote(['mode' => 'manual', 'registrationIds' => [2]]);
        self::assertTrue($result->success, $result->reason);
        self::assertSame([2], $result->promotedIds);
        self::assertSame(1, $result->waitingAfter);
        self::assertSame(1, $this->waiting(1));
    }

    /**
     * @return void Preserve existing uid=0 registrations without manufacturing a Joomla account.
     */
    public function testExistingGuestRemainsEligible(): void
    {
        $this->registration(1, 999);
        $this->registration(2, 0);
        $result = $this->promote();
        self::assertTrue($result->success, $result->reason);
        self::assertSame([2], $result->promotedIds);
        self::assertSame(1, $result->waitingAfter);
    }

    /**
     * @return void Do not query confirmed owners or release their existing capacity.
     */
    public function testConfirmedOrphanStillConsumesCapacity(): void
    {
        $this->registration(1, 999, 1, 0);
        $this->registration(2, 100);
        $result = $this->promote();
        self::assertTrue($result->success, $result->reason);
        self::assertSame([], $result->promotedIds);
        self::assertSame(0, $result->availableBefore);
        self::assertStringNotContainsString('999', implode(' ', $this->db->ownerQueries));
        self::assertSame(0, $this->waiting(1));
        self::assertSame(1, $this->waiting(2));
    }

    /**
     * @return void Keep FIFO ordering among legitimate requests and honour exclusions.
     */
    public function testValidQueueOrderAndExclusionsRemainUnchanged(): void
    {
        $this->registration(1, 999);
        $this->registration(2, 100, 2);
        $this->registration(3, 101);
        self::assertSame([], $this->promote()->promotedIds);
        self::assertSame([3], $this->promote(['excludeIds' => [2]])->promotedIds);
        self::assertSame(1, $this->waiting(1));
        self::assertSame(1, $this->waiting(2));
    }

    /**
     * @return void Return the full pending count when no owner can receive the free place.
     */
    public function testOnlyOrphansRemainVisibleInCounts(): void
    {
        $this->registration(1, 999);
        $result = $this->promote();
        self::assertTrue($result->success, $result->reason);
        self::assertSame('nothing_to_promote', $result->reason);
        self::assertSame(1, $result->waitingBefore);
        self::assertSame(1, $result->waitingAfter);
        self::assertSame(1, $result->availableAfter);
    }

    /**
     * @return iterable<string, array{string}> SQL stages whose failure must roll back.
     */
    public static function sqlFailures(): iterable
    {
        yield 'owner lookup' => ['FROM `#__users`'];
        yield 'registration update' => ['UPDATE `#__jem_register`'];
    }

    /**
     * @param string $sql Failure stage.
     * @return void No partial promotion or notification on SQL failure.
     */
    #[DataProvider('sqlFailures')]
    public function testDatabaseFailuresDoNotPromoteOrNotify(string $sql): void
    {
        $this->registration(1, 999);
        $this->registration(2, 100);
        $this->db->failSql = $sql;
        $result = $this->promote(['notify' => true]);
        $this->db->failSql = '';
        self::assertFalse($result->success);
        self::assertSame('Injected SQL failure.', $result->reason);
        self::assertSame(1, $this->waiting(1));
        self::assertSame(1, $this->waiting(2));
        self::assertSame([], JemFactory::$notifications);
    }

    /**
     * @return iterable<string, array{int, int}> Shared pool and ticket quota capacities.
     */
    public static function priceCapacities(): iterable
    {
        yield 'available' => [1, 1];
        yield 'pool full' => [0, 1];
        yield 'quota full' => [1, 0];
    }

    /**
     * @param int $pool Pool capacity.
     * @param int $quota Ticket quota.
     * @return void
     */
    #[DataProvider('priceCapacities')]
    public function testPricedPromotionUsesTheSameEligibleCandidates(int $pool, int $quota): void
    {
        if (!$this->priced) {
            self::markTestSkipped('Priced registrations belong to JEM 5.1.0.');
        }
        $this->registration(1, 999);
        $this->registration(2, 100);
        $this->sql("UPDATE #__jem_events SET pricing_mode='priced' WHERE id=1");
        $this->sql("UPDATE #__jem_register SET pricing_mode='priced', currency='EUR', subtotal_net=10, grand_total=10 WHERE event=1");
        $this->sql("INSERT INTO #__jem_capacity_pools (id,event_id,code,name,capacity) VALUES (1,1,'test','Test',$pool)");
        $this->sql("INSERT INTO #__jem_event_prices (id,event_id,code,name,quota) VALUES (1,1,'test','Test',$quota)");
        foreach ([1, 2] as $id) {
            $this->sql("INSERT INTO #__jem_register_items (register_id,registration_revision,line_number,line_kind,event_price_id,capacity_pool_id,item_code,item_name,currency,quantity,unit_net,unit_gross,line_net,line_tax,line_gross) VALUES ($id,1,1,'admission',1,1,'test','Test','EUR',1,10,10,10,0,10)");
        }
        $result = $this->promote();
        self::assertTrue($result->success, $result->reason);
        self::assertSame($pool && $quota ? [2] : [], $result->promotedIds);
        self::assertSame(1, $this->waiting(1));
        self::assertSame($pool && $quota ? 0 : 1, $this->waiting(2));
        self::assertSame($pool && $quota ? 1 : 2, $result->waitingAfter);
        self::assertSame(1, (int) $this->db->setQuery('SELECT revision FROM #__jem_register WHERE id=1')->loadResult());
        $revision = $pool && $quota ? 2 : 1;
        self::assertSame($revision, (int) $this->db->setQuery('SELECT revision FROM #__jem_register WHERE id=2')->loadResult());
        self::assertSame('10.00', $this->db->setQuery('SELECT grand_total FROM #__jem_register WHERE id=2')->loadResult());
        self::assertSame('10.00', $this->db->setQuery('SELECT line_gross FROM #__jem_register_items WHERE register_id=2 AND registration_revision=' . $revision)->loadResult());
    }

    /**
     * @return iterable<string, array> Quota, requests, availability, queue policy and expected promotions.
     */
    public static function pricedQueueCases(): iterable
    {
        yield 'unlimited automatic' => [null, [2], 6, 'strict', false, [1], [], 0];
        yield 'unlimited manual' => [null, [2], 6, 'strict', true, [1], [], 0];
        yield 'strict keeps earlier requests' => [10, [1, 2, 1], 1, 'strict', false, [1], [], 0];
        yield 'legacy fill stops at oversized request' => [10, [1, 3, 1], 2, 'fill', false, [1], [], 0];
        yield 'strict stops at first request' => [10, [3, 1], 2, 'strict', false, [], [], 0];
        yield 'manual selection is atomic' => [10, [1, 2], 1, 'strict', true, [], [], 0];
        yield 'numeric quota insufficient' => [1, [2], 6, 'strict', false, [], [], 0];
        yield 'numeric quota is shared' => [3, [2, 2, 1], 6, 'fill', false, [1], [], 0];
        yield 'zero quota' => [0, [1], 6, 'strict', false, [], [], 0];
        yield 'strict area capacity' => [10, [1, 1], 6, 'strict', false, [1], [1, 0], 0];
        yield 'legacy fill stops at unavailable area' => [10, [1, 1, 1], 6, 'fill', false, [1], [1, 0, 1], 0];
        yield 'manual area capacity is atomic' => [10, [1, 1], 6, 'strict', true, [], [1, 0], 0];
        yield 'confirmed quantity consumes quota' => [3, [2], 6, 'strict', false, [], [], 2];
        yield 'unlimited quota with confirmed quantity' => [null, [2], 6, 'strict', false, [1], [], 2];
        yield 'missing price is rejected' => [-1, [1], 6, 'strict', false, [], [], 0];
    }

    /**
     * Exercise actual promotion persistence, history and post-commit notification dispatch.
     *
     * @param int|null $quota Price quota; -1 omits the referenced price.
     * @param array $quantities Waiting requests in FIFO order.
     * @param int $available Free event places before promotion.
     * @param string $strategy Strict or fill policy.
     * @param bool $manual Whether the administrator explicitly selects all requests.
     * @param array $expected Expected promoted registration ids.
     * @param array $pools Optional per-request area capacities.
     * @param int $confirmed Quantity already booked against the same price.
     * @return void
     */
    #[DataProvider('pricedQueueCases')]
    public function testPricedQueuePreservesQuotasOrderAndSnapshots(
        ?int $quota,
        array $quantities,
        int $available,
        string $strategy,
        bool $manual,
        array $expected,
        array $pools,
        int $confirmed
    ): void {
        if (!$this->priced) {
            self::markTestSkipped('Priced registrations belong to JEM 5.1.0.');
        }
        JemHelper::$strategy = $strategy;
        $this->sql('INSERT INTO #__users (id) VALUES (102),(103)');
        $this->sql("UPDATE #__jem_events SET pricing_mode='priced', maxplaces=" . ($available + $confirmed) . ' WHERE id=1');
        if ($quota !== -1) {
            $value = $quota === null ? 'NULL' : (string) $quota;
            $this->sql("INSERT INTO #__jem_event_prices (id,event_id,code,name,quota) VALUES (1,1,'adult','Adult',$value)");
        }
        foreach ($quantities as $index => $quantity) {
            $id = $index + 1;
            $this->registration($id, 100 + $index, $quantity);
            $poolId = null;
            if (array_key_exists($index, $pools)) {
                $poolId = $id;
                $this->sql("INSERT INTO #__jem_capacity_pools (id,event_id,code,name,capacity) VALUES ($id,1,'area$id','Area $id'," . $pools[$index] . ')');
            }
            $this->pricedAdmission($id, $quantity, $poolId);
        }
        if ($confirmed > 0) {
            $this->registration(10, 103, $confirmed, 0);
            $this->pricedAdmission(10, $confirmed);
        }
        $itemsBefore = $this->db->setQuery('SELECT * FROM #__jem_register_items ORDER BY id')->loadAssocList();
        $options = ['notify' => true];
        if ($manual) {
            $options += ['mode' => 'manual', 'registrationIds' => range(1, count($quantities))];
        }
        $result = $this->promote($options);
        self::assertSame(!$manual || $expected !== [], $result->success, $result->reason);
        self::assertSame($expected, $result->promotedIds);
        foreach ($quantities as $index => $quantity) {
            $id = $index + 1;
            $promoted = in_array($id, $expected, true);
            self::assertSame($promoted ? 0 : 1, $this->waiting($id));
            $row = $this->db->setQuery('SELECT * FROM #__jem_register WHERE id=' . $id)->loadObject();
            self::assertSame($promoted ? 2 : 1, (int) $row->revision);
            self::assertSame(number_format(10.90 * $quantity, 2, '.', ''), $row->grand_total);
            $item = $this->db->setQuery('SELECT * FROM #__jem_register_items WHERE register_id=' . $id
                . ' AND registration_revision=' . (int) $row->revision)->loadObject();
            self::assertNotNull($item);
            self::assertSame(number_format(0.90 * $quantity, 2, '.', ''), $item->line_tax);
            self::assertSame(number_format(10.90 * $quantity, 2, '.', ''), $item->line_gross);
        }
        $history = $this->db->setQuery('SELECT registration_id FROM #__jem_register_history ORDER BY id')->loadColumn();
        self::assertSame($expected, array_map('intval', $history));
        self::assertSame($itemsBefore, $this->db->setQuery('SELECT * FROM #__jem_register_items WHERE registration_revision=1 ORDER BY id')->loadAssocList());
        $mail = [];
        foreach (JemFactory::$notifications as [$name, $arguments, $inTransaction]) {
            self::assertSame(0, $inTransaction, 'Dispatch must happen after commit.');
            if ($name === 'onUserOnOffWaitinglist') {
                $mail[] = $arguments[0];
            }
        }
        self::assertSame($expected, $mail);
    }

    /**
     * @param int $id Existing fixture registration.
     * @param int $quantity Admission quantity.
     * @param int|null $poolId Optional capacity area.
     * @return void Attach a commercial snapshot with 9 percent tax to the fixture.
     */
    private function pricedAdmission(int $id, int $quantity, ?int $poolId = null): void
    {
        $net = 10 * $quantity;
        $tax = number_format(0.90 * $quantity, 2, '.', '');
        $gross = number_format(10.90 * $quantity, 2, '.', '');
        $pool = $poolId === null ? 'NULL' : (string) $poolId;
        $this->sql("UPDATE #__jem_register SET pricing_mode='priced', currency='EUR', subtotal_net=$net, tax_total=$tax, grand_total=$gross WHERE id=$id");
        $this->sql("INSERT INTO #__jem_register_items (register_id,registration_revision,line_number,line_kind,event_price_id,capacity_pool_id,item_code,item_name,currency,quantity,unit_net,unit_gross,line_net,line_tax,line_gross) VALUES ($id,1,1,'admission',1,$pool,'adult','Adult','EUR',$quantity,10,10.90,$net,$tax,$gross)");
    }


    /**
     * @param array $options Promotion overrides.
     * @return object Production service response.
     */
    private function promote(array $options = []): object
    {
        return JemWaitingListPromotion::promote(1, $options + ['notify' => false]);
    }

    /**
     * @param string $sql Statement against this test database only.
     * @return void
     */
    private function sql(string $sql): void
    {
        $this->db->setQuery($sql)->execute();
    }

    /**
     * @param int $id Registration id.
     * @return int Stored waiting state.
     */
    private function waiting(int $id): int
    {
        return (int) $this->db->setQuery('SELECT waiting FROM #__jem_register WHERE id=' . $id)->loadResult();
    }

    /**
     * @param int $id Registration id.
     * @param int $uid Owner.
     * @param int $places Quantity.
     * @param int $waiting State.
     * @param int $eventId Date being booked.
     * @return void
     */
    private function registration(int $id, int $uid, int $places = 1, int $waiting = 1, int $eventId = 1): void
    {
        $row = (object) ['id' => $id, 'event' => $eventId, 'uid' => $uid, 'places' => $places, 'waiting' => $waiting,
            'status' => 1, 'uregdate' => sprintf('2031-11-%02d 10:00:00', $id)];
        if ($this->priced) {
            $row->reference = JemRegistrationIdentity::generateRegistrationReference();
        }
        $this->db->insertObject('#__jem_register', $row);
    }

    /** @return iterable<string, array{array, string, bool}> Closed-list promotion cases. */
    public static function closedWaitingCases(): iterable
    {
        yield 'manual existing row' => [[], '', true];
        yield 'manual with notification' => [['notify' => true], '', true];
        yield 'automatic stays disabled' => [['mode' => 'automatic'], 'waiting_list_unavailable', false];
        yield 'full event' => [['maxplaces' => 1], 'capacity_exceeded', false];
        yield 'zero capacity' => [['maxplaces' => 0], 'waiting_list_unavailable', false];
        yield 'empty selection' => [['registrationIds' => []], 'no_selection', false];
        yield 'confirmed selection' => [['registrationIds' => [1]], 'selection_not_waiting', false];
        yield 'mixed selection' => [['registrationIds' => [1, 2]], 'selection_not_waiting', false];
        yield 'deleted owner' => [['uid' => 999], 'selected_user_missing', false];
        yield 'cancelled event' => [['event_status' => 'cancelled'], 'event_cancelled', false];
        yield 'postponed event' => [['event_status' => 'postponed'], 'event_postponed', false];
        yield 'enabled list unchanged' => [['waitinglist' => 1], '', true];
    }

    /**
     * @param array $options Fixture and promotion overrides.
     * @param string $reason Expected failure/skip reason, empty for a promotion.
     * @param bool $promoted Whether the waiting registration must become confirmed.
     * @return void Verify closed-list resolution without weakening selection or status guards.
     */
    #[DataProvider('closedWaitingCases')]
    public function testClosedWaitingListManualResolution(array $options, string $reason, bool $promoted): void
    {
        $this->sql('UPDATE #__jem_events SET waitinglist=' . (int) ($options['waitinglist'] ?? 0)
            . ', maxplaces=' . (int) ($options['maxplaces'] ?? 3)
            . ', event_status=' . $this->db->quote($options['event_status'] ?? 'scheduled') . ' WHERE id=1');
        $this->registration(1, 100, 1, 0);
        $this->registration(2, (int) ($options['uid'] ?? 101));
        $result = $this->promote($options + ['mode' => 'manual', 'registrationIds' => [2], 'notify' => false]);
        self::assertSame($promoted ? [2] : [], $result->promotedIds, $result->reason);
        self::assertSame($promoted ? 0 : 1, $this->waiting(2));
        self::assertSame(0, $this->waiting(1));
        if ($promoted) {
            self::assertTrue($result->success, $result->reason);
            self::assertSame(0, JemWaitingListPromotion::availability(1)->waitingBefore);
        } else {
            self::assertSame($reason, $result->reason);
        }
        $mail = array_values(array_filter(JemFactory::$notifications, static fn($row) => $row[0] === 'onUserOnOffWaitinglist'));
        self::assertCount($promoted && !empty($options['notify']) ? 1 : 0, $mail);
        if ($this->priced) {
            self::assertSame($promoted ? [2] : [], array_map('intval', $this->db->setQuery('SELECT registration_id FROM #__jem_register_history')->loadColumn()));
        }
    }

    /** @return void A closed queue still rejects a confirmed-to-waiting write. */
    public function testClosedWaitingListRejectsNewWaitingAdmission(): void
    {
        require_once JEM_TEST_ROOT . '/site/classes/registrationservice.class.php';
        $install = file_get_contents(JEM_TEST_ROOT . '/admin/sql/install.mysql.utf8.sql');
        self::assertSame(1, preg_match('/CREATE TABLE IF NOT EXISTS `#__jem_config`.*?;/s', $install, $match));
        $this->sql($match[0]);
        $this->sql("INSERT INTO #__jem_config (keyname,value) VALUES ('registration_schema_ready','1')");
        $this->sql('UPDATE #__jem_events SET waitinglist=0, maxplaces=3 WHERE id=1');
        $this->registration(1, 100, 1, 0);
        $after = $this->db->setQuery('SELECT * FROM #__jem_register WHERE id=1')->loadObject();
        $after->waiting = 1;
        try {
            (new JemRegistrationService($this->db))->save($after, ['respectPlaces' => true]);
            self::fail('Closed queue accepted a new waiting admission.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('waiting list', $error->getMessage());
        }
        self::assertSame(0, $this->waiting(1));
    }

    /** @return iterable<string, array{int, int, bool}> Closed-list priced capacity checks. */
    public static function closedPricedCases(): iterable
    {
        yield 'available pool and quota' => [1, 1, true];
        yield 'full pool' => [0, 1, false];
        yield 'full ticket quota' => [1, 0, false];
    }

    /**
     * @param int $pool Shared pool capacity.
     * @param int $quota Ticket quota.
     * @param bool $promoted Expected promotion result.
     * @return void Keep priced capacity, stored amounts and history when resolving a closed list.
     */
    #[DataProvider('closedPricedCases')]
    public function testClosedWaitingListPricedCapacity(int $pool, int $quota, bool $promoted): void
    {
        $this->sql("UPDATE #__jem_events SET waitinglist=0, maxplaces=3, pricing_mode='priced' WHERE id=1");
        $this->registration(2, 100);
        $this->sql("INSERT INTO #__jem_capacity_pools (id,event_id,code,name,capacity) VALUES (1,1,'area','Area',$pool)");
        $this->sql("INSERT INTO #__jem_event_prices (id,event_id,code,name,quota) VALUES (1,1,'adult','Adult',$quota)");
        $this->pricedAdmission(2, 1, 1);
        $result = $this->promote(['mode' => 'manual', 'registrationIds' => [2], 'notify' => false]);
        self::assertSame($promoted ? [2] : [], $result->promotedIds, $result->reason);
        self::assertSame($promoted ? 0 : 1, $this->waiting(2));
        self::assertSame('10.90', $this->db->setQuery('SELECT grand_total FROM #__jem_register WHERE id=2')->loadResult());
        self::assertSame($promoted ? [2] : [], array_map('intval', $this->db->setQuery('SELECT registration_id FROM #__jem_register_history')->loadColumn()));
        if (!$promoted) {
            self::assertSame('capacity_exceeded', $result->reason);
        }
    }

    /** @return iterable Queue policies and the registrations that may receive an ordinary seat. */
    public static function specialSeatQueueCases(): iterable
    {
        yield 'strict' => ['strict', []];
        yield 'legacy fill' => ['fill', []];
    }

    /** @param string $strategy Queue policy. @param array $expected Promoted registrations. @return void */
    #[DataProvider('specialSeatQueueCases')]
    public function testAutomaticPromotionNeverTakesSpecialSeats(string $strategy, array $expected): void
    {
        JemHelper::$strategy = $strategy;
        $this->sql('CREATE TABLE #__jem_config (keyname VARCHAR(128) PRIMARY KEY, value TEXT)');
        foreach (explode(';', file_get_contents(JEM_TEST_ROOT . '/admin/sql/seatplans.mysql.utf8.sql')) as $sql) {
            if (trim($sql) !== '') {
                $this->sql($sql);
            }
        }
        $this->sql("INSERT INTO #__jem_seat_plans (id,venue_layout_id,revision,published,geometry,created,modified,created_by,modified_by)"
            . " VALUES (1,1,1,1,'{}','2026-01-01','2026-01-01',1,1)");
        $areas = [];
        foreach ([1 => 'wheelchair', 2 => 'standard'] as $id => $type) {
            $code = 'area' . $id;
            $areas[] = ['id' => $id, 'code' => $code, 'name' => $code, 'published' => 1, 'capacity' => 1];
            $this->sql("INSERT INTO #__jem_seat_plan_seats (id,plan_id,area_code,seat_key,row_label,seat_label,position_x,position_y,seat_type)"
                . " VALUES ($id,1,'$code',LPAD('$id',32,'0'),'A','$id',20,30,'$type')");
            $this->registration($id, 99 + $id);
            $this->sql("INSERT INTO #__jem_register_capacity_allocations (register_id,registration_revision,event_id,venue_capacity_area_id,"
                . "venue_layout_id,venue_layout_revision,area_code,area_name,space_code,space_name,quantity)"
                . " VALUES ($id,1,1,$id,1,1,'$code','$code','room','Room',1)");
        }
        $snapshot = ['schema' => 'jem-venue-capacity/v1', 'spaces' => [['code' => 'room', 'name' => 'Room',
            'layout' => ['id' => 1, 'revision' => 1, 'capacity' => 2], 'capacity_areas' => $areas]],
            'seating' => ['schema' => 'jem-event-seating/v1', 'plans' => [['layout_id' => 1, 'plan_id' => 1]], 'reserved' => []]];
        $this->sql("UPDATE #__jem_events SET maxplaces=2, capacity_mode='areas', venue_snapshot="
            . $this->db->quote(json_encode($snapshot, JSON_THROW_ON_ERROR)) . ' WHERE id=1');
        $result = $this->promote(['mode' => 'automatic']);
        self::assertTrue($result->success, $result->reason);
        self::assertSame($expected, $result->promotedIds);
        self::assertSame($expected, array_map('intval', $this->db->setQuery('SELECT seat_id FROM #__jem_event_seats')->loadColumn()));
        self::assertSame(1, $this->waiting(1));
    }

    /** @return iterable<string, array{int, bool}> Available and occupied capacity-only areas. */
    public static function closedAreaCases(): iterable
    {
        yield 'space remains' => [2, true];
        yield 'area is full' => [1, false];
    }

    /**
     * @param int $capacity Area capacity, with one place already confirmed.
     * @param bool $promoted Expected outcome.
     * @return void Verify manual resolution preserves physical area capacity and allocations.
     */
    #[DataProvider('closedAreaCases')]
    public function testClosedWaitingListAreaCapacity(int $capacity, bool $promoted): void
    {
        $snapshot = ['schema' => 'jem-venue-capacity/v1', 'spaces' => [[
            'code' => 'room', 'name' => 'Room', 'layout' => ['id' => 1, 'revision' => 1],
            'capacity_areas' => [['id' => 1, 'code' => 'area', 'name' => 'Area', 'published' => 1, 'capacity' => $capacity]],
        ]]];
        $this->sql("UPDATE #__jem_events SET waitinglist=0, maxplaces=3, capacity_mode='areas', venue_snapshot="
            . $this->db->quote(json_encode($snapshot, JSON_THROW_ON_ERROR)) . ' WHERE id=1');
        $this->registration(1, 100, 1, 0);
        $this->registration(2, 101);
        foreach ([1, 2] as $id) {
            $this->sql("INSERT INTO #__jem_register_capacity_allocations (register_id,registration_revision,event_id,venue_capacity_area_id,venue_layout_id,venue_layout_revision,area_code,area_name,space_code,space_name,quantity) VALUES ($id,1,1,1,1,1,'area','Area','room','Room',1)");
        }
        $result = $this->promote(['mode' => 'manual', 'registrationIds' => [2], 'notify' => false]);
        self::assertSame($promoted ? [2] : [], $result->promotedIds, $result->reason);
        self::assertSame($promoted ? 0 : 1, $this->waiting(2));
        self::assertSame(0, $this->waiting(1));
        self::assertSame($promoted ? [2] : [], array_map('intval', $this->db->setQuery('SELECT registration_id FROM #__jem_register_history')->loadColumn()));
        self::assertSame(1, (int) $this->db->setQuery('SELECT quantity FROM #__jem_register_capacity_allocations WHERE register_id=2 ORDER BY registration_revision DESC')->loadResult());
        if (!$promoted) {
            self::assertStringContainsString('capacity area', $result->reason);
        }
    }

    public function testSeriesCapacityIncreasePromotesBothDatesAndCancellationSkipsWaitingUsers(): void
    {
        require_once JEM_TEST_ROOT . '/site/classes/seriesregistrationchange.class.php';
        $this->sql('CREATE TABLE #__jem_cats_event_relations (itemid INT, catid INT)');
        $this->sql('CREATE TABLE #__jem_links (id INT, event_id INT, type INT, title TEXT, url TEXT, description TEXT, params TEXT, state INT, ordering INT)');
        $child = $this->db->setQuery('SELECT * FROM #__jem_events WHERE id=1')->loadObject();
        $child->id = 2;
        $child->recurrence_first_id = 1;
        $this->db->insertObject('#__jem_events', $child);
        $this->registration(1, 100, 1, 0);
        $this->registration(2, 101);
        $this->registration(3, 100, 1, 0, 2);
        $this->registration(4, 101, 1, 1, 2);
        $edit = new JemSeriesRegistrationChange($this->db, 1, 0);
        $this->sql('UPDATE #__jem_events SET maxplaces=5');
        self::assertSame([1 => true, 2 => true], $edit->changes());
        foreach (array_keys(array_filter($edit->changes())) as $id) {
            $result = JemWaitingListPromotion::promote($id, ['notify' => false]);
            self::assertSame([$id * 2], $result->promotedIds, $result->reason);
        }
        self::assertSame(0, $this->waiting(2));
        self::assertSame(0, $this->waiting(4));

        $this->sql('UPDATE #__jem_register SET waiting=1 WHERE id=4');
        $edit = new JemSeriesRegistrationChange($this->db, 1, 0);
        $this->sql("UPDATE #__jem_events SET event_status='cancelled'");
        self::assertSame([1 => false, 2 => true], $edit->changes());
        self::assertSame('event_cancelled', JemWaitingListPromotion::promote(2, ['notify' => false])->reason);
        self::assertSame(1, $this->waiting(4));
    }

    /** @return void A public request must join the queue even when a smaller party would fit. */
    public function testNewRegistrationCannotPassAnEarlierParty(): void
    {
        require_once JEM_TEST_ROOT . '/site/classes/registrationservice.class.php';
        $this->sql('CREATE TABLE #__jem_config (keyname VARCHAR(128) PRIMARY KEY, value TEXT)');
        $this->sql("INSERT INTO #__jem_config VALUES ('registration_schema_ready','1')");
        $this->sql('UPDATE #__jem_events SET maxplaces=7, reservedplaces=4, maxbookeduser=4 WHERE id=1');
        $this->registration(1, 100, 4);
        $this->sql("UPDATE #__jem_register SET uregdate='2020-01-01 00:00:00' WHERE id=1");
        $row = ['event' => 1, 'uid' => 101, 'places' => 1, 'status' => 1, 'waiting' => 0];
        $saved = (new JemRegistrationService($this->db))->save($row, [
            'actorId' => 101, 'respectPlaces' => true, 'allowWaiting' => true,
        ]);
        self::assertSame(1, $this->waiting((int) $saved->after->id));
        self::assertSame([], $this->promote()->promotedIds);
        $this->sql('UPDATE #__jem_events SET reservedplaces=3 WHERE id=1');
        self::assertSame([1], $this->promote()->promotedIds);
        self::assertSame(1, $this->waiting((int) $saved->after->id));
    }

    /** @return void Inactive former owners must not hold an otherwise vacant event. */
    public function testOnlyActiveWaitingRequestsHavePriority(): void
    {
        $this->registration(1, 100);
        foreach (["block=1", "block=0, activation='pending'"] as $change) {
            $this->sql("UPDATE #__users SET $change WHERE id=100");
            self::assertFalse(JemWaitingListPromotion::hasPriority($this->db, 1));
        }
        $this->sql('DELETE FROM #__users WHERE id=100');
        self::assertFalse(JemWaitingListPromotion::hasPriority($this->db, 1));
        $this->sql('UPDATE #__jem_register SET uid=101, status=-1 WHERE id=1');
        self::assertFalse(JemWaitingListPromotion::hasPriority($this->db, 1));
    }

    /** @return iterable<string,array> Explicit choices with three free places. */
    public static function priorityCases(): iterable
    {
        yield 'one party of three' => [[2], [2]];
        yield 'parties of two and one' => [[3, 4], [3, 4]];
        yield 'four places do not fit' => [[1], []];
        yield 'cannot overbook by combining requests' => [[2, 4], []];
    }

    #[DataProvider('priorityCases')]
    public function testManualSelectionWhileAutomaticQueueIsBlocked(array $selection, array $expected): void
    {
        JemHelper::$strategy = 'fill';
        $this->sql('UPDATE #__jem_events SET maxplaces=7, reservedplaces=4 WHERE id=1');
        $this->sql('INSERT INTO #__users (id) VALUES (102),(103)');
        foreach ([1 => 4, 2 => 3, 3 => 2, 4 => 1] as $id => $places) {
            $this->registration($id, 99 + $id, $places);
        }
        self::assertTrue(JemWaitingListPromotion::hasPriority($this->db, 1));
        self::assertFalse(JemWaitingListPromotion::hasPriority($this->db, 2));
        $automatic = $this->promote(['mode' => 'automatic']);
        self::assertTrue($automatic->success, $automatic->reason);
        self::assertSame([], $automatic->promotedIds);
        $manual = $this->promote(['mode' => 'manual', 'registrationIds' => $selection, 'actorId' => 100]);
        self::assertSame($expected, $manual->promotedIds, $manual->reason);
        foreach ([1, 2, 3, 4] as $id) {
            self::assertSame(in_array($id, $expected, true) ? 0 : 1, $this->waiting($id));
        }
    }
}
