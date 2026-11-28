<?php
/**
 * @version    4.2.2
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

?>

<div class="jemmodulebasic<?php echo $params->get('moduleclass_sfx'); ?>" id="jemmodulebasic">
    <?php if (count($list) > 0) : ?>
        <table class="jemmod_table" style="width: 100%; border-collapse: collapse;">
            <tbody>
            <?php foreach ($list as $item) :
                $isFeatured = $highlight_featured && $item->featured;
                $boldStyle  = $isFeatured ? 'font-weight: bold;' : 'font-weight: normal;';

                // Column: Title
                $colTitle = '';
                if ($showtitle) {
                    $contentTitle = ($linkdet == 2) ? '<a href="'.$item->link.'" title="'.strip_tags($item->title).'">'.$item->title.'</a>' : $item->title;
                    $colTitle = '<td style="padding: 10px 5px; vertical-align: middle;"><div class="event-title">' . $contentTitle . JemOutput::moduleEventStatusBadge($item) . '</div></td>';
                }

                // Column: Date
                $contentDate = ($linkdet == 1) ? '<a href="'.$item->link.'" title="'.strip_tags($item->dateinfo).'">'.$item->dateinfo.'</a>' : $item->dateinfo;
                if (!$showtitle) {
                    $contentDate .= JemOutput::moduleEventStatusBadge($item);
                }
                $colDate = '<td style="padding: 10px 5px; vertical-align: middle; font-size: 0.9em;">' . $contentDate . '</td>';

                // Column: Venue
                $colVenue = '';
                if ($showvenue) {
                    $contentVenue = ($linkloc == 1) ? '<a href="'.$item->venueurl.'">'.$item->venue.'</a>' : $item->venue;
                    $colVenue = '<td style="padding: 10px 5px; vertical-align: middle; font-size: 0.9em; font-style: italic;">' . $contentVenue . '</td>';
                }

                // Column: Category
                $colCategory = '';
                if ($showcategory) {
                    $colCategory = '<td style="padding: 10px 5px; vertical-align: middle; font-size: 0.9em;">' . $item->catname . '</td>';
                }
                ?>

                <tr class="event_id<?php echo $item->eventid; ?>" itemprop="event" itemscope itemtype="https://schema.org/Event" style="border-bottom: 1px solid #eee; <?php echo $boldStyle; ?>">

                    <td style="padding: 10px 5px; vertical-align: middle; width: 50px; text-align: center;">
                        <?php if ($showiconcountry == 1 && !empty($item->country)) :
                            $flagFile = $baseUri . $flagPath . strtolower($item->country) . '.' . $flagExt; ?>
                            <img src="<?php echo $flagFile; ?>" alt="<?php echo $item->country; ?>" style="max-width: 30px; height: auto; display: inline-block;">
                        <?php else : ?>
                            <i class="far fa-calendar-alt"></i>
                        <?php endif; ?>
                    </td>

                    <?php
                    switch ($displayorder) {
                        case 1:
                            echo $colTitle . $colVenue . $colDate . $colCategory;
                            break;
                        case 2:
                            echo $colVenue . $colTitle . $colDate . $colCategory;
                            break;
                        case 3:
                            echo $colVenue . $colDate . $colTitle . $colCategory;
                            break;
                        case 4:
                            echo $colDate . $colTitle . $colVenue . $colCategory;
                            break;
                        case 5:
                            echo $colDate . $colVenue . $colTitle . $colCategory;
                            break;
                        case 0:
                        default:
                            echo $colTitle . $colDate . $colVenue . $colCategory;
                            break;
                    }
                    ?>
                    <?php if (JemHelper::getMoreInformationDisplay($params->get('show_more_information', 'link')) !== '') : ?>
                        <td class="jem-module-information">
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
                    <?php endif; ?>
                </tr>

                <tr style="display:none;">
                    <td colspan="4">
                        <?php echo $item->dateschema; ?>
                        <meta itemprop="name" content="<?php echo htmlspecialchars($item->title, ENT_QUOTES, 'UTF-8'); ?>" />
                        <div itemprop="location" itemscope itemtype="https://schema.org/Place">
                            <meta itemprop="name" content="<?php echo htmlspecialchars($item->venue, ENT_QUOTES, 'UTF-8'); ?>" />
                        </div>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    <?php else : ?>
        <p><?php echo Text::_('MOD_JEM_NO_EVENTS'); ?></p>
    <?php endif; ?>
</div>
