<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;

$presentation = $this->eventPresentation;
if (Factory::getApplication()->input->getBool('print')) {
    $presentation['files'] = array_intersect_key($presentation['files'], [$presentation['default'] => true]);
}
$params = $this->params;
$jemsettings = $this->jemsettings;
$settings = $this->settings;
$itemDisplay = $this->itemDisplay;
$lists = $this->lists;
$previousYearMonth = '';
$items = (array) $this->rows;

require JPATH_SITE . '/components/com_jem/layouts/eventslist_results.php';
