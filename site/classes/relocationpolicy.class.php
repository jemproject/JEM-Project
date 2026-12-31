<?php
/** @package JEM @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL */
defined('_JEXEC') or die;

require_once __DIR__ . '/ticketpolicy.class.php';
require_once __DIR__ . '/money.class.php';
require_once __DIR__ . '/taxpolicy.class.php';
require_once __DIR__ . '/taxcalculation.class.php';
require_once __DIR__ . '/taxcalculator.class.php';

/** Exact, transport-independent financial decisions for an administrative relocation. */
final class JemRelocationPolicy
{
    /**
     * Round amount * weight / total without floating point or an overflowing product.
     * @param int $amount Non-negative minor units.
     * @param int $weight Selected share.
     * @param int $total Sum of shares.
     * @return int Rounded share, with halves rounded upwards.
     */
    public static function share(int $amount, int $weight, int $total): int
    {
        if ($amount < 0 || $weight < 0 || $total < 1 || $weight > $total || $total > intdiv(PHP_INT_MAX, 2)) {
            throw new DomainException('COM_JEM_RELOCATION_AMOUNT_INVALID');
        }
        $whole = intdiv($amount, $total) * $weight;
        $factor = $amount % $total;
        $quotient = $remainder = 0;
        foreach (str_split(decbin($weight)) as $bit) {
            $quotient *= 2;
            $remainder *= 2;
            if ($remainder >= $total) {
                $remainder -= $total;
                ++$quotient;
            }
            if ($bit === '1') {
                $remainder += $factor;
                if ($remainder >= $total) {
                    $remainder -= $total;
                    ++$quotient;
                }
            }
        }
        return $whole + $quotient + ($remainder >= $total - $remainder ? 1 : 0);
    }

    /**
     * Carry forward only the share belonging to retained admissions in each tax group.
     * Use the original basis on every revision to avoid cumulative rounding. An increase
     * in quantity never extends an earlier promotion or agreement to the extra tickets.
     *
     * @param object[] $items Previous commercial revision.
     * @param int[] $quantities New admission quantities by event price ID.
     * @return object[] Retained adjustments keyed by the previous item index.
     */
    public static function remainingAdjustments(array $items, array $quantities): array
    {
        $adjustments = [];
        foreach ($items as $index => $item) {
            if ($item->line_kind !== 'relocation_adjustment') {
                continue;
            }
            $basis = empty($item->condition_snapshot)
                ? self::adjustmentBasis($item, $items)
                : json_decode($item->condition_snapshot, true, 512, JSON_THROW_ON_ERROR);
            if (($basis['schema'] ?? '') !== 'jem-relocation/v1' || empty($basis['covered'])) {
                throw new DomainException('COM_JEM_RELOCATION_AMOUNT_INVALID');
            }
            $retained = 0;
            foreach ($items as $line) {
                if ($line->line_kind !== 'admission') {
                    continue;
                }
                $price = (int) $line->event_price_id;
                $covered = min($basis['covered'][$price] ?? 0, (int) ($quantities[$price] ?? 0));
                if (!$covered) {
                    unset($basis['covered'][$price]);
                    continue;
                }
                $basis['covered'][$price] = $covered;
                // Tax-exclusive prices round at line level. Recalculate the retained
                // gross from the same locked unit price used by the order writer.
                if ($basis['by_quantity']) {
                    $retained += $covered;
                } else {
                    $includesTax = !empty($line->price_includes_tax);
                    $retained += JemTaxCalculator::calculate(
                        JemMoney::fromDecimal($includesTax ? $line->unit_gross : $line->unit_net, $item->currency),
                        new JemTaxPolicy($line->tax_type, $line->tax_rate, $includesTax),
                        $covered
                    )->lineGross->minorUnits();
                }
            }
            $amount = self::share(abs($basis['gross']), $retained, $basis['weight']);
            if ($amount > 0) {
                $line = self::adjustmentLine($item, $basis['gross'] < 0 ? -$amount : $amount);
                $line->condition_snapshot = json_encode($basis, JSON_THROW_ON_ERROR);
                $adjustments[$index] = $line;
            }
        }
        return $adjustments;
    }

    /** Capture the destination lines on the first revision, including pre-existing orders. */
    private static function adjustmentBasis(object $item, array $items): array
    {
        $covered = [];
        $gross = 0;
        foreach ($items as $line) {
            if ($line->line_kind !== 'admission' || $line->tax_type !== $item->tax_type
                || $line->tax_rate !== $item->tax_rate) {
                continue;
            }
            $price = (int) $line->event_price_id;
            if ($price < 1 || isset($covered[$price]) || (int) $line->quantity < 1) {
                throw new DomainException('COM_JEM_RELOCATION_AMOUNT_INVALID');
            }
            $covered[$price] = (int) $line->quantity;
            $gross += JemTicketPolicy::cents($line->line_gross);
        }
        return [
            'schema' => 'jem-relocation/v1',
            'gross' => JemMoney::fromDecimal($item->line_gross, $item->currency)->minorUnits(),
            // A no-refund agreement can also cover a move to complimentary tickets.
            'by_quantity' => $gross === 0,
            'weight' => $gross ?: array_sum($covered),
            'covered' => $covered,
        ];
    }

    /** Split the signed gross amount once, using the destination's original tax terms. */
    public static function adjustmentLine(object $item, int $gross): object
    {
        $line = clone $item;
        $calculation = JemTaxCalculator::calculate(
            JemMoney::fromMinorUnits(abs($gross), $line->currency),
            new JemTaxPolicy($line->tax_type, $line->tax_rate, true),
            1
        );
        foreach (['net', 'tax', 'gross'] as $part) {
            $value = $calculation->{'line' . ucfirst($part)}->minorUnits();
            $amount = JemMoney::fromMinorUnits($gross < 0 ? -$value : $value, $line->currency);
            $line->{'unit_' . $part} = $line->{'line_' . $part} = $amount->decimal();
        }
        return $line;
    }

    /**
     * Resolve only this change's supplement/refund; never manufacture a payment.
     * @param int $old Previous payable total in cents.
     * @param int $new Revised quoted total in cents.
     * @param int $paid Actual collected amount.
     * @param string $choice Requested adjustment resolution.
     * @param bool $accepted Recorded holder acceptance of a no-refund agreement.
     * @return array Reviewed totals and adjustment in integer cents.
     */
    public static function resolve(int $old, int $new, int $paid, string $choice, bool $accepted): array
    {
        if (min($old, $new, $paid) < 0) {
            throw new DomainException('COM_JEM_RELOCATION_AMOUNT_INVALID');
        }
        $difference = $new - $old;
        $adjustment = 0;
        if (in_array($choice, ['promotion', 'consolidation_supplement'], true)) {
            if ($difference <= 0) {
                throw new DomainException('COM_JEM_RELOCATION_CHOICE_INVALID');
            }
            $adjustment = -$difference;
        } elseif (in_array($choice, ['agreement', 'consolidation_refund'], true)) {
            // Only money already collected can be retained. Never retain an unpaid debt.
            if ($difference >= 0 || $paid <= $new || $paid > $old || !$accepted) {
                throw new DomainException('COM_JEM_RELOCATION_ACCEPT_REQUIRED');
            }
            $adjustment = $paid - $new;
        } elseif ($choice !== 'standard') {
            throw new DomainException('COM_JEM_RELOCATION_CHOICE_INVALID');
        }
        $total = $new + $adjustment;
        return ['old' => $old, 'quoted' => $new, 'difference' => $difference,
            'adjustment' => $adjustment, 'total' => $total, 'paid' => $paid,
            'due' => max(0, $total - $paid), 'refund' => max(0, $paid - $total),
            'choice' => $choice, 'accepted' => $accepted];
    }
}
