<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
?>

<div id="jem" class="jem_eventslist<?php echo $this->pageclass_sfx; ?>">
    <div class="buttons">
        <?php

        if (!$this->task) {
            $this->task = ($this->params->get('show_archived_events') ? 'archive' : '');
        }
        $btn_params = array('task' => $this->task, 'print_link' => $this->print_link, 'archive_link' => $this->archive_link);
        echo JemOutput::createButtonBar($this->getName(), $this->permissions, $btn_params);
        ?>
    </div>

    <?php
    if ($this->params->get('show_page_heading', 1)) : ?>
        <h1 class="componentheading">
            <?php
            echo $this->escape($this->params->get('page_heading')); ?>
        </h1>
    <?php
    endif; ?>

    <div class="clr"></div>

    <?php
    if ($this->params->get('showintrotext')) : ?>
        <div class="description no_space floattext">
            <?php
            echo $this->params->get('introtext'); ?>
        </div>
    <?php
    endif; ?>

    <!--table-->
    <hr class="jem-hr" style="display: none;"/>

    <form action="<?php
    echo htmlspecialchars($this->action); ?>" method="post" name="adminForm" id="adminForm">
        <?php
        echo $this->loadTemplate(empty($this->eventPresentation) ? 'events_table' : 'events_display'); ?>

        <input type="hidden" name="filter_order" value="<?php
        echo $this->lists['order']; ?>"/>
        <input type="hidden" name="filter_order_Dir" value="<?php
        echo $this->lists['order_Dir']; ?>"/>
        <input type="hidden" name="task" value="<?php
        echo $this->task; ?>"/>
        <input type="hidden" name="view" value="eventslist"/>
        <?php echo HTMLHelper::_('form.token'); ?>
    </form>
    
    <?php $showMoreButton = ((int) $this->params->get('show_more_button', 0) === 1); ?>
    <?php if ($showMoreButton) : ?>
        <noscript>
            <div class="pagination">
                <?php
                echo $this->pagination->getPagesLinks(); ?>
            </div>
        </noscript>
    <?php else : ?>
        <div class="pagination">
            <?php
            echo $this->pagination->getPagesLinks(); ?>
        </div>
    <?php endif; ?>

    <hr class="jem-hr" style="display: none;"/>

    <?php
    if ($this->params->get('showfootertext')) : ?>
        <div class="description no_space floattext">
            <?php
            echo $this->params->get('footertext'); ?>
        </div>
    <?php
    endif; ?>

    <!--footer-->
    <div class="copyright">
        <?php
        echo JemOutput::footer(); ?>
    </div>
</div>
