<?php

declare(strict_types=1);

use Joomla\CMS\Factory;

require_once dirname(__DIR__) . '/JoomlaTestCase.php';

/** Use real PDF generation and connection-local reservations without sending mail. */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
final class GuestRenotifyTicketTest extends JoomlaTestCase
{
    /** A notification cannot reuse a document after its recipient or revision changes. */
    public function testGuestDocumentChecksItsCommittedRecipientAndRevision(): void
    {
        self::bootJoomlaSite();
        require_once JEM_TEST_ROOT . '/site/classes/ticketservice.class.php';
        $stored = (object) ['id' => 1, 'event' => 10, 'status' => 1, 'revision' => 3, 'guest_email' => 'holder@example.invalid'];
        $db = new class ($stored) {
            public function __construct(private object $row) {}
            public function setQuery(string $query): self
            {
                return $this;
            }
            public function loadObject(): object
            {
                return $this->row;
            }
        };
        $service = new JemTicketService($db);
        foreach (['revision' => 2, 'guest_email' => 'old-holder@example.invalid'] as $field => $outdated) {
            $previous = clone $stored;
            $previous->$field = $outdated;
            try {
                $service->guestBookingDocument($previous);
                self::fail('An outdated guest notification must not produce private documents.');
            } catch (DomainException $error) {
                self::assertSame('COM_JEM_TK_NOT_CONFIRMED', $error->getMessage());
            }
        }
    }

    /** @return void Only the verified guest holding a confirmed place receives the two current PDFs. */
    public function testAttachmentsForTheVerifiedHolderOfAConfirmedPlace(): void
    {
        if (getenv('JEM_TEST_TEMP_TABLES') !== '1') {
            self::markTestSkipped('Requires a Joomla test database with temporary tables.');
        }
        self::bootJoomlaSite();
        Factory::getApplication()->loadLanguage(new \Joomla\CMS\Language\Language('en-GB'));
        require_once JEM_TEST_ROOT . '/plugins/plg_jem_mailer/mailer.php';
        require_once JPATH_SITE . '/components/com_jem/classes/registrationidentity.class.php';
        $db = Factory::getContainer()->get('DatabaseDriver');
        $tables = ['#__jem_events', '#__jem_register', '#__jem_register_capacity_allocations', '#__jem_ticket_operations'];
        $temporary = [];
        try {
            $schema = file_get_contents(JEM_TEST_ROOT . '/admin/sql/install.mysql.utf8.sql');
            foreach ($tables as $table) {
                self::assertSame(1, preg_match('/CREATE TABLE IF NOT EXISTS `' . $table . '`\s*\(.*?\)\s*ENGINE=[^;]+;/s', $schema, $definition));
                $db->setQuery(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $definition[0]))->execute();
                $temporary[] = $table;
            }
            $event = (object) ['id' => 10, 'title' => 'Test event', 'introtext' => '', 'fulltext' => '', 'created_by_alias' => '', 'metadata' => ''];
            $db->insertObject('#__jem_events', $event);
            $reference = JemRegistrationIdentity::generateRegistrationReference();
            $row = (object) ['id' => 1, 'event' => 10, 'reference' => $reference, 'guest_email' => 'guest@example.invalid',
                'guest_name' => 'Test Guest', 'guest_verified_at' => '2026-01-02 12:00:00', 'status' => 1, 'waiting' => 0];
            $db->insertObject('#__jem_register', $row);
            $mailer = (new ReflectionClass(plgJemMailer::class))->newInstanceWithoutConstructor();
            $method = new ReflectionMethod($mailer, '_ticketAttachments');
            $spec = (object) ['registration_id' => 1, 'revision' => 1, 'recipient_user_id' => 0];
            $attachments = $method->invoke($mailer, $spec, 'user', $row->guest_email, 'en-GB');
            self::assertSame(["order-$reference.pdf", "admission-$reference.pdf"], array_column($attachments, 'name'));
            foreach ($attachments as $attachment) {
                $pdf = base64_decode($attachment['content_base64'], true);
                self::assertStringStartsWith('%PDF-', $pdf);
                self::assertSame(hash('sha256', $pdf), $attachment['sha256']);
            }

            self::assertSame([], $method->invoke($mailer, $spec, 'admin', $row->guest_email));
            self::assertSame([], $method->invoke($mailer, $spec, 'user', 'other@example.invalid'));
            $spec->revision = 2;
            self::assertSame([], $method->invoke($mailer, $spec, 'user', $row->guest_email));
            $spec->revision = 1;
            foreach (['waiting=1', 'waiting=0,status=-1', 'status=0', 'status=1,guest_verified_at=NULL'] as $change) {
                $db->setQuery('UPDATE #__jem_register SET ' . $change . ' WHERE id=1')->execute();
                self::assertSame([], $method->invoke($mailer, $spec, 'user', $row->guest_email));
            }
        } finally {
            foreach (array_reverse($temporary) as $table) {
                $db->setQuery('DROP TEMPORARY TABLE ' . $table)->execute();
            }
        }
    }
}
