<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once JEM_TEST_ROOT . '/site/classes/registrationidentity.class.php';

/** Check complete locators independently, including transcription mistakes and old documents. */
final class EventRegistrationLocatorTest extends TestCase
{
    /** @return void Prefix, year and event identify context without replacing random digits. */
    public function testWholeLocatorUsesUppercaseAsciiAndFinalCheckDigits(): void
    {
        $reference = JemRegistrationIdentity::generateEventRegistrationReference(2858, 'r', 'es');
        self::assertSame(24, strlen($reference));
        self::assertStringStartsWith('RES' . gmdate('y') . '02858', $reference);
        self::assertMatchesRegularExpression('/^RES[0-9]{21}$/D', $reference);
        $remainder = 0;
        foreach (str_split('826983' . substr($reference, 3)) as $digit) {
            $remainder = ($remainder * 10 + (int) $digit) % 97;
        }
        self::assertSame(1, $remainder);
        self::assertTrue(JemRegistrationIdentity::isRegistrationReference($reference));
    }

    /** @return void Every one-character typo, including the identifying letter and DC, is rejected. */
    public function testSingleCharacterErrorsAndAdjacentTranspositionsAreRejected(): void
    {
        $reference = JemRegistrationIdentity::generateEventRegistrationReference(2858, 'R', 'ES');
        for ($index = 0; $index < strlen($reference); ++$index) {
            foreach (str_split($index < 3 ? 'ABCDEFGHIJKLMNOPQRSTUVWXYZ' : '0123456789') as $character) {
                if ($character !== $reference[$index]) {
                    $changed = $reference;
                    $changed[$index] = $character;
                    self::assertFalse(JemRegistrationIdentity::isRegistrationReference($changed));
                }
            }
            if ($index > 0 && $reference[$index] !== $reference[$index - 1]) {
                $changed = $reference;
                $changed[$index] = $reference[$index - 1];
                $changed[$index - 1] = $reference[$index];
                self::assertFalse(JemRegistrationIdentity::isRegistrationReference($changed));
            }
        }
    }

    /** @return void Twelve random digits are retained even for the largest event ID. */
    public function testLengthFloorAndLegacyCompatibility(): void
    {
        foreach ([1, 2858, 99999, 100000, 4294967295] as $id) {
            $reference = JemRegistrationIdentity::generateEventRegistrationReference($id, 'A', 'DE');
            self::assertSame(19 + max(5, strlen((string) $id)), strlen($reference));
            self::assertStringStartsWith('ADE' . gmdate('y') . str_pad((string) $id, 5, '0', STR_PAD_LEFT), $reference);
            self::assertLessThanOrEqual(29, strlen($reference));
            self::assertTrue(JemRegistrationIdentity::isRegistrationReference($reference));
        }
        self::assertTrue(JemRegistrationIdentity::isRegistrationReference('R-' . str_repeat('0', 26)));
        self::assertFalse(JemRegistrationIdentity::isRegistrationReference('O-' . str_repeat('0', 26)));
        self::assertFalse(JemRegistrationIdentity::isRegistrationReference('J26 2858'));
        // Construct a previously-issued one-letter prerelease locator independently.
        $payload = 'J2602858123456789012';
        $remainder = 0;
        foreach (str_split('74' . substr($payload, 1) . '00') as $digit) {
            $remainder = ($remainder * 10 + (int) $digit) % 97;
        }
        self::assertTrue(JemRegistrationIdentity::isRegistrationReference($payload . sprintf('%02d', 98 - $remainder)));
    }

    /** @return void Independently generated locators are not derived deterministically from event IDs. */
    public function testSameEventProducesDifferentCandidates(): void
    {
        $references = [];
        for ($i = 0; $i < 100; ++$i) {
            $references[] = JemRegistrationIdentity::generateEventRegistrationReference(2858);
        }
        self::assertCount(100, array_unique($references));
    }
}
