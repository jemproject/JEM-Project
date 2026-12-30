<?php

declare(strict_types=1);

use Joomla\CMS\Application\ConsoleApplication;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Language;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once dirname(__DIR__) . '/JoomlaTestCase.php';

/** Exercise the real reminder journal on connection-local tables without sending mail. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class ReminderRecipientTest extends JoomlaTestCase
{
    private object $db;
    private JemReminderService $reminders;
    private JemNotificationService $journal;
    private object $original;
    private array $deliveries = [];

    protected function setUp(): void
    {
        if (getenv('JEM_TEST_TEMP_TABLES') !== '1') {
            self::markTestSkipped('Requires a Joomla test site with JEM and temporary tables.');
        }
        self::bootJoomlaSite();
        Factory::$language = Language::getInstance('en-GB');
        Factory::getApplication()->loadLanguage(Factory::$language);
        require_once JPATH_SITE . '/components/com_jem/helpers/helper.php';
        foreach (['notificationservice', 'reminderservice', 'notificationtemplateservice'] as $name) {
            $file = '/classes/' . $name . '.class.php';
            self::assertFileEquals(JEM_TEST_ROOT . '/site' . $file, JPATH_SITE . '/components/com_jem' . $file);
        }
        $config = JemConfig::getInstance()->toRegistry();
        $config->set('operating_profile', JemFeaturePolicy::PROFILE_ADVANCED);
        $config->set('notification_retention_days', 0);
        JemHelper::config()->formatdate = 'Y-m-d';
        JemHelper::config()->formattime = 'H:i';
        $this->db = Factory::getContainer()->get('DatabaseDriver');
        foreach (['users', 'jem_events', 'jem_register', 'jem_notifications', 'jem_notifications_attempts',
            'jem_reminders', 'jem_venues', 'jem_config'] as $table) {
            $ddl = $this->db->setQuery('SHOW CREATE TABLE #__' . $table)->loadRow()[1];
            self::assertStringStartsWith('CREATE TABLE ', $ddl);
            $this->db->setQuery(preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', $ddl))->execute();
        }
        $now = Factory::getDate()->toSql();
        $sql = [
            "INSERT INTO #__jem_config (keyname, value) VALUES ('reminders_enabled','1')",
            "INSERT INTO #__users (id,name,username,email,params,registerDate)
                VALUES (701,'Original','test701','old@example.org','{}','$now')",
            "INSERT INTO #__jem_events (id,title,alias,dates,times,start_utc,created,created_by_alias,introtext,
                `fulltext`,metadata,published,event_status,registra,access)
                VALUES (42,'Event','event','2099-12-01','10:00:00','2099-12-01 10:00:00','$now','','','','',1,'scheduled',1,1)",
            "INSERT INTO #__jem_register (id,event,uid,places,uregdate,waiting,status,comment,reference,created,modified,revision)
                VALUES (7,42,701,1,'$now',0,1,'','R-TEST','$now','$now',1)",
            "INSERT INTO #__jem_reminders (id,event_id,code,title,minutes,published,created,modified)
                VALUES (4,42,'day','One day',1440,1,'$now','$now')",
        ];
        foreach ($sql as $statement) {
            $this->db->setQuery($statement)->execute();
        }
        $this->reminders = new JemReminderService($this->db);
        $this->journal = new JemNotificationService($this->db);
        self::assertSame(1, $this->reminders->syncRegistration(7));
        $this->db->setQuery("UPDATE #__jem_notifications SET scheduled_at='2025-01-01 00:00:00'")->execute();
        $this->original = $this->db->setQuery('SELECT * FROM #__jem_notifications')->loadObject();
        self::assertSame('old@example.org', $this->original->recipient_email);
    }

    private function changeAddress(): void
    {
        $this->db->setQuery("UPDATE #__users SET email='new@example.org', name='Current' WHERE id=701")->execute();
    }

    private function deliver(int $id, bool $success = true): bool
    {
        return $this->journal->retryStored($id, function ($snapshot) use ($success) {
            $this->deliveries[] = $snapshot->recipient_email;
            return $success;
        });
    }

    public function testSchedulerUsesCurrentAddress(): void
    {
        $this->changeAddress();
        $result = $this->reminders->processDue(fn ($id) => $this->deliver($id));
        self::assertSame(['new@example.org'], $this->deliveries);
        self::assertSame(1, $result->sent);
        self::assertSame('cancelled', $this->journal->getById($this->original->id)->state);
        self::assertSame(0, $this->reminders->processDue(fn ($id) => $this->deliver($id))->due);
    }

    public function testConsoleSchedulerRefreshesTheAddressAndContinuesWithTheNextAttendee(): void
    {
        $now = Factory::getDate()->toSql();
        $this->db->setQuery("INSERT INTO #__users (id,name,username,email,params,registerDate)
            VALUES (702,'Other','test702','other@example.org','{}','$now')")->execute();
        $this->db->setQuery("INSERT INTO #__jem_register (id,event,uid,places,uregdate,waiting,status,comment,reference,created,modified,revision)
            VALUES (8,42,702,1,'$now',0,1,'','R-OTHER','$now','$now',1)")->execute();
        self::assertSame(1, $this->reminders->syncRegistration(8));
        $this->db->setQuery("UPDATE #__jem_notifications SET scheduled_at='2025-01-02 00:00:00'
            WHERE registration_id=8")->execute();
        $this->changeAddress();

        $original = Factory::getApplication();
        $language = Factory::$language;
        $console = Factory::getContainer()->get(ConsoleApplication::class);
        $consoleLanguage = $console->getLanguage();
        Factory::$application = $console;
        try {
            $result = $this->reminders->processDue(fn ($id) => $this->deliver($id));
            self::assertSame(2, $result->due);
            self::assertSame(2, $result->sent);
            self::assertSame(0, $result->failed);
            self::assertSame(['new@example.org', 'other@example.org'], $this->deliveries);
            self::assertSame('cancelled', $this->journal->getById($this->original->id)->state);
            self::assertSame(0, $this->reminders->processDue(fn ($id) => $this->deliver($id))->due);
            $values = $this->db->setQuery('SELECT payload_json FROM #__jem_notifications WHERE resend_of='
                . (int) $this->original->id)->loadResult();
            self::assertSame('2099-12-01', json_decode($values, true)['values']['event_date']);
            self::assertSame($consoleLanguage, $console->getLanguage());
            self::assertSame($language, Factory::$language);
        } finally {
            Factory::$application = $original;
            Factory::$language = $language;
        }
    }

    public function testUnchangedAddressKeepsTheOriginalNotification(): void
    {
        $result = $this->reminders->processDue(fn ($id) => $this->deliver($id));
        self::assertSame(1, $result->sent);
        self::assertSame(['old@example.org'], $this->deliveries);
        self::assertSame('sent', $this->journal->getById($this->original->id)->state);
        self::assertSame(1, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_notifications')->loadResult());
    }

    public function testAutomaticRetryKeepsRemainingBudgetAndDoesNotDuplicate(): void
    {
        $result = $this->reminders->processDue(fn ($id) => $this->deliver($id, false));
        self::assertSame(1, $result->failed);
        $this->changeAddress();
        self::assertSame(0, $this->reminders->processDue(fn ($id) => $this->deliver($id))->due);
        $this->db->setQuery('UPDATE #__jem_notifications SET next_attempt_at=NULL, max_attempts=2')->execute();
        $stale = $this->journal->getById($this->original->id);
        $result = $this->reminders->processDue(fn ($id) => $this->deliver($id, false));
        self::assertSame(1, $result->failed);
        self::assertSame(['old@example.org', 'new@example.org'], $this->deliveries);
        self::assertNull($this->reminders->prepareDelivery($stale));
        $row = $this->db->setQuery('SELECT * FROM #__jem_notifications WHERE resend_of=' . (int) $stale->id)->loadObject();
        self::assertSame(1, (int) $row->max_attempts);
        self::assertNull($row->next_attempt_at);
        $this->db->setQuery("UPDATE #__users SET email='third@example.org'")->execute();
        self::assertFalse($this->deliver((int) $row->id));
        self::assertSame(2, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_notifications')->loadResult());
    }

    public function testInvalidAccountsAndGuestsAreNotRedirected(): void
    {
        $this->changeAddress();
        $queries = [
            "UPDATE #__users SET email='invalid'",
            "UPDATE #__users SET email='new@example.org', block=1",
            "UPDATE #__users SET block=0, activation='pending'",
            "UPDATE #__users SET activation='', id=702",
            'UPDATE #__jem_register SET uid=702',
            'UPDATE #__jem_register SET uid=0',
        ];
        foreach ($queries as $query) {
            $this->db->setQuery($query)->execute();
            $this->db->setQuery("UPDATE #__jem_notifications SET state='queued', cancelled_at=NULL")->execute();
            $result = $this->reminders->processDue(fn ($id) => $this->deliver($id));
            self::assertSame(1, $result->cancelled, $query);
            self::assertSame('cancelled', $this->journal->getById($this->original->id)->state);
        }
        self::assertSame([], $this->deliveries);
        self::assertSame(1, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_notifications')->loadResult());
    }

    public function testDirectClaimCannotSendAnOutdatedSnapshot(): void
    {
        self::assertSame([(int) $this->original->id], $this->journal->getDueNotificationIds());
        $this->changeAddress();
        self::assertFalse($this->journal->beginAttempt($this->original->id));
        self::assertSame('cancelled', $this->journal->getById($this->original->id)->state);
    }

    public function testReplacementFailureRollsBackCancellation(): void
    {
        $this->changeAddress();
        $this->db->setQuery('ALTER TABLE #__jem_notifications ADD UNIQUE KEY fixture (registration_id)')->execute();
        try {
            $this->reminders->processDue(fn ($id) => $this->deliver($id));
            self::fail('The fixture must reject a second notification.');
        } catch (Exception $error) {
            self::assertStringContainsString('fixture', $error->getMessage());
        }
        self::assertSame('queued', $this->journal->getById($this->original->id)->state);
        self::assertSame([], $this->deliveries);
    }

    public function testManualRetryAfterAddressChange(): void
    {
        $this->reminders->processDue(fn ($id) => $this->deliver($id, false));
        $this->changeAddress();
        self::assertTrue($this->deliver((int) $this->original->id));
        self::assertSame(['old@example.org', 'new@example.org'], $this->deliveries);
        $old = $this->journal->getById($this->original->id);
        self::assertSame('cancelled', $old->state);
        self::assertSame('old@example.org', $old->recipient_email);
        self::assertSame(1, (int) $old->attempt_count);
        $new = $this->db->setQuery('SELECT * FROM #__jem_notifications WHERE resend_of=' . (int) $old->id)->loadObject();
        self::assertSame('sent', $new->state);
        self::assertSame('Current', $new->recipient_name);
        self::assertSame($old->scheduled_at, $new->scheduled_at);
        self::assertNotNull($new->queued_at);
        self::assertSame((int) $old->max_attempts - 1, (int) $new->max_attempts);
        self::assertFalse($this->deliver((int) $old->id));
    }
}
