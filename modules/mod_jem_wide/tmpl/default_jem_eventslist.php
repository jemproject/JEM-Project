<?php
/**
 * @package    JEM
 * @subpackage JEM Wide Module
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\Factory;
use Joomla\CMS\Uri\Uri;

$jemsettings = JemHelper::config();

$imagewidth = 'inherit';
if ($jemsettings->imagewidth != 0) {
    $imagewidth = $jemsettings->imagewidth / 2;
    $imagewidth = $imagewidth.'px';
}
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
$highlightFeatured = (bool) $params->get('highlight_featured', 0);
$showCategory = ((int) $params->get('showcategory', 1) === 1) && !JemHelper::jemStringContains($params->get('moduleclass_sfx'), 'jem-nocats');
$showVenue = ((int) $params->get('showvenue', 1) === 1) && !JemHelper::jemStringContains($params->get('moduleclass_sfx'), 'jem-novenue');
$css = '
  #jemmodulewide .jem-list-img {
    width: ' . $imagewidth . ';
  }

  #jemmodulewide .jem-list-img img {
    width: ' . $imagewidth . ';
    height: ' . $imageheight . ';
  }

  @media not print {
    @media only all and (max-width: 47.938rem) {
      #jemmodulewide .jem-event-details {
        flex-basis: 100%;
      }

      #jemmodulewide .jem-list-img img {
          width: ' . $imagewidth . ';
          height: ' . $imageheight . ';
      }
    }
  }';
$document->addStyleDeclaration($css);
?>

<ul class="eventlist">
    <?php
    // Safari has problems with the "onclick" element in the <li>. It covers the links to location and category etc.
    // This detects the browser and just writes the onclick attribute if the broswer is not Safari.
    $userAgent = isset($_SERVER['HTTP_USER_AGENT']) ? (string) $_SERVER['HTTP_USER_AGENT'] : '';
    $isSafari  = (strpos($userAgent, 'Safari') !== false && strpos($userAgent, 'Chrome') === false);
    ?>
    <?php foreach ($list as $item) : ?>
        <?php
        $hasEventImage = !JemHelper::jemStringContains($params->get('moduleclass_sfx'), 'jem-noimageevent')
            && !empty($item->eventimage)
            && strpos($item->eventimage, 'blank.webp') === false;
        $hasVenueImage = !JemHelper::jemStringContains($params->get('moduleclass_sfx'), 'jem-noimagevenue')
            && !empty($item->venueimage)
            && strpos($item->venueimage, 'blank.webp') === false;
        $statusOnVenueImage = !$hasEventImage && $hasVenueImage;
        ?>
        <?php if ($highlightFeatured && !empty($item->featured)) :   ?>
            <li itemprop="event" itemscope itemtype="https://schema.org/Event" class="jem-event jem-row jem-justify-start jem-featured <?php echo ' event_id'.$item->eventid; ?>" <?php if ($params->get('linkevent') == 1 && (!$isSafari)) : echo 'onclick="location.href=\''.$item->eventlink.'\'"'; endif; ?> >
        <?php else : ?>
            <li itemprop="event" itemscope itemtype="https://schema.org/Event" class="jem-event jem-row jem-justify-start <?php echo ' event_id'.$item->eventid; ?>" <?php if ($params->get('linkevent') == 1 && (!$isSafari)) : echo 'onclick="location.href=\''.$item->eventlink.'\'"'; endif; ?> >
        <?php endif; ?>
        <div class="jem-event-details" <?php if ($params->get('linkevent') == 1 && (!$isSafari)) : echo 'onclick="location.href=\''.$item->eventlink.'\'"'; endif; ?>>
            <?php if ($params->get('linkevent') == 1) : // Display title as title of jem-event with link ?>
                <h4 itemprop="name" title="<?php echo Text::_('COM_JEM_TABLE_TITLE').': '.$item->fulltitle; ?>" content="<?php echo $item->fulltitle; ?>">
                    <a href="<?php echo $item->eventlink; ?>" ><?php echo $item->title; ?></a>
                    <?php echo JemOutput::recurrenceicon($item); ?>
                    <?php echo JemOutput::publishstateicon($item); ?>
                    <?php if ($highlightFeatured && !empty($item->featured)) :?>
                        <i class="jem-featured-icon fa fa-exclamation-circle" aria-hidden="true"></i>
                    <?php endif; ?>
                    <?php if (!$hasEventImage && !$hasVenueImage) : ?>
                        <?php echo JemOutput::moduleEventStatusBadge($item); ?>
                    <?php endif; ?>
                </h4>

            <?php elseif ($params->get('linkevent') == 0) : //Display title as title of jem-event without link ?>
                <h4 itemprop="name" title="<?php echo Text::_('COM_JEM_TABLE_TITLE').': '.$item->fulltitle; ?>">
                    <?php echo $item->title . JemOutput::recurrenceicon($item) . JemOutput::publishstateicon($item); ?>
                    <?php if ($highlightFeatured && !empty($item->featured)) :?>
                        <i class="jem-featured-icon fa fa-exclamation-circle" aria-hidden="true"></i>
                    <?php endif; ?>
                    <?php if (!$hasEventImage && !$hasVenueImage) : ?>
                        <?php echo JemOutput::moduleEventStatusBadge($item); ?>
                    <?php endif; ?>
                </h4>
            <?php endif; ?>

            <?php // Display other information below in a row ?>
            <div class="jem-list-row">

                <?php if ($item->date && $params->get('datemethod', 1) == 2) :?>
                    <div class="jem-event-info date" title="<?php echo Text::_('COM_JEM_TABLE_DATE').': '.strip_tags($item->dateinfo); ?>">
                        <?php echo $item->date;
                        echo $item->dateschema; ?>
                    </div>
                <?php elseif ($item->date && $params->get('datemethod', 1) == 1) : ?>
                    <div class="jem-event-info time" title="<?php echo Text::_('COM_JEM_TABLE_DATE').': '.strip_tags($item->dateinfo); ?>">
                        <?php echo $item->dateinfo;
                        echo $item->dateschema; ?>
                    </div>
                <?php endif; ?>

                <?php if ($showVenue && !empty($item->venue)) : ?>
                    <div class="jem-event-info" title="<?php echo Text::_('COM_JEM_TABLE_LOCATION').': '.$item->venue; ?>" itemprop="location" itemscope itemtype="https://schema.org/Place">
                        <i class="fa fa-map-marker" aria-hidden="true"></i>
                        <?php if ($params->get('linkvenue') == 1) : ?>
                            <?php echo "<a href='".$item->venuelink."'>".$item->venue."</a>"; ?>
                        <?php else : ?>
                            <?php echo $item->venue; ?>
                        <?php endif; ?>
                        <meta itemprop="name" content="<?php echo $item->venue; ?>" />
                        <div class="address" itemprop="address" itemscope itemtype="https://schema.org/PostalAddress" style="display:none;">
                            <meta itemprop="streetAddress" content="<?php echo $item->street; ?>" />
                            <meta itemprop="addressLocality" content="<?php echo $item->city; ?>" />
                            <meta itemprop="addressRegion" content="<?php echo $item->state; ?>" />
                            <meta itemprop="postalCode" content="<?php echo $item->postalCode; ?>" />
                        </div>
                    </div>
                <?php endif; ?>

                <?php if ((!JemHelper::jemStringContains($params->get('moduleclass_sfx'), 'jem-nocity')) && (!empty($item->city))) : ?>
                    <div class="jem-event-info" title="<?php echo Text::_('COM_JEM_TABLE_CITY').': '.$item->city; ?>">
                        <i class="fa fa-building" aria-hidden="true"></i>
                        <?php echo $item->city; ?>
                    </div>
                <?php endif; ?>

                <?php if ((!JemHelper::jemStringContains($params->get('moduleclass_sfx'), 'jem-nostate')) && (!empty($item->state))): ?>
                    <div class="jem-event-info" title="<?php echo Text::_('COM_JEM_TABLE_STATE').': '.$item->state; ?>">
                        <i class="fa fa-map" aria-hidden="true"></i>
                        <?php echo $item->state; ?>
                    </div>
                <?php endif;?>

                <?php if ($showCategory) : ?>
                    <div class="jem-event-info" title="<?php echo strip_tags(Text::_('COM_JEM_TABLE_CATEGORY').': '.$item->catname); ?>">
                        <i class="fa fa-tag" aria-hidden="true"></i>
                        <?php echo $item->catname; ?>
                    </div>
                <?php endif; ?>
                <?php $moreInformationDisplay = JemHelper::getMoreInformationDisplay($params->get('show_more_information', 'link')); ?>
                <?php if ($moreInformationDisplay !== '' && !empty($item->articlelink)) : ?>
                    <div class="jem-event-info jem-more-information">
                        <a id="<?php echo JemHelper::getModuleActionId('mod-jem-wide', 'more-information', $item->eventid, $module->id ?? 0); ?>"
                           href="<?php echo htmlspecialchars($item->articlelink, ENT_QUOTES, 'UTF-8'); ?>"
                           class="<?php echo JemHelper::getMoreInformationClass($moreInformationDisplay, 'jem-more-information-link mod-jem-wide__more-information'); ?>">
                            <?php echo Text::_('MOD_JEM_WIDE_MORE_INFORMATION'); ?><?php echo ((int)$params->get('show_more_information_title', 0) && !empty($item->articletitle)) ? ': ' . $item->articletitle : ''; ?>
                        </a>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <?php if (!JemHelper::jemStringContains($params->get('moduleclass_sfx'), 'jem-noimageevent') && (strpos($item->eventimage, 'blank.webp') === false)) : ?>
            <div class="jem-list-img jem-module-event-status-image"<?php echo $item->eventimagecontainerstyle !== '' ? ' style="'.$item->eventimagecontainerstyle.'"' : ''; ?>>
                <?php if ($params->get('use_modal')) : ?>
            <?php if ($item->eventimageorig) {
                $image = $item->eventimageorig;
                $document = Factory::getApplication()->getDocument();
                JemHelper::loadCss('lightbox.min');
                $document->addScript(Uri::base() . 'media/com_jem/js/lightbox.min.js');
                echo '<script>lightbox.option({
                            \'showImageNumberLabel\': false,
                            })
                            </script>';
            } else {
                $image = '';
            } ?>

                <a href="<?php echo $image; ?>" class="flyermodal" rel="lightbox" data-lightbox="wide-flyerimage-<?php echo $item->eventid ?>"  data-title="<?php echo Text::_('COM_JEM_EVENT') .': ' . $item->title; ?>">
                    <?php endif; ?>
                    <img src="<?php echo $item->eventimagedisplay; ?>" itemprop="image" alt="<?php echo $item->fulltitle; ?>" class="image-preview"<?php echo $item->eventimagestyle !== '' ? ' style="'.$item->eventimagestyle.'"' : ''; ?> title="<?php echo Text::_('COM_JEM_CLICK_TO_ENLARGE'); ?>" />
                    <?php if ($params->get('use_modal')) : ?>
                </a>
            <?php endif; ?>
                <?php echo JemOutput::moduleEventStatusRibbon($item); ?>
            </div>
        <?php endif; ?>

        <?php if (!JemHelper::jemStringContains($params->get('moduleclass_sfx'), 'jem-noimagevenue') && (strpos($item->venueimage, 'blank.webp') === false)) : ?>
            <div class="jem-list-img jem-module-event-status-image" >
                <?php if ($params->get('use_modal')) : ?>
                <a href="<?php echo $item->venueimageorig; ?>" class="flyermodal" rel="lightbox" data-lightbox="wide-flyerimage-<?php echo $item->eventid ?>" title="<?php echo $item->venue; ?>" data-title="<?php echo Text::_('COM_JEM_VENUE') .': ' . $item->venue; ?>">
                    <?php endif; ?>
                    <img src="<?php echo $item->venueimage; ?>" alt="<?php echo $item->venue; ?>" class="image-preview" title="<?php echo Text::_('COM_JEM_CLICK_TO_ENLARGE'); ?>" />
                    <?php if ($params->get('use_modal')) : ?>
                </a>
            <?php endif; ?>
                <?php if ($statusOnVenueImage) : ?>
                    <?php echo JemOutput::moduleEventStatusRibbon($item); ?>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        </li>
    <?php endforeach; ?>
</ul>
