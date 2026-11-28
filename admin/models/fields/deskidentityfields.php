<?php
/** @package JEM */
defined('_JEXEC') or die;
use Joomla\CMS\Factory;
use Joomla\CMS\Form\Field\ListField;

/** Explicitly opt in non-secret user fields used for exact cashier identity lookup. */
class JFormFieldDeskIdentityFields extends ListField
{
    protected $type = 'DeskIdentityFields';

    /** @return array Published scalar user fields; passwords and arbitrary contexts are excluded. */
    protected function getOptions()
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        return $db->setQuery("SELECT id AS value,title AS text FROM #__fields WHERE context='com_users.user'"
            . " AND state=1 AND type IN ('text','telephone','integer') ORDER BY title,id")->loadObjectList();
    }
}
