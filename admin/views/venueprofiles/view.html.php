<?php
/**
 * @package JEM
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */
defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Toolbar\ToolbarHelper;

/** Backend inventory of the configuration profiles belonging to each venue. */
class JemViewVenueprofiles extends JemAdminView
{
    public $items = [];
    public $state = null;

    /**
     * Require venue management access and the Advanced capacity feature.
     * @param string|null $tpl Optional template suffix.
     * @return void
     */
    public function display($tpl = null)
    {
        if (!JemHelperBackend::can('venue', 'access')
            || !JemFeaturePolicy::current()->allows(JemFeaturePolicy::FEATURE_VENUE_CAPACITY)) {
            throw new RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }
        $this->items = $this->get('Items');
        $this->state = $this->get('State');
        $this->pagination = $this->get('Pagination');
        if ($errors = $this->get('Errors')) {
            throw new RuntimeException(implode("\n", $errors), 500);
        }
        ToolbarHelper::title(Text::_('COM_JEM_VENUE_PROFILES_TITLE'), 'location');
        parent::display($tpl);
    }
}
