<?php
/**
 * @package    JEM
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

/** Settings for manual retention reviews. A review date never authorises deletion. */
final class JemLegalPolicy
{
    public const DAYS = [
        'legal_ip_days',
        'legal_comment_days',
        'legal_registration_days',
        'legal_attendee_days',
    ];

    public const FINANCIAL = ['legal_financial_years', 'legal_financial_basis'];

    /**
     * Validate before binding. Omitted settings keep their stored values, including
     * when the operator changes profiles or submits an older Settings form.
     */
    public static function normalise(array &$data, bool $ticketing): void
    {
        if (!$ticketing) {
            foreach (self::FINANCIAL as $key) {
                unset($data[$key]);
            }
        }

        foreach (array_merge(self::DAYS, ['legal_financial_years']) as $key) {
            if (!array_key_exists($key, $data)) {
                continue;
            }

            $value = $data[$key];
            $max = $key === 'legal_financial_years' ? 100 : 36500;
            if ($value === '') {
                $value = 0;
            }
            if ((!is_string($value) && !is_int($value)) || !ctype_digit((string) $value) || (int) $value > $max) {
                throw new InvalidArgumentException('COM_JEM_LEGAL_PERIOD_INVALID');
            }
            $data[$key] = (int) $value;
        }

        foreach ([
            'legal_review_action' => ['review', 'anonymise', 'erase'],
            'legal_financial_basis' => ['last_entry', 'year_end', 'document'],
        ] as $key => $allowed) {
            if (array_key_exists($key, $data) && !in_array($data[$key], $allowed, true)) {
                throw new InvalidArgumentException('COM_JEM_LEGAL_POLICY_INVALID');
            }
        }

        // The Joomla options rule also checks the code against the full JEM country list.
        if (array_key_exists('legal_country', $data)
            && (!is_string($data['legal_country']) || !preg_match('/^(?:[A-Z]{2})?$/D', $data['legal_country']))) {
            throw new InvalidArgumentException('COM_JEM_LEGAL_POLICY_INVALID');
        }
    }

    /** Show when a record with the specified reference date would be due for review. */
    public static function reviewDate(DateTimeImmutable $reference, string $key, int $period): ?DateTimeImmutable
    {
        if ($period <= 0) {
            return null;
        }
        if (in_array($key, self::DAYS, true) && $period <= 36500) {
            return $reference->modify('+' . $period . ' days');
        }
        if ($key === 'legal_financial_years' && $period <= 100) {
            return $reference->modify('+' . $period . ' years');
        }

        return null;
    }
}
