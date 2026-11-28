<?php
/** Regression coverage for the one-use, operation-bound cashier email code. */
use PHPUnit\Framework\TestCase;
require_once dirname(__DIR__, 3) . '/site/classes/deskverification.class.php';
final class DeskVerificationTest extends TestCase
{
    private function operation(): object
    {
        $row = (object) ['operation_reference' => 'OP_TEST_A', 'actor_user_id' => 4, 'event_id' => 8,
            'user_id' => 16, 'email_hash' => hash('sha256', 'buyer@example.test'), 'otp_attempts' => 0,
            'otp_expires' => '2026-11-28 12:05:00', 'verified_at' => null, 'consumed_at' => null];
        $row->otp_hash = JemDeskVerification::digest('123456', $row, 'test-secret');
        return $row;
    }

    public function testSuccessfulCodeIsConsumedAndCannotBeReused(): void
    {
        $row = $this->operation();
        self::assertTrue(JemDeskVerification::verify($row, '123456', 'test-secret', strtotime('2026-11-28 12:00 UTC')));
        self::assertNull($row->otp_hash);
        self::assertSame($row->verified_at, $row->consumed_at);
        self::assertFalse(JemDeskVerification::verify($row, '123456', 'test-secret', strtotime('2026-11-28 12:01 UTC')));
    }

    public function testFiveWrongAttemptsInvalidateEvenTheCorrectCode(): void
    {
        $row = $this->operation(); $now = strtotime('2026-11-28 12:00 UTC');
        for ($i = 1; $i <= 5; ++$i) {
            self::assertFalse(JemDeskVerification::verify($row, '999999', 'test-secret', $now));
            self::assertSame($i, $row->otp_attempts);
        }
        self::assertNull($row->otp_hash);
        self::assertFalse(JemDeskVerification::verify($row, '123456', 'test-secret', $now));
        self::assertNull($row->verified_at);
    }

    public function testAllContextFieldsBindTheCode(): void
    {
        foreach (['operation_reference', 'actor_user_id', 'event_id', 'user_id', 'email_hash'] as $field) {
            $row = $this->operation();
            $row->$field = is_int($row->$field) ? $row->$field + 1 : $row->$field . 'x';
            self::assertFalse(JemDeskVerification::verify($row, '123456', 'test-secret', strtotime('2026-11-28 12:00 UTC')), $field);
        }
    }

    public function testExpiryAndMalformedCodesAreRejected(): void
    {
        foreach (['', '12345', '1234567', '12345x', ['123456']] as $invalid) {
            if (is_array($invalid)) { continue; }
            $row = $this->operation();
            self::assertFalse(JemDeskVerification::verify($row, $invalid, 'test-secret', strtotime('2026-11-28 12:00 UTC')));
            self::assertSame(1, $row->otp_attempts);
        }
        $row = $this->operation();
        self::assertFalse(JemDeskVerification::verify($row, '123456', 'test-secret', strtotime('2026-11-28 12:05 UTC')));
        self::assertNull($row->verified_at);
    }

    public function testMissingOrChangedSecretCannotVerify(): void
    {
        $row = $this->operation();
        self::assertFalse(JemDeskVerification::verify($row, '123456', 'different-secret', strtotime('2026-11-28 12:00 UTC')));
        $this->expectException(RuntimeException::class);
        JemDeskVerification::digest('123456', $row, '');
    }
}
