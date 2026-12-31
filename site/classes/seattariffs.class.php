<?php
/** @package JEM @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL */
defined('_JEXEC') or die;

/** Associate exact seats with immutable admission lines, independently of the purchaser's identity. */
final class JemSeatTariffs
{
    /** @param mixed $value Posted JSON. @return array<int,int> Exact seat-to-price identifiers. */
    public static function parse(mixed $value): array
    {
        if (!is_string($value) || strlen($value) > 400000) {
            throw new InvalidArgumentException('COM_JEM_ORDER_SEAT_TARIFF_INVALID');
        }
        $input = json_decode($value, true, 4, JSON_THROW_ON_ERROR);
        if (!is_array($input) || count($input) > 20000) {
            throw new InvalidArgumentException('COM_JEM_ORDER_SEAT_TARIFF_INVALID');
        }
        $result = [];
        foreach ($input as $seat => $price) {
            foreach ([$seat, $price] as $id) {
                if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]*$/D', (string) $id)
                    || filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
                    throw new InvalidArgumentException('COM_JEM_ORDER_SEAT_TARIFF_INVALID');
                }
            }
            $result[(int) $seat] = (int) $price;
        }
        return $result;
    }

    /** @param object $db Joomla connection. @param int $eventId Owning event. @return array<int,string> Pool-to-area keys. */
    public static function areas(object $db, int $eventId): array
    {
        $result = [];
        foreach ($db->setQuery('SELECT id,venue_capacity_area_id,venue_layout_id FROM #__jem_capacity_pools WHERE event_id=' . $eventId)->loadAssocList() as $row) {
            $result[(int) $row['id']] = (int) $row['venue_capacity_area_id'] > 0
                ? 'area:' . (int) $row['venue_capacity_area_id'] : 'layout:' . (int) $row['venue_layout_id'];
        }
        return $result;
    }

    /**
     * Bind the authoritative seat decision to quoted or retained commercial lines.
     * Existing assignments survive partial cancellations; new positions follow their reviewed tariff.
     * @param array $items Immutable admission lines. @param array $seats Validated seat audit rows.
     * @param array $areas Authoritative event pool areas. @param array|null $requested Exact reviewed selection, or automatic.
     * @return array Cloned lines containing seat_ids in their existing condition snapshot.
     */
    public static function bind(array $items, array $seats, array $areas, ?array $requested = null): array
    {
        $positions = array_column($seats, null, 'id');
        $lines = []; $byPrice = []; $assigned = []; $used = [];
        foreach ($items as $offset => $item) {
            $lines[$offset] = clone (object) $item;
            if (($item->line_kind ?? '') !== 'admission') { continue; }
            $price = (int) ($item->event_price_id ?? 0);
            if ($price < 1 || isset($byPrice[$price]) || !isset($areas[(int) $item->capacity_pool_id])) {
                throw new InvalidArgumentException('COM_JEM_ORDER_SEAT_TARIFF_INVALID');
            }
            $byPrice[$price] = $offset; $assigned[$offset] = [];
        }
        if ($requested !== null) {
            $keys = array_map('intval', array_keys($requested)); $expected = array_map('intval', array_keys($positions));
            sort($keys); sort($expected);
            if ($keys !== $expected) { throw new InvalidArgumentException('COM_JEM_ORDER_SEAT_TARIFF_INVALID'); }
            foreach ($requested as $seat => $price) {
                $offset = $byPrice[(int) $price] ?? null;
                if ($offset === null || $positions[$seat]['area'] !== $areas[(int) $lines[$offset]->capacity_pool_id]) {
                    throw new InvalidArgumentException('COM_JEM_ORDER_SEAT_TARIFF_INVALID');
                }
                $assigned[$offset][] = (int) $seat; $used[(int) $seat] = true;
            }
        } else {
            foreach ($assigned as $offset => $_) {
                $conditions = json_decode((string) ($lines[$offset]->condition_snapshot ?? ''), true) ?: [];
                // A revised quote may reduce a tariff. Filter out moved seats before limiting
                // old assignments. A stored cancellation snapshot still requires an exact match.
                $previous = $lines[$offset]->previous_seat_ids ?? [];
                foreach ($conditions['seat_ids'] ?? $previous as $id) {
                    if (!isset($positions[$id])) { continue; }
                    if (isset($used[$id]) || $positions[$id]['area'] !== $areas[(int) $lines[$offset]->capacity_pool_id]) {
                        throw new InvalidArgumentException('COM_JEM_ORDER_SEAT_TARIFF_INVALID');
                    }
                    if (!isset($conditions['seat_ids']) && count($assigned[$offset]) >= (int) $lines[$offset]->quantity) {
                        break;
                    }
                    $assigned[$offset][] = (int) $id; $used[(int) $id] = true;
                }
            }
            foreach ($assigned as $offset => &$ids) {
                $needed = (int) $lines[$offset]->quantity - count($ids);
                foreach ($positions as $id => $seat) {
                    if ($needed < 1) { break; }
                    if (!isset($used[$id]) && $seat['area'] === $areas[(int) $lines[$offset]->capacity_pool_id]) {
                        $ids[] = (int) $id; $used[$id] = true; $needed--;
                    }
                }
            }
            unset($ids);
        }
        foreach ($assigned as $offset => $ids) {
            if (count($ids) !== (int) $lines[$offset]->quantity) {
                throw new InvalidArgumentException('COM_JEM_ORDER_SEAT_TARIFF_INVALID');
            }
            sort($ids);
            $conditions = json_decode((string) ($lines[$offset]->condition_snapshot ?? ''), true) ?: [];
            if (!empty($conditions['conditions']['restricted_view_only'])) {
                foreach ($ids as $id) {
                    if (empty($positions[$id]['restricted_view'])) {
                        throw new InvalidArgumentException('COM_JEM_ORDER_SEAT_TARIFF_INVALID');
                    }
                }
            }
            $conditions['seat_ids'] = $ids;
            unset($lines[$offset]->previous_seat_ids);
            $lines[$offset]->condition_snapshot = json_encode($conditions, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        if (count($used) !== count($positions)) { throw new InvalidArgumentException('COM_JEM_ORDER_SEAT_TARIFF_INVALID'); }
        return $lines;
    }

    /** @param array $items Stored commercial lines. @return array<int,int> Seat IDs mapped to event price IDs. */
    public static function mapping(array $items): array
    {
        $result = [];
        foreach ($items as $item) {
            if (($item->line_kind ?? '') !== 'admission') { continue; }
            $conditions = json_decode((string) ($item->condition_snapshot ?? ''), true) ?: [];
            foreach ($conditions['seat_ids'] ?? [] as $id) { $result[(int) $id] = (int) $item->event_price_id; }
        }
        return $result;
    }

    /**
     * Derive cancelled line quantities from the stored per-seat prices, never the posted tariff counts.
     * @param array $items Current commercial snapshot. @param array $ids Selected owned seats.
     * @return array|null Line quantities, or null for a legacy snapshot with no seat bindings.
     */
    public static function cancellation(array $items, array $ids): ?array
    {
        $bySeat = []; $counts = [];
        foreach ($items as $item) {
            $conditions = json_decode((string) ($item->condition_snapshot ?? ''), true) ?: [];
            foreach ($conditions['seat_ids'] ?? [] as $id) { $bySeat[(int) $id] = (int) $item->line_number; }
        }
        if (!$bySeat) { return null; }
        $seen = [];
        foreach ($ids as $raw) {
            if ((!is_int($raw) && !is_string($raw)) || !preg_match('/^[1-9][0-9]*$/D', (string) $raw)
                || !isset($bySeat[(int) $raw]) || isset($seen[(int) $raw])) {
                throw new InvalidArgumentException('COM_JEM_ORDER_SEAT_TARIFF_INVALID');
            }
            $id = (int) $raw; $seen[$id] = true; $line = $bySeat[$id];
            $counts[$line] = ($counts[$line] ?? 0) + 1;
        }
        return $counts;
    }
}
