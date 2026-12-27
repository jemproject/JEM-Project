<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Form\Field\ListField;
use Joomla\CMS\HTML\HTMLHelper;

require_once JPATH_SITE . '/components/com_jem/classes/eventslistmenupolicy.class.php';

class JFormFieldEventlistLayouts extends ListField
{
    protected $type = 'EventlistLayouts';

    protected function getOptions(): array
    {
        $options = parent::getOptions();
        $templates = glob(JPATH_SITE . '/templates/*', GLOB_ONLYDIR) ?: [];
        foreach (JemEventslistMenuPolicy::layoutFiles($templates) as $mode => $file) {
            $options[] = HTMLHelper::_('select.option', $mode, JemEventslistMenuPolicy::layoutLabel($mode));
        }

        return $options;
    }
}
