<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Form\Field\FileField;
use Joomla\CMS\Language\Text;

require_once JPATH_SITE . '/components/com_jem/classes/imagecamera.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/imagefilenamepolicy.class.php';

/**
 * File upload field enhanced with the shared JEM camera popup.
 */
class JFormFieldJemimagefile extends FileField
{
    protected $type = 'Jemimagefile';

    protected function getInput()
    {
        $profile = (string) ($this->element['imageprofile'] ?? 'event_intro');
        $clearSelectId = (string) ($this->element['clearselect'] ?? '');
        $removeFieldId = (string) ($this->element['removefield'] ?? '');
        $resolutionFieldId = (string) ($this->element['resolutionfield'] ?? '');
        $settings = JemHelper::config();
        $input = preg_replace('/<br\s*\/?>.*$/is', '', parent::getInput());
        $resource = $profile === 'venue' ? 'venue' : ($profile === 'category' ? 'category' : 'event');

        $eventImage = $resource === 'event' && in_array($this->fieldname, ['userfile', 'fulluserfile'], true);
        $mode = JemImageFilenamePolicy::mode($settings, $eventImage ? $resource : '');
        $paste = '';
        if ($eventImage) {
            $paste = '<div class="jem-image-paste" data-jem-paste-for="' . htmlspecialchars($this->id, ENT_QUOTES, 'UTF-8')
                . '" tabindex="0" role="group" aria-label="' . htmlspecialchars(Text::_('COM_JEM_IMAGE_PASTE_ZONE'), ENT_QUOTES, 'UTF-8') . '">'
                . '<input type="hidden" name="jem_image_pasted[' . htmlspecialchars($this->fieldname, ENT_QUOTES, 'UTF-8') . ']" value="0">'
                . '<span>' . Text::_('COM_JEM_IMAGE_PASTE_ZONE') . '</span>'
                . '<button type="button" class="btn btn-sm btn-outline-primary" hidden>'
                . Text::_('COM_JEM_IMAGE_PASTE') . '</button><output role="status"></output></div>';
        }

        $filenameControls = $eventImage || $mode === JemImageFilenamePolicy::ORIGINAL
            ? JemImageFilenamePolicy::renderControls(
                (string) $this->fieldname,
                $resource,
                (string) $this->id,
                (string) ($this->form ? $this->form->getValue('image_path', null, '') : ''),
                (int) ($this->form ? $this->form->getValue('id', null, 0) : 0),
                (int) ($this->form ? $this->form->getValue('parent_id', null, 1) : 1),
                $eventImage ? $mode : ''
            )
            : '';

        return '<div class="jem-image-source-controls">'
            . '<div class="jem-image-file-input">' . $input . '</div>'
            . JemImageCamera::button(
                (string) $this->id,
                $profile,
                $settings,
                $clearSelectId,
                $removeFieldId,
                '',
                $resolutionFieldId
            )
            . '</div>'
            . $paste
            . $filenameControls;
    }
}
