<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

/**
 * Generates opaque registration and operation references.
 */
final class JemRegistrationIdentity
{
    public const REFERENCE_LENGTH = 29;
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public static function generateRegistrationReference($bytes = null)
    {
        return self::generate('R-', $bytes);
    }

    /**
     * Create a stable locator with uppercase letter/country, UTC year, event ID and final MOD-97 DC.
     * All letters use their ASCII decimal values. This identifier never grants access by itself.
     *
     * @param int $eventId Stored unsigned event ID, padded to at least five decimal digits.
     * @param string $prefix One administrator-selected ASCII letter; R means reservation.
     * @param string $country Two-letter country code; ZZ means no country configured.
     * @return string Candidate with exactly twelve random digits; the writer checks uniqueness.
     */
    public static function generateEventRegistrationReference(int $eventId, string $prefix = 'R', string $country = 'ZZ'): string
    {
        $prefix = strtoupper($prefix);
        $country = strtoupper($country);
        if ($eventId < 1 || $eventId > 4294967295 || !preg_match('/^[A-Z]$/D', $prefix)
            || !preg_match('/^[A-Z]{2}$/D', $country)) {
            throw new InvalidArgumentException('Invalid JEM locator configuration.');
        }
        $body = $prefix . $country . gmdate('y') . str_pad((string) $eventId, 5, '0', STR_PAD_LEFT);
        for ($index = 0; $index < 12; ++$index) {
            $body .= (string) random_int(0, 9);
        }
        $check = 98 - self::remainder(self::decimalCharacters($body) . '00');

        return $body . str_pad((string) $check, 2, '0', STR_PAD_LEFT);
    }

    /**
     * Read the configured letter for newly issued locators without changing existing references.
     * @param object $db Database connection owning the current operation.
     * @return string Uppercase ASCII letter, or R for a missing/invalid setting.
     */
    public static function configuredPrefix(object $db): string
    {
        $prefix = strtoupper((string) $db->setQuery("SELECT value FROM #__jem_config WHERE keyname='registration_reference_prefix'")->loadResult());

        return preg_match('/^[A-Z]$/D', $prefix) ? $prefix : 'R';
    }

    /**
     * Expand uppercase ASCII letters without converting the complete locator to an integer.
     * @param string $value Validated uppercase alphanumeric locator.
     * @return string Decimal characters used by the shared checksum algorithm.
     */
    private static function decimalCharacters(string $value): string
    {
        return preg_replace_callback('/[A-Z]/', static fn (array $match): string => (string) ord($match[0]), $value);
    }

    /** @param string $digits Decimal representation. @return int MOD-97 without integer overflow. */
    private static function remainder(string $digits): int
    {
        $remainder = 0;
        foreach (str_split($digits) as $digit) {
            $remainder = ($remainder * 10 + (int) $digit) % 97;
        }

        return $remainder;
    }

    public static function generateOperationReference($bytes = null)
    {
        return self::generate('O-', $bytes);
    }

    public static function isRegistrationReference($reference)
    {
        if (!is_string($reference)) {
            return false;
        }
        if (preg_match('/^R-[0-9A-HJKMNP-TV-Z]{26}$/D', $reference) === 1) {
            return true; // Already-issued documents remain valid.
        }

        // Keep earlier prerelease locators valid; new documents always include country.
        return (preg_match('/^[A-Z]{3}[0-9]{21,26}$/D', $reference) === 1
                || preg_match('/^[A-Z][0-9]{17,27}$/D', $reference) === 1)
            && self::remainder(self::decimalCharacters($reference)) === 1;
    }

    public static function isOperationReference($reference)
    {
        return is_string($reference)
            && preg_match('/^O-[0-9A-HJKMNP-TV-Z]{26}$/D', $reference) === 1;
    }

    private static function generate($prefix, $bytes = null)
    {
        if ($bytes === null) {
            $bytes = random_bytes(16);
        }

        if (!is_string($bytes) || strlen($bytes) !== 16) {
            throw new InvalidArgumentException('JEM references require exactly 16 bytes.');
        }

        return $prefix . self::encodeBase32($bytes);
    }

    private static function encodeBase32($bytes)
    {
        $buffer = 0;
        $bits = 0;
        $encoded = '';

        foreach (unpack('C*', $bytes) as $byte) {
            $buffer = ($buffer << 8) | $byte;
            $bits += 8;

            while ($bits >= 5) {
                $bits -= 5;
                $encoded .= self::ALPHABET[($buffer >> $bits) & 31];
                $buffer &= $bits === 0 ? 0 : (1 << $bits) - 1;
            }
        }

        if ($bits > 0) {
            $encoded .= self::ALPHABET[($buffer << (5 - $bits)) & 31];
        }

        return $encoded;
    }
}
