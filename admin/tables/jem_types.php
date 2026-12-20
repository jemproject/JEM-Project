<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Filter\OutputFilter;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Table\Table;
use Joomla\Registry\Registry;

class jem_types extends Table
{
    public $id             = null;
    public $name           = '';
    public $alias          = '';
    public $description    = null;
    public $base_language  = '';
    public $translation_languages = null;
    public $translations   = null;
    public $entity         = 1;
    public $icon           = null;
    public $color          = null;
    public $published      = 1;
    public $ordering       = 0;
    public $access         = 1;
    // Compatibility column only: a Type is shared by all content languages.
    public $language       = '*';
    public $checked_out    = null;
    public $checked_out_time = null;
    public $created        = null;
    public $created_by     = 0;
    public $modified       = null;
    public $modified_by    = 0;
    public $attribs        = null;

    public function __construct(&$db)
    {
        parent::__construct('#__jem_types', 'id', $db);
    }

    public function bind($array, $ignore = '')
    {
        // Retain the original text's language when editing or importing an existing Type.
        if (!empty($this->id) && trim((string) $this->base_language) !== '') {
            $array['base_language'] = $this->base_language;
        }
        $array['language'] = '*';
        if (isset($array['attribs']) && is_array($array['attribs'])) {
            $registry = new Registry;
            $registry->loadArray($array['attribs']);
            $array['attribs'] = (string) $registry;
        }

        if (isset($array['translations']) && is_array($array['translations'])) {
            $array['translations'] = json_encode($array['translations'], JSON_UNESCAPED_UNICODE);
        }

        if (isset($array['translation_languages']) && is_array($array['translation_languages'])) {
            $array['translation_languages'] = implode(',', array_filter(array_map('trim', $array['translation_languages'])));
        }

        return parent::bind($array, $ignore);
    }

    public function check()
    {
        $this->language = '*';
        $this->name = trim((string) $this->name);

        if (!trim($this->name)) {
            $this->setError(Text::_('COM_JEM_TYPE_ERROR_NAME_REQUIRED'));
            return false;
        }

        $alias = OutputFilter::stringURLSafe($this->name);
        if (empty($this->alias) || $this->alias === $alias) {
            $this->alias = $alias;
        }

        $this->entity = (int) $this->entity;
        if (!in_array($this->entity, array(1, 2, 3, 4), true)) {
            $this->entity = 1;
        }

        // Archived and trashed Types must keep their state on an ordinary edit.
        $state = (int) $this->published;
        $this->published = in_array($state, [-2, 0, 1, 2], true) ? $state : 0;
        $this->ordering  = (int) $this->ordering;
        $this->access    = max(1, (int) $this->access);
        $this->created_by = (int) $this->created_by;
        $this->modified_by = (int) $this->modified_by;

        if (!empty($this->translations)) {
            json_decode((string) $this->translations);
            if (json_last_error() !== JSON_ERROR_NONE) {
                $this->setError(Text::_('COM_JEM_TYPE_ERROR_INVALID_TRANSLATIONS'));
                return false;
            }
        }

        if (empty($this->created)) {
            $this->created = Factory::getDate()->toSql();
        }

        if (empty($this->created_by)) {
            $user = Factory::getApplication()->getIdentity();
            $this->created_by = (int) ($user->id ?? 0);
        }

        return true;
    }
}
