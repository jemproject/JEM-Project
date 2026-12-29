<?php
declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once dirname(__DIR__) . '/JoomlaTestCase.php';

/** Temporary tables shadow the local site only on this connection. The transport never sends mail. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class SeriesRegistrationChangeTest extends JoomlaTestCase
{
    private object $db;
    private object $mailer;
    private Registry $options;

    protected function setUp(): void
    {
        if (getenv('JEM_TEST_TEMP_TABLES') !== '1') {
            self::markTestSkipped('Requires a local Joomla site and JEM_TEST_TEMP_TABLES=1.');
        }
        self::bootJoomlaSite();
        $app = Factory::getApplication();
        self::assertContains($app->get('host'), ['localhost', '127.0.0.1']);
        $app->setSession(Factory::getContainer()->get('session.cli'));
        Factory::$language = Factory::getContainer()->get(Joomla\CMS\Language\LanguageFactoryInterface::class)->createLanguage('en-GB');
        $app->loadLanguage(Factory::$language);
        $app->loadIdentity(new Joomla\CMS\User\User());
        require_once JEM_TEST_ROOT . '/site/classes/seriesregistrationchange.class.php';
        require_once JEM_TEST_ROOT . '/plugins/plg_jem_mailer/mailer.php';
        $app->getLanguage()->load('plg_jem_mailer', JEM_TEST_ROOT . '/plugins/plg_jem_mailer', 'en-GB', true, false);
        Factory::$mailer = new SeriesEditCapture();
        $this->mailer = (new ReflectionClass(plgJemMailer::class))->newInstanceWithoutConstructor();
        $this->options = new Registry([
            'editevent_mail_user' => 0, 'editevent_mail_admin' => 0, 'editevent_mail_registered' => 1,
        ]);
        (new ReflectionProperty($this->mailer, 'params'))->setValue($this->mailer, $this->options);
        (new ReflectionProperty($this->mailer, '_AdminDBList'))->setValue($this->mailer, ['admin@example.invalid']);
        $this->db = Factory::getContainer()->get('DatabaseDriver');
        $this->sql("SET SESSION sql_mode=''");
        $this->sql('CREATE TEMPORARY TABLE #__users AS SELECT * FROM #__users WHERE 1=0');
        $install = file_get_contents(JEM_TEST_ROOT . '/admin/sql/install.mysql.utf8.sql');
        foreach (['jem_events', 'jem_register', 'jem_links', 'jem_cats_event_relations'] as $name) {
            self::assertSame(1, preg_match('/CREATE TABLE IF NOT EXISTS `#__' . $name . '`.*?;/s', $install, $match));
            $this->sql(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $match[0]));
        }
        foreach ([6, 13, 20, 27] as $day) {
            $date = sprintf('2099-04-%02d', $day);
            $parent = $day === 6 ? 0 : 6;
            $this->sql("INSERT INTO #__jem_events
                (id, recurrence_first_id, title, alias, dates, times, event_status, published, maxplaces, waitinglist,
                 created, modified, introtext, `fulltext`, attribs, locid, created_by)
                VALUES ($day, $parent, 'Date-$day', 'date-$day', '$date', '18:00:00', 'scheduled', 1, 1, 1,
                '2026-01-01', '2026-01-01', '', '', '{}', 0, 0)");
        }
        $this->sql("INSERT INTO #__users (id, name, username, email, block, params) VALUES
            (101,'Rob','rob','rob@example.invalid',0,'{}'), (102,'Tess','tess','tess@example.invalid',0,'{}'),
            (103,'Pat','pat','pat@example.invalid',0,'{}'), (104,'Sam','sam','sam@example.invalid',1,'{}')");
        $this->sql("INSERT INTO #__jem_register (reference, event, uid, status, waiting, places) VALUES
            ('TEST1',6,101,1,0,1), ('TEST2',20,101,1,0,1), ('TEST3',20,102,1,0,1), ('TEST4',6,102,1,1,1),
            ('TEST5',13,103,1,0,1), ('TEST6',20,103,-1,0,1), ('TEST7',20,104,1,0,1)");
    }

    private function sql(string $sql): void
    {
        $this->db->setQuery($sql)->execute();
    }

    public function testChangedDatesOnlyAndOneMessagePerRecipient(): void
    {
        $this->sql("UPDATE #__jem_events SET introtext='<p>Rock &amp; Pop</p><p>&quot;Doors&quot;</p>' WHERE id=20");
        $edit = new JemSeriesRegistrationChange($this->db, 6, 0);
        $this->sql("UPDATE #__jem_events SET modified='2026-05-01', version=9");
        self::assertSame([], $edit->changes());
        $this->sql("UPDATE #__jem_events SET event_status='cancelled' WHERE id IN (6,20,27)");
        self::assertSame([6 => true, 20 => false], $edit->changes());
        $this->options->set('editevent_mail_admin', 1);
        self::assertTrue($this->mailer->onEventEdited(6, false, array_keys($edit->changes())));
        $mail = SeriesEditCapture::$messages;
        self::assertCount(3, $mail);
        self::assertCount(1, $mail['admin@example.invalid']);
        self::assertCount(1, $mail['rob@example.invalid']);
        self::assertCount(1, $mail['tess@example.invalid']);
        self::assertStringContainsString('Date-6', $mail['rob@example.invalid'][0]);
        self::assertStringContainsString('Date-20', $mail['rob@example.invalid'][0]);
        self::assertStringNotContainsString('Date-13', $mail['rob@example.invalid'][0]);
        foreach (['rob@example.invalid', 'tess@example.invalid'] as $recipient) {
            self::assertStringContainsString("Rock & Pop\n\"Doors\"", $mail[$recipient][0]);
        }
        self::assertStringNotContainsString('Date-6', $mail['tess@example.invalid'][0]);
        self::assertStringContainsString('Date-20', $mail['tess@example.invalid'][0]);
        self::assertStringContainsString('Cancelled', $mail['tess@example.invalid'][0]);
    }

    public function testCustomScheduleAndSingleDateUseSeparateRecipients(): void
    {
        $this->sql('UPDATE #__jem_events SET recurrence_first_id=0, series_id=9');
        $edit = new JemSeriesRegistrationChange($this->db, 6, 9);
        $this->sql("UPDATE #__jem_events SET series_order=7, attribs='{\"series_inheritance\":{},\"online_meeting_registered\":0,\"online_meeting_access\":\"1\"}'");
        $this->sql("UPDATE #__jem_events SET dates='2099-04-14' WHERE id=13");
        self::assertSame([13 => false], $edit->changes());
        $this->options->set('send_html', 1);
        self::assertTrue($this->mailer->onEventEdited(6, false, [13]));
        self::assertSame(['pat@example.invalid'], array_keys(SeriesEditCapture::$messages));
        self::assertStringContainsString('Date-13', SeriesEditCapture::$messages['pat@example.invalid'][0]);
        SeriesEditCapture::$messages = [];
        self::assertTrue($this->mailer->onEventEdited(6, false));
        self::assertSame(['rob@example.invalid'], array_keys(SeriesEditCapture::$messages));
        self::assertStringNotContainsString('Date-20', SeriesEditCapture::$messages['rob@example.invalid'][0]);
    }

    public function testOverlappingRolesAndClosedDatesDoNotDuplicateMail(): void
    {
        $this->options->set('editevent_mail_admin', 1);
        $this->options->set('send_html', 1);
        (new ReflectionProperty($this->mailer, '_AdminDBList'))->setValue($this->mailer, ['rob@example.invalid']);
        $this->sql("UPDATE #__jem_events SET published=0 WHERE id=13");
        $this->sql("INSERT INTO #__jem_register (reference, event, uid, status, waiting, places) VALUES ('TEST8',27,103,1,0,1)");
        $this->sql("UPDATE #__jem_events SET dates='2001-04-27' WHERE id=27");
        self::assertTrue($this->mailer->onEventEdited(6, false, [6, 13, 20, 20, 27]));
        $mail = SeriesEditCapture::$messages;
        self::assertCount(2, $mail);
        self::assertCount(1, $mail['rob@example.invalid']);
        self::assertStringContainsString('Date-6', $mail['rob@example.invalid'][0]);
        self::assertStringContainsString('Date-20', $mail['rob@example.invalid'][0]);
        self::assertArrayNotHasKey('pat@example.invalid', $mail);
    }

    public function testOnlyVerifiedGuestsReceiveTheirOwnDates(): void
    {
        $this->sql("INSERT INTO #__jem_register (reference, event, uid, guest_email, guest_verified_at, status, waiting, places) VALUES
            ('TEST9',20,NULL,'guest@example.invalid','2026-01-01',1,0,1), ('TEST10',6,NULL,'other@example.invalid',NULL,1,0,1)");
        self::assertTrue($this->mailer->onEventEdited(6, false, [6, 20]));
        $mail = SeriesEditCapture::$messages;
        self::assertArrayNotHasKey('other@example.invalid', $mail);
        self::assertCount(1, $mail['guest@example.invalid']);
        self::assertStringContainsString('Date-20', $mail['guest@example.invalid'][0]);
        self::assertStringNotContainsString('Date-6', $mail['guest@example.invalid'][0]);
    }

    public function testPromotionIsReflectedInTheDigestAndRollbackLeavesNoChangedDates(): void
    {
        $edit = new JemSeriesRegistrationChange($this->db, 6, 0);
        $this->db->transactionStart();
        $this->sql('UPDATE #__jem_events SET maxplaces=5');
        self::assertSame([6 => true, 13 => false, 20 => false], $edit->changes());
        $this->db->transactionRollback();
        self::assertSame([], $edit->changes());

        $this->sql('UPDATE #__jem_events SET maxplaces=5 WHERE id IN (6,20)');
        $changes = $edit->changes();
        $this->sql('UPDATE #__jem_register SET waiting=0 WHERE event=6 AND uid=102');
        self::assertTrue($this->mailer->onEventEdited(6, false, array_keys($changes)));
        $tess = SeriesEditCapture::$messages['tess@example.invalid'];
        self::assertCount(1, $tess);
        self::assertStringContainsString('Date-6', $tess[0]);
        self::assertStringContainsString('Date-20', $tess[0]);
    }

    public function testNoOpAndDisabledAttendeeMail(): void
    {
        self::assertTrue($this->mailer->onEventEdited(6, false, []));
        $this->options->set('editevent_mail_registered', 0);
        self::assertTrue($this->mailer->onEventEdited(6, false, [6, 20]));
        self::assertSame([], SeriesEditCapture::$messages);
    }
}

final class SeriesEditCapture
{
    public static array $messages = [];
    public string $Body = '';
    public string $AltBody = '';
    public string $Encoding = '';
    private string $recipient;

    public function setSender(array $sender): void
    {
    }

    public function setSubject(string $subject): void
    {
    }

    public function isHTML(bool $enabled): void
    {
    }

    public function setBody(string $body): void
    {
        $this->Body = $body;
    }

    public function addRecipient(string $recipient): void
    {
        $this->recipient = $recipient;
    }

    public function send(): bool
    {
        self::$messages[$this->recipient][] = $this->Body;
        return true;
    }
}
