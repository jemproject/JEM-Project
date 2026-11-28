<?php
/** Default order presentation. Override: templates/TEMPLATE/html/layouts/com_jem/tickets/order/default.php */
defined('_JEXEC') or die;
$ticket = $displayData['ticket'];
$t = $displayData['translate'];
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$venue = $ticket['venue'] ?? [];
if ($displayData['image'] !== '') {
    $displayData['pdf']->Image('@' . $displayData['image'], 163, 14, 30, 30, 'JPEG', '', '', true, 150, '', false, false, 0, 'CM');
}
?>
<table cellpadding="9" width="100%"><tr><td height="90" valign="middle" width="77%" bgcolor="#153952" style="color:#ffffff;font-size:17pt;"><b>JEM · <?php echo $escape($t('COM_JEM_TK_ORDER_DOCUMENT')); ?></b></td><td width="23%"></td></tr></table>
<h1 style="font-size:18pt;color:#153952;"><?php echo $escape($ticket['event']); ?></h1>
<p><b><?php echo $escape(trim(($ticket['date'] ?? '') . ' ' . substr($ticket['time'] ?? '', 0, 5))); ?></b><br><?php echo $escape($venue['venue'] ?? ''); ?><br><?php echo $escape(implode(', ', array_filter([$venue['street'] ?? '', trim(($venue['postalCode'] ?? '') . ' ' . ($venue['city'] ?? '')), $venue['country'] ?? '']))); ?></p>
<table cellpadding="6" width="100%" bgcolor="#edf4f7"><tr><td><?php echo $escape($t('COM_JEM_TK_HOLDER')); ?><br><b><?php echo $escape($ticket['holder']); ?></b></td><td><?php echo $escape($t('COM_JEM_TK_RESERVATION')); ?><br><b><?php echo $escape($ticket['reference']); ?></b></td></tr></table>
<h2 style="font-size:12pt;"><?php echo $escape($t('COM_JEM_TK_PLACES') . ': ' . (int) $ticket['places']); ?></h2>
<table cellpadding="5" width="100%" border="0">
<thead><tr bgcolor="#153952" style="color:#ffffff;"><th width="52%"><?php echo $escape($t('COM_JEM_ORDER_TICKET')); ?></th><th width="12%"><?php echo $escape($t('COM_JEM_PLACES')); ?></th><th width="18%"><?php echo $escape($t('COM_JEM_ORDER_UNIT_PRICE')); ?></th><th width="18%"><?php echo $escape($t('COM_JEM_ORDER_TOTAL')); ?></th></tr></thead>
<?php foreach ($ticket['items'] ?? [] as $index => $item) : ?>
<tr bgcolor="<?php echo $index % 2 ? '#ffffff' : '#f1f5f8'; ?>"><td width="52%"><?php echo $escape($item['item_name']); ?></td><td width="12%"><?php echo (int) $item['quantity']; ?></td><td width="18%"><?php echo $escape($item['unit_gross'] . ' ' . $ticket['currency']); ?></td><td width="18%"><?php echo $escape($item['line_gross'] . ' ' . $ticket['currency']); ?></td></tr>
<?php endforeach; ?>
</table>
<p style="text-align:right;font-size:14pt;"><b><?php echo $escape($t('COM_JEM_ORDER_TOTAL') . ': ' . ($ticket['total'] ?? '0.00') . ' ' . ($ticket['currency'] ?? '')); ?></b></p>
<p><b><?php echo $escape($t('COM_JEM_TK_PAYMENT_' . strtoupper($ticket['payment']['state']))); ?></b></p>
<?php if (!empty($ticket['seats'])) : ?><h2 style="font-size:12pt;"><?php echo $escape($t('COM_JEM_TK_ASSIGNED_SEATS')); ?></h2>
<table cellpadding="4" width="100%">
<?php foreach ($ticket['seats'] as $seat) : ?><tr><td width="58%"><?php echo $escape($seat['room'] . ' / ' . $seat['area'] . ' / ' . ($seat['zone'] ?? '')); ?></td><td width="42%"><?php echo $escape($t('COM_JEM_SEATING_ROW') . ' ' . $seat['row'] . ' · ' . $t('COM_JEM_SEATING_SEAT') . ' ' . $seat['seat']); ?></td></tr><?php endforeach; ?>
</table><?php endif; ?>
<p style="font-size:8pt;color:#536778;"><?php echo $escape($t('COM_JEM_TK_ORDER_NOTICE')); ?></p>
