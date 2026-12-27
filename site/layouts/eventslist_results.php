<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;

// Prepare the visible fields once, regardless of how many layouts are enabled.
$initial = isset($lists);
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$showTitle = (bool) $jemsettings->showtitle;
$showImage = (bool) $jemsettings->showeventimage;
$showDetails = (bool) $jemsettings->showdetails;
$showIcons = (bool) $params->get('showiconsineventtitle', 1);
$showDataIcons = (bool) $params->get('showiconsineventdata', 1);
$showMonth = (bool) $params->get('showmonthrow', 0);
$showIntro = (bool) $params->get('show_introtext_events', 0);
$availability = (bool) $params->get('event_show_availability', 0);
$columns = [
    'image' => [$showImage, 'COM_JEM_IMAGE', '', ''],
    'date' => [true, 'COM_JEM_TABLE_DATE', 'a.dates', 'far fa-clock'],
    'title' => [$showTitle, 'COM_JEM_TABLE_TITLE', 'a.title', 'fa fa-comment'],
    'venue' => [$itemDisplay['venue'], 'COM_JEM_TABLE_LOCATION', 'l.venue', 'fa fa-map-marker'],
    'city' => [$itemDisplay['city'], 'COM_JEM_TABLE_CITY', 'l.city', 'fa fa-building'],
    'county' => [$itemDisplay['county'], 'COM_JEM_TABLE_STATE', 'l.state', 'fa fa-map'],
    'category' => [$itemDisplay['category'], 'COM_JEM_TABLE_CATEGORY', 'c.catname', 'fa fa-tag'],
    'type' => [$itemDisplay['type'], 'COM_JEM_TYPE', '', ''],
    'contact' => [$itemDisplay['contact'], 'COM_JEM_EVENTSLIST_ITEM_CONTACT', '', 'fa fa-address-book'],
    'attendees' => [(bool) $jemsettings->showatte, 'COM_JEM_TABLE_ATTENDEES', '', 'fa fa-user'],
];
$columns = array_filter($columns, static fn ($column) => $column[0]);

$headers = [];
$sorting = '';
if ($initial) {
    foreach ($columns as $key => [, $label, $order, $icon]) {
        $prefix = $icon && $params->get('showiconsinorder', 1) ? '<i class="' . $icon . '" aria-hidden="true"></i> ' : '';
        $headers[$key] = $prefix . ($order
            ? HTMLHelper::_('grid.sort', $label, $order, $lists['order_Dir'], $lists['order'])
            : $escape(Text::_($label)));
        if ($order) {
            $sorting .= '<span>' . $headers[$key] . '</span>';
        }
    }
}

$events = [];
$needsDay = (bool) array_diff(array_keys($presentation['files']), ['table', 'rows', 'cards']);
foreach ($items as $row) {
    if (empty($row->user_has_access_category)) {
        continue;
    }

    $monthHeading = '';
    if ($showMonth && !empty($row->dates)) {
        $stamp = strtotime($row->dates);
        $month = Text::_('COM_JEM_' . strtoupper(date('F', $stamp))) . ' ' . date('Y', $stamp);
        if ($month !== $previousYearMonth) {
            $monthHeading = $escape($month);
            $previousYearMonth = $month;
        }
    }

    $image = '';
    if ($showImage && !empty($row->datimage)) {
        $flyer = JemImage::flyercreator($row->datimage, 'event', $row->image_path ?? '');
        $image = (string) JemOutput::flyer($row, $flyer, 'event');
    }

    $date = JemOutput::formatShortDateTime($row->dates, $row->times, $row->enddates, $row->endtimes, $jemsettings->showtime);
    $headline = $showTitle ? $escape($row->title) : $date;
    if ($showDetails) {
        $url = $escape(Route::_(JemHelperRoute::getEventRoute($row->slug), false));
        $headline = '<a href="' . $url . '">' . $headline . '</a>';
    }
    if ($showIcons) {
        $headline .= JemOutput::recurrenceicon($row);
        if (!empty($row->featured)) {
            $headline .= ' <i class="fa fa-star" aria-hidden="true"></i>';
        }
    }
    $headline .= JemOutput::publishstateicon($row);
    if (empty($row->user_has_access_event)) {
        $headline .= ' <span class="icon-lock jem-lockicon" aria-hidden="true"></span>';
    }
    $headline .= JemOutput::eventStateBadges($row, false, $availability);
    if ($showIntro && !empty($row->user_has_access_event) && !empty($row->introtext)) {
        $headline .= '<div class="jem-result-intro">' . $row->introtext;
        if ($showDetails && $settings->get('event_show_readmore') && !empty($row->fulltext) && $row->fulltext !== '<br>') {
            $headline .= ' <a href="' . $url . '">' . $escape(Text::_('COM_JEM_EVENT_READ_MORE_TITLE')) . '</a>';
        }
        $headline .= '</div>';
    }

    $values = ['image' => $image, 'date' => $showTitle ? $date : $headline, 'title' => $headline];
    if (!empty($row->user_has_access_venue)) {
        if ($itemDisplay['venue'] && !empty($row->locid)) {
            $venue = $escape($row->venue);
            if ($jemsettings->showlinkvenue) {
                $venueUrl = $escape(Route::_(JemHelperRoute::getVenueRoute($row->venueslug), false));
                $venue = '<a href="' . $venueUrl . '">' . $venue . '</a>';
            }
            $values['venue'] = $venue;
        }
        $values['city'] = $escape($row->city ?? '');
        $values['county'] = $escape($row->state ?? '');
    }
    if ($itemDisplay['category']) {
        $values['category'] = implode(', ', JemOutput::getCategoryList($row->categories, $jemsettings->catlinklist));
    }
    if ($itemDisplay['type']) {
        $values['type'] = JemOutput::typeBadge($row);
    }
    if ($itemDisplay['contact']) {
        $values['contact'] = $escape($row->contact_labels ?? '');
    }
    if ($jemsettings->showatte) {
        $values['attendees'] = (string) (int) ($row->regCount ?? 0);
        if (!empty($row->maxplaces)) {
            $values['attendees'] .= ' / ' . (int) $row->maxplaces;
        }
    }

    $fields = [];
    foreach ($columns as $key => [, $label, , $icon]) {
        $value = $values[$key] ?? '';
        if ($value !== '' && $showDataIcons && $icon && $key !== 'title') {
            $value = '<i class="' . $icon . '" aria-hidden="true"></i> ' . $value;
        }
        $fields[$key] = $value;
    }

    $day = '';
    $time = '';
    if ($needsDay) {
        $day = JemOutput::formatdate($row->dates) ?: Text::_('COM_JEM_OPEN_DATE');
        if (!$showTitle || (!empty($row->enddates) && $row->enddates !== $row->dates)) {
            $time = $fields['date'];
        } elseif ($jemsettings->showtime && $row->dates) {
            $time = JemOutput::formattime($row->times) ?: Text::_('COM_JEM_TIMETABLE_ALL_DAY');
            if ($row->times && $row->endtimes) {
                $time .= ' – ' . JemOutput::formattime($row->endtimes);
            }
            $time = $escape($time);
        }
    }

    $events[] = [
        'class' => 'jem-result event_id' . (int) $row->id . ($image ? ' jem-has-image' : '')
            . (!empty($row->featured) ? ' jem-result-featured' : ''),
        'month' => $monthHeading,
        'day' => $escape($day),
        'dayKey' => $escape($row->dates ?: 'open'),
        'time' => $time,
        'fields' => $fields,
    ];
}

$emptyText = $escape(Text::_('COM_JEM_NO_EVENTS'));
$renderLayout = static function (string $file) use ($events, $initial, $sorting, $headers, $emptyText): void {
    require $file;
};

foreach ($presentation['files'] as $mode => $file) {
    if (!$initial) {
        echo '<template data-jem-batch="' . $escape($mode) . '">';
        $renderLayout($file);
        echo '</template>';
    } elseif ($mode === $presentation['default']) {
        echo '<div data-jem-active>';
        $renderLayout($file);
        echo '</div>';
    } else {
        // Keep alternative layouts inert until selected, including their images and links.
        echo '<template data-jem-layout="' . $escape($mode) . '">';
        $renderLayout($file);
        echo '</template>';
    }
}
