<?php
declare(strict_types=1);

use Joomla\Database\Mysqli\MysqliDriver;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Validate real SQL seat ownership using a disposable database, without sending notifications. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EventSeatingInventoryTest extends TestCase
{
    private ?mysqli $server = null;
    private ?MysqliDriver $db = null;
    private string $database = '';
    private JemEventSeating $service;
    private array $snapshot;

    /** @return void Install only seating schemas into an isolated local database. */
    protected function setUp(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (getenv('JEM_TEST_WRITABLE') !== '1' || !is_file($root . '/libraries/vendor/autoload.php')) {
            self::markTestSkipped('Local Joomla and writable test database required.');
        }
        require_once $root . '/libraries/vendor/autoload.php';
        require_once $root . '/configuration.php';
        require_once JEM_TEST_ROOT . '/site/classes/eventseating.class.php';
        $config = new JConfig();
        self::assertContains($config->host, ['localhost', '127.0.0.1']);
        $this->server = new mysqli($config->host, $config->user, $config->password);
        $this->database = 'jem_seats_' . bin2hex(random_bytes(8));
        $this->server->query('CREATE DATABASE ' . $this->database . ' CHARACTER SET utf8mb4');
        $this->db = new MysqliDriver(['host' => $config->host, 'user' => $config->user,
            'password' => $config->password, 'database' => $this->database, 'prefix' => 't_']);
        foreach (explode(';', file_get_contents(JEM_TEST_ROOT . '/admin/sql/seatplans.mysql.utf8.sql')) as $sql) {
            if (trim($sql) !== '') {
                $this->db->setQuery($sql)->execute();
            }
        }
        preg_match('/CREATE TABLE IF NOT EXISTS `#__jem_ticket_operations`.*?ENGINE=InnoDB;/s',
            file_get_contents(JEM_TEST_ROOT . '/admin/sql/install.mysql.utf8.sql'), $ticketSchema);
        $this->db->setQuery($ticketSchema[0])->execute();
        preg_match('/CREATE TABLE IF NOT EXISTS `#__jem_config`.*?ENGINE=InnoDB;/s',
            file_get_contents(JEM_TEST_ROOT . '/admin/sql/install.mysql.utf8.sql'), $configSchema);
        $this->db->setQuery($configSchema[0])->execute();
        $plan = (object) ['id' => 1, 'venue_layout_id' => 10,
            'revision' => 1, 'published' => 1, 'geometry' => '{}', 'created' => '2026-01-01 00:00:00',
            'modified' => '2026-01-01 00:00:00', 'created_by' => 1, 'modified_by' => 1];
        $this->db->insertObject('#__jem_seat_plans', $plan);
        foreach (range(1, 6) as $id) {
            $seat = (object) ['id' => $id, 'plan_id' => 1,
                'area_code' => 'general', 'seat_key' => str_pad(dechex($id), 32, '0', STR_PAD_LEFT),
                'row_label' => 'A', 'seat_label' => (string) $id, 'position_x' => 20 * $id, 'position_y' => 50,
                'disabled' => (int) ($id === 5), 'counts_capacity' => (int) ($id !== 6),
                'seat_type' => $id === 6 ? 'stroller' : 'standard'];
            $this->db->insertObject('#__jem_seat_plan_seats', $seat);
        }
        $this->snapshot = ['schema' => 'jem-venue-capacity/v1', 'spaces' => [
            ['layout' => ['id' => 10, 'capacity' => 5], 'capacity_areas' => [
                ['id' => 11, 'code' => 'general', 'published' => 1, 'capacity' => 5],
            ]],
        ]];
        $this->service = new JemEventSeating($this->db);
        $this->snapshot = $this->service->pin($this->snapshot, [4]);
    }

    /** @return void Remove only this test's randomly named database. */
    protected function tearDown(): void
    {
        $this->db?->disconnect();
        if ($this->server && preg_match('/^jem_seats_[a-f0-9]{16}$/D', $this->database)) {
            $this->server->query('DROP DATABASE ' . $this->database);
            $this->server->close();
        }
    }

    /** @return void Disabled positions reduce effective capacity; reserved places are not subtracted twice. */
    public function testPinRetainsPhysicalCapacityAndSeparateReservedInventory(): void
    {
        self::assertSame(4, $this->snapshot['selected_capacity']);
        self::assertSame(5, $this->snapshot['spaces'][0]['capacity_areas'][0]['physical_capacity']);
        self::assertSame(4, $this->snapshot['spaces'][0]['capacity_areas'][0]['capacity']);
        self::assertSame([4], $this->snapshot['seating']['reserved']);
        self::assertCount(6, $this->service->inventory(1, $this->snapshot));
    }

    /** @return void A room capacity changed after plan publication needs a matching revised drawing. */
    public function testPinRejectsChangedPhysicalAreaCapacity(): void
    {
        $snapshot = $this->snapshot;
        $snapshot['spaces'][0]['capacity_areas'][0]['capacity'] = 7;
        $this->expectExceptionMessage('COM_JEM_SEATING_INVALID_INVENTORY');
        $this->service->pin($snapshot);
    }

    /** @return void Occupancy is independent for two events reusing the same room drawing. */
    public function testEventOccupancyDoesNotLeakToAnotherEvent(): void
    {
        $decision = $this->save(1, 1, [1, 2]);
        self::assertSame([1, 2], $decision['ids']);
        self::assertSame('A', $decision['after'][0]['row_label']);
        self::assertSame([1, 2], $this->save(2, 2, [1, 2])['ids']);
        self::assertSame(4, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_event_seats')->loadResult());
    }

    /** @return void Public drawing exposes states, never owners; only the viewer's references are returned. */
    public function testPublicSectorAndOwnReferencesProtectOtherBookings(): void
    {
        $this->save(1, 71, [1]);
        $this->save(1, 72, [2]);
        $sector = $this->service->sector(1, $this->snapshot, 'area:11', 71);
        self::assertCount(6, $sector['seats']);
        self::assertSame(['owned', 'occupied', 'available', 'reserved', 'blocked', 'blocked'],
            array_column($sector['seats'], 'state'));
        self::assertSame([true, false, true, false, false, false], array_column($sector['seats'], 'selectable'));
        $invited = $this->service->sector(1, $this->snapshot, 'area:11', 0, true);
        self::assertSame('reserved', $invited['seats'][3]['state']);
        self::assertTrue($invited['seats'][3]['selectable']);
        self::assertFalse($invited['seats'][2]['selectable']);
        foreach ($sector['seats'] as $seat) {
            self::assertArrayNotHasKey('owner', $seat);
            self::assertArrayNotHasKey('register_id', $seat);
        }
        self::assertSame([['id' => 1, 'type' => 'standard', 'zone' => '', 'area' => 'area:11', 'row' => 'A', 'label' => '1']], $this->service->ownedSeats(1, $this->snapshot, 71));
        self::assertSame([], $this->service->ownedSeats(1, $this->snapshot, 0));
        self::assertSame([], $this->service->ownedSeats(2, $this->snapshot, 71));
    }

    /** @return void Zone labels survive a reservation, its history and the owner's references. */
    public function testZoneFollowsTheSeatWithoutChangingTheAreaPool(): void
    {
        $key = str_pad('1', 32, '0', STR_PAD_LEFT);
        $geometry = ['areas' => ['general' => ['drawing' => ['appearance' => [$key => ['zone' => 'Block 1']]]]]];
        $this->db->setQuery('UPDATE #__jem_seat_plans SET geometry=' . $this->db->quote(json_encode($geometry)) . ' WHERE id=1')->execute();
        $decision = $this->save(1, 91, [1]);
        self::assertSame('Block 1', $decision['after'][0]['zone']);
        self::assertSame('area:11', $decision['after'][0]['area']);
        $own = $this->service->ownedSeats(1, $this->snapshot, 91);
        self::assertSame('Block 1', $own[0]['zone']);
        $sector = $this->service->sector(1, $this->snapshot, 'area:11', 91);
        self::assertSame('Block 1', $sector['seats'][0]['zone']);
        self::assertSame('owned', $sector['seats'][0]['state']);
        self::assertCount(6, $sector['seats']);
    }

    /** @return void The general plan exposes only pinned, published areas, without seats or owners. */
    public function testOverviewUsesPinnedPathsAndSeparatesFloors(): void
    {
        $path = [['x' => 10, 'y' => 20, 'cx' => 80, 'cy' => 10],
            ['x' => 150, 'y' => 20], ['x' => 150, 'y' => 80]];
        $geometry = ['width' => 1000, 'height' => 700, 'areas' => [
            'general' => ['drawing' => ['floor' => 0, 'overview_path' => $path,
                'appearance' => [str_pad('1', 32, '0', STR_PAD_LEFT) => ['zone' => 'Private draft label']]]],
            'balcony' => ['polygon' => [[10, 20], [150, 20], [150, 80]],
                'drawing' => ['floor' => 1, 'floor_label' => 'Balcony']],
        ]];
        $this->db->setQuery('UPDATE #__jem_seat_plans SET geometry=' . $this->db->quote(json_encode($geometry)) . ' WHERE id=1')->execute();
        $this->db->setQuery("INSERT INTO #__jem_seat_plans (venue_layout_id, revision, published, geometry, created, created_by, modified, modified_by) VALUES (10, 2, 0, '{}', NOW(), 1, NOW(), 1)")->execute();
        $this->snapshot['spaces'][0]['name'] = 'Hall';
        $this->snapshot['spaces'][0]['layout']['name'] = 'Concert';
        $this->snapshot['spaces'][0]['capacity_areas'][0]['name'] = 'General';
        $this->snapshot['spaces'][0]['capacity_areas'][] = ['id' => 12, 'code' => 'balcony', 'published' => 1, 'name' => 'Balcony'];
        $this->snapshot['spaces'][0]['capacity_areas'][] = ['id' => 13, 'code' => 'closed', 'published' => 0, 'name' => 'Hidden'];
        $this->save(1, 91, [1]);
        $maps = $this->service->overview($this->snapshot);
        self::assertCount(2, $maps);
        self::assertSame([0, 1], array_column($maps, 'floor'));
        self::assertSame('Hall / Concert', $maps[0]['label']);
        self::assertSame('area:11', $maps[0]['areas'][0]['key']);
        self::assertSame($path, $maps[0]['areas'][0]['path']);
        self::assertSame([['x' => 10, 'y' => 20], ['x' => 150, 'y' => 20], ['x' => 150, 'y' => 80]], $maps[1]['areas'][0]['path']);
        self::assertStringNotContainsString('Hidden', json_encode($maps));
        self::assertStringNotContainsString('Private draft label', json_encode($maps));
        self::assertArrayNotHasKey('seats', $maps[0]);
        self::assertArrayNotHasKey('owner', $maps[0]);
    }

    /** @return void Unknown, draft and mismatched plans cannot enter the public overview. */
    public function testOverviewRejectsUnpublishedAndMismatchedPlans(): void
    {
        self::assertSame([], $this->service->overview([]));
        $snapshot = $this->snapshot;
        $snapshot['seating']['plans'][0]['layout_id'] = 999;
        self::assertSame([], $this->service->overview($snapshot));
        $this->db->setQuery('UPDATE #__jem_seat_plans SET published=0 WHERE id=1')->execute();
        self::assertSame([], $this->service->overview($this->snapshot));
    }

    /** @return void An old plan without a polygon still supplies a labelled area choice. */
    public function testOverviewRetainsAreasWithoutAnOutline(): void
    {
        $maps = $this->service->overview($this->snapshot);
        self::assertCount(1, $maps);
        self::assertSame('area:11', $maps[0]['areas'][0]['key']);
        self::assertSame([], $maps[0]['areas'][0]['path']);
    }

    /** @return void A sector outside the event snapshot is rejected rather than loading the whole venue. */
    public function testUnknownSectorIsRejected(): void
    {
        $this->expectExceptionMessage('COM_JEM_SEATING_INVALID_SELECTION');
        $this->service->sector(1, $this->snapshot, 'area:12');
    }

    /** @return void A large second sector is not returned when the first one is requested. */
    public function testSectorQueryDoesNotReturnOtherAreas(): void
    {
        $extra = (object) ['plan_id' => 1, 'area_code' => 'balcony', 'seat_key' => str_repeat('f', 32),
            'row_label' => 'B', 'seat_label' => '1', 'position_x' => 40, 'position_y' => 40];
        $this->db->insertObject('#__jem_seat_plan_seats', $extra);
        $this->snapshot['spaces'][0]['capacity_areas'][] = ['id' => 12, 'code' => 'balcony', 'published' => 1];
        self::assertCount(6, $this->service->inventory(1, $this->snapshot, 'area:11'));
        self::assertCount(1, $this->service->inventory(1, $this->snapshot, 'area:12'));
        self::assertCount(7, $this->service->inventory(1, $this->snapshot));
    }

    /** @return void An occupied explicit choice fails; another seat is never silently substituted. */
    public function testSecondReservationCannotTakeOccupiedSeat(): void
    {
        $this->save(1, 1, [1]);
        $this->expectExceptionMessage('COM_JEM_SEATING_UNAVAILABLE');
        $this->save(1, 2, [1]);
    }

    /** @return void Cancellation releases exact positions while leaving the old audit references usable. */
    public function testPartialAndFullCancellation(): void
    {
        $this->save(1, 1, [1, 2]);
        $event = (object) ['id' => 1, 'venue_snapshot' => json_encode($this->snapshot)];
        $before = (object) ['id' => 1, 'event' => 1, 'places' => 2, 'status' => 1, 'waiting' => 0];
        $after = clone $before;
        $after->places = 1;
        $after->revision = 2;
        $this->db->transactionStart();
        $decision = $this->service->prepare($event, $before, $after,
            [['venue_capacity_area_id' => 11, 'quantity' => 1]], ['seatSelection' => [2]]);
        $this->service->persist($after, $decision);
        $this->db->transactionCommit();
        self::assertCount(2, $decision['before']);
        self::assertSame([2], $decision['ids']);
        self::assertSame([1], $this->save(1, 2, [1])['ids']);
        $after->status = -1;
        $this->db->transactionStart();
        $cancel = $this->service->prepare($event, $before, $after, [], []);
        $this->service->persist($after, $cancel);
        $this->db->transactionCommit();
        self::assertSame([], $cancel['ids']);
        self::assertSame([2], $this->save(1, 3, [2])['ids']);
    }

    /** @return void Waiting registrations occupy no seats; promotion allocates from the same area. */
    public function testWaitingThenPromotion(): void
    {
        $event = (object) ['id' => 1, 'venue_snapshot' => json_encode($this->snapshot)];
        $waiting = (object) ['id' => 3, 'event' => 1, 'status' => 1, 'waiting' => 1, 'places' => 2, 'revision' => 1];
        $allocations = [['venue_capacity_area_id' => 11, 'quantity' => 2]];
        $decision = $this->service->prepare($event, null, $waiting, $allocations, []);
        self::assertSame([], $decision['ids']);
        $confirmed = clone $waiting;
        $confirmed->waiting = 0;
        self::assertSame([1, 2], $this->service->prepare($event, $waiting, $confirmed, $allocations, [])['ids']);
    }

    /** @return void Organiser-held seats cannot make a general-area booking appear available. */
    public function testGeneralRequestWaitsWhenOnlyReservedSeatsRemain(): void
    {
        $this->save(1, 1, [1, 2, 3]);
        $event = (object) ['id' => 1, 'venue_snapshot' => json_encode($this->snapshot), 'waitinglist' => 1];
        $registration = (object) ['id' => 2, 'event' => 1, 'status' => 1, 'waiting' => 0, 'places' => 1];
        $decision = $this->service->prepare($event, null, $registration,
            [['venue_capacity_area_id' => 11, 'quantity' => 1]], ['allowWaiting' => true]);
        self::assertSame([], $decision['ids']);
        self::assertSame(1, $registration->waiting);
    }

    /** @return void Special seats left in a sector remain available for manual selection. */
    public function testAutomaticBookingOpensManualChoiceWhenOnlySpecialSeatsRemain(): void
    {
        $this->db->setQuery("UPDATE #__jem_seat_plan_seats SET seat_type='wheelchair' WHERE id IN (1,2,3)")->execute();
        $event = (object) ['id' => 1, 'venue_snapshot' => json_encode($this->snapshot), 'waitinglist' => 1];
        $booking = (object) ['id' => 2, 'event' => 1, 'status' => 1, 'waiting' => 0, 'places' => 1];
        $area = [['venue_capacity_area_id' => 11, 'quantity' => 1]];
        try {
            $this->service->prepare($event, null, $booking, $area, ['allowWaiting' => true]);
            self::fail('Expected selection on the plan.');
        } catch (JemManualSeatSelectionRequired $error) {
            self::assertSame('area:11', $error->area);
            self::assertSame(1, $error->eventId);
        }
        self::assertSame(0, $booking->waiting);
        self::assertSame(0, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_event_seats')->loadResult());
        self::assertSame([1], $this->service->prepare($event, null, $booking, $area, ['seatSelection' => [1]])['ids']);
    }

    /** @return void The last area removed from a published plan gets an actionable message too. */
    public function testPinWithAllSeatAreasRemoved(): void
    {
        $snapshot = $this->snapshot;
        $snapshot['spaces'][0]['capacity_areas'] = [];
        $this->expectExceptionMessage('COM_JEM_SEATING_PLAN_INACTIVE_AREA');
        $this->service->pin($snapshot);
    }

    /** @return void Reserved invitations consume their held seats and keep them on acceptance. */
    public function testReservedInvitationAcceptanceKeepsItsSeat(): void
    {
        $event = (object) ['id' => 1, 'venue_snapshot' => json_encode($this->snapshot)];
        $invitation = (object) ['id' => 3, 'event' => 1, 'status' => 0, 'waiting' => 0, 'places' => 1,
            'revision' => 1, 'invitation_kind' => 'reserved'];
        $allocations = [['venue_capacity_area_id' => 11, 'quantity' => 1]];
        $this->db->transactionStart();
        $decision = $this->service->prepare($event, null, $invitation, $allocations, []);
        $this->service->persist($invitation, $decision);
        $this->db->transactionCommit();
        self::assertSame([4], $decision['ids']);
        $confirmed = clone $invitation;
        $confirmed->status = 1;
        self::assertSame([4], $this->service->prepare($event, $invitation, $confirmed, $allocations, [])['ids']);
    }

    /** @return void A unique-key collision rolls back all changes to an existing reservation. */
    public function testDatabaseGuardRollsBackReplacementOnCollision(): void
    {
        $this->save(1, 1, [1]);
        $this->save(1, 2, [2]);
        $this->db->transactionStart();
        try {
            $this->service->persist((object) ['id' => 2, 'event' => 1, 'revision' => 2], ['ids' => [1]]);
            self::fail('Unique event/seat constraint did not reject a collision.');
        } catch (Joomla\Database\Exception\ExecutionFailureException $error) {
            $this->db->transactionRollback();
        }
        $rows = $this->db->setQuery('SELECT seat_id, register_id FROM #__jem_event_seats ORDER BY seat_id')->loadAssocList();
        self::assertSame([1, 2], array_map('intval', array_column($rows, 'seat_id')));
        self::assertSame([1, 2], array_map('intval', array_column($rows, 'register_id')));
    }

    /** @return void Visitors receive pinned geometry and styles without reservation-owner data. */
    public function testSectorUsesPinnedDrawingEvenWhenANewerDraftExists(): void
    {
        $key = str_pad('1', 32, '0', STR_PAD_LEFT);
        $drawing = ['floor' => 1, 'floor_label' => 'Balcony', 'outline' => [
            ['x' => 0, 'y' => 0, 'cx' => 100, 'cy' => 20], ['x' => 200, 'y' => 0], ['x' => 200, 'y' => 100],
        ], 'objects' => [['key' => str_repeat('b', 32), 'kind' => 'screen', 'label' => 'Screen',
            'x' => 100, 'y' => 20, 'width' => 80, 'height' => 10, 'angle' => 0, 'fill' => '#ffffff', 'stroke' => '#123456']],
            'appearance' => [$key => ['angle' => 30, 'fill' => '#ffcc00', 'stroke' => '#123456']]];
        $geometry = json_encode(['areas' => ['general' => ['width' => 200, 'height' => 100, 'drawing' => $drawing]]], JSON_THROW_ON_ERROR);
        $this->db->setQuery('UPDATE #__jem_seat_plans SET geometry = ' . $this->db->quote($geometry) . ' WHERE id = 1')->execute();
        $this->db->setQuery("INSERT INTO #__jem_seat_plans (venue_layout_id, revision, published, geometry, created, created_by, modified, modified_by) VALUES (10, 2, 0, '{}', NOW(), 1, NOW(), 1)")->execute();
        $sector = $this->service->sector(1, $this->snapshot, 'area:11');
        self::assertSame(1, $sector['canvas']['floor']);
        self::assertSame('Screen', $sector['canvas']['objects'][0]['label']);
        self::assertSame(30.0, $sector['seats'][0]['angle']);
        self::assertSame('#ffcc00', $sector['seats'][0]['fill']);
        self::assertSame('available', $sector['seats'][0]['state']);
        self::assertArrayNotHasKey('owner', $sector['seats'][0]);
        self::assertArrayNotHasKey('appearance', $sector['canvas']);
    }

    /** @param int $eventId Event. @param int $id Owner. @param array $ids Seats. @return array Persisted decision. */
    private function save(int $eventId, int $id, array $ids): array
    {
        $event = (object) ['id' => $eventId, 'venue_snapshot' => json_encode($this->snapshot)];
        $registration = (object) ['id' => $id, 'event' => $eventId, 'status' => 1, 'waiting' => 0,
            'places' => count($ids), 'revision' => 1];
        $this->db->transactionStart();
        try {
            $decision = $this->service->prepare($event, null, $registration,
                [['venue_capacity_area_id' => 11, 'quantity' => count($ids)]], ['seatSelection' => $ids]);
            $this->service->persist($registration, $decision);
            $this->db->transactionCommit();

            return $decision;
        } catch (Throwable $error) {
            $this->db->transactionRollback();
            throw $error;
        }
    }
}
