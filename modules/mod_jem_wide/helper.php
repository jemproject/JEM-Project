<?php
/**
 * @package    JEM
 * @subpackage JEM Wide Module
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;

BaseDatabaseModel::addIncludePath(JPATH_SITE.'/components/com_jem/models', 'JemModel');

/**
 * Module-Wide
 */
abstract class ModJemWideHelper
{

    /**
     * Method to get the events
     *
     * @access public
     * @return array
     */
    public static function getList(&$params)
    {
        mb_internal_encoding('UTF-8');

        $db       = Factory::getContainer()->get('DatabaseDriver');
        $user     = JemFactory::getUser();
        $levels   = $user->getAuthorisedViewLevels();
        $settings = JemHelper::config();

        # Retrieve Eventslist model for the data
        $model = BaseDatabaseModel::getInstance('Eventslist', 'JemModel', array('ignore_request' => true));

        # Set params for the model
        # has to go before the getItems function
        $model->setState('params', $params);

        # filter published
        #  0: unpublished
        #  1: published
        #  2: archived
        # -2: trashed

        $type = (int)$params->get('type');
        $offset_hours = $params->get('offset_hours', 0);
        $max_title_length = (int)$params->get('cuttitle', '25');

        # all upcoming or unfinished events
        if (($type == 0) || ($type == 1)) {
            $offset_minutes = JemHelper::normaliseHourOffsetMinutes($offset_hours);

            $model->setState('filter.published',1);
            $model->setState('filter.orderby',array('a.start_utc ASC', 'a.dates ASC', 'a.times ASC', 'a.created ASC'));

            $cal_from = '(' . JemHelper::getEventDateTimeWhere('start', '>', $offset_minutes);
            $cal_from .= ($type == 1)
                ? ' OR ' . JemHelper::getEventDateTimeWhere('end', '>', $offset_minutes) . ')'
                : ')';
        }

        # archived events only
        elseif ($type == 2) {
            $model->setState('filter.published',2);
            $model->setState('filter.orderby',array('a.dates DESC', 'a.times DESC', 'a.created DESC'));
            $cal_from = "";
        }

        # Events occurring on the Joomla-local date reached by the hour offset.
        elseif ($type == 3) {
            $model->setState('filter.published',1);
            $model->setState('filter.orderby',array('a.dates ASC', 'a.times ASC', 'a.created ASC'));

            $targetDate = $db->quote(JemHelper::getJoomlaDateWithHourOffset($offset_hours));
            $cal_from = ' (a.dates <= ' . $targetDate . ' AND IFNULL(a.enddates,a.dates) >= ' . $targetDate . ')';
        }

        $model->setState('filter.calendar_from',$cal_from);
        $model->setState('filter.groupby','a.id');

        # filter category's
        $catids = JemHelper::getValidIds($params->get('catid'));
        if ($catids) {
            $model->setState('filter.category_id', $catids);
            $model->setState('filter.category_id.include', true);
        }

        # filter venue's
        $venids = JemHelper::getValidIds($params->get('venid'));
        if ($venids) {
            $model->setState('filter.venue_id', $venids);
            $model->setState('filter.venue_id.include', true);
        }

        # count
        $count = $params->get('count', '2');
        $model->setState('list.limit', $count);

        # date/time
        $dateFormat = $params->get('formatdate', '');
        $timeFormat = $params->get('formattime', '');
        $addSuffix  = empty($timeFormat); // if we use component's default time format we can also add corresponding suffix

        # Retrieve the available Events
        $events = $model->getItems();
        if ((int) $params->get('show_status_indicators', 1) === 1) {
            JemOutput::prepareModuleEventStatuses($events);
        }
        $associatedArticles = JemHelper::getAssociatedArticles($events, $levels);
        $moduleStatusRibbonScale = JemOutput::moduleStatusRibbonScale($params);

        # Loop through the result rows and prepare data
        $i     = -1;
        // Keep one site-local calendar day for the whole list, independent of the selection offset.
        $today = JemHelper::getJoomlaDate();
        $lists = array();

        foreach ($events as $row)
        {
            $hasEventAccess = !isset($row->user_has_access_event) || (bool) $row->user_has_access_event;
            $hasVenueAccess = !isset($row->user_has_access_venue) || (bool) $row->user_has_access_venue;

            # create thumbnails if needed and receive imagedata
            $dimage = JemImage::getModuleEventImageData($row, $params, 'thumbnail');
            $limage = $row->locimage ? JEMImage::flyercreator($row->locimage, 'venue') : null;



            # cut titel
            $fulltitle = htmlspecialchars($row->title, ENT_COMPAT, 'UTF-8');
            if (mb_strlen($row->title, 'UTF-8') > $max_title_length) {
                $title = htmlspecialchars(
                    mb_substr($row->title, 0, $max_title_length, 'UTF-8'),
                    ENT_COMPAT,
                    'UTF-8'
                ) . '...';
            } else {
                $title = $fulltitle;
            }

            $lists[++$i]            = new stdClass();
            $lists[$i]->eventid     = $row->id;
            $lists[$i]->event_status = $row->event_status ?? 'scheduled';
            $lists[$i]->module_event_status = $row->module_event_status ?? null;
            $lists[$i]->module_status_ribbon_scale = $moduleStatusRibbonScale;
            $lists[$i]->title       = $title;
            $lists[$i]->fulltitle   = $fulltitle;
            list($lists[$i]->date,
                $lists[$i]->time)   = self::_format_date_time($row, $params->get('datemethod', 1), $dateFormat, $timeFormat, $addSuffix, $today);
            $lists[$i]->dateinfo    = JEMOutput::formatDateTime($row->dates, $row->times, $row->enddates, $row->endtimes, $dateFormat, $timeFormat, $addSuffix);
            $lists[$i]->dateschema  = JEMOutput::formatSchemaOrgDateTime($row->dates, $row->times, $row->enddates, $row->endtimes, $showTime = true, $row);

            $lists[$i]->venue       = htmlspecialchars($row->venue ?? '', ENT_COMPAT, 'UTF-8');
            $lists[$i]->catname     = implode(", ", JemOutput::getCategoryList($row->categories, $params->get('linkcategory', 1)));
            $lists[$i]->city        = htmlspecialchars($row->city ?? '', ENT_COMPAT, 'UTF-8');
            $lists[$i]->postalCode  = htmlspecialchars($row->postalCode ?? '', ENT_COMPAT, 'UTF-8');
            $lists[$i]->street      = htmlspecialchars($row->street ?? '', ENT_COMPAT, 'UTF-8');
            $lists[$i]->state       = htmlspecialchars($row->state ?? '', ENT_COMPAT, 'UTF-8');
            $lists[$i]->eventlink   = ($hasEventAccess && $params->get('linkevent', 1)) ? Route::_(JemHelper::applyEventRouteLayout(JEMHelperRoute::getEventRoute($row->slug), $params)) : '';
            $lists[$i]->venuelink   = ($hasVenueAccess && $params->get('linkvenue', 1)) ? Route::_(JEMHelperRoute::getVenueRoute($row->venueslug)) : '';
            $lists[$i]->featured    = $row->featured;
            $lists[$i]->articlelink = '';
            $lists[$i]->articletitle = '';

            if (!empty($row->article_id) && isset($associatedArticles[(int) $row->article_id])) {
                $articleLink = JemHelper::getAssociatedArticleLink($associatedArticles[(int) $row->article_id]);
                $lists[$i]->articlelink = $articleLink['link'];
                $lists[$i]->articletitle = $articleLink['title'];
            }

            if ($dimage == null) {
                $lists[$i]->eventimage     = Uri::base(true).'/media/com_jem/images/blank.webp';
                $lists[$i]->eventimageorig = Uri::base(true).'/media/com_jem/images/blank.webp';
                $lists[$i]->eventimagedisplay = Uri::base(true).'/media/com_jem/images/blank.webp';
                $lists[$i]->eventimagestyle = '';
                $lists[$i]->eventimagecontainerstyle = '';
            } else {
                $lists[$i]->eventimage     = Uri::base(true).'/'.$dimage['thumb'];
                $lists[$i]->eventimageorig = Uri::base(true).'/'.$dimage['original'];
                $lists[$i]->eventimagedisplay = Uri::base(true).'/'.$dimage['display'];
                $lists[$i]->eventimagestyle = $dimage['display_style'];
                $lists[$i]->eventimagecontainerstyle = $dimage['display_container_style'];
            }

            if ($limage == null) {
                $lists[$i]->venueimage     = Uri::base(true).'/media/com_jem/images/blank.webp';
                $lists[$i]->venueimageorig = Uri::base(true).'/media/com_jem/images/blank.webp';
            } else {
                $lists[$i]->venueimage     = Uri::base(true).'/'.$limage['thumb'];
                $lists[$i]->venueimageorig = Uri::base(true).'/'.$limage['original'];
            }

            $lists[$i]->eventdescription   = $row->fulltext ? strip_tags($row->fulltext) : $row->fulltext;
            $lists[$i]->venuedescription   = $row->locdescription ? strip_tags($row->locdescription) : $row->locdescription;

            # provide custom fields
            for ($n = 1; $n <= 10; ++$n) {
                $var = 'custom'.$n;
                $lists[$i]->$var = htmlspecialchars($row->$var, ENT_COMPAT, 'UTF-8');
            }
        }

        return $lists;
    }

    /**
     * Method to format date and time information
     *
     * @access protected
     * @param  string|null $today  Site-local date in Y-m-d format.
     * @return array(string, string) returns date and time strings as array
     */
    protected static function _format_date_time($row, $method, $dateFormat = '', $timeFormat = '', $addSuffix = false, ?string $today = null)
    {
        if (empty($row->dates)) {
            // open date
            $date  = JEMOutput::formatDateTime('', ''); // "Open date"
            $times = $row->times;
            $endtimes = $row->endtimes;
        } else {
            //Get needed timestamps and format
            $today ??= JemHelper::getJoomlaDate();
            $today_stamp     = strtotime($today);
            $yesterday_stamp = strtotime('-1 day', $today_stamp);
            $tomorrow_stamp  = strtotime('+1 day', $today_stamp);
            $yesterday       = date('Y-m-d', $yesterday_stamp);
            $tomorrow        = date('Y-m-d', $tomorrow_stamp);

            $dates_stamp     = $row->dates ? strtotime($row->dates) : null;
            $enddates_stamp  = $row->enddates ? strtotime($row->enddates) : null;

            $times = $row->times; // show starttime by default

            //if datemethod show day difference
            if ($method == 2) {
                //check if today or tomorrow
                if ($row->dates == $today) {
                    $date = Text::_('MOD_JEM_WIDE_TODAY');
                } elseif ($row->dates == $tomorrow) {
                    $date = Text::_('MOD_JEM_WIDE_TOMORROW');
                } elseif ($row->dates == $yesterday) {
                    $date = Text::_('MOD_JEM_WIDE_YESTERDAY');
                }
                //This one isn't very different from the DAYS AGO output but it seems
                //adequate to use a different language string here.
                //
                //the event has an enddate and it's earlier than yesterday
                elseif ($row->enddates && ($enddates_stamp < $yesterday_stamp)) {
                    $days = round(($today_stamp - $enddates_stamp) / 86400);
                    $date = Text::sprintf('MOD_JEM_WIDE_ENDED_DAYS_AGO', $days);
                    // show endtime instead of starttime
                    $times = false;
                    $endtimes = $row->endtimes;
                }
                //the event has an enddate and it's later than today but the startdate is earlier than today
                //means a currently running event
                elseif ($row->dates && $row->enddates && ($enddates_stamp > $today_stamp) && ($dates_stamp < $today_stamp)) {
                    $days = round(($today_stamp - $dates_stamp) / 86400);
                    $date = Text::sprintf('MOD_JEM_WIDE_STARTED_DAYS_AGO', $days);
                }
                //the events date is earlier than yesterday
                elseif ($row->dates && ($dates_stamp < $yesterday_stamp)) {
                    $days = round(($today_stamp - $dates_stamp) / 86400);
                    $date = Text::sprintf('MOD_JEM_WIDE_DAYS_AGO', $days);
                }
                //the events date is later than tomorrow
                elseif ($row->dates && ($dates_stamp > $tomorrow_stamp)) {
                    $days = round(($dates_stamp - $today_stamp) / 86400);
                    $date = Text::sprintf('MOD_JEM_WIDE_DAYS_AHEAD', $days);
                }
                else {
                    $date = JEMOutput::formatDateTime('', ''); // Oops - say "Open date"
                }
            } else { // datemethod show date
                // TODO: check date+time to be more acurate
                //Upcoming multidayevent (From 16.10.2008 Until 18.08.2008)
                if (($dates_stamp >= $today_stamp) && ($enddates_stamp > $dates_stamp)) {
                    $startdate = JEMOutput::formatdate($row->dates, $dateFormat);
                    $enddate = JEMOutput::formatdate($row->enddates, $dateFormat);
                    $date = Text::sprintf('MOD_JEM_WIDE_FROM_UNTIL', $startdate, $enddate);
                    // additionally show endtime
                    $endtimes = $row->endtimes;
                }
                //current multidayevent (Until 18.08.2008)
                elseif ($row->enddates && ($enddates_stamp >= $today_stamp) && ($dates_stamp < $today_stamp)) {
                    $enddate = JEMOutput::formatdate($row->enddates, $dateFormat);
                    $date = Text::sprintf('MOD_JEM_WIDE_UNTIL', $enddate);
                    // show endtime instead of starttime
                    $times = false;
                    $endtimes = $row->endtimes;
                }
                //single day event
                else {
                    $startdate = JEMOutput::formatdate($row->dates, $dateFormat);
                    $date = Text::sprintf('MOD_JEM_WIDE_ON_DATE', $startdate);
                    // additionally show endtime, but on single day events only to prevent user confusion
                    if (empty($row->enddates) || $row->enddates === $row->dates) {
                        $endtimes = $row->endtimes;
                    }
                }
            }
        }

        $time  = empty($times)    ? '' : JEMOutput::formattime($times, $timeFormat, $addSuffix);
        $time .= empty($endtimes) ? '' : ('&nbsp;-&nbsp;' . JEMOutput::formattime($row->endtimes, $timeFormat, $addSuffix));

        return array($date, $time);
    }
}
