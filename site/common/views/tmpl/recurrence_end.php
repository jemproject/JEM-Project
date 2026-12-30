<?php
/**
 * @package JEM
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;

$byCount = $this->form->getValue('recurrence_end_mode') === 'count';
?>
<div class="jem-recurrence-end d-flex flex-wrap align-items-start gap-2">
    <div>
        <?php echo $this->form->getLabel('recurrence_end_mode'); ?>
        <?php echo $this->form->getInput('recurrence_end_mode'); ?>
    </div>
    <div data-jem-end-date<?php echo $byCount ? ' hidden' : ''; ?>>
        <?php echo $this->form->getLabel('recurrence_limit_date'); ?>
        <?php echo $this->form->getInput('recurrence_limit_date'); ?>
    </div>
    <div data-jem-end-count<?php echo $byCount ? '' : ' hidden'; ?>>
        <?php echo $this->form->getLabel('recurrence_occurrences'); ?>
        <?php echo $this->form->getInput('recurrence_occurrences'); ?>
    </div>
</div>
<div data-jem-count-info<?php echo $byCount ? '' : ' hidden'; ?>>
    <small><?php echo Text::_('COM_JEM_RECURRENCE_COUNT_HINT'); ?></small>
</div>
<div aria-live="polite">
    <output class="d-block" data-jem-count-summary></output>
    <div class="fw-semibold" data-jem-session-progress></div>
</div>
<details class="mt-1" data-jem-skipped hidden>
    <summary></summary>
    <ul class="mb-0"></ul>
</details>
