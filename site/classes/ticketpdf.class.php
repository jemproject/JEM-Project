<?php
/** @package JEM @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL */
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Language;
use Joomla\CMS\Layout\FileLayout;

require_once __DIR__ . '/pdf.class.php';
require_once __DIR__ . '/registrationidentity.class.php';

/** Private documents. Layouts control presentation; the ticket service controls identity and validity. */
final class JemTicketPdf
{
    /** @param array $ticket Authorised snapshot. @param string $languageTag Recipient language. @return string Admission PDF bytes. */
    public static function render(array $ticket, string $languageTag = ''): string
    {
        return self::document($ticket, $languageTag, 'admission');
    }

    /** @param array $ticket Authorised snapshot. @param string $languageTag Recipient language. @return string Reservation summary, never an invoice. */
    public static function renderOrder(array $ticket, string $languageTag = ''): string
    {
        return self::document($ticket, $languageTag, 'order');
    }

    /** @param array $ticket Authorised snapshot. @param string $languageTag Recipient language. @return array Two private mail attachment snapshots. */
    public static function attachments(array $ticket, string $languageTag = ''): array
    {
        $attachments = [];
        foreach (['order', 'admission'] as $kind) {
            $bytes = self::document($ticket, $languageTag, $kind);
            $attachments[] = ['name' => $kind . '-' . $ticket['reference'] . '.pdf', 'mime' => 'application/pdf',
                'sha256' => hash('sha256', $bytes), 'content_base64' => base64_encode($bytes)];
        }
        return $attachments;
    }

    /**
     * Render separate, overrideable layouts with authoritative data and QR payloads.
     * @param array $ticket Authorised current document data.
     * @param string $languageTag Resolved recipient language.
     * @param string $kind Internal order/admission discriminator, never a request path.
     * @return string Complete private PDF bytes.
     */
    private static function document(array $ticket, string $languageTag, string $kind): string
    {
        $languageTag = $languageTag ?: Factory::getApplication()->getLanguage()->getTag();
        $language = new Language($languageTag);
        $language->load('com_jem', JPATH_SITE, 'en-GB', true);
        if ($languageTag !== 'en-GB') {
            $language->load('com_jem', JPATH_SITE, $languageTag, true);
        }
        $t = static fn (string $key): string => $language->_($key);
        $title = $t($kind === 'order' ? 'COM_JEM_TK_ORDER_DOCUMENT' : 'COM_JEM_TK_ADMISSION_DOCUMENT');
        $pdf = JemPdf::createDocument($title, 'P', $kind === 'order' ? 'A4' : 'A5', 'UTF-8', 'dejavusans');
        if (!$pdf) {
            throw new RuntimeException('COM_JEM_TK_PDF_UNAVAILABLE');
        }
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);
        $pdf->jemShowFooter = true;
        $pdf->jemFooterPowered = 'Powered by JEM';
        $pdf->jemFooterStamp = $title;
        $pdf->SetMargins(12, 12, 12);
        $pdf->SetAutoPageBreak(true, 17);
        $pdf->SetTextColor(25, 43, 62);
        $pdf->SetFont('dejavusans', '', 9);
        $entries = $kind === 'admission' && ($ticket['qr_mode'] ?? '') === 'seats' && !empty($ticket['seats'])
            ? $ticket['seats'] : [null];
        $image = self::eventImage($ticket['image'] ?? []);
        foreach ($entries as $index => $entry) {
            $pdf->AddPage();
            $layout = new FileLayout('tickets.' . $kind . '.default', null, ['component' => 'none', 'client' => 'site']);
            $layout->setIncludePaths(self::layoutPaths($languageTag));
            $html = $layout->render(['ticket' => $ticket, 'entry' => $entry, 'number' => $index + 1,
                'count' => count($entries), 'translate' => $t, 'image' => $image, 'pdf' => $pdf]);
            $pdf->writeHTML($html, true, false, true, false, '');
            if ($kind === 'admission') {
                $reference = $entry['reference'] ?? $ticket['reference'];
                if (!JemRegistrationIdentity::isRegistrationReference($reference)) {
                    throw new RuntimeException('COM_JEM_TK_INVALID_QR');
                }
                $y = max(112, $pdf->GetY() + 2);
                if ($y > 124) {
                    $pdf->AddPage();
                    $y = 20;
                }
                $pdf->write2DBarcode($reference, 'QRCODE,M', 51, $y, 46, 46,
                    ['border' => 0, 'padding' => 3, 'fgcolor' => [0, 0, 0], 'bgcolor' => [255, 255, 255]], 'N');
                $pdf->SetY($y + 48);
                $pdf->SetFont('dejavusans', '', 9);
                $pdf->MultiCell(0, 5, $t($entry ? 'COM_JEM_TK_TICKET_REFERENCE' : 'COM_JEM_TK_REFERENCE') . ': ' . $reference, 0, 'C');
                $pdf->SetFont('dejavusans', '', 7.5);
                $pdf->MultiCell(0, 4, $t($entry ? 'COM_JEM_TK_PDF_TICKET_NOTICE' : 'COM_JEM_TK_PDF_NOTICE'), 0, 'L');
            }
        }
        return $pdf->Output($kind . '.pdf', 'S');
    }

    /**
     * Render a private, overrideable print document for standard or thermal paper.
     * @param array $ticket Authorised current ticket snapshot. @param string $paper A4, A5, 58 or 80 mm.
     * @return string Complete HTML; the browser still asks the operator to choose a printer.
     */
    public static function printDocument(array $ticket, string $paper): string
    {
        if (!in_array($paper, ['A4', 'A5', '58', '80'], true)) {
            throw new InvalidArgumentException('COM_JEM_DESK_PAPER');
        }
        require_once __DIR__ . '/tcpdf/tcpdf_barcodes_2d.php';
        $tag = Factory::getApplication()->getLanguage()->getTag();
        $language = new Language($tag);
        $language->load('com_jem', JPATH_SITE, 'en-GB', true);
        if ($tag !== 'en-GB') {
            $language->load('com_jem', JPATH_SITE, $tag, true);
        }
        $entries = ($ticket['qr_mode'] ?? '') === 'seats' && !empty($ticket['seats']) ? $ticket['seats'] : [null];
        $qrs = [];
        foreach ($entries as $entry) {
            $reference = $entry['reference'] ?? $ticket['reference'];
            if (!JemRegistrationIdentity::isRegistrationReference($reference)) {
                throw new DomainException('COM_JEM_TK_INVALID_QR');
            }
            $svg = (new TCPDF2DBarcode($reference, 'QRCODE,M'))->getBarcodeSVGcode(4, 4, 'black');
            $qrs[] = substr($svg, strpos($svg, '<svg'));
        }
        $layout = new FileLayout('tickets.admission.print', null, ['component' => 'none', 'client' => 'site']);
        $layout->setIncludePaths(self::layoutPaths($tag));
        return $layout->render(['ticket' => $ticket, 'entries' => $entries, 'qrs' => $qrs,
            'paper' => $paper, 'language' => $tag, 'translate' => static fn ($key) => $language->_($key)]);
    }

    /**
     * Use the active site template, or the recipient-language default when rendering from BE/task mail.
     * @param string $languageTag Recipient language. @return array Trusted local override search paths.
     */
    private static function layoutPaths(string $languageTag): array
    {
        $app = Factory::getApplication();
        $paths = [];
        $template = null;
        if (method_exists($app, 'isClient')) {
            if ($app->isClient('site')) {
                $template = $app->getTemplate(true);
            } else {
                $db = Factory::getContainer()->get('DatabaseDriver');
                $template = $db->setQuery('SELECT template FROM #__template_styles WHERE client_id=0 AND home IN ('
                    . $db->quote($languageTag) . ',' . $db->quote('1') . ') ORDER BY home=' . $db->quote($languageTag) . ' DESC')->loadObject();
            }
        }
        if ($template && preg_match('/^[a-zA-Z0-9_-]+$/D', $template->template)) {
            $paths[] = JPATH_SITE . '/templates/' . $template->template . '/html/layouts/com_jem';
            if (!empty($template->parent) && preg_match('/^[a-zA-Z0-9_-]+$/D', $template->parent)) {
                $paths[] = JPATH_SITE . '/templates/' . $template->parent . '/html/layouts/com_jem';
            }
        }
        $paths[] = dirname(__DIR__) . '/layouts';
        return $paths;
    }

    /**
     * Prepare a small JPEG from a bounded local JEM event image; never fetch remote PDF images.
     * @param array $image Stored relative image folder/name. @return string JPEG bytes or an empty decorative fallback.
     */
    private static function eventImage(array $image): string
    {
        if (empty($image['name']) || !function_exists('imagecreatefromstring')) {
            return '';
        }
        $base = realpath(JPATH_SITE . '/images/jem/events');
        $path = realpath(JPATH_SITE . '/images/jem/events/' . ($image['path'] ?? '') . '/' . $image['name']);
        if (!$base || !$path || !str_starts_with(str_replace('\\', '/', $path), str_replace('\\', '/', $base) . '/')
            || !is_file($path) || filesize($path) > 8000000) {
            return '';
        }
        $size = @getimagesize($path);
        if (!$size || $size[0] * $size[1] > 16000000 || !in_array($size[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) {
            return '';
        }
        $source = @imagecreatefromstring(file_get_contents($path));
        if (!$source) {
            return '';
        }
        $width = min(700, $size[0]);
        $height = max(1, (int) round($size[1] * $width / $size[0]));
        $thumb = imagecreatetruecolor($width, $height);
        imagefill($thumb, 0, 0, imagecolorallocate($thumb, 255, 255, 255));
        imagecopyresampled($thumb, $source, 0, 0, 0, 0, $width, $height, $size[0], $size[1]);
        ob_start();
        imagejpeg($thumb, null, 82);
        $bytes = (string) ob_get_clean();
        imagedestroy($thumb);
        imagedestroy($source);
        return $bytes;
    }
}
