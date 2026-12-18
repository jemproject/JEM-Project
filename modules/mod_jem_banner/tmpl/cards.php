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
$imageRatio      = preg_match('#^\d+\s*/\s*\d+$#', (string) $params->get('imageratio', '1 / 1')) ? (string) $params->get('imageratio', '1 / 1') : '1 / 1';
$noImageText     = Text::_('MOD_JEM_BANNER_NO_IMAGE');
$noImageText     = ($noImageText === 'MOD_JEM_BANNER_NO_IMAGE') ? 'No image' : $noImageText;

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
        
    @media (max-width: 768px) {
        .events-grid {
            grid-template-columns: 1fr;
        }
        
        .event-date-container {
            flex-direction: column;
            align-items: flex-start;
            gap: 0.8rem;
        }
    }

    #jemmodulebanner_cards .event-media {
        aspect-ratio: ' . $imageRatio . ';
    }
';
$wa->addInlineStyle($css);
?>

<div class="jemmodulebanner<?php echo $params->get('moduleclass_sfx')?>" id="jemmodulebanner_cards">
    <div class="events-grid">
        <?php if (count($list) > 0) : ?>
            <?php foreach ($list as $item) : ?>
                <?php
                $showCategoryBadge = (((int) $params->get('showcategory', 1) === 1) && !JemHelper::jemStringContains($params->get('moduleclass_sfx'), 'jem-nocats') && !empty($item->catname));
                $hasEventImage = $showflyer === 1 && !empty($item->eventimage);
                ?>
                <div class="event-card event_id<?php echo $item->eventid; ?><?php echo $showCategoryBadge ? ' has-event-badge' : ''; ?>" itemprop="event" itemscope itemtype="https://schema.org/Event">
                    <?php if ($showflyer == 1) : ?>
                        <div class="event-media<?php echo $hasEventImage ? ' jem-module-event-status-image' : ''; ?>"<?php echo $hasEventImage && $item->eventimagecontainerstyle !== '' ? ' style="'.$item->eventimagecontainerstyle.'"' : ''; ?>>
                            <?php if (!empty($item->flyerlink)) : ?>
                                <a class="event-media-link" href="<?php echo htmlspecialchars($item->flyerlink, ENT_QUOTES, 'UTF-8', false); ?>" rel="<?php echo $modal; ?>" data-title="<?php echo $item->fulltitle; ?>" aria-label="<?php echo $item->fulltitle; ?>">
                            <?php else : ?>
                                <div class="event-media-link">
                            <?php endif; ?>

                                <?php if (!empty($item->eventimage)) : ?>
                                    <img src="<?php echo $item->eventimagedisplay; ?>"<?php echo $item->eventimagestyle !== '' ? ' style="'.$item->eventimagestyle.'"' : ''; ?> alt="<?php echo $item->title; ?>">
                                <?php else : ?>
                                    <span class="event-media-placeholder">
                                        <i class="far fa-image" aria-hidden="true"></i>
                                        <span><?php echo $noImageText; ?></span>
                                    </span>
                                <?php endif; ?>

                            <?php if (!empty($item->flyerlink)) : ?>
                                </a>
                            <?php else : ?>
                                </div>
                            <?php endif; ?>

                            <?php if ($hasEventImage) : ?>
                                <?php echo JemOutput::moduleEventStatusRibbon($item); ?>
                            <?php endif; ?>

                            <?php if ($showCategoryBadge) : ?>
                                <div class="event-badge"><span class="event-badge-content"><?php echo $item->catname; ?></span></div>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>

                    <div class="event-content">
                        <h3 class="event-title">
                            <?php echo $item->eventlink ? '<a href="'.$item->eventlink.'">'.$item->title.'</a>' : $item->title; ?>
                            <?php if (!$hasEventImage) : ?>
                                <?php echo JemOutput::moduleEventStatusBadge($item); ?>
                            <?php endif; ?>
                        </h3>

                        <div class="event-date-container">
                            <?php if ($showcalendar && $datemethod === 1) : ?>
                            <div class="date-box" style="--event-specific-color: <?php echo (isset($item->color) ? $item->color : $item->colorclass); ?>;">
                                <div class="date-day"><?php echo $item->startdate['day']; ?></div>
                                <div class="date-month"><?php echo substr($item->startdate['month'], 0, 3); ?></div>
                            </div>
                            <?php endif; ?>
                            <div class="date-time">
                                <div class="date-weekday"><?php echo $showcalendar && $datemethod === 1 ? $item->startdate['weekday'] : $item->date; ?></div>
                                <div class="date-hours"><?php echo $item->time ?: Text::_('MOD_JEM_BANNER_ALL_DAY'); ?></div>
                            </div>
                        </div>

                        <div class="event-meta">
                            <?php if (((int) $params->get('showvenue', 1) === 1) && !JemHelper::jemStringContains($params->get('moduleclass_sfx'), 'jem-novenue') && !empty($item->venue)) : ?>
                                <div class="meta-item">
                                    <div class="meta-icon" style="--event-specific-color: <?php echo (isset($item->color) ? $item->color : $item->colorclass); ?>;"><i class="fas fa-map-marker-alt"></i></div>
                                    <div class="meta-text"><?php echo $item->venuelink ? '<a href="'.$item->venuelink.'">'.$item->venue.'</a>' : $item->venue; ?></div>
                                </div>
                            <?php endif; ?>

                            <?php if (($params->get('showtype', 1) == 1) && !empty($item->typename)) : ?>
                                <div class="meta-item">
                                    <div class="meta-icon" style="--event-specific-color: <?php echo (isset($item->color) ? $item->color : $item->colorclass); ?>;"><i class="fas fa-tag"></i></div>
                                    <div class="meta-text"><?php echo $item->typelink ? '<a href="'.$item->typelink.'">'.$item->typename.'</a>' : $item->typename; ?></div>
                                </div>
                            <?php endif; ?>

                        </div>

                        <?php if ($params->get('showdesc', 1) == 1) : ?>
                            <div class="event-description">
                                <?php echo strip_tags(substr($item->eventdescription, 0, 150)); ?>...
                            </div>
                        <?php endif; ?>

                        <div class="event-actions">
                            <?php $readmoreDisplay = JemHelper::getMoreInformationDisplay($params->get('readmore', 1)); ?>
                            <?php if (isset($item->link) && $item->readmore != 0 && $readmoreDisplay !== '') : ?>
                                <a id="<?php echo JemHelper::getModuleActionId('mod-jem-banner', 'readmore', $item->eventid, $module->id ?? 0); ?>"
                                   href="<?php echo htmlspecialchars($item->link, ENT_QUOTES, 'UTF-8'); ?>"
                                   class="<?php echo JemHelper::getMoreInformationClass($readmoreDisplay, 'jem-readmore-link mod-jem-banner__readmore'); ?>"><i class="far fa-calendar-plus"></i><?php echo Text::_('MOD_JEM_BANNER_READMORE'); ?></a>
                            <?php endif; ?>
                            <?php $moreInformationDisplay = JemHelper::getMoreInformationDisplay($params->get('show_more_information', 'link')); ?>
                            <?php if ($moreInformationDisplay !== '' && !empty($item->articlelink)) : ?>
                                <a id="<?php echo JemHelper::getModuleActionId('mod-jem-banner', 'more-information', $item->eventid, $module->id ?? 0); ?>"
                                   href="<?php echo htmlspecialchars($item->articlelink, ENT_QUOTES, 'UTF-8'); ?>"
                                   class="<?php echo JemHelper::getMoreInformationClass($moreInformationDisplay, 'jem-more-information-link mod-jem-banner__more-information'); ?>">
                                    <?php echo Text::_('MOD_JEM_BANNER_MORE_INFORMATION'); ?><?php echo ((int)$params->get('show_more_information_title', 0) && !empty($item->articletitle)) ? ': ' . $item->articletitle : ''; ?>
                                </a>
                            <?php endif; ?>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        <?php else : ?>
            <div class="jem-no-events">
                <?php echo Text::_('MOD_JEM_BANNER_NO_EVENTS'); ?>
            </div>
        <?php endif; ?>
    </div>
</div>
