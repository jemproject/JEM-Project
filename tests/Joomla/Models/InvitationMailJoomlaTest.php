<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\CMS\Language\LanguageFactoryInterface;
use Joomla\CMS\User\User;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

require_once dirname(__DIR__) . '/JoomlaTestCase.php';

/** Render the checkout's invitation messages against a temporary queue, without SMTP. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class InvitationMailJoomlaTest extends JoomlaTestCase
{
    /** @return void Check recipient formatting and site deadlines independently of the sender's timezone. */
    public function testInvitationAndReplyUseEventDetails(): void
    {
        if (getenv('JEM_TEST_TEMP_TABLES') !== '1') {
            self::markTestSkipped('Requires a JEM 5.1 Joomla test site with temporary tables.');
        }
        self::bootJoomlaSite();
        $app = Factory::getApplication();
        $app->set('offset', 'Europe/Amsterdam');
        $actor = new User();
        $actor->setParam('timezone', 'America/New_York');
        $app->loadIdentity($actor);
        $language = Factory::getContainer()->get(LanguageFactoryInterface::class)->createLanguage('en-GB');
        $app->loadLanguage($language);
        Factory::$language = $language;
        $language->load('joomla', JPATH_SITE, 'en-GB', true);
        $language->load('com_jem', JPATH_SITE, 'en-GB', true);
        require_once JEM_TEST_ROOT . '/plugins/plg_jem_mailer/mailer.php';

        $db = Factory::getContainer()->get('DatabaseDriver');
        foreach (['jem_events', 'jem_venues', 'jem_notifications', 'mail_templates'] as $table) {
            $schema = $db->setQuery('SHOW CREATE TABLE #__' . $table)->loadRow()[1];
            self::assertStringStartsWith('CREATE TABLE ', $schema);
            $db->setQuery(preg_replace('/^CREATE TABLE /', 'CREATE TEMPORARY TABLE ', $schema))->execute();
        }
        $db->setQuery("INSERT INTO #__jem_venues (id, venue, city, published) VALUES (9, 'Museo del Prado', 'Madrid', 1)")->execute();
        $db->setQuery("INSERT INTO #__jem_events
            (id, title, alias, dates, times, locid, published, event_status, created_by_alias, introtext, `fulltext`, metadata)
            VALUES (41, 'First', 'first', '2027-02-26', '18:30:00', 9, 1, 'scheduled', '', '', '', ''),
                   (42, 'Second', 'second', '2027-02-27', NULL, 0, 1, 'scheduled', '', '', '', '')")->execute();
        $row = (object) [
            'id' => 1, 'uid' => 0, 'event' => 41, 'guest_email' => 'invite@example.invalid', 'guest_name' => 'Guest',
            'invitation_kind' => 'open', 'invitation_quantity' => 1, 'invitation_actor' => 0, 'invitation_free' => 1,
            'invitation_message' => '', 'invitation_key' => 'test-invitation', 'invitation_expires' => '2027-01-05 22:59:59',
            'revision' => 1, 'reference' => 'R-INVITATION', 'status' => 0, 'waiting' => 0,
        ];
        $second = clone $row;
        $second->id = 2;
        $second->event = 42;
        $mailer = (new ReflectionClass(plgJemMailer::class))->newInstanceWithoutConstructor();
        foreach (['invitation', 'declined'] as $action) {
            self::assertTrue($mailer->onJemInvitationNotification([$row, $second], '', $action));
            $mail = $db->setQuery('SELECT * FROM #__jem_notifications ORDER BY id DESC')->loadObject();
            self::assertSame('invitation_' . $action, $mail->notification_type);
            self::assertSame('queued', $mail->state);
            $firstDay = JemNotificationTemplateService::formatEventDateTime('2027-02-26', '18:30:00', $mail->resolved_language);
            $secondDay = JemNotificationTemplateService::formatEventDateTime('2027-02-27', null, $mail->resolved_language);
            self::assertStringContainsString('First — ' . $firstDay['event_date'] . ' ' . $firstDay['event_time'], $mail->body);
            self::assertStringContainsString('Second — ' . $secondDay['event_date'], $mail->body);
            self::assertStringContainsString('Museo del Prado', $mail->body);
            self::assertStringContainsString('Madrid', $mail->body);
            self::assertStringContainsString('2027-01-05 23:59 CET', $mail->body);
        }
    }
}
