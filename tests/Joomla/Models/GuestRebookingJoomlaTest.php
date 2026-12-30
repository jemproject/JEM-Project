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

    /** Switch from the public booking form to an authorised organiser. */
    private function editor(object $row, bool $frontend): object
    {
        require_once JPATH_SITE . '/components/com_jem/factory.php';
        require_once JPATH_SITE . '/components/com_jem/models/editattendee.php';
        $app = Factory::getApplication();
        $operator = new class extends JemUser {
            public function __construct()
            {
                $this->id = 91;
                $this->name = 'Event organiser';
                $this->guest = 0;
            }

            public function authorise($action, $assetname = null)
            {
                return $action === 'jem.attendees.manage';
            }
        };
        (new ReflectionProperty(JemUserAbstract::class, 'instances_jemuser'))->setValue(null, [91 => $operator]);
        $app->loadIdentity($operator);
        $identity = new \Joomla\CMS\User\User();
        $identity->id = $operator->id;
        $app->getSession()->set('user', $identity);
        $model = $frontend ? new JemModelEditattendee() : new JemModelAttendee();
        $model->setId((int) $row->id);

        return $model;
    }

    private function persisted(object $row): object
    {
        return $this->db->setQuery('SELECT * FROM #__jem_register WHERE id=' . (int) $row->id)->loadObject();
    }

    public function testBackendGuestNameAndQuantity(): void
    {
        $row = $this->reserve(2, 'Guest & Co');
        $model = $this->editor($row, false);
        self::assertSame('Guest & Co', $model->getData()->username);
        $same = ['id' => $row->id, 'event' => 11, 'uid' => 0, 'places' => 2, 'status' => 1];
        self::assertNotFalse($model->store($same), (string) $model->getError());
        self::assertSame((int) $row->revision, (int) $this->persisted($row)->revision);
        $data = ['id' => $row->id, 'event' => 11, 'uid' => 0, 'places' => 3, 'status' => 1];
        self::assertNotFalse($model->store($data), (string) $model->getError());
        $changed = $this->persisted($row);
        self::assertSame(3, (int) $changed->places);
        self::assertNull($changed->uid);
        foreach (['reference', 'guest_name', 'guest_email', 'guest_verified_at'] as $field) {
            self::assertSame($row->$field, $changed->$field);
        }
        $data['_expected_revision'] = $row->revision;
        $data['places'] = 1;
        self::assertFalse($model->store($data));
        self::assertSame(3, (int) $this->persisted($row)->places);
        $data['_expected_revision'] = $changed->revision;
        $data['places'] = $changed->places;
        $data['status'] = -1;
        self::assertNotFalse($model->store($data), (string) $model->getError());
        self::assertSame(-1, (int) $this->persisted($row)->status);
    }

    public function testBackendKeepsGuestAndAccountSeparate(): void
    {
        $row = $this->reserve(2);
        $model = $this->editor($row, false);
        $data = ['id' => $row->id, 'event' => 11, 'uid' => 91, 'places' => 4, 'status' => 1];
        self::assertFalse($model->store($data));
        $unchanged = $this->persisted($row);
        self::assertSame(2, (int) $unchanged->places);
        self::assertNull($unchanged->uid);
        self::assertSame((int) $row->revision, (int) $unchanged->revision);
        $data['uid'] = 0;
        $data['id'] = 0;
        self::assertFalse($model->store($data));
        self::assertSame(1, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_register')->loadResult());
    }

    public function testFrontendGuestEditsRespectCapacityAndRevision(): void
    {
        $row = $this->reserve(2);
        $model = $this->editor($row, true);
        $data = ['revision' => $row->revision, 'places' => 3, 'status' => 1, 'comment' => 'Updated'];
        self::assertNotFalse($model->store($data), (string) $model->getError());
        $changed = $this->persisted($row);
        self::assertSame(3, (int) $changed->places);
        self::assertSame('Updated', $changed->comment);
        self::assertSame($row->guest_email, $changed->guest_email);
        self::assertNull($changed->uid);
        $model->setId((int) $row->id);
        $data['places'] = 4;
        self::assertFalse($model->store($data));
        $data['revision'] = $changed->revision;
        $this->db->setQuery('UPDATE #__jem_events SET maxplaces=3 WHERE id=11')->execute();
        self::assertFalse($model->store($data));
        self::assertSame(3, (int) $this->persisted($row)->places);
    }

    public function testBackendAndFrontendKeepInvitationQuantities(): void
    {
        $row = $this->reserve(2);
        $this->db->setQuery("UPDATE #__jem_register SET invitation_key='test2611', invitation_quantity=2 WHERE id="
            . (int) $row->id)->execute();
        foreach ([false, true] as $frontend) {
            $model = $this->editor($row, $frontend);
            $data = ['id' => $row->id, 'event' => 11, 'revision' => $row->revision, 'places' => 3, 'status' => 1];
            self::assertFalse($model->store($data));
            self::assertSame(\Joomla\CMS\Language\Text::_('COM_JEM_ATTENDEE_INVITATION_FIXED'), $model->getError());
            self::assertSame(2, (int) $this->persisted($row)->places);
        }
    }

    public function testBackendAndFrontendPreserveGuestOrder(): void
    {
        $this->enablePricing();
        $row = $this->reserve(2, 'Guest', [1 => 2]);
        foreach ([false, true] as $frontend) {
            $model = $this->editor($row, $frontend);
            $data = ['id' => $row->id, 'event' => 11, 'revision' => $row->revision, 'status' => 1,
                'comment' => $frontend ? 'Front' : 'Back'];
            if ($frontend) {
                $data['admissions'] = [1 => 2];
            }
            self::assertNotFalse($model->store($data), (string) $model->getError());
            $row = $this->persisted($row);
            self::assertSame($data['comment'], $row->comment);
            self::assertSame(16.0, (float) $row->grand_total);
            $items = $this->service->commercialItems((int) $row->id, (int) $row->revision);
            self::assertSame(2, (int) $items[0]->quantity);
            $model->setId((int) $row->id);
            $data['revision'] = $row->revision;
            $data['admissions'] = [1 => 3];
            self::assertFalse($model->store($data));
            self::assertSame(2, (int) $this->persisted($row)->places);
        }
    }

    public function testBackendKeepsDeskBuyerWithoutEmailSeparateFromOtherGuests(): void
    {
        $row = $this->reserve(2);
        $this->db->setQuery('UPDATE #__jem_register SET guest_email=NULL, guest_verified_at=NULL WHERE id='
            . (int) $row->id)->execute();
        $other = $this->reserve(1, 'Second guest');
        $model = $this->editor($row, false);
        $data = ['id' => $row->id, 'event' => 11, 'status' => 1, 'places' => 3];
        self::assertNotFalse($model->store($data), (string) $model->getError());
        $changed = $this->persisted($row);
        self::assertSame(3, (int) $changed->places);
        self::assertNull($changed->uid);
        self::assertNull($changed->guest_email);
        self::assertSame(1, (int) $this->persisted($other)->places);
    }
}
