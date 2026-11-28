<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Uri\Uri;
use Joomla\CMS\Factory;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Language\Text;
use Joomla\CMS\HTML\HTMLHelper;

require_once __DIR__ . '/../../helpers/calendardaylink.php';

require_once __DIR__ . '/../../helpers/calendaragenda.php';

/**
 * Weekcal-View
 */
class JemViewWeekcal extends JemView
{
    /** @var array Normalized model period shared with the templates. */
    public array $calendarPeriod = [];

    /** @var string ISO week caption, independent of Sunday-first display. */
    public string $weekTitle = '';

    /**
     * Creates the Calendar View
     */
    public function display($tpl = null)
    {
        // initialize variables
        $app          = Factory::getApplication();
        $document     = $app->getDocument();
        $menu         = $app->getMenu();
        $menuitem     = $menu->getActive();
        $jemsettings  = JemHelper::config();
        $settings     = JemHelper::globalattribs();
        $user         = JemFactory::getUser();
        $params       = $app->getParams();
        $top_category = (int)$params->get('top_category', 0);
        $jinput       = $app->input;
        $print        = $jinput->getBool('print', false);

        $this->param_topcat = $top_category > 0 ? ('&topcat='.$top_category) : '';
        $url             = Uri::root();

        // Load css
        JemHelper::loadCss('jem');
        JemHelper::loadCss('calendar');
        if (in_array(JemCalendarAgendaHelper::getWeekMode($params), array('timetable', 'agenda'), true)) {
            JemHelper::loadCss('calendar-hourgrid');
        }
        JemHelper::loadCustomCss();
        JemHelper::loadCustomTag();

        if ($print) {
            JemHelper::loadCss('print');
            $document->setMetaData('robots', 'noindex, nofollow');
        }

        $evlinkcolor = $params->get('eventlinkcolor');
        $evbackgroundcolor = $params->get('eventbackgroundcolor');
        $currentdaycolor = $params->get('currentdaycolor');
        $eventandmorecolor = $params->get('eventandmorecolor');

        $style = '
        div#jem .eventcontentinner a {
            color: inherit;
        }
        div#jem .eventandmore a {
            color:' . $evlinkcolor . ';
        }
        .eventcontentinner {
            background-color:'.$evbackgroundcolor .';
        }
        .eventandmore {
            background-color:'.$eventandmorecolor .';
        }

        .today .daynum {
            background-color:'.$currentdaycolor.';
        }';

        $document->addStyleDeclaration($style);

        // add javascript (using full path - see issue #590)
        // HTMLHelper::_('script', 'media/com_jem/js/calendar.js');
        $calendarScript = JPATH_ROOT . '/media/com_jem/js/calendar.js';
        $document->addScript($url . 'media/com_jem/js/calendar.js' . (is_file($calendarScript) ? '?v=' . filemtime($calendarScript) : ''));

        $model = $this->getModel();
        $period = $model->getCalendarPeriod();
        $year = $period['year'];
        $week = $period['week'];
        if (JemCalendarAgendaHelper::getWeekMode($params) === 'timetable') {
            $model->getState();
            $model->setLimit(0);
            $model->setLimitStart(0);
            $model->setState('filter.calendar_multiday', false);
        }

        $rows = $this->get('Items');

        // Set Page title
        $pagetitle = $params->def('page_title', $menuitem->title ?? Text::_('COM_JEM_WEEKCALENDAR'));
        $params->def('page_heading', $pagetitle);
        $pageclass_sfx = $params->get('pageclass_sfx');

        // Add site name to title if param is set
        if ($app->get('sitename_pagetitles', 0) == 1) {
            $pagetitle = Text::sprintf('JPAGETITLE', $app->get('sitename'), $pagetitle);
        }
        elseif ($app->get('sitename_pagetitles', 0) == 2) {
            $pagetitle = Text::sprintf('JPAGETITLE', $pagetitle, $app->get('sitename'));
        }

        $document->setTitle($pagetitle);
        $document->setMetaData('title', $pagetitle);

        // Check if the user has permission to add things
        $permissions = new stdClass();
        $catIds = $model->getCategories('all');
        $permissions->canAddEvent = $user->can('add', 'event', false, false, $catIds);
        $permissions->canAddVenue = $user->can('add', 'venue', false, false, $catIds);

        $itemid  = $jinput->getInt('Itemid', 0);

        $partItemid = ($itemid > 0) ? '&Itemid=' . $itemid : '';
        $partDate = ($year ? ('&yearID=' . $year) : '') . ($week ? ('&weekID=' . $week) : '');
        $url_base = 'index.php?option=com_jem&view=weekcal' . $partItemid
            . '&mode=' . JemCalendarAgendaHelper::getWeekMode($params);
        $archive_link = Route::_($url_base);
        $task = $jinput->getCmd('task', '');
        $partArchive = $task === 'archive' ? '&task=archive' : '';
        $navigationBase = $url_base . $partArchive
            . ($jinput->getBool('print', false) ? '&print=1&tmpl=component' : '');
        $nrweeks = $period['weeks'];
        $weekStart = $period['iso_start'];
        $weekEnd = $weekStart->modify('+' . ($nrweeks - 1) . ' weeks');
        $previousWeek = $weekStart->modify('-' . $nrweeks . ' weeks');
        $nextWeek = $weekStart->modify('+' . $nrweeks . ' weeks');
        $previousYear = (int) $weekStart->format('o') - 1;
        $nextYear = (int) $weekStart->format('o') + 1;
        $previousYearWeek = min((int) $weekStart->format('W'), ((new \DateTimeImmutable())->setISODate($previousYear, 53)->format('W') === '53') ? 53 : 52);
        $nextYearWeek = min((int) $weekStart->format('W'), ((new \DateTimeImmutable())->setISODate($nextYear, 53)->format('W') === '53') ? 53 : 52);
        $weekTitle = Text::_('COM_JEM_WKCAL_WEEK') . ' ' . (int) $weekStart->format('W') . ', ' . $weekStart->format('o');

        if ($nrweeks > 1) {
            $weekTitle = Text::_('COM_JEM_WKCAL_WEEKS') . ' ' . (int) $weekStart->format('W') . '-' . (int) $weekEnd->format('W') . ', ' . $weekStart->format('o');

            if ($weekStart->format('o') !== $weekEnd->format('o')) {
                $weekTitle = Text::_('COM_JEM_WKCAL_WEEKS') . ' ' . (int) $weekStart->format('W') . ', ' . $weekStart->format('o') . ' - ' . (int) $weekEnd->format('W') . ', ' . $weekEnd->format('o');
            }
        }

        $print_link = Route::_(JemOutput::prepareExportLink($url_base . $partDate . $partArchive . '&print=1&tmpl=component'));

        // init calendar
        $cal = new activeCalendarWeek($year,1,1);
        $cal->enableWeekNum(Text::_('COM_JEM_WKCAL_WEEK'),null,''); // enables week number column with linkable week numbers
        $cal->setFirstWeekDay(JemHelper::firstWeekDay($params));
        $cal->enableDayLinks(JemCalendarDayLink::build('index.php?option=com_jem&view=day' . $this->param_topcat . $partItemid . $partArchive, (int) $itemid, $task));
        // Navigation stays within the range around the events (#2538); '' renders a link without href.
        $periodDays = 7 * $nrweeks - 1;
        $weekNavLink = static function (\DateTimeImmutable $start, $url) use ($periodDays, $period) {
            if ($period['first_weekday'] === 0) {
                $start = $start->modify('-1 day');
            }
            return JemHelper::isCalendarPeriodNavigable($start, $start->modify('+' . $periodDays . ' days')) ? Route::_($url) : '';
        };
        $previousYearStart = (new \DateTimeImmutable())->setISODate($previousYear, $previousYearWeek);
        $nextYearStart = (new \DateTimeImmutable())->setISODate($nextYear, $nextYearWeek);

        $cal->setWeekNavigation(
            $this->escape($weekTitle),
            $weekNavLink($previousWeek, $navigationBase . '&yearID=' . $previousWeek->format('o') . '&weekID=' . (int) $previousWeek->format('W')),
            $weekNavLink($nextWeek, $navigationBase . '&yearID=' . $nextWeek->format('o') . '&weekID=' . (int) $nextWeek->format('W')),
            jemhtml::icon('com_jem/prev.webp', 'fa-solid fa-angle-left jem-calendar-nav-icon', Text::_('COM_JEM_WKCAL_PREVIOUS_WEEK'), array('class' => 'jem-calendar-nav-icon')),
            jemhtml::icon('com_jem/next.webp', 'fa-solid fa-angle-right jem-calendar-nav-icon', Text::_('COM_JEM_WKCAL_NEXT_WEEK'), array('class' => 'jem-calendar-nav-icon')),
            $params->get('show_year_navigation', 0) ? $weekNavLink($previousYearStart, $navigationBase . '&yearID=' . $previousYear . '&weekID=' . $previousYearWeek) : null,
            $params->get('show_year_navigation', 0) ? $weekNavLink($nextYearStart, $navigationBase . '&yearID=' . $nextYear . '&weekID=' . $nextYearWeek) : null,
            jemhtml::icon('com_jem/prev.webp', 'fa-solid fa-angles-left jem-calendar-nav-icon', Text::_('JPREV'), array('class' => 'jem-calendar-nav-icon')),
            jemhtml::icon('com_jem/next.webp', 'fa-solid fa-angles-right jem-calendar-nav-icon', Text::_('JNEXT'), array('class' => 'jem-calendar-nav-icon'))
        );

        $this->rows          = $rows;
        $this->params        = $params;
        $this->jemsettings   = $jemsettings;
        $this->settings      = $settings;
        $this->permissions   = $permissions;
        $this->currentweek   = $week;
        $this->calendarPeriod = $period;
        $this->weekTitle     = $weekTitle;
        $this->cal           = $cal;
        $this->pageclass_sfx = $pageclass_sfx ? htmlspecialchars($pageclass_sfx) : $pageclass_sfx;
        $this->print_link    = $print_link;
        $this->print         = $print;
        $this->ical_link     = $partDate;
        $this->archive_link  = $archive_link;
        $this->task          = $task;

        parent::display($tpl);
    }
}
?>
