<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;

require_once __DIR__ . '/eventrelationshipfilter.class.php';

/**
 * Normalises Events List menu layouts, metadata, dates and ordering.
 */
final class JemEventslistMenuPolicy
{
    /**
     * Only files in dedicated layout directories are eligible. Later overrides win.
     */
    public static function layoutFiles(array $templates): array
    {
        $base = __DIR__ . '/../layouts/eventslist';
        $files = [];
        foreach (['table', 'rows', 'cards', 'agenda'] as $name) {
            $files[$name] = $base . '/' . $name . '.php';
        }

        $directories = [$base];
        foreach ($templates as $template) {
            $directories[] = $template . '/html/layouts/com_jem/eventslist';
        }

        foreach ($directories as $directory) {
            foreach (glob($directory . '/*.php') ?: [] as $file) {
                $name = basename($file, '.php');
                if (preg_match('/^[a-z][a-z0-9_-]*$/D', $name) && is_file($file)) {
                    $files[$name] = $file;
                }
            }
        }

        return $files;
    }

    public static function layoutLabel(string $mode): string
    {
        $key = 'COM_JEM_EVENTSLIST_' . strtoupper(str_replace('-', '_', $mode));
        $label = Text::_($key);

        return $label === $key ? ucwords(str_replace(['-', '_'], ' ', $mode)) : $label;
    }

    /**
     * Leave existing menus and alternative Joomla layouts untouched.
     */
    public static function presentation(object $params, string $layout, ?array $templates = null): array
    {
        $modes = $params->get('eventlist_modes', []);
        if ($layout !== 'default' || !$modes) {
            return [];
        }

        if ($templates === null) {
            $style = Factory::getApplication()->getTemplate(true);
            $templates = [];
            foreach ([$style->parent ?? '', $style->template] as $name) {
                if ($name !== '') {
                    $templates[] = JPATH_SITE . '/templates/' . $name;
                }
            }
        }

        $modes = is_string($modes) ? explode(',', $modes) : (array) $modes;
        $files = self::layoutFiles($templates);
        $files = array_filter($files, static fn ($key) => in_array($key, $modes, true), ARRAY_FILTER_USE_KEY);
        if (!$files) {
            return [];
        }

        $allowed = array_keys($files);
        $default = $params->get('eventlist_display', '');
        if (!in_array($default, $allowed, true)) {
            $default = $allowed[0];
        }

        $columns = $params->get('eventlist_columns', 'auto');
        $ratio = $params->get('eventlist_ratio', 'wide');

        return [
            'default' => $default,
            'modes' => $allowed,
            'files' => $files,
            'remember' => (bool) $params->get('eventlist_remember', 1),
            'columns' => in_array($columns, [2, 3, 4, '2', '3', '4'], true) ? (int) $columns : 0,
            'ratio' => in_array($ratio, ['original', 'wide', 'standard', 'square'], true) ? $ratio : 'wide',
        ];
    }

    /**
     * Resolve the metadata shown for every event row in this menu item.
     *
     * @param   object  $params       Active menu parameters.
     * @param   object  $jemsettings  Global JEM settings.
     *
     * @return array<string, bool|int>
     */
    public static function prepareItemDisplay($params, $jemsettings): array
    {
        return array(
            'venue' => self::resolveItemDisplayOption(
                $params->get('eventlist_show_venue', -1),
                (int) $jemsettings->showlocate === 1
            ),
            'city' => self::resolveItemDisplayOption(
                $params->get('eventlist_show_city', -1),
                (int) $jemsettings->showcity === 1
            ),
            'county' => self::resolveItemDisplayOption(
                $params->get('eventlist_show_county', -1),
                (int) $jemsettings->showstate === 1
            ),
            'type' => (int) $params->get('eventlist_show_type', 1) === 1,
            'category' => self::resolveItemDisplayOption(
                $params->get('eventlist_show_category', -1),
                (int) $jemsettings->showcat === 1
            ),
            'contact' => (int) $params->get('eventlist_show_contact', 0) === 1,
            'contact_category' => min(2, max(0, (int) $params->get('eventlist_contact_category_mode', 1))),
        );
    }

    /**
     * Resolve a Show/Hide/Use Global menu option.
     */
    private static function resolveItemDisplayOption($value, bool $global): bool
    {
        $value = (int) $value;

        return $value === -1 ? $global : $value === 1;
    }

    /**
     * Available programme/recurrence display modes for the Events List selector.
     *
     * @return array<string, string> Stored values mapped to language keys.
     */
    public static function eventTreeOptions(): array
    {
        return JemEventRelationshipFilter::treeOptions();
    }

    /**
     * Reject unsupported or structured hierarchy values.
     *
     * @param mixed $value Requested or configured value.
     * @param string $fallback Validated menu default for invalid visitor input.
     * @return string Supported hierarchy mode.
     */
    public static function normaliseEventTree($value, string $fallback = 'calendar'): string
    {
        return JemEventRelationshipFilter::normaliseTree($value, $fallback);
    }

    /**
     * Resolve optional visitor input without overriding a hidden menu filter.
     *
     * @param object $app Application with input and user state.
     * @param object $params Menu parameters; event_tree_mode remains the default.
     * @param string $context Events List menu/request context.
     * @return string Effective mode, also retained for pagination and load-more.
     */
    public static function resolveEventTree($app, $params, string $context): string
    {
        $default = self::normaliseEventTree($params->get('event_tree_mode', 'calendar'));
        if ((int) $params->get('show_event_tree_filter', 0) !== 1) {
            return $default;
        }

        $key = 'com_jem.eventslist.' . $context . '.event_tree.' . $default;
        $value = JemFilterInput::state($app, $key, 'filter_event_tree', $default, 'string', true);
        $value = self::normaliseEventTree($value, $default);
        $app->setUserState($key, $value);

        return $value;
    }

    /**
     * Resolve series input only when the menu exposes the selector.
     *
     * @param object $app Application with input and user state.
     * @param object $params Events List menu parameters.
     * @param string $context Menu/request context, shared by pagination and load-more.
     * @return string Validated series mode; hidden filters always use the menu default.
     */
    public static function resolveEventSeries($app, $params, string $context): string
    {
        $default = JemEventRelationshipFilter::normaliseSeries($params->get('event_series_mode', 'all'));
        if ((int) $params->get('show_event_series_filter', 0) !== 1) {
            return $default;
        }

        $key = 'com_jem.eventslist.' . $context . '.event_series.' . $default;
        $value = JemFilterInput::state($app, $key, 'filter_event_series', $default, 'string', true);
        $value = JemEventRelationshipFilter::normaliseSeries($value, $default);
        $app->setUserState($key, $value);

        return $value;
    }

    /**
     * Preserve the three date-filter states defined by issue #2121:
     * empty (unrestricted), zero (today), and a positive day offset.
     *
     * @return int|string
     */
    public static function normaliseDayLimit($value)
    {
        if (is_array($value) || is_object($value) || is_resource($value)) {
            return '';
        }

        $value = trim((string) $value);

        if ($value === '' || strcasecmp($value, 'all') === 0) {
            return '';
        }

        if (!preg_match('/^(?:0|[1-9][0-9]*)$/D', $value)) {
            return '';
        }

        $days = filter_var($value, FILTER_VALIDATE_INT, array(
            'options' => array('min_range' => 0),
        ));

        return $days === false ? '' : (int) $days;
    }

    /**
     * Build a stable user-state key from scalar JEM ids and Joomla tag-id arrays.
     */
    public static function requestIdStateKey($value): string
    {
        if (!is_array($value)) {
            return is_scalar($value) ? (string) (int) $value : '0';
        }

        $ids = array();

        foreach ($value as $id) {
            if (!is_scalar($id)) {
                continue;
            }

            $id = (int) $id;

            if ($id > 0) {
                $ids[] = $id;
            }
        }

        $ids = array_values(array_unique($ids));
        sort($ids, SORT_NUMERIC);

        return $ids ? 'tags-' . substr(hash('sha256', implode(',', $ids)), 0, 16) : '0';
    }

    /**
     * Resolve both sides of the date window against the same local day.
     *
     * @return array{from_days: int|string, until_days: int|string, from_date: ?string, until_date: ?string}
     */
    public static function dateWindow($fromValue, $untilValue, $today)
    {
        $fromDays  = self::normaliseDayLimit($fromValue);
        $untilDays = self::normaliseDayLimit($untilValue);
        $fromDate  = null;
        $untilDate = null;

        if ($fromDays !== '') {
            $fromDate = (clone $today)->modify('-' . $fromDays . ' days')->format('Y-m-d');
        }

        if ($untilDays !== '') {
            $untilDate = (clone $today)->modify('+' . $untilDays . ' days')->format('Y-m-d');
        }

        return array(
            'from_days'  => $fromDays,
            'until_days' => $untilDays,
            'from_date'  => $fromDate,
            'until_date' => $untilDate,
        );
    }

    /**
     * Map the menu option to an allowed query field without treating zero as empty.
     */
    public static function orderField($value)
    {
        $fields = array(
            '0' => 'a.dates',
            '1' => 'a.title',
            '2' => 'l.venue',
            '3' => 'l.city',
            '4' => 'l.state',
            '5' => 'c.catname',
        );
        $key = trim((string) $value);

        return isset($fields[$key]) ? $fields[$key] : 'a.dates';
    }

    /**
     * Return an allowed SQL order direction.
     */
    public static function orderDirection($value, $fallback = 'ASC')
    {
        $fallback = strtoupper(trim((string) $fallback));
        $fallback = in_array($fallback, array('ASC', 'DESC'), true) ? $fallback : 'ASC';
        $value    = strtoupper(trim((string) $value));

        return in_array($value, array('ASC', 'DESC'), true) ? $value : $fallback;
    }

    /**
     * Preserve interactive sorting while invalidating stale session defaults
     * after the menu configuration changes.
     */
    public static function orderContext($itemId, $defaultField, $defaultDirection, $archive = false)
    {
        $signature = implode('|', array(
            (string) $defaultField,
            (string) $defaultDirection,
            $archive ? 'archive' : 'current',
        ));

        return 'com_jem.eventslist.' . $itemId . '.order.' . substr(hash('sha256', $signature), 0, 16);
    }

    /**
     * Build deterministic ordering without repeating the primary field.
     *
     * @return array<int, string>
     */
    public static function buildOrderBy($field, $direction, $archive = false)
    {
        $direction    = self::orderDirection($direction);
        $tieDirection = $field === 'a.dates' ? $direction : ($archive ? 'DESC' : 'ASC');
        $orderby      = array($field . ' ' . $direction);

        foreach (array('a.dates', 'a.times', 'a.created') as $tieField) {
            if ($tieField !== $field) {
                $orderby[] = $tieField . ' ' . $tieDirection;
            }
        }

        return $orderby;
    }
}
