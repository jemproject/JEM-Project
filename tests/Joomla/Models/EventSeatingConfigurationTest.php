<?php
declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunClassInSeparateProcess;

require_once dirname(__DIR__) . '/JoomlaTestCase.php';

/** Exercise installed configuration validation using an unpublished disposable venue. */
#[RunClassInSeparateProcess]
#[PreserveGlobalState(false)]
final class EventSeatingConfigurationTest extends JoomlaTestCase
{
    private ?DatabaseInterface $db = null;
    private int $venueId = 0;
    private int $planId = 0;
    private int $layoutId = 0;
    private int $spaceId = 0;
    private int $profileId = 0;
    private int $eventId = 0;
    private array $ids = [];

    /** @return void Build venue capacity and its published plan using the installed services. */
    protected function setUp(): void
    {
        parent::setUp();
        if (getenv('JEM_TEST_WRITABLE') !== '1') {
            self::markTestSkipped('Writable local Joomla required.');
        }
        self::bootJoomlaSite();
        require_once JPATH_ADMINISTRATOR . '/components/com_jem/classes/eventpricingcapacity.class.php';
        $this->db = Factory::getContainer()->get(DatabaseInterface::class);
        $venue = (object) ['venue' => 'QA Seating configuration', 'alias' => 'qa-seating-' . bin2hex(random_bytes(8)),
            'capacity' => 6, 'country' => 'ES', 'published' => 0];
        $this->db->insertObject('#__jem_venues', $venue, 'id');
        $this->venueId = (int) $venue->id;
        $config = JemVenueCapacityService::normaliseFormData(['spaces' => [[
            'space_name' => 'Cinema', 'space_code' => 'cinema', 'layout_name' => 'Rows',
            'layout_code' => 'rows', 'layout_capacity' => 6,
            'areas' => [['name' => 'General', 'code' => 'general', 'capacity' => 6, 'published' => 1]],
        ]]], 6);
        JemVenueCapacityService::saveDefaultConfiguration($this->venueId, $config);
        $row = $this->db->setQuery('SELECT s.id AS space, l.id AS layout FROM #__jem_venue_spaces AS s'
            . ' INNER JOIN #__jem_venue_layouts AS l ON l.venue_space_id=s.id WHERE s.venue_id=' . $this->venueId)->loadAssoc();
        $this->spaceId = (int) $row['space'];
        $this->layoutId = (int) $row['layout'];
        $this->profileId = (int) $this->db->setQuery('SELECT id FROM #__jem_venue_capacity_profiles WHERE venue_id=' . $this->venueId)->loadResult();
        $plan = (object) ['venue_layout_id' => $this->layoutId, 'revision' => 1, 'published' => 1, 'geometry' => '{}',
            'created' => '2026-01-01 00:00:00', 'modified' => '2026-01-01 00:00:00', 'created_by' => 0, 'modified_by' => 0];
        $this->db->insertObject('#__jem_seat_plans', $plan, 'id');
        $this->planId = (int) $plan->id;
        foreach (range(1, 6) as $number) {
            $seat = (object) ['plan_id' => $this->planId, 'area_code' => 'general', 'seat_key' => bin2hex(random_bytes(16)),
                'row_label' => 'A', 'seat_label' => (string) $number, 'position_x' => $number * 20,
                'position_y' => 40, 'disabled' => (int) ($number === 6)];
            $this->db->insertObject('#__jem_seat_plan_seats', $seat, 'id');
            $this->ids[] = (int) $seat->id;
        }
    }

    /** @return void Delete only recorded fixture identifiers, never other installed records. */
    protected function tearDown(): void
    {
        if ($this->db) {
            foreach ([['jem_register', 'event', $this->eventId], ['jem_event_space_layouts', 'event_id', $this->eventId],
                ['jem_events', 'id', $this->eventId], ['jem_seat_plan_seats', 'plan_id', $this->planId],
                ['jem_seat_plans', 'id', $this->planId], ['jem_venue_profile_spaces', 'venue_profile_id', $this->profileId],
                ['jem_venue_capacity_profiles', 'venue_id', $this->venueId], ['jem_venue_capacity_areas', 'venue_layout_id', $this->layoutId],
                ['jem_venue_layouts', 'id', $this->layoutId], ['jem_venue_spaces', 'id', $this->spaceId],
                ['jem_venues', 'id', $this->venueId]] as [$table, $column, $id]) {
                if ($id > 0) {
                    $this->db->setQuery('DELETE FROM #__' . $table . ' WHERE ' . $column . '=' . $id)->execute();
                }
            }
        }
        parent::tearDown();
    }

    /** @return array Minimal event settings accepted by the existing physical-capacity service. */
    private function data(): array
    {
        return ['locid' => $this->venueId, 'maxplaces' => 6, 'reservedplaces' => 1,
            'venue_allocation_mode' => 'profile', 'capacity_mode' => 'areas', 'pricing_mode' => 'classic',
            'seating_enabled' => 1, 'seating_reserved_ids' => json_encode([$this->ids[0]])];
    }

    /** @return void Numbering reduces usable capacity while preserving physical positions. */
    public function testPreparePinsPlanAndRemovesVirtualFormFields(): void
    {
        $data = $this->data();
        $context = JemEventPricingCapacityService::prepareEventData($data, 0);
        self::assertSame(5, $data['maxplaces']);
        self::assertArrayNotHasKey('seating_enabled', $data);
        self::assertArrayNotHasKey('seating_reserved_ids', $data);
        self::assertSame($this->planId, $context['snapshot']['seating']['plans'][0]['plan_id']);
        self::assertSame([$this->ids[0]], $context['snapshot']['seating']['reserved']);
        self::assertTrue($context['seating_changed']);
    }

    /** @return void Do not save organiser counts that do not identify real held seats. */
    public function testReservedCountMustMatchDrawing(): void
    {
        $data = $this->data();
        $data['reservedplaces'] = 2;
        $this->expectException(InvalidArgumentException::class);
        JemEventPricingCapacityService::prepareEventData($data, 0);
    }

    /** @return void Changing the reserved pool retains the exact published plan already pinned to the event. */
    public function testExistingConfigurationRetainsItsPlanWhenChangingHeldSeats(): void
    {
        $data = $this->data();
        $context = JemEventPricingCapacityService::prepareEventData($data, 0);
        $event = (object) array_merge($data, ['title' => 'QA Seating held seats', 'introtext' => '', 'fulltext' => '',
            'created_by_alias' => '', 'metadata' => '{}', 'published' => 0]);
        $this->db->insertObject('#__jem_events', $event, 'id');
        $this->eventId = (int) $event->id;
        JemEventPricingCapacityService::saveChildren($this->eventId, $context);
        $changed = $this->data();
        $changed['reservedplaces'] = 0;
        $changed['seating_reserved_ids'] = '[]';
        $changed['venue_configuration_key'] = 'saved';
        $next = JemEventPricingCapacityService::prepareEventData($changed, $this->eventId);
        self::assertSame($this->planId, $next['snapshot']['seating']['plans'][0]['plan_id']);
        self::assertSame([], $next['snapshot']['seating']['reserved']);
        self::assertSame(5, $changed['maxplaces']);
        self::assertTrue($next['seating_changed']);
    }

    /** @return void A late booking blocks configuration replacement inside saveChildren. */
    public function testLateRegistrationPreventsReplacingPlan(): void
    {
        $data = $this->data();
        $context = JemEventPricingCapacityService::prepareEventData($data, 0);
        $event = (object) array_merge($data, ['title' => 'QA Seating late booking', 'introtext' => '', 'fulltext' => '',
            'created_by_alias' => '', 'metadata' => '{}', 'published' => 0]);
        $this->db->insertObject('#__jem_events', $event, 'id');
        $this->eventId = (int) $event->id;
        $registration = (object) ['event' => $this->eventId, 'uid' => 0, 'places' => 1, 'status' => 1,
            'reference' => 'JEM-' . strtoupper(bin2hex(random_bytes(6)))];
        $this->db->insertObject('#__jem_register', $registration);
        $this->expectException(InvalidArgumentException::class);
        JemEventPricingCapacityService::saveChildren($this->eventId, $context);
    }
}
