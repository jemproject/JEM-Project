<?php
/** Exact seat choices for the owner's cancellation; included only when occupied seats exist. @package JEM */
defined('_JEXEC') or die;
use Joomla\CMS\Language\Text;
use Joomla\CMS\HTML\HTMLHelper;
HTMLHelper::_('script', 'com_jem/seat-cancellation.js', ['version' => 'auto', 'relative' => true], ['defer' => true]);
?>
<fieldset class="jem-cancellation-areas my-3" data-cancel-seats hidden disabled>
    <legend><?php echo Text::_('COM_JEM_SEATING_CANCEL_CHOOSE'); ?></legend>
    <?php require __DIR__ . '/seat-cancellation-list.php'; ?>
</fieldset>
