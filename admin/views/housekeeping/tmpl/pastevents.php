<?php
/**
 * @package    JEM
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */
defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

$preview = $this->pastEvents;
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
?>
<div class="card jem-housekeeping-tool">
    <div class="card-body">
        <h2 class="h4"><?php echo Text::_('COM_JEM_PAST_EVENTS'); ?></h2>
        <p><?php echo Text::_('COM_JEM_PAST_EVENTS_DESC'); ?></p>
        <form action="index.php" method="get" class="d-flex flex-wrap gap-3 align-items-end mb-4">
            <input type="hidden" name="option" value="com_jem">
            <input type="hidden" name="view" value="housekeeping">
            <input type="hidden" name="tool" value="pastevents">
            <input type="hidden" name="preview" value="1">
            <?php foreach (['from' => 'COM_JEM_PAST_EVENTS_FROM', 'to' => 'COM_JEM_PAST_EVENTS_TO'] as $name => $label) : ?>
                <div>
                    <label class="form-label" for="past-<?php echo $name; ?>"><?php echo Text::_($label); ?></label>
                    <input type="date" class="form-control" id="past-<?php echo $name; ?>" name="<?php echo $name; ?>"
                           max="<?php echo JemHelper::getJoomlaDate(-1); ?>" required value="<?php echo $escape($preview[$name] ?? ''); ?>">
                </div>
            <?php endforeach; ?>
            <button type="submit" class="btn btn-primary"><?php echo Text::_('COM_JEM_PAST_EVENTS_PREVIEW'); ?></button>
        </form>
        <?php if ($preview !== null) : ?>
            <?php if (!$preview['items']) : ?>
                <p class="alert alert-info"><?php echo Text::_('COM_JEM_PAST_EVENTS_EMPTY'); ?></p>
            <?php else : ?>
                <form action="<?php echo Route::_('index.php?option=com_jem&task=housekeeping.deletePastEvents'); ?>" method="post">
                    <div class="table-responsive">
                        <table class="table table-striped align-middle">
                            <caption class="caption-top"><?php echo Text::sprintf('COM_JEM_PAST_EVENTS_CAPTION', $preview['from'], $preview['to']); ?></caption>
                            <thead><tr>
                                <th scope="col"><?php echo Text::_('JGLOBAL_TITLE'); ?></th>
                                <th scope="col"><?php echo Text::_('COM_JEM_PAST_EVENTS_END'); ?></th>
                                <th scope="col"><?php echo Text::_('JSTATUS'); ?></th>
                            </tr></thead>
                            <tbody>
                            <?php foreach ($preview['items'] as $id => $event) : ?>
                                <tr>
                                    <td>
                                        <input type="checkbox" class="form-check-input" id="past-event-<?php echo $id; ?>"
                                               name="events[]" value="<?php echo $id; ?>" <?php echo $event['reason'] ? 'disabled' : ''; ?>>
                                        <label for="past-event-<?php echo $id; ?>">#<?php echo $id; ?> · <?php echo $escape($event['title']); ?></label>
                                    </td>
                                    <td><?php echo $escape($event['end']); ?></td>
                                    <td><?php echo Text::_($event['reason'] ?: 'COM_JEM_PAST_EVENTS_ELIGIBLE'); ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($this->pastNonce) : ?>
                        <div class="form-check my-3">
                            <input type="checkbox" required class="form-check-input" name="confirm" id="confirm-delete" value="1">
                            <label class="form-check-label" for="confirm-delete"><?php echo Text::_('COM_JEM_PAST_EVENTS_CONFIRM'); ?></label>
                        </div>
                        <input type="hidden" name="review_nonce" value="<?php echo $escape($this->pastNonce); ?>">
                        <?php echo HTMLHelper::_('form.token'); ?>
                        <button type="submit" class="btn btn-danger"><?php echo Text::_('COM_JEM_PAST_EVENTS_DELETE'); ?></button>
                    <?php endif; ?>
                </form>
            <?php endif; ?>
            <?php if ($preview['next']) : ?>
                <a class="btn btn-outline-secondary mt-3" href="<?php echo Route::_('index.php?option=com_jem&view=housekeeping&tool=pastevents&preview=1'
                    . '&from=' . $preview['from'] . '&to=' . $preview['to'] . '&after=' . $preview['next']); ?>">
                    <?php echo Text::_('COM_JEM_PAST_EVENTS_NEXT'); ?>
                </a>
            <?php endif; ?>
        <?php endif; ?>
    </div>
</div>
