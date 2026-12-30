<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once JEM_TEST_ROOT . '/admin/helpers/legalpolicy.php';

final class LegalPolicyTest extends TestCase
{
    public function testManualReviewAndCalendarPeriods(): void
    {
        $start = new DateTimeImmutable('2028-02-28 00:00:00', new DateTimeZone('Europe/Madrid'));
        self::assertNull(JemLegalPolicy::reviewDate($start, 'legal_ip_days', 0));
        self::assertSame('2028-02-29', JemLegalPolicy::reviewDate($start, 'legal_comment_days', 1)->format('Y-m-d'));
        self::assertSame('2030-02-28', JemLegalPolicy::reviewDate($start, 'legal_financial_years', 2)->format('Y-m-d'));
        self::assertSame('2028-02-28', $start->format('Y-m-d'));
    }

    public function testHiddenAndOmittedPeriodsKeepTheirSavedValues(): void
    {
        $saved = ['legal_registration_days' => 60, 'legal_financial_basis' => 'document', 'legal_financial_years' => 5];
        $data = ['legal_ip_days' => '', 'legal_financial_years' => '0', 'legal_financial_basis' => 'last_entry'];
        JemLegalPolicy::normalise($data, false);
        self::assertSame(['legal_ip_days' => 0] + $saved, $data + $saved);
        $data = ['legal_financial_years' => '10', 'legal_review_action' => 'anonymise'];
        JemLegalPolicy::normalise($data, true);
        self::assertSame(10, $data['legal_financial_years']);
    }

    public function testPeriodsRequireWholeNumbersAndValidRanges(): void
    {
        foreach (['1.5', '1e3', '-1', '36501', ['5'], null] as $invalid) {
            $data = ['legal_attendee_days' => $invalid];
            try {
                JemLegalPolicy::normalise($data, true);
                self::fail('Invalid review period accepted');
            } catch (InvalidArgumentException $exception) {
                self::assertSame('COM_JEM_LEGAL_PERIOD_INVALID', $exception->getMessage());
            }
        }
    }
}
