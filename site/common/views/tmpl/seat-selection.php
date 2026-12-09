<?php
/** Event registration seat selector shared by the default and responsive layouts. @package JEM */
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;

$seatEvent = $seatSelectionEvent ?? $this->item;
$seatRegistration = $seatSelectionRegistration ?? $this->registration;
$seatAreas = $seatSelectionAreas ?? $this->capacityRegistration->options;
$seatManage = !empty($seatSelectionManage);
$seatSnapshot = json_decode((string) ($seatEvent->venue_snapshot ?? ''), true);
if (($seatSnapshot['seating']['schema'] ?? '') !== 'jem-event-seating/v1') {
    return;
}
require_once JPATH_SITE . '/components/com_jem/classes/eventseating.class.php';
$seatService = new JemEventSeating(Factory::getContainer()->get('DatabaseDriver'));
$seatOwner = $seatManage || ((int) ($this->user->id ?? 0) > 0
    && (int) ($seatRegistration->uid ?? 0) === (int) $this->user->id)
    ? (int) $seatRegistration->id : 0;
$seatConfig = ['url' => Uri::root(true) . (Factory::getApplication()->isClient('administrator') ? '/administrator' : '')
    . '/index.php?option=com_jem&task=seating.area&format=raw&id=' . (int) $seatEvent->id
    . ($seatManage ? '&registration_id=' . $seatOwner : '')
    . (!empty($this->deskOperation) ? '&desk_sale=' . rawurlencode($this->deskOperation) : ''),
    'owned' => $seatService->ownedSeats((int) $seatEvent->id, $seatSnapshot, $seatOwner),
    'manualArea' => Factory::getApplication()->getInput()->getString('jem_seat_area', ''),
    'manage' => $seatManage,
    'labels' => []];
$seatConfig['labels']['restricted_view'] = Text::_('COM_JEM_SEATING_RESTRICTED_VIEW');
foreach (['LOADING', 'LOAD_FAILED', 'OWNED', 'AVAILABLE', 'UNAVAILABLE', 'SELECTED', 'ROW', 'SEAT', 'OCCUPIED', 'RESERVED', 'BLOCKED', 'NONE', 'KEYBOARD', 'ZONE', 'ZONE_SELECT', 'ZONE_UNASSIGNED', 'AREA_SELECT', 'PLAN_OVERVIEW', 'ZONE_MAP', 'SEAT_MAP', 'FLOOR'] as $seatLabel) {
    $seatConfig['labels'][strtolower($seatLabel)] = Text::_('COM_JEM_SEATING_' . $seatLabel);
}
foreach (['standard', 'wheelchair', 'companion', 'stroller', 'child'] as $type) {
    $seatConfig['types'][$type] = Text::_('COM_JEM_SEATING_TYPE_' . strtoupper($type));
}
HTMLHelper::_('script', 'com_jem/seat-plan-shapes.js', ['version' => 'auto', 'relative' => true], ['defer' => true]);
HTMLHelper::_('script', 'com_jem/seat-navigation.js', ['version' => 'auto', 'relative' => true], ['defer' => true]);
HTMLHelper::_('script', 'com_jem/seat-selection.js', ['version' => 'auto', 'relative' => true], ['defer' => true]);
HTMLHelper::_('stylesheet', 'com_jem/seat-selection.css', ['version' => 'auto', 'relative' => true]);
?>
<div class="jem-seat-selection mt-3" data-seat-selection data-seat-config="<?php echo $this->escape(json_encode($seatConfig, JSON_THROW_ON_ERROR)); ?>">
    <label class="jem-seat-manual-choice d-inline-flex align-items-center gap-2">
        <input type="checkbox" data-seat-manual> <?php echo Text::_('COM_JEM_SEATING_CHOOSE'); ?>
    </label>
    <p class="small"><?php echo Text::_($seatManage ? 'COM_JEM_SEATING_MOVE_HELP' : 'COM_JEM_SEATING_SELECTION_HELP'); ?></p>
    <input type="hidden" data-seat-value disabled value="[]">
    <div data-seat-panel hidden>
        <label hidden><?php echo Text::_('COM_JEM_SEATPLAN_AREA'); ?>
            <select class="form-select" data-seat-area>
                <?php foreach ((array) $seatAreas as $seatArea) : ?>
                    <option value="<?php echo $this->escape($seatArea['key']); ?>"><?php echo $this->escape($seatArea['space_name'] . ' — ' . $seatArea['area_name']); ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label data-seat-zone-field hidden><?php echo Text::_('COM_JEM_SEATING_ZONE'); ?>
            <select class="form-select" data-seat-zone></select>
        </label>
        <div class="jem-seat-navigation">
            <section class="jem-seat-map-step" aria-label="<?php echo $this->escape(Text::_('COM_JEM_SEATING_PLAN_OVERVIEW')); ?>">
                <h4><?php echo Text::_('COM_JEM_SEATING_PLAN_OVERVIEW'); ?></h4>
                <p class="small"><?php echo Text::_('COM_JEM_SEATING_AREA_SELECT'); ?></p>
                <div data-seat-overview></div>
            </section>
            <section class="jem-seat-map-step" data-seat-zones-panel hidden aria-label="<?php echo $this->escape(Text::_('COM_JEM_SEATING_ZONE_MAP')); ?>">
                <h4><?php echo Text::_('COM_JEM_SEATING_ZONE_MAP'); ?></h4>
                <p data-seat-area-caption class="small"></p>
                <div data-seat-zones-map></div>
            </section>
        </div>
        <p data-seat-feedback role="status" aria-live="polite"></p>
        <p data-wheelchair-notice class="alert alert-warning" role="status" hidden><?php echo Text::_('COM_JEM_SEATING_WHEELCHAIR_NOTICE'); ?></p>
        <p data-restricted-notice class="alert alert-warning" role="status" hidden><?php echo Text::_('COM_JEM_SEATING_RESTRICTED_NOTICE'); ?></p>
        <section data-seat-detail hidden>
        <h4 data-seat-detail-caption><?php echo Text::_('COM_JEM_SEATING_SEAT_MAP'); ?></h4>
        <p class="small"><?php echo Text::_('COM_JEM_SEATING_KEYBOARD'); ?></p>
        <div class="btn-group mb-2" role="group" aria-label="<?php echo $this->escape(Text::_('COM_JEM_SEATPLAN_ZOOM')); ?>">
            <button type="button" class="btn btn-sm btn-outline-secondary" data-seat-zoom="out" aria-label="<?php echo $this->escape(Text::_('COM_JEM_SEATPLAN_ZOOM_OUT')); ?>">−</button>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-seat-zoom="fit"><?php echo Text::_('COM_JEM_SEATPLAN_FIT'); ?></button>
            <button type="button" class="btn btn-sm btn-outline-secondary" data-seat-zoom="in" aria-label="<?php echo $this->escape(Text::_('COM_JEM_SEATPLAN_ZOOM_IN')); ?>">+</button>
        </div>
        <div class="jem-seat-selection-scroll">
            <svg data-seat-canvas role="group" aria-label="<?php echo $this->escape(Text::_('COM_JEM_SEATING_CHOOSE')); ?>"></svg>
        </div>
        <ul class="jem-seat-legend" aria-label="<?php echo $this->escape(Text::_('COM_JEM_SEATING_LEGEND')); ?>">
            <?php foreach (['available', 'occupied', 'reserved', 'blocked', 'selected', 'owned'] as $seatState) : ?>
            <li><span class="jem-seat-swatch" data-state="<?php echo $seatState; ?>" aria-hidden="true"></span><?php echo Text::_('COM_JEM_SEATING_' . strtoupper($seatState)); ?></li>
            <?php endforeach; ?>
        </ul>
        <p data-seat-types class="small" hidden></p>
        </section>
        <section data-seat-summary class="jem-seat-summary" aria-live="polite" hidden></section>
    </div>
</div>
