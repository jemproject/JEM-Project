<?php
/** @package JEM @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL */
defined('_JEXEC') or die;

/** Allocation preferences use physical positions, never alphabetical or numeric ticket labels. */
final class JemSeatAssignmentPolicy
{
    /**
     * Validate the policy stored in an immutable area drawing.
     * @param mixed $policy Drawing settings. @return array Mode and direction towards the stage/screen.
     */
    public static function normalise(mixed $policy): array
    {
        $policy ??= [];
        if (!is_array($policy)) { throw new InvalidArgumentException('Invalid seat assignment policy'); }
        $mode = $policy['mode'] ?? 'front_left';
        $front = $policy['front'] ?? 0;
        if (!in_array($mode, ['front_left', 'front_right', 'front_center', 'center_center'], true)
            || !is_numeric($front) || !is_finite((float) $front) || (float) $front < 0 || (float) $front >= 360) {
            throw new InvalidArgumentException('Invalid seat assignment policy');
        }
        $centre = $policy['centre'] ?? null;
        if ($centre !== null && (!is_array($centre) || count($centre) !== 2
            || !is_numeric($centre[0] ?? null) || !is_numeric($centre[1] ?? null)
            || !is_finite((float) $centre[0]) || !is_finite((float) $centre[1])
            || min($centre) < 0 || max($centre) > 20000)) {
            throw new InvalidArgumentException('Invalid seat assignment centre');
        }
        $rows = $policy['rows'] ?? 'straight';
        if (!in_array($rows, ['straight', 'concentric'], true) || ($rows === 'concentric' && $centre === null)) {
            throw new InvalidArgumentException('Concentric rows require their physical centre');
        }
        return ['mode' => $mode, 'rows' => $rows, 'front' => (float) $front,
            'centre' => $centre === null ? null : array_map('floatval', $centre)];
    }

    /**
     * Attach deterministic physical preference scores to one area's complete inventory.
     * Row labels identify membership only; their order and seat numbers do not influence priority.
     * @param array $seats Positions in a single area, including unavailable ones for stable geometry.
     * @param array $policy Validated drawing policy. @return array Inventory with assignment scores.
     */
    public static function score(array $seats, array $policy): array
    {
        $policy = self::normalise($policy);
        $angle = deg2rad($policy['front']);
        $rows = [];
        foreach ($seats as $index => &$seat) {
            $x = (float) $seat['position_x']; $y = (float) $seat['position_y'];
            $seat['_depth'] = $policy['rows'] === 'concentric'
                ? hypot($x - $policy['centre'][0], $y - $policy['centre'][1])
                : -$x * sin($angle) + $y * cos($angle);
            $seat['_side'] = $x * cos($angle) + $y * sin($angle);
            $key = (string) ($seat['row_label'] ?? '');
            $key = $key !== '' ? 'row:' . ($seat['zone'] ?? '') . ':' . $key : 'seat:' . $index;
            $seat['_row'] = $key;
            $rows[$key][] = $seat['_depth'];
        }
        unset($seat);
        if (!$seats) { return []; }
        $depths = array_map(static fn (array $values): float => array_sum($values) / count($values), $rows);
        $middleDepth = (min($depths) + max($depths)) / 2;
        $sides = array_column($seats, '_side');
        $middleSide = (min($sides) + max($sides)) / 2;
        if ($policy['centre'] !== null) {
            [$cx, $cy] = $policy['centre'];
            if ($policy['rows'] !== 'concentric') {
                $middleDepth = -$cx * sin($angle) + $cy * cos($angle);
            }
            $middleSide = $cx * cos($angle) + $cy * sin($angle);
        }
        $rowSides = [];
        foreach ($seats as $seat) { $rowSides[$seat['_row']][] = $seat['_side']; }
        $spacing = [];
        foreach ($rowSides as $key => $values) {
            sort($values, SORT_NUMERIC);
            $gaps = [];
            for ($i = 1; $i < count($values); $i++) {
                if ($values[$i] - $values[$i - 1] > .01) { $gaps[] = $values[$i] - $values[$i - 1]; }
            }
            sort($gaps, SORT_NUMERIC);
            $spacing[$key] = $gaps ? $gaps[(int) floor((count($gaps) - 1) / 2)] : 0;
        }
        foreach ($seats as &$seat) {
            // Drawing coordinates are rounded to hundredths; equal circular rows remain tied.
            $depth = $policy['rows'] === 'concentric'
                ? round($depths[$seat['_row']], 1) : $depths[$seat['_row']];
            $side = $seat['_side'];
            $seat['assignment_score'] = [
                round($policy['mode'] === 'center_center' ? abs($depth - $middleDepth) : $depth, 4),
                round(match ($policy['mode']) {
                    'front_left' => $side,
                    'front_right' => -$side,
                    default => abs($side - $middleSide),
                }, 4),
                round($depth, 4), round($side, 4), (int) $seat['id'],
            ];
            $seat['assignment_row'] = $seat['_row'];
            $seat['assignment_side'] = $side;
            $seat['assignment_spacing'] = $spacing[$seat['_row']];
            unset($seat['_depth'], $seat['_side'], $seat['_row']);
        }
        unset($seat);
        return $seats;
    }
}
