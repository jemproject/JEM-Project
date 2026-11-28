<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Router\Route;
use Joomla\String\StringHelper;

HTMLHelper::addIncludePath(JPATH_COMPONENT_ADMINISTRATOR.'/helpers/html');

$colspan = ($this->event->waitinglist ? 10 : 9);

$detaillink = Route::_(JemHelperRoute::getEventRoute($this->event->id.':'.$this->event->alias));

$namefield = $this->settings->get('global_regname', '1') ? 'name' : 'username';
$namelabel = $this->settings->get('global_regname', '1') ? 'COM_JEM_NAME' : 'COM_JEM_USERNAME';
?>
<style>
    <?php if (!empty($this->isModal)) : ?>
    body {
        background: #fff !important;
        overflow: auto !important;
    }

    body > .container-header,
    body > .container-footer,
    .container-header,
    .container-footer,
    .site-grid > .container-sidebar-left,
    .site-grid > .container-sidebar-right,
    .container-sidebar-left,
    .container-sidebar-right,
    .sidebar-left,
    .sidebar-right,
    aside {
        display: none !important;
    }

    .site-grid,
    .grid-child,
    .container-component,
    main {
        display: block !important;
        max-width: none !important;
        width: 100% !important;
    }

    .container-component {
        padding: 0 !important;
    }
    <?php endif; ?>

    #jem.jem_attendees #jem_filter {
        display: grid;
        grid-template-columns: auto minmax(7rem, auto) minmax(14rem, 1fr) auto auto auto minmax(7rem, auto) auto minmax(4.5rem, auto);
        align-items: center;
        gap: .5rem;
        clear: both;
        width: 100%;
        max-width: none;
        margin: 0;
        padding: .75rem;
        box-sizing: border-box;
    }

    #jem.jem_attendees #jem_filter .jem_fleft,
    #jem.jem_attendees #jem_filter .jem_fright {
        display: contents;
        float: none;
        margin: 0;
    }

    #jem.jem_attendees #jem_filter #filter_search {
        min-width: 10rem;
        width: 100%;
    }

    #jem.jem_attendees #jem_filter select {
        min-width: 5.5rem;
        width: auto;
    }

    #jem.jem_attendees #jem_filter button,
    #jem.jem_attendees #jem_filter label {
        white-space: nowrap;
    }

    @media (max-width: 900px) {
        #jem.jem_attendees #jem_filter {
            grid-template-columns: auto minmax(7rem, auto) minmax(12rem, 1fr) auto auto;
        }

        #jem.jem_attendees #jem_filter #filter_search {
            min-width: 0;
        }
    }

    @media (max-width: 640px) {
        #jem.jem_attendees #jem_filter {
            grid-template-columns: 1fr;
            align-items: stretch;
        }

        #jem.jem_attendees #jem_filter select,
        #jem.jem_attendees #jem_filter button {
            width: 100%;
        }
    }
</style>
<script>
    function tableOrdering(order, dir, view)
    {
        var form = document.getElementById("adminForm");

        form.filter_order.value     = order;
        form.filter_order_Dir.value = dir;
        form.submit(view);
    }
</script>
<script>
    function jSelectUsers_newusers(ids, count, status, places, eventid, seriesbooking) {
        var form = document.getElementById('adminForm');
        var values = {status: status, places: places, uids: ids, series: seriesbooking};

        Object.keys(values).forEach(function (name) {
            var input = form.querySelector('input[name="' + name + '"]');

            if (!input) {
                input = document.createElement('input');
                input.type = 'hidden';
                input.name = name;
                form.appendChild(input);
            }

            input.value = values[name];
        });

        form.querySelector('input[name="id"]').value = eventid;
        form.querySelector('input[name="task"]').value = 'attendees.attendeeadd';
        form.submit();
    }
</script>

<div id="jem" class="jem_attendees<?php echo $this->pageclass_sfx;?>">
    <div class="buttons">
        <?php
        $permissions = new stdClass();
        $permissions->canAddUsers = true;
        $btn_params = array('print_link' => $this->print_link, 'id' => $this->event->id);
        echo JemOutput::createButtonBar($this->getName(), $permissions, $btn_params);
        ?>
    </div>

    <?php if ($this->params->get('show_page_heading', 1)) : ?>
    <h1 class="componentheading">
        <?php echo $this->escape($this->params->get('page_heading')); ?>
    </h1>
    <?php endif; ?>

    <div class="clr"></div>

    <?php if ($this->params->get('showintrotext')) : ?>
    <div class="description no_space floattext">
        <?php echo $this->params->get('introtext'); ?>
    </div>
    <?php endif; ?>

    <h2><?php echo $this->escape($this->event->title) . JemOutput::eventStatusNotice($this->event); ?></h2>

    <form action="<?php echo htmlspecialchars($this->action); ?>"  method="post" name="adminForm" id="adminForm">
        <table class="adminlist">
            <tr>
                <td style="width: 80%">
                    <b><?php echo Text::_('COM_JEM_TITLE').':'; ?></b>&nbsp;
                    <a href="<?php echo $detaillink ; ?>"><?php echo $this->escape($this->event->title) . JemOutput::eventStatusNotice($this->event); ?></a> <?php echo ($this->event->recurrence_type || !empty($this->event->series_id)) ? '<i class="fa fa-fw fa-refresh jem-recurrenceicon"></i>':'' ;?>
                    <br>
                    <b><?php echo Text::_('COM_JEM_DATE').':'; ?></b>&nbsp;<?php
                        echo JemOutput::formatLongDateTime($this->event->dates, $this->event->times, $this->event->enddates, $this->event->endtimes, $this->settings->get('global_show_timedetails', 1)); ?>
                </td>
            </tr>
        </table>
        <br>

        <div id="jem_filter" class="floattext">
            <div class="jem_fleft jem-attendees-search">
                <label for="filter"><?php echo Text::_('COM_JEM_SEARCH'); ?></label>
                <?php echo $this->lists['filter'].'&nbsp;'; ?>
                <input type="text" name="filter_search" id="filter_search" value="<?php echo htmlspecialchars($this->lists['search'], ENT_QUOTES, 'UTF-8'); ?>" class="inputbox" onChange="document.adminForm.submit();" />
                <button class="btn btn-primary" type="submit"><?php echo Text::_('JSEARCH_FILTER_SUBMIT'); ?></button>
                <button class="btn btn-secondary" type="button" onclick="document.getElementById('filter_search').value='';this.form.submit();"><?php echo Text::_('JSEARCH_FILTER_CLEAR'); ?></button>
            </div>
            <div class="jem_fleft">
                <label for="filter_status"><?php echo Text::_('COM_JEM_STATUS'); ?></label>
                <?php echo $this->lists['status']; ?>
            </div>
            <div class="jem_fright">
                <label for="limit"><?php echo Text::_('COM_JEM_DISPLAY_NUM'); ?></label>
                <?php echo $this->pagination->getLimitBox(); ?>
            </div>
        </div>

        <?php if ($this->event->waitinglist || (int) $this->waitingListStatus->waitingBefore > 0) : ?>
            <div class="alert alert-info" role="status">
                <?php echo Text::sprintf('COM_JEM_WAITINGLIST_CAPACITY_SUMMARY', (int) $this->waitingListStatus->availableBefore, (int) $this->waitingListStatus->waitingBefore); ?>
                <?php if ($this->event->waitinglist && JemWaitingListPromotion::eventMode($this->event, $this->jemsettings) === JemWaitingListPromotion::MODE_AUTOMATIC) : ?>
                    <?php echo ($this->jemsettings->waitinglist_strategy ?? 'strict') === 'fill'
                        ? Text::_('COM_JEM_WAITINGLIST_MODE_AUTOMATIC_FILL')
                        : Text::_('COM_JEM_WAITINGLIST_MODE_AUTOMATIC_STRICT'); ?>
                <?php else : ?>
                    <?php echo Text::_('COM_JEM_WAITINGLIST_MODE_MANUAL'); ?>
                <?php endif; ?>
                <label class="ms-3 mb-0">
                    <input type="hidden" name="waitinglist_notify" value="0">
                    <input id="jem-waitinglist-notify" type="checkbox" name="waitinglist_notify" value="1" checked="checked">
                    <?php echo Text::_('COM_JEM_WAITINGLIST_NOTIFY_PROMOTED'); ?>
                </label>
            </div>
        <?php endif; ?>

        <div class="table-responsive">
            <table class="eventtable table table-striped" style="margin: 20px 0 0 0;" id="articleList">
                <thead>
                    <tr>
                        <th style="width: 1%" class="center"><?php echo Text::_('COM_JEM_NUM'); ?></th>
                        <!--th style="width: 1%" class="center"><input type="checkbox" name="checkall-toggle" value="" title="<?php echo Text::_('JGLOBAL_CHECK_ALL'); ?>" onclick="Joomla.checkAll(this)" /></th-->
                        <th class="title"><?php echo HTMLHelper::_('grid.sort', $namelabel, 'u.'.$namefield, $this->lists['order_Dir'], $this->lists['order'] ); ?></th>
                        <?php if ($this->enableemailaddress == 1) : ?>
                        <th class="title"><?php echo Text::_('COM_JEM_EMAIL'); ?></th>
                        <?php endif; ?>
                        <th class="title"><?php echo HTMLHelper::_('grid.sort', 'COM_JEM_REGDATE', 'r.uregdate', $this->lists['order_Dir'], $this->lists['order'] ); ?></th>
                        <th class="center"><?php echo HTMLHelper::_('grid.sort', 'COM_JEM_STATUS', 'r.status', $this->lists['order_Dir'], $this->lists['order'] ); ?></th>
                        <th class="center"><?php echo HTMLHelper::_('grid.sort', 'COM_JEM_PLACES', 'r.places', $this->lists['order_Dir'], $this->lists['order'] ); ?></th>
                        <?php if (!empty($this->jemsettings->regallowcomments)) : ?>
                        <th class="title"><?php echo Text::_('COM_JEM_COMMENT'); ?></th>
                        <?php endif;?>
                        <th class="center"><?php echo Text::_('COM_JEM_REMOVE_USER'); ?></th>
                    </tr>
                </thead>
                <tbody>
                <?php if (empty($this->rows)) : ?>
                    <tr class="row0">
                        <td colspan="<?php echo (int) $colspan; ?>">
                            <strong><i><?php echo Text::_('COM_JEM_ATTENDEES_EMPTY_YET'); ?></i></strong>
                        </td>
                    </tr>
                <?php endif; ?>
                <?php foreach ($this->rows as $i => $row) : ?>
                    <tr class="row<?php echo $i % 2; ?>">
                        <td class="center"><?php echo $this->pagination->getRowOffset($i); ?></td>
                        <!--td class="center"><?php echo HTMLHelper::_('grid.id', $i, $row->id); ?></td-->
                        <td><a href="<?php echo Route::_('index.php?option=com_jem&view=editattendee&layout=default&id=' . (int) $row->id); ?>"><?php echo $this->escape($row->$namefield); ?></a></td>
                        <?php if ($this->enableemailaddress == 1) : ?>
                        <td><a href="mailto:<?php echo htmlspecialchars((string) $row->email, ENT_QUOTES, 'UTF-8'); ?>"><?php echo $this->escape($row->email); ?></a></td>
                        <?php endif; ?>
                        <td><?php if (!empty($row->uregdate)) { echo HTMLHelper::_('date', $row->uregdate, Text::_('DATE_FORMAT_LC5')); } ?></td>
                        <td class="center">
                            <?php
                            $status = (int) $row->status;
                            if ($status === 1 && (int) $row->waiting === 1) {
                                $status = 2;
                            }
                            if ($this->event->waitinglist || ($status === 2 && (int) $this->event->maxplaces > 0)) {
                                echo jemhtml::toggleAttendanceStatus($row->id, $status, true);
                            } else {
                                echo jemhtml::toggleAttendanceStatus($row->id, $status, false);
                            }
                            ?>
                        </td>
                        <td class="center"><?php echo (int) $row->places; ?></td>
                        <?php if (!empty($this->jemsettings->regallowcomments)) : ?>
                        <?php $cmnt = (StringHelper::strlen($row->comment) > 16) ? (StringHelper::substr($row->comment, 0, 14).'…') : $row->comment; ?>
                        <td><?php if ($cmnt !== '') { echo '<span title="' . $this->escape((string) $row->comment) . '">' . $this->escape($cmnt) . '</span>'; } ?></td>
                        <?php endif;?>
                        <td class="center">
                            <button type="submit" class="btn btn-link p-0" name="cid[]" value="<?php echo (int) $row->id; ?>" onclick="this.form.task.value='attendees.attendeeremove';">
                                <?php echo JemOutput::removebutton(Text::_('COM_JEM_ATTENDEES_DELETE'), array('title' => Text::_('COM_JEM_ATTENDEES_DELETE'), 'class' => 'hasTooltip')); ?>
                            </button>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <?php echo HTMLHelper::_('form.token'); ?>
        <input type="hidden" name="option" value="com_jem" />
        <input type="hidden" name="boxchecked" value="0" />
        <input type="hidden" name="task" value="" />
        <input type="hidden" name="attendee_id" value="0" />
        <input type="hidden" name="view" value="attendees" />
        <input type="hidden" name="id" value="<?php echo $this->event->id; ?>" />
        <input type="hidden" name="Itemid" value="<?php echo $this->item->id;?>" />
        <input type="hidden" name="filter_order" value="<?php echo $this->lists['order']; ?>" />
        <input type="hidden" name="filter_order_Dir" value="<?php echo $this->lists['order_Dir']; ?>" />
        <input type="hidden" name="enableemailaddress" value="<?php echo $this->enableemailaddress; ?>" />
    </form>

    <div class="pagination">
        <?php echo $this->pagination->getPagesLinks(); ?>
    </div>

    <div class="copyright">
        <?php echo JemOutput::footer(); ?>
    </div>
</div>
