<?php
declare(strict_types=1);

use Joomla\CMS\Factory;

require_once dirname(__DIR__) . '/JoomlaTestCase.php';

/** Test real challenge persistence with connection-local MariaDB tables and no outgoing mail. */
final class GuestBookingVerificationTest extends JoomlaTestCase
{
    private object $db;
    private JemGuestBooking $booking;

    /** @return void Create an isolated challenge table from the branch's installation schema. */
    protected function setUp(): void
    {
        if (getenv('JEM_TEST_TEMP_TABLES') !== '1') {
            self::markTestSkipped('Requires a Joomla test database with temporary tables.');
        }
        self::bootJoomlaSite();
        require_once JEM_TEST_ROOT . '/site/classes/guestbooking.class.php';
        $this->db = Factory::getContainer()->get('DatabaseDriver');
        $schema = file_get_contents(JEM_TEST_ROOT . '/admin/sql/install.mysql.utf8.sql');
        self::assertSame(1, preg_match('/CREATE TABLE IF NOT EXISTS .#__jem_guest_codes.\s*\(.*?\)\s*ENGINE=[^;]+;/s', $schema, $match));
        $this->db->setQuery(str_replace('CREATE TABLE IF NOT EXISTS', 'CREATE TEMPORARY TABLE', $match[0]))->execute();
        $this->db->setQuery('CREATE TEMPORARY TABLE #__users (id INT PRIMARY KEY, email VARCHAR(254) NOT NULL, block TINYINT DEFAULT 0)')->execute();
        $this->booking = new JemGuestBooking($this->db);
    }

    /** @return void Remove only the shadow table, even when an assertion fails. */
    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->db->setQuery('DROP TEMPORARY TABLE IF EXISTS #__jem_guest_codes, #__users')->execute();
        }
    }

    /** @param int $event Synthetic event ID. @param string $mail Distinct synthetic mailbox. @return object Challenge and its test digest. */
    private function operation(int $event, string $mail): object
    {
        $row = (object) [
            'operation_reference' => JemRegistrationIdentity::generateOperationReference(), 'event_id' => $event,
            'email_hash' => hash('sha256', $mail), 'network_hash' => hash('sha256', 'shared network'),
            'otp_attempts' => 0, 'otp_sent_at' => gmdate('Y-m-d H:i:s'), 'otp_expires' => gmdate('Y-m-d H:i:s', time() + 300),
        ];
        $row->otp_hash = JemDeskVerification::digest('012345', $row, (string) Factory::getApplication()->get('secret'));
        return $row;
    }

    /** @return void A shared network can hit one event's limit and still verify or book elsewhere. */
    public function testEventLimitIsIndependentOfVerificationAndOtherEvents(): void
    {
        $issue = new ReflectionMethod($this->booking, 'issue');
        $verify = new ReflectionMethod($this->booking, 'verify');
        $row = $this->operation(21, 'one');
        $issue->invoke($this->booking, $row, 1, 2);
        try {
            $issue->invoke($this->booking, $this->operation(21, 'two'), 1, 2);
            self::fail('The second request should reach this event quota.');
        } catch (DomainException $error) {
            self::assertSame('COM_JEM_GUEST_LIMIT', $error->getMessage());
        }
        $issue->invoke($this->booking, $this->operation(22, 'two'), 1, 2);
        try {
            $issue->invoke($this->booking, $this->operation(23, 'three'), 20, 2);
            self::fail('The site limit should span events.');
        } catch (DomainException $error) {
            self::assertSame('COM_JEM_GUEST_LIMIT', $error->getMessage());
        }
        $verified = $verify->invoke($this->booking, ['event' => 21, 'email' => 'one@example.invalid', 'operation' => $row->operation_reference], '012345');
        self::assertNotEmpty($verified->verified_at);
        self::assertNull($verified->otp_hash);
        self::assertSame(2, (int) $this->db->setQuery('SELECT COUNT(*) FROM #__jem_guest_codes')->loadResult());
    }

    /** A selection needs an already verified operation; opening it never consumes a code attempt or books a place. */
    public function testSelectionRequiresAnAlreadyVerifiedEmail(): void
    {
        $issue = new ReflectionMethod($this->booking, 'issue');
        $verify = new ReflectionMethod($this->booking, 'verify');
        $row = $this->operation(23, 'selection');
        $pending = ['event' => 23, 'email' => 'selection@example.invalid', 'operation' => $row->operation_reference];
        $issue->invoke($this->booking, $row, 2, 2);
        try {
            $verify->invoke($this->booking, $pending, null);
            self::fail('A guest must first enter the email code.');
        } catch (DomainException $error) {
            self::assertSame('COM_JEM_GUEST_CODE_INVALID', $error->getMessage());
        }
        self::assertSame(0, (int) $this->db->setQuery('SELECT otp_attempts FROM #__jem_guest_codes')->loadResult());
        $verify->invoke($this->booking, $pending, '012345');
        $verified = $verify->invoke($this->booking, $pending, null);
        self::assertNotEmpty($verified->verified_at);
        self::assertNull($verified->registration_id);
        self::assertNull($verified->otp_hash);
    }

    /** A correct code proves mailbox ownership but cannot book for an existing Joomla account. */
    public function testExistingAccountRequiresLoginOnlyAfterVerification(): void
    {
        $email = 'member@example.invalid';
        $row = $this->operation(26, $email);
        $pending = ['event' => 26, 'operation' => $row->operation_reference, 'email' => $email];
        $this->db->setQuery("INSERT INTO #__users (id,email) VALUES (1,'Member@example.invalid')")->execute();
        (new ReflectionMethod($this->booking, 'issue'))->invoke($this->booking, $row, 20, 200);

        foreach (['wrong' => 'COM_JEM_GUEST_CODE_INVALID', '012345' => 'COM_JEM_GUEST_ACCOUNT_LOGIN'] as $code => $expected) {
            try {
                $this->booking->confirm($pending, (object) ['id' => 0], $code);
                self::fail('An account holder cannot confirm a guest reservation.');
            } catch (DomainException $error) {
                self::assertSame($expected, $error->getMessage());
            }
        }
        $stored = $this->db->setQuery('SELECT * FROM #__jem_guest_codes')->loadObject();
        self::assertNotEmpty($stored->verified_at);
        self::assertNull($stored->otp_hash);
        self::assertNull($stored->registration_id);
    }

    /** Recheck a verified email on review and confirmation if it has since become a Joomla account. */
    public function testNewAccountBetweenVerificationAndBookingRequiresLogin(): void
    {
        $email = 'new@example.invalid';
        $row = $this->operation(27, $email);
        $pending = ['event' => 27, 'operation' => $row->operation_reference, 'email' => $email];
        (new ReflectionMethod($this->booking, 'issue'))->invoke($this->booking, $row, 20, 200);
        $verify = new ReflectionMethod($this->booking, 'verify');
        self::assertNotEmpty($verify->invoke($this->booking, $pending, '012345')->verified_at);
        $this->db->setQuery("INSERT INTO #__users (id,email,block) VALUES (1,'new@example.invalid',1)")->execute();
        foreach (['select', 'confirm'] as $step) {
            try {
                if ($step === 'select') {
                    $this->booking->select($pending, (object) ['id' => 0], []);
                } else {
                    $this->booking->confirm($pending, (object) ['id' => 0], null);
                }
                self::fail('The guest flow cannot continue with an account email.');
            } catch (DomainException $error) {
                self::assertSame('COM_JEM_GUEST_ACCOUNT_LOGIN', $error->getMessage());
            }
        }
        self::assertNull($this->db->setQuery('SELECT registration_id FROM #__jem_guest_codes')->loadResult());
    }

    /** @return void Once the attempts are exhausted, the original code cannot confirm even with correct digits. */
    public function testFailedAttemptsAreCommitted(): void
    {
        $row = $this->operation(25, 'three');
        (new ReflectionMethod($this->booking, 'issue'))->invoke($this->booking, $row, 20, 200);
        $pending = ['event' => 25, 'email' => 'three@example.invalid', 'operation' => $row->operation_reference];
        foreach (['bad', 'bad', 'bad', 'bad', 'bad', '012345'] as $attempt) {
            try {
                (new ReflectionMethod($this->booking, 'verify'))->invoke($this->booking, $pending, $attempt);
                self::fail('This attempt should be rejected.');
            } catch (DomainException $error) {
                self::assertSame('COM_JEM_GUEST_CODE_INVALID', $error->getMessage());
            }
        }
        $stored = $this->db->setQuery('SELECT * FROM #__jem_guest_codes')->loadObject();
        self::assertSame(5, (int) $stored->otp_attempts);
        self::assertNull($stored->otp_hash);
        self::assertNull($stored->registration_id);
    }
}
