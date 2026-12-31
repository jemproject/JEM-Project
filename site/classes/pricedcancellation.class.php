<?php
/**
 * @package JEM
 * @copyright (C) 2013-2026 joomlaeventmanager.net
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */
defined('_JEXEC') or die;

require_once __DIR__ . '/registrationquantity.class.php';
require_once __DIR__ . '/money.class.php';
require_once __DIR__ . '/taxpolicy.class.php';
require_once __DIR__ . '/taxcalculation.class.php';
require_once __DIR__ . '/taxcalculator.class.php';
require_once __DIR__ . '/relocationpolicy.class.php';

/** Reduce immutable admission lines without buying again at today's prices. */
final class JemPricedCancellation
{
    /**
     * Attach physical areas to the stored admission lines for an owned reservation.
     *
     * @param object $db Database connection used by the registration writer.
     * @param object $registration Authorised current registration.
     * @return array Stored commercial lines, with an internal cancellation area key.
     */
    public static function items(object $db, object $registration): array
    {
        $service = new JemRegistrationService($db);
        $items = $service->commercialItems((int) $registration->id, (int) $registration->revision);
        $capacity = $service->capacityOptions((int) $registration->event, (int) $registration->id);
        $pools = [];
        if ($capacity->current) {
            $pools = $db->setQuery('SELECT id, venue_capacity_area_id, venue_layout_id FROM #__jem_capacity_pools'
                . ' WHERE event_id=' . (int) $registration->event)->loadObjectList('id');
        }
        foreach ($items as $item) {
            $pool = $pools[(int) $item->capacity_pool_id] ?? null;
            $item->cancellation_area = $pool
                ? ((int) $pool->venue_capacity_area_id > 0 ? 'area:' . (int) $pool->venue_capacity_area_id
                    : 'layout:' . (int) $pool->venue_layout_id)
                : (count($capacity->current) === 1 ? (string) array_key_first($capacity->current) : '');
        }
        return $items;
    }

    /**
     * Calculate a partial reduction using saved prices, taxes and selected ticket quantities.
     *
     * @param object $registration Authoritative registration and monetary totals.
     * @param array $items Current immutable commercial lines with cancellation_area keys.
     * @param int $quantity Total admissions to cancel, strictly below the current total.
     * @param array $requested Quantities keyed by stored line number; empty permits unambiguous inference.
     * @param array $requestedAreas Explicit area reductions, also supplied by selected numbered seats.
     * @param array $currentAreas Stored capacity quantities to validate physical/commercial consistency.
     * @return array Revised lines, monetary fields, area reductions and human-readable ticket quantities.
     * @throws InvalidArgumentException When selection, amounts or stored allocations are inconsistent.
     */
    public static function reduce(
        object $registration,
        array $items,
        int $quantity,
        array $requested,
        array $requestedAreas,
        array $currentAreas
    ): array {
        if ($quantity < 1 || $quantity > (int) $registration->places) {
            throw new InvalidArgumentException('COM_JEM_CANCELLATION_QUANTITY_INVALID');
        }
        $admissions = $byArea = $storedAreas = [];
        foreach ($items as $item) {
            if ($item->line_kind !== 'admission') {
                continue;
            }
            $number = (int) $item->line_number;
            if ($number < 1 || isset($admissions[$number]) || (int) $item->quantity < 1) {
                throw new InvalidArgumentException('COM_JEM_PRICED_CANCELLATION_REVIEW');
            }
            $admissions[$number] = $item;
            $area = (string) ($item->cancellation_area ?? '');
            $byArea[$area][] = $number;
            $storedAreas[$area] = ($storedAreas[$area] ?? 0) + (int) $item->quantity;
        }
        if (array_sum($storedAreas) !== (int) $registration->places) {
            throw new InvalidArgumentException('COM_JEM_PRICED_CANCELLATION_REVIEW');
        }
        if ($currentAreas) {
            $positive = array_filter(array_map('intval', $currentAreas));
            ksort($positive);
            ksort($storedAreas);
            if ($storedAreas !== $positive) {
                throw new InvalidArgumentException('COM_JEM_PRICED_CANCELLATION_REVIEW');
            }
        }
        if (!$requested) {
            if (count($admissions) === 1) {
                $requested[array_key_first($admissions)] = $quantity;
            } else {
                foreach ($requestedAreas as $area => $value) {
                    $value = JemRegistrationQuantity::parseOptional($value);
                    if ($value === 0) {
                        continue;
                    }
                    if (count($byArea[$area] ?? []) !== 1) {
                        throw new InvalidArgumentException('COM_JEM_PRICED_CANCELLATION_CHOOSE');
                    }
                    $requested[$byArea[$area][0]] = $value;
                }
            }
        }
        $cancelledAreas = $cancelled = $labels = [];
        foreach ($requested as $number => $value) {
            $number = JemRegistrationQuantity::parse($number);
            $value = JemRegistrationQuantity::parseOptional($value);
            if (!isset($admissions[$number]) || $value > (int) $admissions[$number]->quantity) {
                throw new InvalidArgumentException('COM_JEM_PRICED_CANCELLATION_CHOOSE');
            }
            $cancelled[$number] = $value;
            if ($value > 0) {
                $area = (string) ($admissions[$number]->cancellation_area ?? '');
                if ($currentAreas) {
                    $cancelledAreas[$area] = ($cancelledAreas[$area] ?? 0) + $value;
                }
                $labels[] = (string) $admissions[$number]->item_name . ': ' . $value;
            }
        }
        if (array_sum($cancelled) !== $quantity) {
            throw new InvalidArgumentException('COM_JEM_PRICED_CANCELLATION_CHOOSE');
        }
        if ($requestedAreas) {
            $positive = array_filter(array_map([JemRegistrationQuantity::class, 'parseOptional'], $requestedAreas));
            ksort($positive);
            ksort($cancelledAreas);
            if ($positive !== $cancelledAreas) {
                throw new InvalidArgumentException('COM_JEM_CANCELLATION_AREAS_INVALID');
            }
        }
        if ($quantity === (int) $registration->places) {
            return ['lines' => $items, 'fields' => [], 'cancelledAreas' => $cancelledAreas, 'labels' => $labels];
        }
        $currency = (string) $registration->currency;
        $fields = ['subtotal_net' => 'line_net', 'tax_total' => 'line_tax', 'grand_total' => 'line_gross'];
        $totals = [];
        foreach ($fields as $field => $lineField) {
            $totals[$field] = JemMoney::fromDecimal((string) $registration->$field, $currency);
        }
        $quantities = [];
        foreach ($admissions as $number => $admission) {
            $quantities[(int) ($admission->event_price_id ?? 0)] = (int) $admission->quantity - ($cancelled[$number] ?? 0);
        }
        $adjustments = JemRelocationPolicy::remainingAdjustments($items, $quantities);
        $lines = [];
        foreach ($items as $index => $source) {
            $line = clone $source;
            $removed = $line->line_kind === 'admission' ? ($cancelled[(int) $line->line_number] ?? 0) : 0;
            if ($line->line_kind === 'management_fee') {
                $feePolicy = json_decode((string) $line->condition_snapshot, true, 512, JSON_THROW_ON_ERROR);
                // An unpaid release removes the fee. Only fees already paid can be retained.
                $paid = in_array($registration->payment_state ?? '', ['paid', 'refund_pending'], true);
                if (!$paid || !empty($feePolicy['refundable'])) {
                    $removed = min($quantity, (int) $line->quantity);
                }
            }
            if ($removed > 0) {
                $line->quantity = (int) $line->quantity - $removed;
                $storedConditions = json_decode((string) ($line->condition_snapshot ?? ''), true);
                $conditions = $storedConditions['conditions'] ?? $storedConditions ?? [];
                if ($line->quantity > 0 && $line->quantity < max(1, (int) ($conditions['min_quantity'] ?? 1))) {
                    throw new InvalidArgumentException('COM_JEM_PRICED_CANCELLATION_REVIEW');
                }
                $calculation = $line->quantity > 0 ? JemTaxCalculator::calculate(
                    JemMoney::fromDecimal((string) (!empty($line->price_includes_tax) ? $line->unit_gross : $line->unit_net), $currency),
                    new JemTaxPolicy((string) $line->tax_type, (string) $line->tax_rate, !empty($line->price_includes_tax)),
                    $line->quantity
                ) : null;
                foreach (['line_net' => 'lineNet', 'line_tax' => 'lineTax', 'line_gross' => 'lineGross'] as $field => $property) {
                    $line->$field = $calculation ? $calculation->$property->decimal() : '0.00';
                }
            }
            if ($source->line_kind === 'relocation_adjustment') {
                $line = $adjustments[$index] ?? null;
            }
            if ($removed > 0 || $source->line_kind === 'relocation_adjustment') {
                foreach ($fields as $field => $lineField) {
                    $totals[$field] = $totals[$field]
                        ->minus(JemMoney::fromDecimal((string) $source->$lineField, $currency))
                        ->plus(JemMoney::fromDecimal($line->$lineField ?? '0.00', $currency));
                }
            }
            if (!$line) {
                continue;
            }
            if ($line->line_kind === 'management_fee') {
                foreach (['net', 'tax', 'gross'] as $part) {
                    $totals['management_fee_' . $part] = JemMoney::fromDecimal($line->{'line_' . $part}, $currency);
                }
            }
            if ((int) $line->quantity > 0) {
                $lines[] = $line;
            }
        }
        $values = [];
        foreach ($totals as $field => $money) {
            if ($money->minorUnits() < 0) {
                throw new InvalidArgumentException('COM_JEM_PRICED_CANCELLATION_REVIEW');
            }
            $values[$field] = $money->decimal();
        }
        return ['lines' => $lines, 'fields' => $values, 'cancelledAreas' => $cancelledAreas, 'labels' => $labels];
    }
}
