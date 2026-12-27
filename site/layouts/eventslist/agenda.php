<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

?>
<?php if ($initial) : ?>
<div class="jem-result-sort"><?= $sorting ?></div>
<div class="jem-agenda" data-jem-results>
<?php endif; ?>
<?php $lastDay = null; ?>
<?php foreach ($events as $event) : ?>
    <?php if ($event['month']) : ?>
        <h3 class="jem-result-month row-month"><?= $event['month'] ?></h3>
    <?php endif; ?>
    <?php if ($event['dayKey'] !== $lastDay) : ?>
        <h4 data-jem-day="<?= $event['dayKey'] ?>"><?= $event['day'] ?></h4>
        <?php $lastDay = $event['dayKey']; ?>
    <?php endif; ?>
    <article class="<?= $event['class'] ?>">
        <div class="jem-result-time"><?= $event['time'] ?></div>
        <div class="jem-result-body">
            <?php foreach ($event['fields'] as $name => $html) : ?>
                <?php if ($html !== '' && $name !== 'date') : ?>
                    <div class="jem-result-<?= $name ?>"><?= $html ?></div>
                <?php endif; ?>
            <?php endforeach; ?>
        </div>
    </article>
<?php endforeach; ?>
<?php if ($initial) : ?>
    <?php if (!$events) : ?>
        <p><?= $emptyText ?></p>
    <?php endif; ?>
</div>
<?php endif; ?>
