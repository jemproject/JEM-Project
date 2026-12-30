<?php
/** Guest alternative inside the ordinary registration panel. @package JEM */
defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Router\Route;
use Joomla\Registry\Registry;

HTMLHelper::_('script', 'com_jem/guest-booking.js', ['version' => 'auto', 'relative' => true], ['defer' => true]);
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$endpoint = Uri::root(true) . '/index.php?option=com_jem&format=raw&task=guestbooking.';
$options = $this->guestBookingOptions;
$privacyLink = '';
if (PluginHelper::isEnabled('system', 'privacyconsent')) {
    $privacy = new Registry(PluginHelper::getPlugin('system', 'privacyconsent')->params);
    $menu = $privacy->get('privacy_type', 'article') === 'menu_item';
    $privacyId = (int) $privacy->get($menu ? 'privacy_menu_item' : 'privacy_article', 0);
    if ($privacyId > 0) {
        $privacyLink = Route::_($menu ? 'index.php?Itemid=' . $privacyId
            : 'index.php?option=com_content&view=article&id=' . $privacyId, false);
    }
}
?>
<details name="jem-registration-method" data-jem-guest-booking>
    <summary class="btn btn-outline-primary"><?php echo Text::_('COM_JEM_GUEST_BOOK'); ?></summary>
    <form method="post" action="<?php echo $escape($endpoint . 'identify'); ?>" class="mt-2">
        <fieldset>
            <label class="form-label d-block"><?php echo Text::_('COM_JEM_GUEST_NAME'); ?>
                <input class="form-control" name="guest_name" maxlength="255" autocomplete="name" required>
            </label>
            <label class="form-label d-block"><?php echo Text::_('COM_JEM_GUEST_EMAIL'); ?>
                <input class="form-control" type="email" name="guest_email" maxlength="254" autocomplete="email" required>
            </label>
            <label class="d-block mb-2"><input type="checkbox" name="consent" value="1" required> <?php echo Text::_('COM_JEM_GUEST_CONSENT'); ?></label>
            <?php if ($privacyLink !== '') : ?>
                <p><a href="<?php echo $escape($privacyLink); ?>" target="_blank" rel="noopener"><?php echo Text::_('COM_JEM_GUEST_PRIVACY'); ?></a></p>
            <?php endif; ?>
            <button type="submit" class="btn btn-primary"><?php echo Text::_('COM_JEM_GUEST_SEND'); ?></button>
        </fieldset>
        <input type="hidden" name="event_id" value="<?php echo (int) $this->item->id; ?>">
        <?php echo HTMLHelper::_('form.token'); ?>
    </form>
    <form method="post" action="<?php echo $escape($endpoint . 'verify'); ?>" hidden>
        <label class="form-label"><?php echo Text::_('COM_JEM_GUEST_CODE'); ?>
            <input name="code" class="form-control" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" autocomplete="one-time-code" required>
        </label>
        <button type="submit" class="btn btn-primary"><?php echo Text::_('COM_JEM_GUEST_VERIFY'); ?></button>
        <button type="button" class="btn btn-link" data-guest-restart><?php echo Text::_('COM_JEM_GUEST_RESTART'); ?></button>
    </form>
    <?php
    $orderConfig = ['prices' => $options['prices'], 'fee' => $options['prices'][0]['management_fee_value'] ?? '0.00', 'labels' => [
        'fee' => Text::_('COM_JEM_ORDER_FEE'),
        'order' => Text::_('COM_JEM_ORDER_SHEET'), 'seat' => Text::_('COM_JEM_SEATING_SEAT'),
        'ticket' => Text::_('COM_JEM_ORDER_TICKET'), 'price' => Text::_('COM_JEM_ORDER_UNIT_PRICE'),
        'choose' => Text::_('COM_JEM_ORDER_CHOOSE_TARIFF'), 'total' => Text::_('COM_JEM_ORDER_TOTAL'),
    ]];
    ?>
    <form method="post" action="<?php echo $escape($endpoint . 'review'); ?>" data-guest-selection
          data-order-config="<?php echo $escape(json_encode($orderConfig, JSON_THROW_ON_ERROR)); ?>" hidden>
        <?php if ((float) $orderConfig['fee'] > 0) : ?>
            <?php $refundable = !empty($options['prices'][0]['management_fee_refundable']); ?>
            <p>
                <?php echo $escape(Text::sprintf('COM_JEM_ORDER_FEE_PER_TICKET', $orderConfig['fee'], $options['prices'][0]['currency'])); ?>
                <?php echo $escape(Text::_($refundable ? 'COM_JEM_ORDER_FEE_RETURNED' : 'COM_JEM_ORDER_FEE_RETAINED')); ?>
            </p>
        <?php endif; ?>
        <div data-order-quantities>
            <?php if ($options['prices']) : ?>
                <?php foreach ($options['prices'] as $price) : ?>
                    <label class="form-label d-block"><?php echo $escape($price['name'] . ' / ' . $price['unit_gross'] . ' ' . $price['currency']); ?>
                        <input type="number" class="form-control" data-price-area="area:<?php echo (int) $price['venue_capacity_area_id']; ?>" name="prices[<?php echo (int) $price['id']; ?>]" min="0" max="<?php echo $options['max']; ?>" value="0">
                    </label>
                <?php endforeach; ?>
            <?php elseif ($options['areas']) : ?>
                <?php foreach ($options['areas'] as $area) : ?>
                    <label class="form-label d-block"><?php echo $escape($area['area_name']); ?>
                        <input type="number" class="form-control" name="capacity_areas[<?php echo $escape($area['key']); ?>]" min="0" max="<?php echo min($options['max'], $area['remaining']); ?>" value="0">
                    </label>
                <?php endforeach; ?>
            <?php else : ?>
                <label class="form-label d-block"><?php echo Text::_('COM_JEM_GUEST_PLACES'); ?>
                    <input type="number" class="form-control" name="places" min="<?php echo $options['min']; ?>" max="<?php echo $options['max']; ?>" value="<?php echo $options['min']; ?>" required>
                </label>
            <?php endif; ?>
        </div>
        <?php
        if (!empty($options['seat_areas'])) {
            $seatSelectionAreas = $options['seat_areas'];
            require __DIR__ . '/seat-selection.php';
        }
        ?>
        <button type="submit" class="btn btn-primary mt-2"><?php echo Text::_('COM_JEM_ORDER_REVIEW'); ?></button>
    </form>
    <p role="status" aria-live="polite" data-guest-message data-fallback="<?php echo $escape(Text::_('COM_JEM_GUEST_NETWORK')); ?>"></p>
    <form method="post" action="<?php echo $escape($endpoint . 'book'); ?>" hidden>
        <button type="submit" class="btn btn-primary"><?php echo Text::_('COM_JEM_ORDER_CONFIRM'); ?></button>
        <button type="button" class="btn btn-secondary" data-guest-back><?php echo Text::_('COM_JEM_ORDER_BACK'); ?></button>
    </form>
    <noscript><?php echo Text::_('COM_JEM_GUEST_SCRIPT'); ?></noscript>
</details>
