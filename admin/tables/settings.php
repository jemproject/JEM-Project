<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Table\Table;
use Joomla\Registry\Registry;

/**
 * Compatibility adapter for sites that still have the single-row #__jem_settings table.
 * JemConfig stores current settings in #__jem_config.
 */
class JemTableSettings extends Table
{
    public function __construct(&$db)
    {
        parent::__construct('#__jem_settings', 'id', $db);
    }

    /**
     * Validators
     */
    public function check()
    {
        return true;
    }

    /**
     * Overloaded the store method
     */
    public function store($updateNulls = false)
    {
        return parent::store($updateNulls);
    }

    /**
     * Encode registry fields for the legacy table.
     */
    public function bind($array, $ignore = '')
    {
        if (isset($array['globalattribs']) && is_array($array['globalattribs']))
        {
            $registry = new Registry;
            $registry->loadArray($array['globalattribs']);
            $array['globalattribs'] = (string) $registry;
        }

        if (isset($array['css']) && is_array($array['css']))
        {
            $registrycss = new Registry;
            $registrycss->loadArray($array['css']);
            $array['css'] = (string) $registrycss;
        }

        //don't override without calling base class
        return parent::bind($array, $ignore);
    }
}
?>
