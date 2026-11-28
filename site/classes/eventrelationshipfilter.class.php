<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

/** Shared list restrictions for programmes and regular/custom-date series. */
final class JemEventRelationshipFilter
{
    /** @return array<string, string> Programme display modes and translation keys. */
    public static function treeOptions(): array
    {
        return array(
            'calendar' => 'COM_JEM_EVENT_TREE_MODE_CALENDAR',
            'parents' => 'COM_JEM_EVENT_TREE_MODE_PARENTS',
            'parents_no_recurrences' => 'COM_JEM_EVENT_TREE_MODE_PARENTS_NO_RECURRENCES',
            'children' => 'COM_JEM_EVENT_TREE_MODE_CHILDREN',
            'all' => 'COM_JEM_EVENT_TREE_MODE_ALL',
        );
    }

    /** @return array<string, string> Series membership modes and translation keys. */
    public static function seriesOptions(): array
    {
        return array(
            'all' => 'COM_JEM_EVENT_SERIES_ALL',
            'roots' => 'COM_JEM_EVENT_SERIES_ROOTS',
            'occurrences' => 'COM_JEM_EVENT_SERIES_OCCURRENCES',
            'standalone' => 'COM_JEM_EVENT_SERIES_STANDALONE',
        );
    }

    /**
     * Reject unknown or structured hierarchy input.
     *
     * @param mixed $value Requested mode.
     * @param string $fallback Client/menu default.
     * @return string An allowed hierarchy mode.
     */
    public static function normaliseTree($value, string $fallback = 'calendar'): string
    {
        $options = self::treeOptions();

        return is_string($value) && isset($options[$value])
            ? $value : (isset($options[$fallback]) ? $fallback : 'calendar');
    }

    /**
     * Reject unknown or structured series input.
     *
     * @param mixed $value Requested mode.
     * @param string $fallback Client/menu default.
     * @return string An allowed series mode.
     */
    public static function normaliseSeries($value, string $fallback = 'all'): string
    {
        $options = self::seriesOptions();

        return is_string($value) && isset($options[$value])
            ? $value : (isset($options[$fallback]) ? $fallback : 'all');
    }

    /**
     * Restrict programme relationships without changing publication, dates or ACL.
     *
     * @param object $query Joomla event query using alias a.
     * @param string $mode Validated hierarchy mode; unknown values use calendar behaviour.
     * @return void
     */
    public static function applyTree($query, string $mode): void
    {
        if ($mode === 'parents' || $mode === 'parents_no_recurrences') {
            $query->where('(a.parent_event_id IS NULL OR a.parent_event_id = 0)');
            if ($mode === 'parents_no_recurrences') {
                // A custom-date child has no recurrence_first_id. Its series root is authoritative.
                $query->where('NOT (' . self::occurrenceCondition() . ')');
            }
        } elseif ($mode === 'children') {
            $query->where('a.parent_event_id > 0');
        } elseif ($mode !== 'all') {
            $query->where('(a.parent_event_id IS NULL OR a.parent_event_id = 0 OR a.show_in_calendar = 1)');
        }
    }

    /**
     * Restrict series membership before counting/pagination, independently of programme membership.
     *
     * @param object $query Joomla event query using alias a.
     * @param mixed $mode Series filter; unsupported values leave the query unrestricted.
     * @return void
     */
    public static function applySeries($query, $mode): void
    {
        $mode = self::normaliseSeries($mode);
        if ($mode === 'all') {
            return;
        }

        if ($mode === 'occurrences') {
            $query->where('(' . self::occurrenceCondition() . ')');
            return;
        }

        // A rule may have been disabled while its existing occurrences still belong to the root.
        $regularRoot = '(COALESCE(a.recurrence_type, 0) > 0 OR EXISTS (SELECT 1'
            . ' FROM #__jem_events AS series_child WHERE series_child.recurrence_first_id = a.id'
            . ' AND COALESCE(series_child.series_id, 0) = 0))';
        $notRegularChild = 'COALESCE(a.recurrence_first_id, 0) = 0';

        if ($mode === 'roots') {
            $query->where('((COALESCE(a.series_id, 0) > 0 AND ' . self::customRootCondition() . ')'
                . ' OR (COALESCE(a.series_id, 0) = 0 AND ' . $notRegularChild . ' AND ' . $regularRoot . '))');
        } else {
            $query->where('COALESCE(a.series_id, 0) = 0 AND ' . $notRegularChild . ' AND NOT ' . $regularRoot);
        }
    }

    /** @return string Fixed SQL identifying the canonical custom-date root, independent of series_order. */
    private static function customRootCondition(): string
    {
        return 'EXISTS (SELECT 1 FROM #__jem_event_series AS event_series'
            . ' WHERE event_series.id = a.series_id AND event_series.root_event_id = a.id)';
    }

    /** @return string Fixed SQL identifying children, including those with inheritance disabled. */
    private static function occurrenceCondition(): string
    {
        return '(COALESCE(a.series_id, 0) > 0 AND NOT ' . self::customRootCondition() . ')'
            . ' OR (COALESCE(a.series_id, 0) = 0 AND COALESCE(a.recurrence_first_id, 0) > 0)';
    }
}
