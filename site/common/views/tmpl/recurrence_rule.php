<?php
/**
 * @package JEM
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;

$intervals = [
    1 => Text::_('COM_JEM_REPEAT_DAYS'),
    2 => Text::_('COM_JEM_REPEAT_WEEKS'),
    3 => Text::_('COM_JEM_REPEAT_MONTHS'),
    4 => Text::_('COM_JEM_REPEAT_WEEK_POSITION'),
    5 => Text::_('COM_JEM_REPEAT_YEARS'),
    6 => Text::_('COM_JEM_REPEAT_MONTHS'),
    'weekdays' => Text::_('COM_JEM_RECURRENCE_WEEKLY_DAYS'),
    'lastDays' => Text::_('COM_JEM_REPEAT_LAST_DAYS'),
];
$today = new DateTimeImmutable('now', new DateTimeZone('UTC'));
foreach ([1 => 'day', 'week', 'month', 'week', 'year', 'lastday'] as $type => $unit) {
    $months = (int) $this->jemsettings->{'recurrence_anticipation_' . $unit};
    $limit = $today->modify('+' . $months . ' months')->format('d-m-Y');
    $intervals['limits'][$type] = Text::sprintf('COM_JEM_REPEAT_GENERATION', $limit);
}
?>
<div id="jem-repeat-editor" class="jem-repeat-editor">
    <div class="jem-repeat-rule">
        <div>
            <?php echo $this->form->getLabel('recurrence_type'); ?>
            <?php echo $this->form->getInput('recurrence_type', null, $recurrenceRule->recurrence_type); ?>
        </div>
        <div id="recurrence_output" data-intervals="<?php echo htmlspecialchars(json_encode($intervals), ENT_QUOTES, 'UTF-8'); ?>"></div>
    </div>
    <div id="counter_row" style="display: none;">
        <?php require __DIR__ . '/recurrence_end.php'; ?>
        <small id="jem-generation-limit" class="form-text jem-repeat-note"></small>
        <div class="mt-3">
            <?php echo $this->form->renderField('recurrence_exclusions'); ?>
        </div>
    </div>
    <?php if (empty($this->item->recurrence_first_id) && empty($this->item->recurr_bak->recurrence_first_id)
        && (empty($this->item->series_id) || !empty($this->item->custom_series_is_root))) : ?>
        <div id="jem-series-period" hidden>
            <?php echo $this->form->getLabel('series_period'); ?>
            <?php echo $this->form->getInput('series_period'); ?>
            <small class="form-text d-block"><?php echo Text::_('COM_JEM_SERIES_PERIOD_DESC'); ?></small>
        </div>
    <?php endif; ?>
</div>
