<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;

?>
<?php if ($initial) : ?>
<div class="jem-results-scroll">
    <table class="jem-results-table" aria-label="<?= htmlspecialchars(Text::_('COM_JEM_EVENTS'), ENT_QUOTES, 'UTF-8') ?>">
        <thead><tr>
        <?php foreach ($headers as $label) : ?>
            <th scope="col"><?= $label ?></th>
        <?php endforeach; ?>
        </tr></thead>
        <tbody data-jem-results>
<?php endif; ?>
<?php foreach ($events as $event) : ?>
    <?php if ($event['month']) : ?>
        <tr class="jem-result-month"><th colspan="<?= count($event['fields']) ?>"><span class="row-month"><?= $event['month'] ?></span></th></tr>
    <?php endif; ?>
    <tr class="<?= $event['class'] ?>">
        <?php foreach ($event['fields'] as $name => $html) : ?>
            <td class="jem-result-<?= $name ?>"><?= $html ?></td>
        <?php endforeach; ?>
    </tr>
<?php endforeach; ?>
<?php if ($initial) : ?>
        <?php if (!$events) : ?>
            <tr><td colspan="<?= count($headers) ?>"><?= $emptyText ?></td></tr>
        <?php endif; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
