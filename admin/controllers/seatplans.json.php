<?php
/** @package JEM @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL */
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;

// Restrict JSON dispatch to the editor API; service ACL and POST checks still apply.
if (!in_array(strtolower(Factory::getApplication()->input->getCmd('task', '')),
    ['area', 'draft', 'save', 'publish'], true)) {
    throw new RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
}

require_once __DIR__ . '/seatplans.php';
