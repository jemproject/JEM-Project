<?php
/**
 * @package    JEM
 * @subpackage JEM Module
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;

// Extract parameters
$highlight_featured = $params->get('highlight_featured');
$displayorder       = (int) $params->get('display_order', 0);
$showtitle          = $params->get('showtitle');
$showvenue          = $params->get('showvenue');
$showcategory       = ((int) $params->get('showcategory', 0) === 1);
$linkloc            = $params->get('linkloc');
$linkdet            = $params->get('linkdet');
$showiconcountry    = $params->get('showiconcountry');
$settings           = JemHelper::config();
$baseUri            = Uri::getInstance()->base();

// Prepare flag path and extension
$flagPathRaw = $settings->flagicons_path;
$flagPath    = $flagPathRaw . (str_ends_with($flagPathRaw, '/') ? '' : '/');
$flagExt     = substr($flagPath, strrpos($flagPath, "-") + 1, -1);

// Use one column sequence for both the headers and every event row.
$orders = [
    ['title', 'date', 'venue'],
    ['title', 'venue', 'date'],
    ['venue', 'title', 'date'],
    ['venue', 'date', 'title'],
    ['date', 'title', 'venue'],
    ['date', 'venue', 'title'],
];
$columns = $orders[$displayorder] ?? $orders[0];
$dateColumns = [
    'dates' => ['COM_JEM_STARTDATE', 'fa-calendar-check'],
    'times' => ['COM_JEM_STARTTIME', 'fa-hourglass-start'],
    'enddates' => ['COM_JEM_ENDDATE', 'fa-calendar-xmark'],
    'endtimes' => ['COM_JEM_ENDTIME', 'fa-hourglass-end'],
];
$dateFormat = $params->get('formatdate', '') ?: (($settings->formatShortDate ?? '') ?: Text::_('COM_JEM_FORMAT_SHORT_DATE'));
$timeFormat = $params->get('formattime', '');
?>

<div class="jemmodulebasic<?php echo $params->get('moduleclass_sfx'); ?>" id="jemmodulebasic-tableadvanced">
    <?php if (count($list)) : ?>
        <table class="jemmod" style="width: 100%; border-collapse: collapse;">
            <thead>
                <tr>
                    <?php foreach ($columns as $column) : ?>
                        <?php if ($column === 'title' && $showtitle) : ?>
                            <th><i class="fa-solid fa-calendar-days"></i><?php echo Text::_('COM_JEM_EVENT'); ?></th>
                        <?php elseif ($column === 'venue' && $showvenue) : ?>
                            <th><i class="fa-solid fa-location-dot"></i><?php echo Text::_('COM_JEM_VENUE'); ?></th>
                        <?php elseif ($column === 'date') : ?>
                            <?php foreach ($dateColumns as [$label, $icon]) : ?>
                                <th><i class="fa-solid <?php echo $icon; ?>"></i><?php echo Text::_($label); ?></th>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    <?php endforeach; ?>
                    <?php if ($showcategory) : ?>
                        <th><i class="fa-solid fa-tag"></i><?php echo Text::_('COM_JEM_CATEGORY'); ?></th>
                    <?php endif; ?>
                    <th><i class="fa-solid fa-link"></i><?php echo Text::_('COM_JEM_LINK'); ?></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($list as $item) : ?>
                    <?php $eventClass = 'event-title' . ($highlight_featured && $item->featured ? ' highlight_featured' : ''); ?>
                    <tr>
                        <?php foreach ($columns as $column) : ?>
                            <?php if ($column === 'title' && $showtitle) : ?>
                                <td><span class="<?php echo $eventClass; ?>">
                                    <?php if ($showiconcountry == 1 && !empty($item->country)) : ?>
                                        <img src="<?php echo htmlspecialchars($baseUri . $flagPath . strtolower($item->country) . '.' . $flagExt, ENT_QUOTES, 'UTF-8'); ?>" alt="<?php echo htmlspecialchars($item->country, ENT_QUOTES, 'UTF-8'); ?>">
                                    <?php endif; ?>
                                    <?php if ($linkdet == 2) : ?>
                                        <a href="<?php echo $item->link; ?>"><?php echo $item->title; ?></a>
                                    <?php else : ?>
                                        <?php echo $item->title; ?>
                                    <?php endif; ?>
                                    <?php echo JemOutput::moduleEventStatusBadge($item); ?>
                                </span></td>
                            <?php elseif ($column === 'venue' && $showvenue) : ?>
                                <td><span class="<?php echo $eventClass; ?>">
                                    <?php if (empty($item->venue)) : ?>
                                        <i class="fa-solid fa-minus" title="<?php echo htmlspecialchars(Text::_('MOD_JEM_NO_TITLE_OR_VENUE'), ENT_QUOTES, 'UTF-8'); ?>"></i>
                                    <?php elseif ($linkloc == 1 && !empty($item->venueurl)) : ?>
                                        <a href="<?php echo $item->venueurl; ?>"><?php echo $item->venue; ?></a>
                                    <?php else : ?>
                                        <?php echo $item->venue; ?>
                                    <?php endif; ?>
                                </span></td>
                            <?php elseif ($column === 'date') : ?>
                                <?php foreach ($dateColumns as $field => $definition) : ?>
                                    <td><span class="<?php echo $eventClass; ?>">
                                        <?php if (!empty($item->$field)) : ?>
                                            <?php echo str_ends_with($field, 'dates')
                                                ? JemOutput::formatdate($item->$field, $dateFormat)
                                                : JemOutput::formattime($item->$field, $timeFormat, !$timeFormat); ?>
                                        <?php endif; ?>
                                        <?php if ($field === 'dates' && !$showtitle) : ?>
                                            <?php echo JemOutput::moduleEventStatusBadge($item); ?>
                                        <?php endif; ?>
                                    </span></td>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        <?php endforeach; ?>
                        <?php if ($showcategory) : ?>
                            <td><span class="event-category"><?php echo $item->catname; ?></span></td>
                        <?php endif; ?>
                        <td>
                            <?php if ($linkdet == 1) : ?>
                                <a href="<?php echo $item->link; ?>"><div style="text-align: center;"><i class="far fa-eye"></i></div></a>
                            <?php else : ?>
                                <?php echo $item->dateinfo; ?>
                            <?php endif; ?>
                            <?php $moreInformationDisplay = JemHelper::getMoreInformationDisplay($params->get('show_more_information', 'link')); ?>
                            <?php if ($moreInformationDisplay !== '' && !empty($item->articlelink)) : ?>
                                <div class="jem-more-information">
                                    <a id="<?php echo JemHelper::getModuleActionId('mod-jem', 'more-information', $item->eventid, $module->id ?? 0); ?>"
                                       href="<?php echo htmlspecialchars($item->articlelink, ENT_QUOTES, 'UTF-8'); ?>"
                                       class="<?php echo JemHelper::getMoreInformationClass($moreInformationDisplay, 'jem-more-information-link mod-jem__more-information'); ?>">
                                        <?php echo Text::_('MOD_JEM_MORE_INFORMATION'); ?><?php echo ((int)$params->get('show_more_information_title', 0) && !empty($item->articletitle)) ? ': ' . $item->articletitle : ''; ?>
                                    </a>
                                </div>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    <?php else : ?>
        <p><?php echo Text::_('MOD_JEM_NO_EVENTS'); ?></p>
    <?php endif; ?>
</div>
