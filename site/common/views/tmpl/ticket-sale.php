<?php
/** Cashier sale: identify, verify, reserve, collect payment and deliver tickets. @package JEM */
defined('_JEXEC') or die;
use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$sale = $this->deskSale;
?>
<section class="jem-ticket-sale">
<h1><?php echo Text::_('COM_JEM_DESK_TITLE'); ?></h1>
<p><?php echo Text::_('COM_JEM_DESK_INTRO'); ?></p>
<p><a class="btn btn-outline-secondary" href="<?php echo Route::_('index.php?option=com_jem&view=registrationstatus'); ?>"><?php echo Text::_('COM_JEM_RS_TITLE'); ?></a>
<?php if ($sale) : ?><a class="btn btn-outline-primary" href="<?php echo Route::_('index.php?option=com_jem&view=ticketsale'); ?>"><?php echo Text::_('COM_JEM_DESK_NEW'); ?></a><?php endif; ?></p>
<?php if (!$sale) : ?>
<form data-desk-form method="post" action="<?php echo $escape($this->deskOrderEndpoint . 'begin'); ?>">
    <div class="row g-3">
    <div class="col-md-6"><label for="desk-event"><?php echo Text::_('COM_JEM_RS_EVENT'); ?></label>
    <select id="desk-event" name="event_id" class="form-select" required><option value=""><?php echo Text::_('COM_JEM_TK_CHOOSE_EVENT'); ?></option>
    <?php foreach ($this->deskEvents as $id => $title) : ?><option value="<?php echo (int) $id; ?>"><?php echo $escape($title); ?></option><?php endforeach; ?></select></div>
    <div class="col-md-6"><label for="desk-buyer"><?php echo Text::_('COM_JEM_DESK_BUYER'); ?></label>
    <select id="desk-buyer" name="buyer" class="form-select" data-desk-buyer><option value="user"><?php echo Text::_('COM_JEM_DESK_EXISTING_USER'); ?></option><option value="guest"><?php echo Text::_('COM_JEM_DESK_GUEST'); ?></option></select></div>
    <div class="col-12" data-desk-user><label for="desk-identity"><?php echo Text::_('COM_JEM_DESK_IDENTITY'); ?></label><input id="desk-identity" name="identity" class="form-control" maxlength="255" autocomplete="off" required></div>
    <div class="col-md-6" data-desk-guest hidden><label for="desk-name"><?php echo Text::_('COM_JEM_TK_HOLDER'); ?></label><input id="desk-name" name="guest_name" class="form-control" maxlength="255"></div>
    <div class="col-md-6" data-desk-guest hidden><label for="desk-email"><?php echo Text::_('COM_JEM_DESK_EMAIL_OPTIONAL'); ?></label><input id="desk-email" name="guest_email" type="email" class="form-control" maxlength="255"></div>
    </div>
    <button class="btn btn-primary mt-3" type="submit"><?php echo Text::_('COM_JEM_DESK_CONTINUE'); ?></button>
    <?php echo HTMLHelper::_('form.token'); ?><p data-desk-error class="text-danger" role="alert"></p>
</form>
<?php elseif ($sale->user_id && !$sale->verified_at) : ?>
<p class="alert alert-info"><?php echo Text::_('COM_JEM_DESK_CODE_SENT'); ?></p>
<form data-desk-form method="post" action="<?php echo $escape($this->deskOrderEndpoint . 'verify'); ?>">
    <label for="desk-code"><?php echo Text::_('COM_JEM_DESK_CODE'); ?></label>
    <input id="desk-code" name="code" class="form-control" inputmode="numeric" pattern="[0-9]{6}" minlength="6" maxlength="6" autocomplete="one-time-code" style="max-width:12em" required>
    <input type="hidden" name="sale" value="<?php echo $escape($sale->operation_reference); ?>">
    <button class="btn btn-primary mt-3" type="submit"><?php echo Text::_('COM_JEM_DESK_VERIFY'); ?></button>
    <?php echo HTMLHelper::_('form.token'); ?><p data-desk-error class="text-danger" role="alert"></p>
</form>
<?php elseif (!$sale->registration_id) : ?>
<h2><?php echo $escape($this->item->title); ?></h2>
<p><?php echo Text::_('COM_JEM_TK_HOLDER'); ?>: <strong><?php echo $escape($sale->user_id ? $this->user->name : $sale->guest_name); ?></strong></p>
<?php
if (in_array((string) $this->item->pricing_mode, ['single', 'multiple', 'priced'], true)) {
    require JPATH_SITE . '/components/com_jem/views/event/tmpl/default_order.php';
} else {
    require __DIR__ . '/ticket-sale-free.php';
}
?>
<?php else : ?>
<?php
$db = Factory::getContainer()->get('DatabaseDriver');
$registration = $db->setQuery('SELECT reference FROM #__jem_register WHERE id=' . (int) $sale->registration_id)->loadObject();
$report = $this->report;
?>
<p class="alert alert-success"><?php echo Text::_('COM_JEM_DESK_RESERVED'); ?></p>
<p><strong><?php echo Text::_('COM_JEM_TK_REFERENCE'); ?>:</strong> <span data-desk-reference><?php echo $escape($registration->reference); ?></span></p>
<p><?php echo Text::_('COM_JEM_DESK_COLLECT_HELP'); ?></p>
<?php require __DIR__ . '/ticket-desk.php'; ?>
<form data-desk-form method="post" class="mt-3" action="<?php echo $escape($this->deskOrderEndpoint . 'notify'); ?>">
    <input type="hidden" name="sale" value="<?php echo $escape($sale->operation_reference); ?>">
    <button type="submit" class="btn btn-primary"><?php echo Text::_('COM_JEM_DESK_SEND_TICKETS'); ?></button>
    <?php echo HTMLHelper::_('form.token'); ?><p data-desk-error class="text-danger" role="alert"></p>
</form>
<?php endif; ?>
</section>
