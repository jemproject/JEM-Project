<?php
declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\CMS\Language\LanguageFactoryInterface;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once JEM_TEST_ROOT . '/tests/Joomla/JoomlaTestCase.php';

/** Test series invitations against connection-local copies of the JEM tables. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SeriesInvitationJoomlaTest extends JoomlaTestCase
{
    private object $db;
    private object $service;
    private object $operator;
    private string $token = '';
    private array $notices = [];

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
        $installed = JPATH_SITE . '/components/com_jem/classes/invitationservice.class.php';
        $expected = JEM_TEST_ROOT . '/site/classes/invitationservice.class.php';
        $source = static fn (string $path): string => str_replace("\r", '', file_get_contents($path));
        self::assertTrue($source($expected) === $source($installed), 'Install the matching invitation service on the test site.');
        require_once $installed;
        $this->db = Factory::getContainer()->get('DatabaseDriver');
        foreach (['events', 'register', 'register_history', 'register_capacity_allocations', 'register_items',
            'event_seats', 'capacity_pools', 'ticket_operations', 'notifications', 'notifications_attempts', 'cats_event_relations'] as $name) {
            $ddl = $this->db->setQuery('SHOW CREATE TABLE #__jem_' . $name)->loadRow()[1];
            self::assertStringStartsWith('CREATE TABLE ', $ddl);
            $this->db->setQuery(preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', $ddl))->execute();
        }
        $app->getDispatcher()->addListener('onJemInvitationNotification', function ($event): void {
            [$rows, $token, $action] = array_values($event->getArguments());
            $this->notices[] = [$action, array_map('intval', array_column($rows, 'event'))];
            $this->token = $token;
            $event->setArgument('result', [true]);
            $event->stopPropagation();
        }, 100);
        $this->operator = new class {
            public int $id = 81001;
            public function authorise($action, $asset): bool
            {
                return str_starts_with($action, 'jem.invitations.');
            }
        };
        $this->service = new JemInvitationService($this->db);
        foreach ([11, 12, 13] as $id) {
            $event = (object) [
                'id' => $id, 'title' => 'Session ' . $id, 'published' => 1, 'event_status' => 'scheduled',
                'dates' => '2099-11-' . $id, 'times' => '10:00:00', 'introtext' => '', 'fulltext' => '',
                'created_by_alias' => '', 'metadata' => '{}', 'registra' => 1, 'access' => 1,
                'maxbookeduser' => 10, 'maxplaces' => 30, 'reservedplaces' => 10,
                'recurrence_first_id' => $id === 11 ? 0 : 11,
            ];
            $this->db->insertObject('#__jem_events', $event);
        }
    }

    private function compose(string $name): array
    {
        $input = ['event_id' => 12, 'scope' => 'series', 'audience' => 'users', 'users' => [],
            'external' => $name . '; ' . $name . '@example.invalid', 'kind' => 'reserved', 'quantity' => 2, 'free' => 1];
        $preview = $this->service->compose($input, $this->operator);
        return $this->service->compose($input + ['fingerprint' => $preview['fingerprint']], $this->operator, true);
    }

    /** @return void The selected date retains its own validation and old dates hold no places. */
    public function testSeriesCompositionAndAcceptance(): void
    {
        self::assertSame(3, $this->compose('initial')['dates']);
        $token = $this->token;
        $firstReview = $this->service->respond($token, true, true);
        self::assertCount(3, $firstReview);
        $this->db->setQuery("UPDATE #__jem_events SET dates='2001-01-01' WHERE id=11")->execute();
        self::assertSame([11, 12, 13], array_keys($this->service->dates(11, 'series')));
        self::assertSame([11], array_keys($this->service->dates(11, 'single')));
        $report = $this->compose('later');
        self::assertSame(2, $report['dates']);
        self::assertSame(4, $report['places']);
        self::assertSame(['invitation', [12, 13]], end($this->notices));
        try {
            $this->service->respond($token, true, false, JemInvitationService::responseFingerprint($firstReview));
            self::fail('A changed selection needs a new review.');
        } catch (DomainException $error) {
            self::assertSame('COM_JEM_INV_PREVIEW_AGAIN', $error->getMessage());
        }
        $preview = $this->service->respond($token, true, true);
        self::assertSame([12, 13], array_map('intval', array_column($preview, 'event')));
        self::assertCount(3, $this->service->resolve($token));
        $accepted = $this->service->respond($token, true, false, JemInvitationService::responseFingerprint($preview));
        self::assertCount(2, $accepted);
        self::assertSame(['accepted', [12, 13]], end($this->notices));
        $old = $this->db->setQuery('SELECT * FROM #__jem_register WHERE event=11')->loadObject();
        self::assertSame(0, (int) $old->reserved_assigned);
        self::assertSame(1, (int) $old->invitation_revoked);
        self::assertNull($old->invitation_token_hash);
        self::assertSame(2, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_register WHERE status=1')->loadResult());
    }

    /** @return void Resending includes only the remaining invitations and leaves no stale link. */
    public function testTrashedMiddleDateAndResend(): void
    {
        $this->compose('initial');
        $rows = $this->service->resolve($this->token);
        $this->db->setQuery('UPDATE #__jem_events SET published=-2 WHERE id=11')->execute();
        self::assertSame(2, $this->compose('later')['dates']);
        $this->db->setQuery('UPDATE #__jem_events SET published=1 WHERE id=11')->execute();
        $this->db->setQuery('UPDATE #__jem_events SET published=-2 WHERE id=12')->execute();
        $this->service->manage((int) $rows[2]->id, $this->operator, false);
        self::assertSame(['invitation', [11, 13]], end($this->notices));
        self::assertCount(2, $this->service->resolve($this->token));
        self::assertCount(2, $this->service->respond($this->token, true));
    }

    /** @return void An empty acceptance is rejected without consuming the invitation. */
    public function testNoCurrentDates(): void
    {
        $this->compose('initial');
        // Joomla-timezone events derive their start from local dates, even with cached UTC values.
        $this->db->setQuery("UPDATE #__jem_events SET dates='2001-01-01', times='10:00:00',"
            . " start_utc='2001-01-01 10:00:00', end_utc='2001-01-01 11:00:00'")->execute();
        try {
            $this->service->respond($this->token, true);
            self::fail('All three sessions have started.');
        } catch (DomainException $error) {
            self::assertSame('COM_JEM_INV_EVENT_CLOSED', $error->getMessage());
        }
        self::assertCount(3, $this->service->resolve($this->token));
        self::assertCount(1, $this->notices);
    }
}
