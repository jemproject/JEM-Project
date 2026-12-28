<?php
declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\CMS\Language\LanguageFactoryInterface;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once JEM_TEST_ROOT . '/tests/Joomla/JoomlaTestCase.php';

/** Test guest rebooking against connection-local copies of the JEM tables. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class GuestRebookingJoomlaTest extends JoomlaTestCase
{
    private object $db;
    private object $booking;
    private object $guest;
    private object $service;

    protected function setUp(): void
    {
        if (getenv('JEM_TEST_TEMP_TABLES') !== '1') {
            self::markTestSkipped('Requires a Joomla test site with JEM and temporary tables.');
        }
        self::bootJoomlaSite();
        $app = Factory::getApplication();
        $language = Factory::getContainer()->get(LanguageFactoryInterface::class)->createLanguage('en-GB');
        $app->loadLanguage($language);
        Factory::$language = $language;
        $language->load('joomla', JPATH_SITE, 'en-GB', true);
        $language->load('com_jem', JPATH_SITE, 'en-GB', true);
        require_once JPATH_SITE . '/components/com_jem/helpers/helper.php';
        require_once JPATH_SITE . '/components/com_jem/classes/guestbooking.class.php';
        $this->db = Factory::getContainer()->get('DatabaseDriver');
        foreach (['events', 'register', 'register_history', 'register_capacity_allocations', 'register_items',
            'event_seats', 'capacity_pools', 'ticket_operations', 'notifications', 'notifications_attempts',
            'cats_event_relations', 'guest_codes', 'event_prices', 'tax_rates'] as $name) {
            $ddl = $this->db->setQuery('SHOW CREATE TABLE #__jem_' . $name)->loadRow()[1];
            self::assertStringStartsWith('CREATE TABLE ', $ddl);
            $this->db->setQuery(preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', $ddl))->execute();
        }
        $this->db->setQuery('CREATE TEMPORARY TABLE #__jem_categories (id INT, published INT, access INT)')->execute();
        $this->db->setQuery('INSERT INTO #__jem_categories VALUES (1,1,1)')->execute();
        $this->db->setQuery('INSERT INTO #__jem_cats_event_relations (catid,itemid) VALUES (1,11)')->execute();
        $event = (object) [
            'id' => 11, 'title' => 'Guest event', 'published' => 1, 'event_status' => 'scheduled',
            'dates' => '2099-11-11', 'times' => '10:00:00', 'introtext' => '', 'fulltext' => '',
            'created_by_alias' => '', 'metadata' => '{}', 'registra' => 1, 'access' => 1,
            'maxbookeduser' => 5, 'maxplaces' => 10, 'attribs' => '{"guest_booking":2}', 'unregistra' => 1,
        ];
        $this->db->insertObject('#__jem_events', $event);
        $this->guest = new \Joomla\CMS\User\User();
        $app->loadIdentity($this->guest);
        $this->booking = new JemGuestBooking($this->db);
        $this->service = new JemRegistrationService($this->db);
    }

    private function reserve(int $places = 1, string $name = 'Test Guest', array $prices = []): object
    {
        $email = 'guest2612@example.invalid';
        $operation = (object) [
            'operation_reference' => JemRegistrationIdentity::generateOperationReference(), 'event_id' => 11,
            'email_hash' => hash('sha256', $email), 'network_hash' => hash('sha256', 'test'),
            'otp_attempts' => 0, 'otp_sent_at' => gmdate('Y-m-d H:i:s'), 'otp_expires' => gmdate('Y-m-d H:i:s', time() + 300),
        ];
        $operation->otp_hash = JemDeskVerification::digest('012345', $operation, (string) Factory::getApplication()->get('secret'));
        $this->db->insertObject('#__jem_guest_codes', $operation);
        $pending = ['event' => 11, 'email' => $email, 'name' => $name, 'operation' => $operation->operation_reference];
        $this->booking->verifyEmail($pending, $this->guest, '012345');
        $pending = $this->booking->select($pending, $this->guest, ['places' => $places, 'prices' => $prices, 'areas' => []]);
        return $this->booking->confirm($pending, $this->guest, null);
    }

    public function testGuestCanBookAgainAfterRemove(): void
    {
        $row = $this->reserve();
        $this->service->cancelByIds([$row->id], 11, ['actorId' => 42]);
        $new = $this->reserve(2, 'Guest again');
        self::assertSame((int) $row->id, (int) $new->id);
        self::assertSame(2, (int) $new->places);
        self::assertSame(1, (int) $new->status);
        self::assertSame('Guest again', $new->guest_name);
        self::assertSame(1, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_register')->loadResult());
        self::assertSame(3, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_register_history')->loadResult());
        $this->expectExceptionMessage('COM_JEM_GUEST_EXISTS');
        $this->reserve();
    }

    private function enablePricing(): void
    {
        JemConfig::getInstance()->toRegistry()->set('operating_profile', JemFeaturePolicy::PROFILE_TICKETING);
        $this->db->setQuery("UPDATE #__jem_events SET pricing_mode='single', currency='EUR', pricing_revision=1,"
            . " pricing_country_code='ES', prices_include_tax=1, default_tax_rate_id=1 WHERE id=11")->execute();
        $tax = (object) ['id' => 1, 'code' => 'qa2612', 'name' => 'Test', 'tax_type' => 'zero',
            'rate' => '0.00', 'country_code' => 'ES', 'published' => 1];
        $this->db->insertObject('#__jem_tax_rates', $tax);
        $price = (object) ['id' => 1, 'event_id' => 11, 'code' => 'standard', 'name' => 'Standard',
            'tax_rate_id' => 1, 'amount' => '8.00', 'published' => 1];
        $this->db->insertObject('#__jem_event_prices', $price);
    }

    public function testUnpaidGuestBooksAtCurrentPrice(): void
    {
        $this->enablePricing();
        $row = $this->reserve(1, 'Guest', [1 => 1]);
        $this->service->cancelByIds([$row->id], 11, ['actorId' => 42]);
        $this->db->setQuery('UPDATE #__jem_event_prices SET amount=9.00 WHERE id=1')->execute();
        $new = $this->reserve(2, 'Guest', [1 => 2]);
        self::assertSame((int) $row->id, (int) $new->id);
        self::assertSame('18.00', $new->grand_total);
        self::assertSame(2, (int) $new->places);
        self::assertNull($new->uid);
    }

    public function testInvitationAndDeskGuestAreNotReused(): void
    {
        $row = $this->reserve();
        $this->service->cancelByIds([$row->id], 11, ['actorId' => 42]);
        $this->db->setQuery("UPDATE #__jem_register SET invitation_key='test'")->execute();
        foreach (['invitation', 'desk'] as $case) {
            if ($case === 'desk') {
                $this->db->setQuery('UPDATE #__jem_register SET invitation_key=NULL, guest_verified_at=NULL')->execute();
            }
            try {
                $this->reserve();
                self::fail('Cannot reuse a ' . $case . ' booking');
            } catch (DomainException $error) {
                self::assertSame('COM_JEM_GUEST_EXISTS', $error->getMessage());
            }
        }
    }

    public function testPendingRefundIsPreserved(): void
    {
        $this->enablePricing();
        $row = $this->reserve(1, 'Guest', [1 => 1]);
        $this->service->cancelByIds([$row->id], 11, ['actorId' => 42]);
        $this->db->setQuery("UPDATE #__jem_register SET payment_state='refund_pending'")->execute();
        try {
            $this->reserve(1, 'Guest', [1 => 1]);
            self::fail('A pending refund must be reviewed');
        } catch (DomainException $error) {
            self::assertSame('COM_JEM_TK_SETTLEMENT_REVIEW', $error->getMessage());
        }
        self::assertSame('refund_pending', $this->db->setQuery('SELECT payment_state FROM #__jem_register')->loadResult());
    }

    public function testOrganiserCanRestoreAttendance(): void
    {
        $row = $this->reserve();
        $this->service->setLogicalStatusByIds([$row->id], 11, -1, ['actorId' => 42]);
        $result = $this->service->setLogicalStatusByIds([$row->id], 11, 1, ['actorId' => 42]);
        self::assertSame(1, (int) $result[0]->after->status);
        self::assertNull($result[0]->after->uid);
        self::assertSame($row->guest_email, $result[0]->after->guest_email);
    }
}
