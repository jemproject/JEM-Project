<?php
/** @package JEM @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL */
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Toolbar\ToolbarHelper;

require_once JPATH_ADMINISTRATOR . '/components/com_jem/classes/seatplans.class.php';

/** Independent backend library and visual editor for reusable venue seating plans. */
class JemViewSeatplans extends JemAdminView
{
    public array $layouts = [];
    public ?array $overview = null;
    public int $venueId = 0;
    public string $search = '';

    /** @param string|null $tpl Template suffix. @return void */
    public function display($tpl = null)
    {
        if (!JemHelperBackend::can('venue', 'access')) {
            throw new RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }
        $input = Factory::getApplication()->input;
        $service = new JemSeatPlanService();
        $this->venueId = $input->getInt('venue_id', 0);
        $this->search = $input->getString('search', '');
        $this->layouts = $service->layouts($this->venueId, $this->search);
        $layoutId = $input->getInt('layout_id', 0);
        if ($layoutId > 0) {
            $this->overview = $service->overview($layoutId);
        }
        ToolbarHelper::title(Text::_('COM_JEM_SEATPLAN_TITLE'), 'map');
        parent::display($tpl);
    }
}
