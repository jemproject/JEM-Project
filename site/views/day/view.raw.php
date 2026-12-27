<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\View\HtmlView;

/**
 * Raw: Day
 */
class JemViewDay extends HtmlView
{
    /**
     * Creates the PDF output for the Day view.
     */
    public function display($tpl = null)
    {
        $app = Factory::getApplication();

        if ($app->input->getCmd('layout', '') !== 'pdf') {
            $app->close();

            return;
        }

        $model = $this->getModel();
        $requestDate = $app->input->getCmd('id', '');

        if ($model && method_exists($model, 'setDate')) {
            $model->setDate($requestDate);
        }

        // Initialise saved filters and paging before requesting the full selected interval.
        $model->getState();
        $model->setState('list.start', 0);
        $model->setState('list.limit', 0);

        $menuitem = $app->getMenu()->getActive();
        $params = $app->getParams('com_jem');
        $isDayMenu = $menuitem
            && ($menuitem->query['option'] ?? '') === 'com_jem'
            && ($menuitem->query['view'] ?? '') === 'day';

        if ($isDayMenu && method_exists($menuitem, 'getParams')) {
            foreach ($menuitem->getParams()->toArray() as $key => $value) {
                $params->set($key, $value);
            }
        }

        $menuLayout = $isDayMenu ? (string) ($menuitem->query['layout'] ?? '') : '';
        $sourceLayout = $app->input->getCmd('day_pdf_layout', '');
        // Old export URLs use the matching menu; only supported source markers override it.
        $pdfLayout = in_array($sourceLayout, ['timeline', 'default'], true) ? $sourceLayout : $menuLayout;
        $isTimelinePdf = $pdfLayout === 'timeline';
        $day = $this->get('Day');
        $title = $isTimelinePdf ? Text::_('COM_JEM_DAY_VIEW_TIMELINE_TITLE') : Text::_('COM_JEM_DAY_VIEW');

        // getItems() enforces the calendar bounds and visibility before we decide whether to export.
        $rows = (array) $model->getItems();
        if (!$rows) {
            http_response_code(204);
            header('Cache-Control: private, no-store');
            $app->close();

            return;
        }

        if ($isTimelinePdf) {
            JemPdfView::renderDayTimeline($title, $rows, 'jem-day-timeline.pdf', (string) $day, $params);

            return;
        }

        JemPdfView::renderEventList($title, $rows, 'jem-day.pdf', 'calendar', (string) $day);
    }
}
