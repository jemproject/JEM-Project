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
<div class="jem-cards" data-jem-results>
<?php endif; ?>
<?php foreach ($events as $event) : ?>
    <?php if ($event['month']) : ?>
        <h3 class="jem-result-month row-month"><?= $event['month'] ?></h3>
    <?php endif; ?>
    <article class="<?= $event['class'] ?>">
        <?php foreach ($event['fields'] as $name => $html) : ?>
            <?php if ($html !== '') : ?>
                <div class="jem-result-<?= $name ?>"><?= $html ?></div>
            <?php endif; ?>
        <?php endforeach; ?>
    </article>
<?php endforeach; ?>
<?php if ($initial) : ?>
    <?php if (!$events) : ?>
        <p><?= $emptyText ?></p>
    <?php endif; ?>
</div>
<?php endif; ?>
