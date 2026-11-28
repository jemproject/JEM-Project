<?php
/** Print-only presentation. Override: html/layouts/com_jem/tickets/admission/print.php. @package JEM */
defined('_JEXEC') or die;
$ticket = $displayData['ticket'];
$t = $displayData['translate'];
$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$paper = $displayData['paper'];
$width = ['58' => '58mm', '80' => '80mm', 'A5' => '148mm', 'A4' => '210mm'][$paper];
$size = in_array($paper, ['58', '80'], true) ? $width . ' 200mm' : $paper;
$content = in_array($paper, ['58', '80'], true) ? '100%' : '120mm';
?>
<!doctype html><html lang="<?php echo $escape($displayData['language']); ?>"><head><meta charset="utf-8">
<title><?php echo $escape($t('COM_JEM_DESK_PRINT')); ?></title>
<meta name="viewport" content="width=device-width, initial-scale=1">
<style>
@page { size: <?php echo $size; ?>; margin: 3mm; }
body { margin: 0; background: #eee; color: #000; font: 10pt Arial,sans-serif; }
.print-controls { padding: 1rem; background: white; }
.ticket { box-sizing: border-box; width: <?php echo $width; ?>; margin: 1rem auto; padding: 3mm; background: white; break-after: page; }
.ticket:last-child { break-after: auto; }
.ticket-inner { width: <?php echo $content; ?>; max-width: 100%; margin: auto; overflow-wrap: anywhere; }
h1 { font-size: 13pt; margin: 0 0 3mm; } p { margin: 2mm 0; }
.qr { padding: 3mm; background: #fff; text-align: center; break-inside: avoid; } .qr svg { width: 38mm; height: 38mm; max-width: 100%; }
.reference { font: 8pt monospace; text-align: center; overflow-wrap: anywhere; }
footer { font-size: 8pt; border-top: 1px solid #000; margin-top: 3mm; padding-top: 2mm; text-align: center; }
@media print { body { background: white; } .print-controls { display: none; } .ticket { width: auto; margin: 0; padding: 0; } }
</style></head><body>
<div class="print-controls"><button type="button" onclick="window.print()"><strong><?php echo $escape($t('COM_JEM_DESK_PRINT')); ?></strong></button><p><?php echo $escape($t('COM_JEM_DESK_PRINT_HELP')); ?></p></div>
<?php foreach ($displayData['entries'] as $index => $entry) : ?>
<article class="ticket"><div class="ticket-inner">
<h1>JEM · <?php echo $escape($ticket['event']); ?></h1>
<p><strong><?php echo $escape(trim($ticket['date'] . ' ' . substr($ticket['time'] ?? '', 0, 5))); ?></strong></p>
<p><?php echo $escape($ticket['venue']['venue'] ?? ''); ?></p>
<p><?php echo $escape($t('COM_JEM_TK_HOLDER') . ': ' . $ticket['holder']); ?></p>
<?php if ($entry) : ?>
<p><strong><?php echo $escape($entry['room'] . ' / ' . $entry['area']); ?></strong><br><?php echo $escape($entry['zone'] ?? ''); ?></p>
<p><strong><?php echo $escape($t('COM_JEM_SEATING_ROW') . ' ' . $entry['row'] . ' · ' . $t('COM_JEM_SEATING_SEAT') . ' ' . $entry['seat']); ?></strong></p>
<p><?php echo $escape(trim(($entry['ticket_type'] ?? '') . ' ' . ($entry['price'] ?? '') . ' ' . $ticket['currency'])); ?></p>
<?php else : ?><p><?php echo $escape($t('COM_JEM_TK_PLACES') . ': ' . $ticket['places']); ?></p><?php endif; ?>
<p><strong><?php echo $escape($t('COM_JEM_TK_PAYMENT_' . strtoupper($ticket['payment']['state']))); ?></strong></p>
<p class="reference"><?php echo $escape($t('COM_JEM_TK_REFERENCE') . ': ' . $ticket['reference']); ?></p>
<div class="qr"><?php echo $displayData['qrs'][$index]; ?></div>
<?php if ($entry) : ?><p class="reference"><?php echo $escape($t('COM_JEM_TK_TICKET_REFERENCE') . ': ' . $entry['reference']); ?></p><?php endif; ?>
<footer>Powered by JEM</footer>
</div></article>
<?php endforeach; ?>
</body></html>
