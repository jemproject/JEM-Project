<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;

$occurrence = !empty($this->item->recurrence_first_id)
    || (!empty($this->item->series_id) && empty($this->item->custom_series_is_root));
?>
<?php if ($occurrence) : ?>
    <?php if (!empty($this->item->seriesAttachments)) : ?>
        <fieldset class="mb-3">
            <legend class="fs-6"><?php echo Text::_('COM_JEM_SERIES_ATTACHMENTS'); ?></legend>
            <p class="form-text"><?php echo Text::_('COM_JEM_SERIES_ATTACHMENTS_HINT'); ?></p>
            <?php foreach ($this->item->seriesAttachments as $shared) : ?>
                <div class="form-check">
                    <input type="hidden" name="jem_series_attachment[<?php echo (int) $shared->id; ?>]" value="0">
                    <input class="form-check-input" type="checkbox" id="jem-series-attachment-<?php echo (int) $shared->id; ?>"
                        name="jem_series_attachment[<?php echo (int) $shared->id; ?>]" value="1"<?php echo empty($shared->excluded) ? ' checked' : ''; ?>>
                    <label class="form-check-label" for="jem-series-attachment-<?php echo (int) $shared->id; ?>">
                        <?php echo $this->escape($shared->name ?: $shared->file); ?>
                        <?php if (!empty($shared->name) && $shared->name !== $shared->file) : ?>
                            <small>(<?php echo $this->escape($shared->file); ?>)</small>
                        <?php endif; ?>
                    </label>
                </div>
            <?php endforeach; ?>
        </fieldset>
    <?php endif; ?>
    <p class="form-text"><?php echo Text::_('COM_JEM_SERIES_ATTACHMENTS_LOCAL'); ?></p>
<?php else : ?>
    <p class="form-text"><?php echo Text::_('COM_JEM_SERIES_ATTACHMENTS_ROOT'); ?></p>
<?php endif; ?>
