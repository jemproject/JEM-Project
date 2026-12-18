<?php
/**
 * @package    JEM
 * @subpackage JEM Banner Module
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Factory;
use Joomla\CMS\Uri\Uri;

$app = Factory::getApplication();
$wa  = $app->getDocument()->getWebAssetManager();

$datemethod      = (int)$params->get('datemethod', 1);
$showcalendar    = (int)$params->get('showcalendar', 1);
$showflyer       = (int)$params->get('showflyer', 1);
$flyer_link_type = (int)$params->get('flyer_link_type', 0);
$imagewidthmax   = (int)$params->get('imagewidthmax', 0);

if ($flyer_link_type == 1) {
    echo JemOutput::lightbox();
    $modal = 'lightbox';
} elseif ($flyer_link_type == 0) {
    $modal = 'notmodal';
} else {
    $modal = '';
}

$uri = Uri::getInstance();

$banneralignment = "jem-vertical-banner";
if (JemHelper::jemStringContains($params->get('moduleclass_sfx'), "jem-horizontal")){
    $banneralignment = "jem-horizontal-banner";
}
$imagewidth = '100%';
$imagewidthstring = 'jem-imagewidth';
if (JemHelper::jemStringContains($params->get('moduleclass_sfx'), $imagewidthstring)) {
    $pageclass_sfx = $params->get('moduleclass_sfx');
    $imagewidthpos = strpos($pageclass_sfx, $imagewidthstring);
    $spacepos = strpos($pageclass_sfx, ' ', $imagewidthpos);
    if ($spacepos === false) {
        $spacepos = strlen($pageclass_sfx);
    }
    $startpos = $imagewidthpos + strlen($imagewidthstring);
    $endpos = $spacepos - $startpos;
    $imagewidth = substr($pageclass_sfx, $startpos, $endpos);
}
$imageheight = 'auto';
$imageheigthstring = 'jem-imageheight';
if (JemHelper::jemStringContains($params->get('moduleclass_sfx'), $imageheigthstring)) {
    $pageclass_sfx = $params->get('moduleclass_sfx');
    $imageheightpos = strpos($pageclass_sfx, $imageheigthstring);
    $spacepos = strpos($pageclass_sfx, ' ', $imageheightpos);
    if ($spacepos === false) {
        $spacepos = strlen($pageclass_sfx);
    }
    $startpos = $imageheightpos + strlen($imageheigthstring);
    $endpos = $spacepos - $startpos;
    $imageheight = substr($pageclass_sfx, $startpos, $endpos);
}

$document = Factory::getApplication()->getDocument();
$additionalCSS = '';
if (JemHelper::jemStringContains($params->get('moduleclass_sfx'), "jem-imagetop")) {
    $additionalCSS = 'order: -1;';
}

$widthStyle = $imagewidthmax ? 'width:' . $imagewidthmax . 'px' : 'max-width:' . $imagewidth;
$heightStyle = $imagewidthmax ? 'auto' : $imageheight;

$css = '
    #jemmodulebanner .jem-eventimg-banner {
        width: ' . $imagewidth . ';
        ' . $additionalCSS . '
    }
    #jemmodulebanner .jem-eventimg-banner img {
        ' . $widthStyle . ';
        height: ' . $heightStyle . ';
    }

    @media not print {
        @media only all and (max-width: 47.938rem) {
            #jemmodulebanner .jem-eventimg-banner {
            }
            #jemmodulebanner .jem-eventimg-banner img {
                   width: ' . $imagewidth . ';
                height: ' . $imageheight . ';
            }
        }
    }';
$wa->addInlineStyle($css);
?>

<div class="jemmodulebanner<?php echo $params->get('moduleclass_sfx')?>" id="jemmodulebanner">
    <div class="eventset">
        <?php $i = count($list); ?>
        <?php if ($i > 0) : ?>
        <?php foreach ($list as $item) : ?>
        <?php $hasEventImage = $showflyer === 1 && !empty($item->eventimage); ?>
        <div class="event_id<?php echo $item->eventid; ?>" itemprop="event" itemscope itemtype="https://schema.org/Event">
            <h2 class="event-title" itemprop="name">
                <?php if ($item->eventlink) : ?>
                    <a href="<?php echo $item->eventlink; ?>" title="<?php echo $item->fulltitle; ?>" itemprop="url"><?php echo $item->title; ?></a>
                <?php else : ?>
                    <?php echo $item->title; ?>
                <?php endif; ?>
                <?php if (!$hasEventImage) : ?>
                    <?php echo JemOutput::moduleEventStatusBadge($item); ?>
                <?php endif; ?>
            </h2>

            <div class="jem-row-banner <?php echo $banneralignment; ?>">
                <?php if ($showcalendar == 1) :?>
            <?php if ($item->colorclass === "category" || $item->colorclass === "alpha"): ?>
                <div class="calendar<?php echo '-' . $item->colorclass; ?> jem-banner-calendar" title="<?php echo strip_tags($item->dateinfo); ?>">
                    <div class="color-bar" style="background-color:<?php echo !empty($item->color) ? $item->color : 'rgb(128,128,128)'; ?>"></div>
                    <div class="lower-background"></div>
                    <div class="background-image"></div>
                    <?php else: ?>
                    <div class="calendar<?php echo '-'.$item->colorclass; ?> jem-banner-calendar"
                         title="<?php echo strip_tags($item->dateinfo); ?>"
                        <?php if (!empty($item->color)) : ?>
                            style="background-color: <?php echo $item->color; ?>"
                        <?php endif; ?>>
                        <?php endif; ?>

                        <?php if (isset($item->color_is_dark)) : ?>
                        <div class="monthbanner monthcolor-<?php echo !empty($item->color_is_dark) ? 'light' : 'dark'; ?>">
                            <?php else : ?>
                            <div class="monthbanner">
                                <?php endif;
                                echo $item->startdate['month']; ?>
                            </div>
                            <div class="daybanner">
                                <?php echo $item->startdate['weekday']; ?>
                            </div>
                            <div class="daynumbanner">
                                <?php echo $item->startdate['day']; ?>
                            </div>
                            <?php echo $item->dateschema; ?>
                        </div>
                        <?php endif; ?>
                        <div class="jem-event-details-banner jem-row-banner">
                            <div class="jem-row-banner <?php echo $banneralignment; ?> jem-banner-datecat">
                                <?php /* Date and time specification:
                 *  showcalendar 1, datemethod 1 : date inside calendar image + time
                 *  showcalendar 1, datemethod 2 : date inside calendar image + relative date + time
                 *  showcalendar 0, datemethod 1 : no calendar image, date + time
                 *  showcalendar 0, datemethod 2 : no calendar image, relative date + time
                 */
                                ?>
                                <?php /* when no calendar sheet is displayed */ ?>
                                <?php if ($showcalendar == 0) : ?>
                                    <?php if ($item->date && $datemethod == 2) :?>
                                        <div class="date" title="<?php echo Text::_('COM_JEM_TABLE_DATE').': '.strip_tags($item->dateinfo); ?>">
                                            <?php echo $item->date; ?>
                                        </div>
                                    <?php endif; ?>

                                    <?php if ($item->date && $datemethod == 1) :?>
                                        <div class="date" title="<?php echo Text::_('COM_JEM_TABLE_DATE').': '.strip_tags($item->dateinfo); ?>">
                                            <?php echo $item->date; ?>
                                        </div>
                                        <?php if ($item->time && $datemethod == 1) :?>
                                            <div class="time" title="<?php echo Text::_('COM_JEM_TABLE_DATE').': '.strip_tags($item->dateinfo); ?>">
                                                <?php echo $item->time; ?>
                                            </div>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <?php /* when calendar sheet is displayed */ ?>
                                <?php else : ?>
                                    <?php /* if time difference should be displayed */ ?>
                                    <?php if ($item->date && $datemethod == 2) : ?>
                                        <div class="date" title="<?php echo Text::_('COM_JEM_TABLE_DATE').': '.strip_tags($item->dateinfo); ?>">
                                            <?php echo $item->date; ?>
                                        </div>
                                    <?php endif;

                                    // if date is to be displayed
                                    if ($item->time && $datemethod == 1) :
                                        // only the time needs to be displayed (as the date is already displayed on the calendar page) ?>
                                        <div class="time" title="<?php echo Text::_('COM_JEM_TABLE_DATE').': '.strip_tags($item->dateinfo); ?>">
                                            <?php echo $item->time; ?>
                                        </div>
                                    <?php endif; ?>
                                <?php endif; ?>

                                <?php /*venue*/ ?>
                                <?php if (((int) $params->get('showvenue', 1) === 1) && !JemHelper::jemStringContains($params->get('moduleclass_sfx'), 'jem-novenue') && (!empty($item->venue))) :?>
                                    <div class="venue-title" title="<?php echo Text::_('COM_JEM_TABLE_LOCATION').': '.strip_tags($item->venue); ?>">
                                        <?php if ($item->venuelink) : ?>
                                            <a href="<?php echo $item->venuelink; ?>"><?php echo $item->venue; ?></a>
                                        <?php else : ?>
                                            <?php echo $item->venue; ?>
                                        <?php endif; ?>
                                    </div>
                                <?php endif;

                                // category
                                if (((int) $params->get('showcategory', 1) === 1) && !JemHelper::jemStringContains($params->get('moduleclass_sfx'), 'jem-nocats') && !empty($item->catname)) :?>
                                    <div class="category" title="<?php echo Text::_('COM_JEM_TABLE_CATEGORY').': '.strip_tags($item->catname); ?>">
                                        <?php echo $item->catname; ?>
                                    </div>
                                <?php endif; ?>

                                <?php if ((int) $params->get('showtype', 1) === 1 && !empty($item->typename)) : ?>
                                    <div class="event-type">
                                        <?php if (!empty($item->typelink)) : ?>
                                            <a href="<?php echo htmlspecialchars($item->typelink, ENT_QUOTES, 'UTF-8', false); ?>"><?php echo $item->typename; ?></a>
                                        <?php else : ?>
                                            <?php echo $item->typename; ?>
                                        <?php endif; ?>
                                    </div>
                                <?php endif; ?>
                                <div itemprop="location" itemscope itemtype="https://schema.org/Place" style="display:none;">
                                    <meta itemprop="name" content="<?php echo $item->venue; ?>" />
                                    <div itemprop="address" itemscope itemtype="https://schema.org/PostalAddress" style="display:none;">
                                        <meta itemprop="streetAddress" content="<?php echo $item->street; ?>" />
                                        <meta itemprop="addressLocality" content="<?php echo $item->city; ?>" />
                                        <meta itemprop="addressRegion" content="<?php echo $item->state; ?>" />
                                        <meta itemprop="postalCode" content="<?php echo $item->postalCode; ?>" />
                                    </div>
                                </div>
                            </div>

                            <?php if (($showflyer == 1) && !empty($item->eventimage)) : ?>
                                <div class="jem-eventimg-banner jem-module-event-status-image jem-module-event-status-image--inline"<?php echo $item->eventimagecontainerstyle !== '' ? ' style="'.$item->eventimagecontainerstyle.'"' : ''; ?>>
                                    <?php $class = ($showcalendar == 1) ? 'image-preview' : 'image-preview2'; ?>
                                    <?php if (!empty($item->flyerlink)) : ?>
                                    <a href="<?php echo htmlspecialchars($item->flyerlink, ENT_QUOTES, 'UTF-8', false); ?>" class="flyermodal" rel="<?php echo $modal;?>"
                                       title="<?php echo ($flyer_link_type == 2) ? $item->fulltitle : Text::_('COM_JEM_CLICK_TO_ENLARGE'); ?> " data-title="<?php echo $item->title; ?>">
                                    <?php endif; ?>
                                        <img class="<?php echo $class; ?>" src="<?php echo $item->eventimagedisplay; ?>"<?php echo $item->eventimagestyle !== '' ? ' style="'.$item->eventimagestyle.'"' : ''; ?> alt="<?php echo $item->title; ?>" itemprop="image" />
                                    <?php if (!empty($item->flyerlink)) : ?>
                                    </a>
                                    <?php endif; ?>
                                    <?php echo JemOutput::moduleEventStatusRibbon($item); ?>
                                </div>
                            <?php endif; ?>

                            <?php if ($params->get('showdesc', 1) == 1) :?>
                                <div class="desc" itemprop="description">
                                    <?php echo $item->eventdescription; ?>
                                </div>
                                <?php $readmoreDisplay = JemHelper::getMoreInformationDisplay($params->get('readmore', 1)); ?>
                                <?php if (isset($item->link) && $item->readmore != 0 && $readmoreDisplay !== '') : ?>
                                    <div class="jem-readmore-banner">
                                        <a id="<?php echo JemHelper::getModuleActionId('mod-jem-banner', 'readmore', $item->eventid, $module->id ?? 0); ?>"
                                           href="<?php echo $item->link ?>"
                                           title="<?php echo Text::_('COM_JEM_EVENT_READ_MORE_TITLE'); ?>"
                                           class="<?php echo JemHelper::getMoreInformationClass($readmoreDisplay, 'jem-readmore-link mod-jem-banner__readmore'); ?>">
                                            <!--<button class="jem-btn btn">-->
                                            <?php echo Text::_('COM_JEM_EVENT_READ_MORE_TITLE'); ?>
                                            <!--</button>-->
                                        </a>
                                    </div>
                                <?php endif; ?>
                                <?php $moreInformationDisplay = JemHelper::getMoreInformationDisplay($params->get('show_more_information', 'link')); ?>
                                <?php if ($moreInformationDisplay !== '' && !empty($item->articlelink)) : ?>
                                    <div class="jem-more-information">
                                        <a id="<?php echo JemHelper::getModuleActionId('mod-jem-banner', 'more-information', $item->eventid, $module->id ?? 0); ?>"
                                           href="<?php echo htmlspecialchars($item->articlelink, ENT_QUOTES, 'UTF-8'); ?>"
                                           class="<?php echo JemHelper::getMoreInformationClass($moreInformationDisplay, 'jem-more-information-link mod-jem-banner__more-information'); ?>">
                                            <?php echo Text::_('MOD_JEM_BANNER_MORE_INFORMATION'); ?><?php echo ((int)$params->get('show_more_information_title', 0) && !empty($item->articletitle)) ? ': ' . $item->articletitle : ''; ?>
                                        </a>
                                    </div>
                                <?php endif; ?>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>

                <?php if (--$i > 0) : /* no hr after last entry */ ?>
                    <hr class="jem-hr">
                <?php endif; ?>
                <?php endforeach; ?>
                <?php else : ?>
                    <?php echo Text::_('MOD_JEM_BANNER_NO_EVENTS'); ?>
                <?php endif; ?>
            </div>
        </div>
