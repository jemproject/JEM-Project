<?php
/** Default admission presentation. Override: templates/TEMPLATE/html/layouts/com_jem/tickets/admission/default.php */
defined('_JEXEC') or die;
$ticket = $displayData['ticket'];
$entry = $displayData['entry'];
$t = $displayData['translate'];
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$venue = $ticket['venue'] ?? [];
$pdf = $displayData['pdf'];
if ($displayData['image'] !== '') {
    $pdf->Image('@' . $displayData['image'], 107, 14, 28, 25, 'JPEG', '', '', true, 150, '', false, false, 0, 'CM');
}
?>
<table cellpadding="7" width="100%"><tr><td height="85" valign="middle" width="73%" bgcolor="#153952" style="color:#ffffff;font-size:14pt;"><b>JEM · <?php echo $escape($t('COM_JEM_TK_ADMISSION_DOCUMENT')); ?></b></td><td width="27%"></td></tr></table>
<h2 style="font-size:14pt;color:#153952;"><?php echo $escape($ticket['event']); ?></h2>
<table cellpadding="3" width="100%" style="font-size:9pt;">
    <tr><td width="28%" style="color:#536778;"><?php echo $escape($t('COM_JEM_TK_DATE_TIME')); ?></td><td width="72%"><b><?php echo $escape(trim(($ticket['date'] ?? '') . ' ' . substr($ticket['time'] ?? '', 0, 5))); ?></b></td></tr>
    <tr><td><?php echo $escape($t('COM_JEM_TK_VENUE')); ?></td><td><b><?php echo $escape($venue['venue'] ?? ''); ?></b><br><?php echo $escape(implode(', ', array_filter([$venue['street'] ?? '', trim(($venue['postalCode'] ?? '') . ' ' . ($venue['city'] ?? '')), $venue['country'] ?? '']))); ?></td></tr>
    <tr><td><?php echo $escape($t('COM_JEM_TK_HOLDER')); ?></td><td><?php echo $escape($ticket['holder']); ?></td></tr>
</table>
<?php if ($entry) : ?>
<table cellpadding="6" width="100%" bgcolor="#edf4f7"><tr><td><b><?php echo $escape($entry['room'] . ' / ' . $entry['area']); ?></b><br><?php echo $escape($entry['zone'] ?? ''); ?><br><b><?php echo $escape($t('COM_JEM_SEATING_ROW') . ' ' . $entry['row'] . ' · ' . $t('COM_JEM_SEATING_SEAT') . ' ' . $entry['seat']); ?></b><br><?php echo $escape(trim(($entry['ticket_type'] ?? '') . ' ' . ($entry['price'] ?? '') . ' ' . ($ticket['currency'] ?? ''))); ?></td></tr></table>
<p><?php echo $escape($t('COM_JEM_TK_TICKET_NUMBER') . ' ' . $displayData['number'] . ' / ' . $displayData['count']); ?> · <b><?php echo $escape($t('COM_JEM_TK_PAYMENT_' . strtoupper($ticket['payment']['state']))); ?></b></p>
<?php else : ?>
<p style="background-color:#edf4f7;"><b><?php echo $escape($t('COM_JEM_TK_PLACES') . ': ' . (int) $ticket['places']); ?></b> · <?php echo $escape($t('COM_JEM_TK_PAYMENT_' . strtoupper($ticket['payment']['state']))); ?></p>
<?php foreach ($ticket['pools'] as $pool) : ?><div><?php echo $escape($pool['name'] === 'COM_JEM_TK_GENERAL' ? $t($pool['name']) : $pool['name']); ?>: <?php echo (int) $pool['quantity']; ?></div><?php endforeach; ?>
<?php endif; ?>
<p style="font-size:7pt;color:#536778;"><?php echo $escape($t('COM_JEM_TK_RESERVATION') . ': ' . $ticket['reference']); ?></p>
