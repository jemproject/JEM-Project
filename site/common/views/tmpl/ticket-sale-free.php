<?php
/** Free cashier orders reuse the capacity and seat writers, without creating price rows. @package JEM */
defined('_JEXEC') or die;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
$capacity = (new JemRegistrationService())->capacityOptions((int) $this->item->id);
$config = ['url' => $this->deskOrderEndpoint, 'prices' => [], 'free' => true,
    'labels' => ['places' => Text::_('COM_JEM_PLACES'), 'failed' => Text::_('COM_JEM_ORDER_REVIEW_CHANGED'), 'total' => Text::_('COM_JEM_ORDER_TOTAL'),
        'waiting' => Text::_('COM_JEM_ORDER_WAITING'), 'unpaid' => Text::_('COM_JEM_TK_PAYMENT_FREE'),
        'seat' => Text::_('COM_JEM_SEATING_SEAT'), 'ticket' => Text::_('COM_JEM_ORDER_TICKET'), 'price' => Text::_('COM_JEM_ORDER_UNIT_PRICE')]];
HTMLHelper::_('script', 'com_jem/frontend-order.js', ['version' => 'auto', 'relative' => true], ['defer' => true]);
?>
<form method="post" data-jem-order data-order-config="<?php echo $this->escape(json_encode($config, JSON_THROW_ON_ERROR)); ?>">
    <div data-order-inputs>
    <?php if ($capacity->enabled) : ?>
        <div class="table-responsive"><table class="table"><thead><tr><th><?php echo Text::_('COM_JEM_SEATPLAN_AREA'); ?></th><th><?php echo Text::_('COM_JEM_PLACES'); ?></th></tr></thead><tbody>
        <?php foreach ($capacity->options as $index => $area) : ?>
            <tr><td><label for="desk-area-<?php echo $index; ?>"><?php echo $this->escape($area['space_name'] . ' / ' . $area['area_name']); ?></label></td>
            <td><input class="form-control" style="max-width:7em" type="number" min="0" step="1" value="0" max="<?php echo (int) $area['remaining']; ?>" id="desk-area-<?php echo $index; ?>" name="capacity_areas[<?php echo $this->escape($area['key']); ?>]"></td></tr>
        <?php endforeach; ?></tbody></table></div>
    <?php else : ?>
        <label for="desk-places"><?php echo Text::_('COM_JEM_PLACES'); ?></label>
        <input type="number" id="desk-places" class="form-control" style="max-width:7em" name="places" min="<?php echo max(1, (int) $this->item->minbookeduser); ?>" max="<?php echo (int) ($this->item->maxbookeduser ?: $this->item->maxplaces); ?>" value="<?php echo max(1, (int) $this->item->minbookeduser); ?>" step="1" required>
    <?php endif; ?>
    <?php $seatSelectionAreas = $capacity->options; require __DIR__ . '/seat-selection.php'; ?>
    <button type="submit" class="btn btn-primary mt-3" data-order-preview><?php echo Text::_('COM_JEM_ORDER_REVIEW'); ?></button>
    </div>
    <div data-order-review hidden><h3><?php echo Text::_('COM_JEM_ORDER_REVIEW'); ?></h3><div data-order-summary></div>
        <button type="button" class="btn btn-secondary" data-order-back><?php echo Text::_('COM_JEM_ORDER_BACK'); ?></button>
        <button type="button" class="btn btn-primary" data-order-confirm><?php echo Text::_('COM_JEM_ORDER_CONFIRM'); ?></button>
    </div>
    <p data-order-error class="text-danger" role="alert"></p>
    <input type="hidden" name="sale" value="<?php echo $this->escape($this->deskOperation); ?>">
    <?php echo HTMLHelper::_('form.token'); ?>
</form>
