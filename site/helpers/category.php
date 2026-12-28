<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Categories\Categories;
use Joomla\CMS\Categories\CategoryInterface;

/**
 * Joomla Fields asks for the event category service when binding the form.
 * JEM categories are independent of Joomla's category tree.
 */
class JemEventCategories implements CategoryInterface
{
    public function get($id = 'root', $forceload = false)
    {
        return null;
    }
}

/**
 * Content Component Category Tree
 */
class JEM2Categories extends Categories
{
    public function __construct($options = array())
    {
        $options['table'] = '#__jem_categories';
        $options['extension'] = 'com_jem';
        parent::__construct($options);
    }
}
