<?php
/**
 * @package    JEM
 * @subpackage JEM Calendar Module
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2008 Toni Smillie www.qivva.com
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 *
 * Original Eventlist calendar from Christoph Lukes
 * PHP Calendar (version 2.3), written by Keith Devens
 * https://keithdevens.com/software/php_calendar
 * see example at https://keithdevens.com/weblog
 * License: https://keithdevens.com/software/license
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Helper\ModuleHelper;

BaseDatabaseModel::addIncludePath(JPATH_SITE.'/components/com_jem/models', 'JemModel');

abstract class ModJemCalHelper extends ModuleHelper
{
    /**
     * A native GET button keeps month navigation usable without JavaScript.
     * Do not publish a second set of crawlable URLs for every hosting page.
     */
    public static function navigationButton(string $url, string $title, string $label): string
    {
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $title = $escape(html_entity_decode($title, ENT_QUOTES, 'UTF-8'));
        $label = $escape(html_entity_decode($label, ENT_QUOTES, 'UTF-8'));
        // A GET submission replaces the current query. Keep repeated keys and array fields.
        $html = '<form method="get" class="d-inline m-0">';
        foreach (explode('&', (string) parse_url($url, PHP_URL_QUERY)) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if ($key !== '') {
                $html .= '<input type="hidden" name="' . $escape(urldecode($key))
                    . '" value="' . $escape(urldecode($value)) . '">';
            }
        }

        return $html . '<button type="submit" class="btn btn-link p-0 border-0 align-baseline text-reset"'
            . ' title="' . $title . '" aria-label="' . $title . '">' . $label . '</button></form>';
    }

    /**
     * Get module by id
     *
     * Same as Joomla's module lookup, but checking id instead of name.
     * This is required because multiple instances with different settings
     * can be shown on same position. The only unique thing is the id.
     *
     * @param   int  $id  The id of the module
     *
     * @return  stdClass  The Module object or null
     *
     * @since   2.2.3
     */
    public static function &getModuleById($id)
    {
        $result = null;
        $modules =& static::load();
        $total = count($modules);

        for ($i = 0; $id && $i < $total; $i++)
        {
            # Match the id of the module
            if ($modules[$i]->id == $id)
            {
                # Found it
                $result = &$modules[$i];
                break;
            }
        }

        return $result;
    }

    /**
     * Get rendered content.
     *
     * This function is called by com_ajax if user navigates through
     * calendar module's months. Url query must contain id, month, and year.
     *
     * @return  string  The rendered content.
     *
     * @since   2.2.3
     */
    public static function getAjax()
    {
        $app     = Factory::getApplication();
        $modid   = $app->input->getInt('modjemcal_id');
        // Joomla's module helper does not provide module lookup by id.
        $module = self::getModuleById($modid);
        if (!empty($module->id) && ((int)$module->id === $modid)) {
            # Indicate ajax mode where some parts will be suppressed or rendered different.
            $module->in_ajax_call = true;
            return self::renderModule($module);
        }
    }

    /**
     * Format stored wall-clock times without interpreting missing values as timestamps.
     */
    protected static function formatTooltipTimeRange(?string $startTime, ?string $endTime): string
    {
        $times = [];

        foreach ([$startTime, $endTime] as $time) {
            $valid = preg_match('/\A([01]\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?\z/', (string) $time, $matches);
            $times[] = $valid === 1 ? (int) $matches[1] . ':' . $matches[2] : '';
        }

        [$start, $end] = $times;

        if ($start !== '') {
            return $end !== '' ? $start . '-' . $end : $start;
        }

        return $end !== '' ? Text::sprintf('MOD_JEM_CAL_TIME_UNTIL', $end) : '';
    }

    /**
     * Use identical publication, ACL, category and venue scope for items and bounds.
     *
     * @param object $params Module parameters.
     * @param string $daylinkparams Receives the matching day-view filter query.
     * @return object Configured Eventslist model, without a displayed date restriction.
     */
    protected static function createCalendarModel($params, string &$daylinkparams = '')
    {
        # Retrieve Eventslist model for the data
        $model = BaseDatabaseModel::getInstance('Eventslist', 'JemModel', array('ignore_request' => true));

        # Set params for the model
        $model->setState('params', $params);
        $model->setState('filter.event_tree', $params->get('event_tree_mode', 'calendar'));

        # Clean parameter data
        $catids   = JemHelper::getValidIds($params->get('catid'));
        $venids   = JemHelper::getValidIds($params->get('venid'));

        # Filter categories
        if ($catids) {
            $model->setState('filter.category_id', $catids);
            $model->setState('filter.category_id.include', true);
            $daylinkparams .= '&catids=' . implode(',', $catids);
        }

        # Filter venues
        if ($venids) {
            $model->setState('filter.venue_id', $venids);
            $model->setState('filter.venue_id.include', true);
            $daylinkparams .= '&locids=' . implode(',', $venids);
        }

        $CurrentEvents = $params->get('CurrentEvents', '1');
        $ArchivedEvents = $params->get('ArchivedEvents', '0');

        # Filter published
        #  0: unpublished
        #  1: published
        #  2: archived
        # -2: trashed

        if ($CurrentEvents && $ArchivedEvents) {
            $model->setState('filter.published',array(1,2));
            $daylinkparams .= '&pub=1,2';
        } else {
            if ($CurrentEvents == 1) {
                $model->setState('filter.published',1);
                $daylinkparams .= '&pub=1';
            }

            # Filter archived
            if ($ArchivedEvents == 1) {
                $model->setState('filter.published',2);
                $daylinkparams .= '&pub=2';
            }
        }

        // Both options off must not fall back to the model's published events.
        if (!$CurrentEvents && !$ArchivedEvents) {
            $model->setState('filter.event_id', 0);
            $model->setState('filter.event_id.include', true);
        }

        $model->setState('filter.groupby','a.id');

        return $model;
    }

    /**
     * Obtain this module's visible month bounds without changing the component's range.
     *
     * @param object $params Module parameters.
     * @return array{start: string, end: string} Inclusive month bounds.
     */
    public static function getNavigationRange($params): array
    {
        return self::createCalendarModel($params)->getCalendarNavigationRange();
    }

    /**
     * Resolve the displayed month, rejecting explicit out-of-range navigation.
     *
     * Initial or remembered months outside the interval use its nearest boundary.
     * Month_offset is applied before checking, so it cannot bypass the limits.
     *
     * @param int $year Requested base year.
     * @param int $month Requested base month.
     * @param int $offset Configured whole-month offset.
     * @param array $range This module's filtered bounds.
     * @param bool $explicit Whether the visitor requested this module's month.
     * @return DateTimeImmutable First day of the allowed displayed month.
     * @throws RuntimeException HTTP 404 for explicit invalid/out-of-range months.
     */
    public static function navigationMonth(int $year, int $month, int $offset, array $range, bool $explicit): DateTimeImmutable
    {
        require_once JPATH_SITE . '/components/com_jem/helpers/calendarnavigation.php';
        $date = $year >= 1000 && $year <= 9999 && checkdate($month, 1, $year)
            ? (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $month)))->modify(sprintf('%+d months', $offset))
            : null;

        if ($date !== null && JemCalendarNavigation::overlaps($range, $date->format('Y-m-01'), $date->format('Y-m-t'))) {
            return $date;
        }

        if ($explicit) {
            throw new RuntimeException(Text::_('COM_JEM_CALENDAR_NO_MORE_EVENTS'), 404);
        }

        return (new DateTimeImmutable($date !== null && $date->format('Y-m-d') > $range['end']
            ? $range['end'] : $range['start']))->modify('first day of this month');
    }

    /**
     * Check one module link using its own range and configured month offset.
     *
     * @param int $year Destination base year.
     * @param int $month Destination base month.
     * @param int $offset Configured whole-month offset.
     * @param array $range This module's filtered bounds.
     * @return bool Whether the link may navigate to that displayed month.
     */
    public static function allowsMonth(int $year, int $month, int $offset, array $range): bool
    {
        try {
            self::navigationMonth($year, $month, $offset, $range, true);
            return true;
        } catch (RuntimeException $error) {
            return false;
        }
    }

    public static function getDays($greq_year, $greq_month, &$params)
    {
        $daylinkparams = '';
        $model = self::createCalendarModel($params, $daylinkparams);

        $db       = Factory::getDbo();
        $user     = JemFactory::getUser();
        $levels   = $user->getAuthorisedViewLevels();
        $settings = JemHelper::globalattribs();

        $StraightToDetails = $params->get('StraightToDetails', '1');
        $DisplayLink       = $params->get('DisplayLink', '0');
        $DisplayTime       = $params->get('DisplayTime', '0');
        $DisplayCat        = $params->get('DisplayCat', '0');
        $DisplayVenue      = $params->get('DisplayVenue', '0');
        $ArchivedEvents    = $params->get('ArchivedEvents', '0');
        $CurrentEvents     = $params->get('CurrentEvents', '1');
        $FixItemID         = $params->get('FixItemID', '0');
        $defaultItemid     = $settings->get('default_Itemid', '');
        $max_title_len     = (int)$params->get('event_cut_title', '25');

        # Only select events within specified date range. (choosen month)
        $monthstart = mktime(0, 0,  1, $greq_month,     1, $greq_year);
        $monthend   = mktime(0, 0, -1, $greq_month + 1, 1, $greq_year);
        $filter_date_from = $db->Quote(date('Y-m-d', $monthstart));
        $filter_date_to   = $db->Quote(date('Y-m-d', $monthend));
        $where_from = ' DATEDIFF(IF (a.enddates IS NOT NULL, a.enddates, a.dates), ' . $filter_date_from . ') >= 0';
        $model->setState('filter.calendar_from', $where_from);
        $where_to = ' DATEDIFF(a.dates, ' . $filter_date_to . ') <= 0';
        $model->setState('filter.calendar_to', $where_to);

        # Retrieve the available Items
        $events = $model->getItems();
        JemOutput::prepareEventStatusItems((array) $events, (int) $params->get('show_status_indicators', 1) === 1);
        JemHelper::loadModuleStatusAssets();

        // SQL TIME is zero-padded. Empty starts sort before midnight, then ties use the event ID.
        usort($events, static function ($left, $right): int {
            return strcmp((string) $left->times, (string) $right->times)
                ?: (int) ($left->id ?? 0) <=> (int) ($right->id ?? 0);
        });

        # Create an array to catch days
        $days = array();

        foreach ($events as $index => $event) {
            $hasEventAccess = !isset($event->user_has_access_event) || (bool) $event->user_has_access_event;
            $eventRoute     = $hasEventAccess ? Route::_(JemHelper::applyEventRouteLayout(JemHelperRoute::getEventRoute($event->slug), $params)) : Route::_('index.php?option=com_users&view=login');
            $timeRange = $DisplayTime == 1
                ? self::formatTooltipTimeRange($event->times, $event->endtimes)
                : '';

            # Adding categories
            $nr      = is_array($event->categories) ? count($event->categories) : 0;
            $catname = '';
            $ix      = 0;

            # Walk through categories assigned to an event
            foreach($event->categories AS $category) {
                $catname .= htmlspecialchars($category->catname, ENT_COMPAT, 'UTF-8');

                $ix++;
                if ($ix != $nr) {
                    $catname .= ', ';
                }
            }

            # Cope with no end date set i.e. set it to same as start date
            if (is_null($event->enddates)) {
                $eyear = $event->created_year;    # Note: "created_*" refers to start date
                $emonth = $event->created_month;
                $eday = $event->created_day;
            } else {
                list($eyear, $emonth, $eday) = explode('-', $event->enddates);
            }
            # The two cases for roll over the year end with an event that goes across the year boundary.
            if ($greq_year < $eyear) {
                $emonth = $emonth + 12;
            }

            if ($event->created_year < $greq_year) {
                $event->created_month = $event->created_month - 12;
            }

            if (($greq_year >= $event->created_year) && ($greq_year <= $eyear) &&
                ($greq_month >= $event->created_month) && ($greq_month <= $emonth))
            {
                //JemHelper::addLogEntry("mod_jem_cal[$params->module_id] : Show event $event->title on $event->dates - $event->enddates");

                # Set end day for current month
                if ($emonth > $greq_month) {
                    $emonth = $greq_month;

                    $eday = date('t', mktime(0, 0, 0, $greq_month, 1, $greq_year));
                }

                # Set start day for current month
                if ($event->created_month < $greq_month) {
                    $event->created_month = $greq_month;
                    $event->created_day = 1;
                }
                $stod = 1;

                for ($count = $event->created_day; $count <= $eday; $count++) {

                    $uxdate = mktime(0, 0, 0, $greq_month, $count, $greq_year);
                    $tdate = date('Ymd', $uxdate);

                    if (empty($days[$count][1])) {
                        // First event of the day
                        $cut   = ($max_title_len > 0) && (($l = mb_strlen($event->title)) > $max_title_len);
                        $title = '';
                        if ($DisplayLink == 1) {
                            $title .= '<a href="' . $eventRoute . '">';
                        }
                        if ($timeRange !== '') {
                            $title .= htmlspecialchars($timeRange, ENT_COMPAT, 'UTF-8') . ' ';
                        }
                        $title .= htmlspecialchars($cut ? mb_substr($event->title,  0, $max_title_len) . '...' : $event->title, ENT_COMPAT, 'UTF-8');
                        if ($DisplayCat == 1) {
                            $title .= ' (' . $catname . ')';
                        }
                        if ($DisplayVenue == 1 && isset($event->venue)) {
                            $title .= ' @' . htmlspecialchars($event->venue, ENT_COMPAT, 'UTF-8');
                        }
                        if ($DisplayLink == 1) {
                            $title .= '</a>';
                        }

                        $title .= JemOutput::moduleEventStatusBadge($event);
                        $stod = 1;
                    } else {
                        // Other events on the same day
                        $cut      = ($max_title_len > 0) && (($l = mb_strlen($event->title)) > $max_title_len);
                        $newTitle = '';
                        if ($DisplayLink == 1) {
                            $newTitle .= '<a href="' . $eventRoute . '">';
                        }
                        if ($timeRange !== '') {
                            $newTitle .= htmlspecialchars($timeRange, ENT_COMPAT, 'UTF-8') . ' ';
                        }
                        $newTitle .= htmlspecialchars($cut ? mb_substr($event->title,  0, $max_title_len) . '...' : $event->title, ENT_COMPAT, 'UTF-8');
                        if ($DisplayCat == 1) {
                            $newTitle .= ' (' . $catname . ')';
                        }
                        if ($DisplayVenue == 1 && isset($event->venue)) {
                            $newTitle .= ' @' . htmlspecialchars($event->venue, ENT_COMPAT, 'UTF-8');
                        }
                        if ($DisplayLink == 1) {
                            $newTitle .= '</a>';
                        }

                        $newTitle .= JemOutput::moduleEventStatusBadge($event);
                        $title = $days[$count][1] . '+%+%+' . $newTitle;
                        $stod  = 0;
                    }

                    if (($StraightToDetails == 1) and ($stod == 1)) {
                        if (!$hasEventAccess) {
                            $link = Route::_('index.php?option=com_users&view=login');
                        } elseif ($FixItemID == 0) {
                            $link = $eventRoute;
                        } else {
                            # Create the link - copied from Route
                            $evlink = JemHelper::applyEventRouteLayout(JemHelperRoute::getEventRoute($event->slug).'&Itemid='.$FixItemID, $params);
                            $link = Route::_($evlink);
                        }
                    } else {
                        /// @todo fix the getroute link
                        if ($FixItemID == 0) {
                            if ($defaultItemid)
                            {
                                $evlink = 'index.php?option=com_jem&view=day&id=' . $tdate . $daylinkparams . '&Itemid=' . $defaultItemid;
                            } else {
                                $evlink = 'index.php?option=com_jem&view=day&id=' . $tdate . $daylinkparams;
                            }
                            $link = Route::_($evlink);
                            //$link = JemHelperRoute::getRoute($tdate, 'day');
                        } else {
                            # Create the link - copied from Route
                            $evlink = 'index.php?option=com_jem&view=day&id=' . $tdate . $daylinkparams . '&Itemid=' . $FixItemID;
                            $link = Route::_($evlink);
                        }
                    }
                    $days[$count] = array($link,$title);
                }
            }
            // End of Toni modification
            else {
                JemHelper::addLogEntry("mod_jem_cal[" . $params->get("module_id",0) ."] : Skip event $event->title on $event->dates - $event->enddates");
            }

            # Check if the item-categories is empty, if so the user has no access to that event at all.
            if (empty($event->categories)) {
                unset ($events[$index]);
            }
        } // end foreach

        return $days;
    }
}
