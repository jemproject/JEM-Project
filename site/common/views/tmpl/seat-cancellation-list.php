<?php
/** Owner-only seats grouped by area and zone; shared by priced and classic cancellation. @package JEM */
defined('_JEXEC') or die;
use Joomla\CMS\Language\Text;
?>
<input type="hidden" name="cancel_seats_present" value="1">
<div class="jem-cancellation-seats">
    <?php foreach ($bookedAreas as $seatArea) : ?>
        <?php
        if ((int) $seatArea['current_quantity'] < 1) { continue; }
        $zones = [];
        foreach ($cancellationSeats as $seat) {
            if ($seat['area'] === $seatArea['key']) {
                $zones[(string) ($seat['zone'] ?? '')][] = $seat;
            }
        }
        ?>
        <input type="hidden" data-cancel-area data-area="<?php echo $this->escape($seatArea['key']); ?>"
            name="cancel_capacity_areas[<?php echo $this->escape($seatArea['key']); ?>]" value="<?php echo (int) $seatArea['current_quantity']; ?>">
        <?php foreach ($zones as $zone => $zoneSeats) : ?>
            <div class="jem-cancellation-seat-group">
                <div class="jem-cancellation-location">
                    <strong><?php echo $this->escape($seatArea['space_name'] . ' — ' . $seatArea['area_name']); ?></strong>
                    <?php if ($zone !== '') : ?><span><?php echo $this->escape($zone); ?></span><?php endif; ?>
                </div>
                <ul class="jem-cancellation-seat-list<?php echo count($zoneSeats) >= 4 ? ' jem-cancellation-seat-list-multiple' : ''; ?>"
                    aria-label="<?php echo $this->escape($seatArea['area_name'] . ($zone !== '' ? ' / ' . $zone : '')); ?>">
                    <?php foreach ($zoneSeats as $seat) : ?>
                        <li><label>
                            <input type="checkbox" name="cancel_seats[]" value="<?php echo (int) $seat['id']; ?>"
                                data-cancel-seat data-area="<?php echo $this->escape($seat['area']); ?>" checked>
                            <span><?php echo $this->escape(Text::_('COM_JEM_SEATING_ROW') . ' ' . $seat['row'] . ', '
                                . Text::_('COM_JEM_SEATING_SEAT') . ' ' . $seat['label']); ?></span>
                        </label></li>
                    <?php endforeach; ?>
                </ul>
            </div>
        <?php endforeach; ?>
    <?php endforeach; ?>
</div>
