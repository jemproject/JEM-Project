<?php
/**
 * @package JEM
 * @copyright (C) 2013-2026 joomlaeventmanager.net
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */
defined('_JEXEC') or die;

/** The requested group fits only if someone explicitly chooses a special position. */
final class JemManualSeatSelectionRequired extends DomainException
{
    /** @param string $area Affected area key. @param int $eventId Occurrence whose plan must be opened. */
    public function __construct(public readonly string $area, public readonly int $eventId = 0)
    {
        parent::__construct('COM_JEM_SEATING_MANUAL_REQUIRED');
    }
}

/** Deterministic seat selection; callers must supply inventory read under the event lock. */
final class JemSeatAllocation
{
    /**
     * Translate exact cancelled positions into retained seats, checking owner and per-area totals.
     * @param array $owned Server-resolved positions belonging to this reservation.
     * @param array $cancelled Raw requested seat IDs.
     * @param array $areaQuantities Authoritative cancellation totals from the existing quantity policy.
     * @return array Sorted retained seat IDs. No database changes are made here.
     */
    public static function retainAfterCancellation(array $owned, array $cancelled, array $areaQuantities): array
    {
        $positions = array_column($owned, 'area', 'id');
        $removed = [];
        $counts = [];
        foreach ($cancelled as $value) {
            $id = self::id($value);
            if (!isset($positions[$id]) || isset($removed[$id])) {
                throw new InvalidArgumentException('COM_JEM_SEATING_INVALID_SELECTION');
            }
            $removed[$id] = true;
            $area = $positions[$id];
            $counts[$area] = ($counts[$area] ?? 0) + 1;
        }
        $expected = array_filter($areaQuantities, static fn ($value): bool => (int) $value > 0);
        $expected = array_map('intval', $expected);
        ksort($expected);
        ksort($counts);
        if ($counts !== $expected) {
            throw new InvalidArgumentException('COM_JEM_SEATING_AREA_QUANTITY');
        }
        $retained = array_map('intval', array_keys(array_diff_key($positions, $removed)));
        sort($retained, SORT_NUMERIC);

        return $retained;
    }

    /**
     * Reconcile a registration with its requested area quantities without moving other guests.
     *
     * Each inventory position contains id, area, disabled, counts_capacity, reserved and owner.
     * The reserved pool is exclusively for reserved invitations. New automatic assignments use standard seats only.
     * Explicit selection is authoritative; an unavailable selection is never silently replaced.
     * Without an explicit selection, existing seats are retained before allocating free positions.
     *
     * @param array $inventory Positions from the event's immutable plan revisions.
     * @param array $quantities Desired positive quantities keyed by capacity area.
     * @param int $registrationId Current owner; zero when creating a reservation.
     * @param bool $reserved Whether this reservation uses the organiser's reserved pool.
     * @param array|null $selection Explicit final seat IDs, or null for automatic assignment.
     * @param bool $allowMove Allow authorised explicit movement of retained places.
     * @param array<int,bool> $preferredOwned Existing seat IDs to prioritise when reducing an area.
     * @return array Sorted IDs to assign; an exception leaves the caller's transaction unchanged.
     */
    public static function choose(
        array $inventory,
        array $quantities,
        int $registrationId,
        bool $reserved = false,
        ?array $selection = null,
        bool $allowMove = false,
        array $preferredOwned = []
    ): array {
        $wanted = [];
        foreach ($quantities as $area => $quantity) {
            if (!is_int($quantity) || $quantity < 0 || !is_string($area) || $area === '') {
                throw new InvalidArgumentException('COM_JEM_SEATING_INVALID_SELECTION');
            }
            if ($quantity > 0) {
                $wanted[$area] = $quantity;
            }
        }
        $positions = [];
        $owned = [];
        foreach ($inventory as $position) {
            $id = self::id($position['id'] ?? null);
            if (isset($positions[$id]) || !is_string($position['area'] ?? null)) {
                throw new InvalidArgumentException('COM_JEM_SEATING_INVALID_INVENTORY');
            }
            $positions[$id] = $position;
            if ($registrationId > 0 && (int) ($position['owner'] ?? 0) === $registrationId) {
                $owned[$position['area']][$id] = $id;
            }
        }
        uasort($positions, static function (array $a, array $b): int {
            // Scores come only from the pinned plan; retained seats and explicit choices still take precedence.
            if (isset($a['assignment_score'], $b['assignment_score']) && $a['area'] === $b['area']) {
                return $a['assignment_score'] <=> $b['assignment_score'];
            }
            return [$a['area'], (int) $a['id']] <=> [$b['area'], (int) $b['id']];
        });
        $chosen = [];
        if ($selection !== null) {
            foreach ($selection as $value) {
                $id = self::id($value);
                if (isset($chosen[$id]) || !isset($positions[$id])) {
                    throw new InvalidArgumentException('COM_JEM_SEATING_INVALID_SELECTION');
                }
                $position = $positions[$id];
                if (!self::available($position, $registrationId, $reserved)) {
                    throw new DomainException('COM_JEM_SEATING_UNAVAILABLE');
                }
                $chosen[$id] = $position['area'];
            }
        } else {
            $manualArea = null;
            foreach ($wanted as $area => $quantity) {
                // Stable identities survive plan labels and registration revisions.
                $existing = $owned[$area] ?? [];
                if ($preferredOwned && count($existing) > $quantity) {
                    $existing = array_intersect_key($existing, $preferredOwned) + $existing;
                }
                foreach ($existing as $id) {
                    if ($quantity === 0) {
                        break;
                    }
                    if (!self::available($positions[$id], $registrationId, $reserved)) {
                        throw new DomainException('COM_JEM_SEATING_EXISTING_UNAVAILABLE');
                    }
                    $chosen[$id] = $area;
                    $quantity--;
                }
                $available = array_filter($positions, static fn (array $position): bool =>
                    $position['area'] === $area && !isset($chosen[(int) $position['id']])
                    && self::available($position, $registrationId, $reserved));
                if (count($available) < $quantity) {
                    throw new DomainException('COM_JEM_SEATING_UNAVAILABLE');
                }
                $standard = array_filter($available, static fn (array $seat): bool =>
                    ($seat['seat_type'] ?? $seat['type'] ?? 'standard') === 'standard' && empty($seat['restricted_view']));
                if (count($standard) < $quantity) {
                    $manualArea ??= $area;
                    continue;
                }
                foreach (self::automatic($standard, $quantity) as $id) {
                    $chosen[$id] = $area;
                }
            }
            if ($manualArea !== null) {
                throw new JemManualSeatSelectionRequired($manualArea);
            }
        }
        $actual = array_count_values($chosen);
        ksort($actual);
        ksort($wanted);
        if ($actual !== $wanted) {
            throw new InvalidArgumentException('COM_JEM_SEATING_AREA_QUANTITY');
        }
        if (!$allowMove) {
            foreach ($owned as $area => $ids) {
                $retained = count(array_intersect($ids, array_keys($chosen)));
                if ($retained < min(count($ids), $wanted[$area] ?? 0)) {
                    throw new DomainException('COM_JEM_SEATING_MOVE_REQUIRES_REVIEW');
                }
            }
        }
        $result = array_keys($chosen);
        sort($result, SORT_NUMERIC);

        return $result;
    }

    /**
     * Prefer a complete adjacent group in one physical row, then one row, then nearby rows.
     * @param array $available Usable positions already ordered by physical preference.
     * @param int $quantity Additional seats needed. @return int[] Chosen position IDs.
     */
    private static function automatic(array $available, int $quantity): array
    {
        if ($quantity < 1) { return []; }
        $rows = [];
        foreach ($available as $id => $seat) {
            if (isset($seat['assignment_row'])) { $rows[$seat['assignment_row']][$id] = $seat; }
        }
        $best = null;
        $bestScore = null;
        foreach ($rows as $row) {
            if (count($row) < $quantity) { continue; }
            uasort($row, static fn (array $a, array $b): int => $a['assignment_side'] <=> $b['assignment_side']);
            $values = array_values($row);
            // Prefix totals make large groups linear after sorting, without copying every candidate block.
            $totals = [0.0];
            $breaks = [0];
            foreach ($values as $index => $seat) {
                $totals[] = $totals[$index] + (float) $seat['assignment_score'][1];
                $gap = $index > 0 && $seat['assignment_side'] - $values[$index - 1]['assignment_side']
                    > max(.01, $seat['assignment_spacing'] * 1.7);
                $breaks[] = $breaks[$index] + (int) $gap;
            }
            for ($start = 0, $last = count($values) - $quantity; $start <= $last; $start++) {
                $end = $start + $quantity;
                if ($breaks[$end] !== $breaks[$start + 1]) { continue; }
                $first = $values[$start];
                $score = [$first['assignment_score'][0], ($totals[$end] - $totals[$start]) / $quantity,
                    $first['assignment_score'][2], (int) $first['id']];
                if ($bestScore === null || $score < $bestScore) {
                    $bestScore = $score;
                    $best = [$values, $start];
                }
            }
        }
        if ($best !== null) {
            return array_map(static fn (array $seat): int => (int) $seat['id'], array_slice($best[0], $best[1], $quantity));
        }
        foreach ($rows as $row) {
            if (count($row) >= $quantity) { return array_slice(array_map('intval', array_keys($row)), 0, $quantity); }
        }
        return array_slice(array_map('intval', array_keys($available)), 0, $quantity);
    }

    /**
     * Parse an exact positive identifier; never truncate malformed CSV/POST values.
     * @param mixed $value Raw identifier.
     * @return int Valid ID.
     */
    private static function id(mixed $value): int
    {
        if ((!is_int($value) && !is_string($value))
            || !preg_match('/^[1-9][0-9]*$/D', (string) $value)
            || filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw new InvalidArgumentException('COM_JEM_SEATING_INVALID_SELECTION');
        }

        return (int) $value;
    }

    /**
     * Check physical usability, ownership and the organiser/general pool boundary.
     * @param array $position Authoritative inventory entry.
     * @param int $registrationId Current reservation, zero for a new one.
     * @param bool $reserved Reserved invitation entitlement.
     * @return bool Whether this reservation may keep or acquire this seat.
     */
    private static function available(array $position, int $registrationId, bool $reserved): bool
    {
        $owner = (int) ($position['owner'] ?? 0);

        return empty($position['disabled']) && !empty($position['counts_capacity'])
            && ($owner === 0 || ($registrationId > 0 && $owner === $registrationId))
            && (bool) ($position['reserved'] ?? false) === $reserved;
    }
}
