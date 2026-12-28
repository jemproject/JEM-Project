<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\MVC\View\HtmlView;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Router\Route;

/**
 * Raw: Venue
 */
class JemViewVenue extends HtmlView
{
    /**
     * Creates the output for the Venue view
     */
    public function display($tpl = null)
    {
        $settings  = JemHelper::config();
        $settings2 = JemHelper::globalattribs();

        $app          = Factory::getApplication();
        $jinput       = $app->input;

        $currentDate = explode('-', JemHelper::getJoomlaDate());
        list($year, $month) = JemHelper::normaliseCalendarMonth(
            $jinput->getInt('yearID', (int) $currentDate[0]),
            $jinput->getInt('monthID', (int) $currentDate[1])
        );

        $layout = $jinput->getCmd('layout', '');

        if ($layout === 'pdf' && $jinput->getBool('venue_calendar_pdf', false)) {
            $venue = $this->get('Venue');

            if (empty($venue)) {
                throw new \Exception(Text::_('COM_JEM_VENUE_ERROR_VENUE_NOT_FOUND'), 404);
            }

            if (!JemFrontendAccess::enforceViewAccess(!empty($venue->user_has_access_venue), $app)) {
                return;
            }

            $model = $this->getModel('VenueCal');
            $model->setState('list.start', 0);
            $model->setState('list.limit', 0);
            $model->setDate(sprintf('%04d-%02d-01', $year, $month));
            $venueid = $jinput->getInt('id');

            JemPdfView::renderMonthlyCalendar(
                (string) $venue->venue . ' - ' . $year . '-' . str_pad((string) $month, 2, '0', STR_PAD_LEFT),
                (array) $model->getItems(),
                'jem-venue-' . $venueid . '-' . $year . str_pad((string) $month, 2, '0', STR_PAD_LEFT) . '.pdf',
                $year,
                $month,
                $app->getParams()
            );

            return;
        }

        if ($layout === 'pdf') {
            $model = $this->getModel();
            $model->setState('list.start', 0);
            $model->setState('list.limit', 0);
            $venue = $this->get('Venue');

            if (empty($venue)) {
                throw new \Exception(Text::_('COM_JEM_VENUE_ERROR_VENUE_NOT_FOUND'), 404);
            }

            if (!JemFrontendAccess::enforceViewAccess(!empty($venue->user_has_access_venue), $app)) {
                return;
            }

            if (trim((string) $venue->locdescription) !== '' && trim((string) $venue->locdescription) !== '<br>') {
                $venue->text = $venue->locdescription;
                $venue->title = $venue->venue;
                $params = $app->getParams();
                PluginHelper::importPlugin('content');
                $app->triggerEvent('onContentPrepare', array('com_jem.venue', &$venue, &$params, 0));
                $venue->locdescription = $venue->text;
            }

            if (!empty($venue->url) && !preg_match('%^http(s)?://%', $venue->url)) {
                $venue->url = 'https://' . $venue->url;
            }

            $rows = $model->getItems();
            $alias = trim((string) ($venue->slug ?: $venue->id));
            $alias = preg_replace('/[^a-zA-Z0-9_-]+/', '-', $alias);

            JemPdfView::renderVenueDetail(
                trim((string) $venue->venue) !== '' ? (string) $venue->venue : Text::_('COM_JEM_VENUE'),
                $venue,
                (array) $rows,
                $app->getParams(),
                'jem-venue-' . $alias . '.pdf'
            );

            return;
        }

        if ($settings2->get('global_show_ical_icon','0')==1) {
            $venue = $this->get('Venue');

            if (empty($venue)) {
                throw new \Exception(Text::_('COM_JEM_VENUE_ERROR_VENUE_NOT_FOUND'), 404);
            }

            if (!JemFrontendAccess::enforceViewAccess(!empty($venue->user_has_access_venue), $app)) {
                return;
            }

            // Only calendar links request a month. List exports keep the venue filters.
            $byMonth = $jinput->exists('yearID') || $jinput->exists('monthID');
            $model = $this->getModel($byMonth ? 'VenueCal' : 'Venue');
            if ($byMonth) {
                $model->setDate(sprintf('%04d-%02d-01', $year, $month));
            }
            $model->getState();
            if (!$byMonth) {
                $model->setState('filter.opendates', 0);
            }
            $model->setState('list.start', 0);
            $model->setState('list.limit', $settings->ical_max_items);
            $model->setState('filter.calendar_multiday', false);
            $rows = $model->getItems();
            $venueid = (int) $venue->id;

            // initiate new CALENDAR
            $vcal     = JemHelper::getCalendarTool();
            $filename = "events_venue_" . $venueid . "_" . $year . str_pad($month, 2, '0', STR_PAD_LEFT) . ".ics";

            if (!empty($rows)) {
                foreach ($rows as $row) {
                    JemHelper::icalAddEvent($vcal, $row);
                }
            }

            // generate and redirect output to user browser
            JemHelper::sendCalendar($vcal, $filename);
        }
    }
}
