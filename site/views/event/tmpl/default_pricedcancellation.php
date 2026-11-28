<?php
/** Owner-only ticket and numbered-seat cancellation controls. @package JEM */
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;

if (!$this->registration || (int) $this->user->id < 1
    || (int) $this->registration->uid !== (int) $this->user->id) {
    return;
}
require_once JPATH_SITE . '/components/com_jem/classes/pricedcancellation.class.php';
$db = Factory::getContainer()->get('DatabaseDriver');
$items = array_filter(JemPricedCancellation::items($db, $this->registration),
    static fn ($item) => $item->line_kind === 'admission');
if (!$items) {
    return;
}
$snapshot = json_decode((string) ($this->item->venue_snapshot ?? ''), true);
$seats = [];
if (($snapshot['seating']['schema'] ?? '') === 'jem-event-seating/v1') {
    require_once JPATH_SITE . '/components/com_jem/classes/eventseating.class.php';
    $seats = (new JemEventSeating($db))->ownedSeats((int) $this->item->id, $snapshot, (int) $this->registration->id);
}
HTMLHelper::_('script', 'com_jem/seat-cancellation.js', ['version' => 'auto', 'relative' => true], ['defer' => true]);
?>
<fieldset class="jem-cancellation-areas jem-priced-cancellation my-3" data-priced-cancellation<?php echo $seats ? ' data-cancel-seats' : ''; ?> hidden disabled>
    <legend><?php echo Text::_('COM_JEM_PRICED_CANCELLATION_TICKETS'); ?></legend>
    <div class="table-responsive">
        <table class="table table-sm">
            <thead><tr>
                <th scope="col"><?php echo Text::_('COM_JEM_ORDER_TICKET'); ?></th>
                <th scope="col"><?php echo Text::_('COM_JEM_PRICED_CANCELLATION_UNIT_PRICE'); ?></th>
                <th scope="col"><?php echo Text::_('COM_JEM_ORDER_RESERVED'); ?></th>
                <th scope="col"><?php echo Text::_('COM_JEM_PRICED_CANCELLATION_QUANTITY'); ?></th>
            </tr></thead>
            <tbody>
            <?php foreach ($items as $item) : ?>
                <tr>
                    <th scope="row"><label for="jem-cancel-item-<?php echo (int) $item->line_number; ?>"><?php echo $this->escape($item->item_name); ?></label></th>
                    <td><?php echo $this->escape($item->unit_gross . ' ' . $item->currency); ?></td>
                    <td><?php echo (int) $item->quantity; ?></td>
                    <td><input class="form-control w-auto" type="number" min="0" max="<?php echo (int) $item->quantity; ?>"
                        id="jem-cancel-item-<?php echo (int) $item->line_number; ?>"
                        name="cancel_items[<?php echo (int) $item->line_number; ?>]" value="<?php echo (int) $item->quantity; ?>"
                        data-seat-ids="<?php echo $this->escape(json_encode(json_decode((string) ($item->condition_snapshot ?? ''), true)['seat_ids'] ?? [])); ?>"
                        data-cancel-item data-area="<?php echo $this->escape($item->cancellation_area); ?>"<?php echo !$seats ? ' data-cancel-area' : ''; ?>></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php if ($seats) : ?>
        <p><?php echo Text::_('COM_JEM_SEATING_CANCEL_CHOOSE'); ?></p>
        <?php
        $bookedAreas = $this->capacityRegistration->options;
        $cancellationSeats = $seats;
        require JPATH_SITE . '/components/com_jem/common/views/tmpl/seat-cancellation-list.php';
        ?>
    <?php endif; ?>
</fieldset>
