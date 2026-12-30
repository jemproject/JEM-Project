<?php
/** Reviewed admission order for a first public reservation. @package JEM */
defined('_JEXEC') or die;

use Joomla\CMS\Log\Log;

use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;

require_once JPATH_SITE . '/components/com_jem/classes/frontendorder.class.php';
try {
    $orderOptions = (new JemFrontendOrder(Factory::getContainer()->get('DatabaseDriver')))
        ->options((int) $this->item->id, $this->user);
} catch (Throwable $error) {
    JemHelper::addLogEntry('Admission selector unavailable: ' . get_class($error), __FILE__, Log::WARNING);
    echo '<p class="alert alert-warning">' . Text::_('COM_JEM_ORDER_UNAVAILABLE') . '</p>';
    return;
}
if (!$orderOptions) {
    echo '<p class="alert alert-info">' . Text::_('COM_JEM_ORDER_NO_PRICES') . '</p>';
    return;
}
$existingOrder = (new JemFrontendOrder(Factory::getContainer()->get('DatabaseDriver')))
    ->existingOrder($this->item, is_object($this->registration) ? $this->registration : null);
foreach ($orderOptions as &$option) {
    if (isset($existingOrder['prices'][(int) $option['id']])) {
        $option['unit_gross'] = $existingOrder['prices'][(int) $option['id']];
    }
}
unset($option);
HTMLHelper::_('script', 'com_jem/frontend-order.js', ['version' => 'auto', 'relative' => true], ['defer' => true]);
$orderConfig = ['existingSeats' => (object) $existingOrder['seats'], 'prices' => $orderOptions, 'url' => $this->deskOrderEndpoint ?? (Uri::root(true) . '/index.php?option=com_jem&format=raw&task=ticketorder.'),
    'fee' => $existingOrder['fee'] ?? $orderOptions[0]['management_fee_value'],
    'feeOffset' => ($existingOrder['fee_units'] ?? 0) - array_sum($existingOrder['quantities']),
    'labels' => ['failed' => Text::_('COM_JEM_ORDER_REVIEW_CHANGED'), 'total' => Text::_('COM_JEM_ORDER_TOTAL'),
        'fee' => Text::_('COM_JEM_ORDER_FEE'), 'feeTax' => Text::_('COM_JEM_ORDER_FEE_TAX'),
        'admissions' => Text::_('COM_JEM_ORDER_ADMISSIONS'), 'tax' => Text::_('COM_JEM_ORDER_TAX_INCLUDED'),
        'places' => Text::_('COM_JEM_PLACES'),
        'waiting' => Text::_('COM_JEM_ORDER_WAITING'), 'unpaid' => Text::_('COM_JEM_ORDER_UNPAID'), 'order' => Text::_('COM_JEM_ORDER_SHEET'), 'seat' => Text::_('COM_JEM_SEATING_SEAT'), 'ticket' => Text::_('COM_JEM_ORDER_TICKET'), 'price' => Text::_('COM_JEM_ORDER_UNIT_PRICE'), 'choose' => Text::_('COM_JEM_ORDER_CHOOSE_TARIFF')]];
?>
<form method="post" data-jem-order data-order-config="<?php echo $this->escape(json_encode($orderConfig, JSON_THROW_ON_ERROR)); ?>">
    <p><?php echo Text::_('COM_JEM_ORDER_HELP'); ?></p>
    <?php if ((float) $orderConfig['fee'] > 0) : ?>
        <?php $refundable = $existingOrder['fee_refundable'] ?? !empty($orderOptions[0]['management_fee_refundable']); ?>
        <p>
            <?php echo $this->escape(Text::sprintf('COM_JEM_ORDER_FEE_PER_TICKET', $orderConfig['fee'], $orderOptions[0]['currency'])); ?>
            <?php echo $this->escape(Text::_($refundable ? 'COM_JEM_ORDER_FEE_RETURNED' : 'COM_JEM_ORDER_FEE_RETAINED')); ?>
        </p>
    <?php endif; ?>
    <div data-order-inputs>
        <div class="table-responsive" data-order-quantities>
            <table class="table">
                <thead><tr><th><?php echo Text::_('COM_JEM_ORDER_TICKET'); ?></th><th><?php echo Text::_('COM_JEM_SEATPLAN_AREA'); ?></th><th><?php echo Text::_('COM_JEM_ORDER_UNIT_PRICE'); ?></th><th><?php echo Text::_('COM_JEM_PLACES'); ?></th></tr></thead>
                <tbody>
                    <?php foreach ($orderOptions as $orderOption) : ?>
                        <tr>
                            <td><label for="jem-order-price-<?php echo (int) $orderOption['id']; ?>"><?php echo $this->escape($orderOption['name']); ?></label></td>
                            <td><?php echo $this->escape((string) $orderOption['area_name']); ?></td>
                            <td><?php echo $this->escape($orderOption['unit_gross'] . ' ' . $orderOption['currency']); ?></td>
                            <td><input class="form-control" style="max-width:7em" type="number" min="<?php echo (int) ($existingOrder['quantities'][(int) $orderOption['id']] ?? 0); ?>" step="1" value="<?php echo (int) ($existingOrder['quantities'][(int) $orderOption['id']] ?? 0); ?>"
                                id="jem-order-price-<?php echo (int) $orderOption['id']; ?>" name="prices[<?php echo (int) $orderOption['id']; ?>]"
                                data-price-area="area:<?php echo (int) $orderOption['venue_capacity_area_id']; ?>"
                                <?php if ($orderOption['max_quantity'] !== null) : ?>max="<?php echo (int) $orderOption['max_quantity']; ?>"<?php endif; ?>></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
        $seatSelectionAreas = (new JemRegistrationService())->capacityOptions((int) $this->item->id)->options;
        require JPATH_SITE . '/components/com_jem/common/views/tmpl/seat-selection.php';
        ?>
        <?php if (!empty($this->jemsettings->regallowcomments)) : ?>
            <label for="jem-order-comment"><?php echo Text::_('COM_JEM_OPTIONAL_COMMENT'); ?></label>
            <textarea class="form-control" id="jem-order-comment" name="reg_comment" maxlength="255" rows="2"></textarea>
        <?php endif; ?>
        <button type="submit" class="btn btn-primary mt-3" data-order-preview><?php echo Text::_('COM_JEM_ORDER_REVIEW'); ?></button>
    </div>
    <div data-order-review hidden>
        <h3><?php echo Text::_('COM_JEM_ORDER_REVIEW'); ?></h3>
        <div data-order-summary></div>
        <button type="button" class="btn btn-secondary" data-order-back><?php echo Text::_('COM_JEM_ORDER_BACK'); ?></button>
        <button type="button" class="btn btn-primary" data-order-confirm><?php echo Text::_('COM_JEM_ORDER_CONFIRM'); ?></button>
    </div>
    <p class="text-danger mt-2" role="alert" data-order-error></p>
    <?php if (!empty($this->deskOperation)) : ?><input type="hidden" name="sale" value="<?php echo $this->escape($this->deskOperation); ?>"><?php endif; ?>
    <input type="hidden" name="rdid" value="<?php echo (int) $this->item->id; ?>">
    <?php echo HTMLHelper::_('form.token'); ?>
</form>
