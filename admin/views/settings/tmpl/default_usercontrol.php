<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
?>
<div class="width-50 fltlft">
    <div class="width-100" style="padding: 10px 1vw;">
        <fieldset class="options-form">
            <legend><?php echo Text::_('COM_JEM_USER_CONTROL'); ?></legend>
            <ul class="adminformlist">
                <?php foreach ($this->form->getFieldset('usercontrol') as $field): ?>
                    <li><div class="label-form"><?php echo $this->form->renderfield($field->fieldname); ?></div></li>
                <?php endforeach; ?>
            </ul>
        </fieldset>
    </div>
    <div class="width-100" style="padding: 10px 1vw;">
        <fieldset class="options-form">
            <legend><?php echo Text::_('COM_JEM_AC_EVENTS'); ?></legend>
            <ul class="adminformlist">
                <?php foreach ($this->form->getFieldset('usercontrolacevent') as $field): ?>
                    <li><div class="label-form"><?php echo $this->form->renderfield($field->fieldname); ?></div></li>
                <?php endforeach; ?>
            </ul>
        </fieldset>
    </div>
</div>
<div class="width-50 fltrt">
    <div class="width-100" style="padding: 10px 1vw;">
        <fieldset class="options-form">
            <legend><?php echo Text::_('COM_JEM_REGISTRATION'); ?></legend>
            <ul class="adminformlist">
                <li><div class="label-form"><?php echo $this->form->renderfield('showfroregistra'); ?></div></li>
                <li><div class="label-form"><?php echo $this->form->renderfield('registration_reference_prefix'); ?></div></li>
                <li><div class="label-form"><?php echo $this->form->renderField('guest_booking_ip_limit'); ?></div></li>
                <li><div class="label-form"><?php echo $this->form->renderfield('desk_identity_fields'); ?></div></li>
                <li><div class="label-form"><?php echo $this->form->renderfield('regallowinvitation'); ?></div></li>
                <li><div class="label-form"><?php echo $this->form->renderfield('regallowcomments'); ?></div></li>
                <li><div class="label-form"><?php echo $this->form->renderfield('waitinglist_automatic'); ?></div></li>
                <li><div class="label-form"><?php echo $this->form->renderfield('waitinglist_strategy'); ?></div></li>
            </ul>
        </fieldset>
    </div>
    <div class="width-100" style="padding: 10px 1vw;">
        <fieldset class="options-form">
            <legend><?php echo Text::_('COM_JEM_AC_VENUES'); ?></legend>
            <ul class="adminformlist">
                <?php foreach ($this->form->getFieldset('usercontrolacvenue') as $field): ?>
                    <li><div class="label-form"><?php echo $this->form->renderfield($field->fieldname); ?></div></li>
                <?php endforeach; ?>
            </ul>
        </fieldset>
    </div>
</div><div class="clr"></div>
