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
use Joomla\CMS\Helper\ModuleHelper;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Language\Text;
use Joomla\CMS\HTML\HTMLHelper;

$mod_name = 'mod_jem_cal';

// get module helper
require_once __DIR__ . '/helper.php';
require_once(JPATH_SITE.'/components/com_jem/helpers/route.php');
require_once(JPATH_SITE.'/components/com_jem/helpers/helper.php');
require_once(JPATH_SITE.'/components/com_jem/factory.php');
require_once JPATH_SITE . '/components/com_jem/classes/output.class.php';
JemHelper::loadComponentLanguage();

HTMLHelper::_('bootstrap.tooltip','.hasTooltip');

# Create JEM's file logger (for debug)
JemHelper::addFileLogger();

# Parameters
$app                 = Factory::getApplication();
$day_name_length     = $params->get('day_name_length', '2');
$first_day           = $params->get('first_day', '');
// The module supports all seven days; an inherited/invalid value follows JEM settings.
$first_day = (is_int($first_day) || is_string($first_day)) && preg_match('/^[0-6]$/D', (string) $first_day)
    ? (int) $first_day : JemHelper::firstWeekDay();
$Year_length         = $params->get('Year_length', '1');
$Month_length        = $params->get('Month_length', '0');
// Parse whole months without truncating fractions or accepting numeric prefixes.
$rawMonthOffset      = $params->get('Month_offset', '0');
$monthOffsetText     = is_int($rawMonthOffset) || is_string($rawMonthOffset)
    ? trim((string) $rawMonthOffset) : '';
$Month_offset        = preg_match('/\A[+-]?[0-9]+\z/', $monthOffsetText) === 1 ? (int) $monthOffsetText : 0;
$Time_offset         = $params->get('Time_offset', '0');
$Show_Tooltips       = $params->get('Show_Tooltips', '1');
$Show_Tooltips_Title = $params->get('Show_Tooltips_Title', '1');
$Remember            = $params->get('Remember', '1');
$use_ajax            = $params->get('use_ajax', '1');
$CalTooltipsTitle    = $params->get('cal15q_tooltips_title', Text::_('MOD_JEM_CAL_EVENT'));
$CalTooltipsTitlePl  = $params->get('cal15q_tooltipspl_title', Text::_('MOD_JEM_CAL_EVENTS'));
$tooltips_max_events = $params->get('tooltips_max_events', 0);
$Itemid              = $app->input->getInt('Itemid', 0);

if($Itemid ==0){

    $Itemid = $app->getMenu()->getActive()->id;
}

# Get switch trigger
$req_modid = $app->input->getInt('modjemcal_id');
if ((int)$module->id === $req_modid) {
    $req_month = $app->input->getInt('modjemcal_month');
    $req_year  = $app->input->getInt('modjemcal_year');
} else {
    $req_month = $req_year = 0;
}

# Remember which month / year is selected. Don't jump back to today on page change
if ($Remember == 1) {
    if ($req_month == 0) {
        $req_month = $app->getUserState("modjemcal.month.".$module->id);
        $req_year  = $app->getUserState("modjemcal.year.".$module->id);
    }
}

# Set today in Joomla's timezone, then apply the module's optional hour offset.
$calendarNow = new DateTimeImmutable('now', new DateTimeZone(JemHelper::getJoomlaTimeZoneName()));
if ((int) $Time_offset !== 0) {
    $calendarNow = $calendarNow->modify(sprintf('%+d hours', (int) $Time_offset));
}
$today_month = $calendarNow->format('m');
$today_year  = $calendarNow->format('Y');
$today       = $calendarNow->format('j');

if ($req_month == 0) { $req_month = $today_month; }
if ($req_year  == 0) { $req_year  = $today_year;  }

// Reject offsets outside the supported four-digit database date range before adding.
$minimumMonthOffset = (1000 - (int) $req_year) * 12 + 1 - (int) $req_month;
$maximumMonthOffset = (9999 - (int) $req_year) * 12 + 12 - (int) $req_month;
if ($Month_offset < $minimumMonthOffset || $Month_offset > $maximumMonthOffset) {
    $Month_offset = 0;
}

// Normalise across any number of year boundaries, including negative offsets.
$offset_index = (int) $req_month - 1 + $Month_offset;
$offset_year  = (int) $req_year + (int) floor($offset_index / 12);
$offset_month = (($offset_index % 12 + 12) % 12) + 1;

// The displayed month and every navigation link use this module's actual scope.
$navigationRange = ModJemCalHelper::getNavigationRange($params);
$explicitNavigation = (int) $module->id === $req_modid
    && ($app->input->getInt('modjemcal_month') !== 0 || $app->input->getInt('modjemcal_year') !== 0);
$displayedMonth = ModJemCalHelper::navigationMonth((int) $req_year, (int) $req_month, $Month_offset, $navigationRange, $explicitNavigation);
$baseMonth = $displayedMonth->modify(sprintf('%+d months', -$Month_offset));
$req_year = (int) $baseMonth->format('Y');
$req_month = (int) $baseMonth->format('n');
$offset_year = (int) $displayedMonth->format('Y');
$offset_month = (int) $displayedMonth->format('n');
if ($Remember == 1 && ($explicitNavigation || $app->getUserState("modjemcal.month.".$module->id))) {
    $app->setUserState("modjemcal.month.".$module->id, $req_month);
    $app->setUserState("modjemcal.year.".$module->id, $req_year);
}

# Setting the previous and next month numbers
$prev_month_year = $req_year;
$next_month_year = $req_year;

$prev_month = $req_month - 1;
if ($prev_month < 1) {
    $prev_month = 12;
    --$prev_month_year;
}

$next_month = $req_month + 1;
if ($next_month > 12) {
    $next_month = 1;
    ++$next_month_year;
}

$prev_year = $req_year - 1;
$next_year = $req_year + 1;

# Requested URL
$uri   = Uri::getInstance();
$myurl = $uri->toString(array('query'));

//08/09/09 - Added Fix for sh404sef
if (empty($myurl)) {
    $request_link = $uri->toString(array('path')).'?';
} else {
    # Remove modjemcal params from url
    $request_link = $uri->toString(array('path')).$myurl;
    $request_link = preg_replace('/&modjemcal_(month|year|id)=\d+/i', '', $request_link);
}

$ajax_link = Uri::base().'?option=com_ajax&module=jem_cal&format=raw'.'&Itemid='.$Itemid;

# By default use links working on browsers with JavaScript disabled.
# Then let a JavaScript change this to ajax links.
$url_base_nojs = Route::_($request_link, false) . '&modjemcal_id='.$module->id;
$url_base_ajax = Route::_($ajax_link, false) . '&modjemcal_id='.$module->id;

# Create link params - template must concatenate one of the url_bases above and one of the props below.
$props_prev = '&modjemcal_month='.$prev_month.'&modjemcal_year='.$prev_month_year;
$props_next = '&modjemcal_month='.$next_month.'&modjemcal_year='.$next_month_year;
$props_home = '&modjemcal_month='.$today_month.'&modjemcal_year='.$today_year;
$props_prev_year = '&modjemcal_month='.$req_month.'&modjemcal_year='.$prev_year;
$props_next_year = '&modjemcal_month='.$req_month.'&modjemcal_year='.$next_year;

// Disabled controls retain their label and explanation, without an HTML or AJAX link.
foreach ([
    'props_prev' => [$prev_month_year, $prev_month],
    'props_next' => [$next_month_year, $next_month],
    'props_home' => [$today_year, $today_month],
    'props_prev_year' => [$prev_year, $req_month],
    'props_next_year' => [$next_year, $req_month],
] as $property => [$year, $month]) {
    if (!ModJemCalHelper::allowsMonth((int) $year, (int) $month, $Month_offset, $navigationRange)) {
        $$property = '';
    }
}
$disabledNavigation = JemCalendarNavigation::disabledAttributes();

# Get data
$params->set('module_id', $module->id); // used for debug log
JemLog::beginEventslistModuleTrace($module, $params);
try {
    $days = ModJemCalHelper::getDays($offset_year, $offset_month, $params);
} finally {
    JemLog::endEventslistModuleTrace();
}

$mod_name = 'mod_jem_cal';

# Add css
$layout = JemHelper::getModuleLayoutName($params->get('layout', 'default'));
JemHelper::loadModuleStyleSheet($mod_name, $layout);

$wa = Factory::getApplication()->getDocument()->getWebAssetManager()->useScript('jquery');

# Load icon font if needed
JemHelper::loadIconFont();

# Render
$moduleIntroText  = empty($module->in_ajax_call) ? JemHelper::renderModuleText($params, 'intro') : '';
$moduleFooterText = empty($module->in_ajax_call) ? JemHelper::renderModuleText($params, 'footer') : '';
echo $moduleIntroText;
require ModuleHelper::getLayoutPath($mod_name, $params->get('layout', 'default'));
echo $moduleFooterText;
JemHelper::loadModuleUserCss();
?>
