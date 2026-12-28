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
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Router\Route;

/**
 * Raw: Category
 */
class JemViewCategory extends HtmlView
{
    /**
     * Creates the output for the Category view
     */
    public function display($tpl = null)
    {
        $settings  = JemHelper::config();
        $settings2 = JemHelper::globalattribs();
        $app       = Factory::getApplication();
        $jinput    = $app->input;

        $currentDate = explode('-', JemHelper::getJoomlaDate());
        list($year, $month) = JemHelper::normaliseCalendarMonth(
            $jinput->getInt('yearID', (int) $currentDate[0]),
            $jinput->getInt('monthID', (int) $currentDate[1])
        );

        $catid = (int)$jinput->getInt('id', 0);
        if (empty($catid)) {
            $catid = (int)$app->getParams()->get('id', 0);
        }
        $layout = $jinput->getCmd('layout', '');

        if ($layout === 'pdf') {
            $model = $this->getModel('Category');
            $model->setId($catid);
            $model->setState('list.start', 0);
            $model->setState('list.limit', 0);
            $category = $model->getCategory();

            if (empty($category)) {
                throw new \Exception(Text::_('JGLOBAL_CATEGORY_NOT_FOUND'), 404);
            }

            if (!JemFrontendAccess::enforceViewAccess(!empty($category->user_has_access_category), $app)) {
                return;
            }

            $description = Text::_('COM_JEM_NO_DESCRIPTION');
            if (!empty($category->description)) {
                $category->text = $category->description;
                $category->title = $category->catname ?? $category->title ?? Text::_('COM_JEM_CATEGORY');
                $params = $app->getParams();
                PluginHelper::importPlugin('content');
                $app->triggerEvent('onContentPrepare', array('com_jem.category', &$category, &$params, 0));
                $description = (string) $category->text;
            }

            $categoryName = trim((string) ($category->catname ?? $category->title ?? ''));
            if ($categoryName === '') {
                $categoryName = Text::_('COM_JEM_CATEGORY');
            }

            JemPdfView::renderCategoryDetail(
                $categoryName,
                $category,
                (array) $model->getChildren(),
                $model->getPdfEvents(),
                $description,
                'jem-category-' . $catid . '.pdf'
            );

            return;
        }

        if ($settings2->get('global_show_ical_icon','0')==1) {
            $categoryModel = $this->getModel('Category');
            $categoryModel->setId($catid);
            // Populate request defaults before applying the ID resolved from the menu.
            $categoryModel->getState();
            $categoryModel->setState('category.id', $catid);
            $categoryModel->setState('filter.req_catid', $catid);
            $categoryItem = $categoryModel->getCategory();

            if (empty($categoryItem)) {
                throw new \Exception(Text::_('JGLOBAL_CATEGORY_NOT_FOUND'), 404);
            }

            if (!JemFrontendAccess::enforceViewAccess(!empty($categoryItem->user_has_access_category), $app)) {
                return;
            }

            // Only calendar links request a month. List exports keep the category filters.
            $model = $categoryModel;
            if ($jinput->exists('yearID') || $jinput->exists('monthID')) {
                $model = $this->getModel('CategoryCal');
                $model->setId($catid);
                $model->setDate(sprintf('%04d-%02d-01', $year, $month));
            } else {
                $model->setState('filter.opendates', 0);
            }
            $model->getState();
            $model->setState('list.start', 0);
            $model->setState('list.limit', $settings->ical_max_items);
            $model->setState('filter.calendar_multiday', false);

            $rows = $model->getItems();

            // Reuse the authorized category, not the categories of an event with the same ID.
            $categoryName = trim((string) ($categoryItem->catname ?? ''));
            $categoryName = preg_replace('~[\x00-\x1F\x7F<>:"/\\\\|?*]+~u', '-', $categoryName) ?? '';
            if ($categoryName === '') {
                $categoryName = 'category-' . $catid;
            }

            $vcal     = JemHelper::getCalendarTool();
            $filename = 'events_category_' . $categoryName . '_' . $year . str_pad($month, 2, '0', STR_PAD_LEFT) . '.ics';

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
