<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

final class PdfExportConfiguration
{
    public static object $settings;

    public static function firstWeekDay($params): int
    {
        return 1;
    }

    public static function config(): object
    {
        return self::$settings;
    }
}

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class PdfViewSettingsTest extends TestCase
{
    protected function setUp(): void
    {
        define('JPATH_COMPONENT_SITE', JEM_TEST_ROOT . '/site');
        require_once JPATH_COMPONENT_SITE . '/classes/pdf.class.php';
        class_alias(PdfExportConfiguration::class, 'JemHelper');
        PdfExportConfiguration::$settings = (object) [
            'pdf_include_generated_stamp' => 0,
            'pdf_background_color' => '#fff0c0',
            'pdf_body_font_family' => 'times',
        ];
    }

    public function testTheBackgroundIsPaintedWithoutAHeaderOnEveryPage(): void
    {
        $pdf = JemPdf::createDocument('List');
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);
        $pdf->setCompression(false);
        $pdf->AddPage();
        self::assertSame('times', $pdf->getFontFamily());
        $pdf->writeHTML('<p>Madrid</p><p>Český Αθήνα</p>');
        self::assertSame('times', $pdf->getFontFamily());
        $pdf->AddPage();
        $pdf->writeHTML('<p>Page Two</p>');
        $bytes = $pdf->Output('', 'S');
        self::assertSame(2, substr_count($bytes, '1.000000 0.941176 0.752941 rg'));
        self::assertStringContainsString('/Times-Roman', $bytes);
        self::assertStringContainsString('DejaVuSans', $bytes);
    }

    public function testDefaultInvalidAndIndependentDocumentsRemainWhite(): void
    {
        foreach (['#ffffff', '', 'invalid', '#fff0c0extra'] as $color) {
            PdfExportConfiguration::$settings->pdf_background_color = $color;
            self::assertNull(JemPdf::createDocument()->jemBackground);
        }

        PdfExportConfiguration::$settings->pdf_background_color = '#abcdef';
        $pdf = JemPdf::createDocument('Ticket', 'P', 'A5', 'UTF-8', 'dejavusans');
        self::assertNull($pdf->jemBackground);
        self::assertSame('dejavusans', $pdf->getFontFamily());
    }

    public function testAnnualMonthPlacementHonoursBothGapsAndAlignment(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!is_file($root . '/libraries/vendor/autoload.php')) {
            self::markTestSkipped('Requires JEM_TEST_JOOMLA_ROOT for the annual calendar view.');
        }

        define('JPATH_BASE', JEM_TEST_ROOT);
        define('JPATH_ROOT', JEM_TEST_ROOT);
        require_once $root . '/libraries/vendor/autoload.php';
        spl_autoload_register(static function (string $class) use ($root): void {
            if (str_starts_with($class, 'Joomla\\CMS\\')) {
                $file = $root . '/libraries/src/' . str_replace('\\', '/', substr($class, 11)) . '.php';
                if (is_file($file)) {
                    require_once $file;
                }
            }
        });
        Joomla\CMS\Factory::$language = new Joomla\CMS\Language\Language('en-GB', false);
        Joomla\CMS\HTML\HTMLHelper::register('date', static fn ($value, $format) => date($format, strtotime($value)));
        require_once JPATH_COMPONENT_SITE . '/classes/pdfview.class.php';
        require_once JPATH_COMPONENT_SITE . '/views/annualcalendar/view.raw.php';
        PdfExportConfiguration::$settings->pdf_include_view_text = 0;
        $view = (new ReflectionClass(JemViewAnnualcalendar::class))->newInstanceWithoutConstructor();
        $grid = new ReflectionMethod($view, 'writePdfGrid');
        $params = new Joomla\Registry\Registry();

        // Simulate 30 mm months inside 50 mm cells with a 10 mm gap on each axis.
        self::assertTrue(JemPdf::isAvailable());
        $pdf = $this->createMock(TCPDF::class);
        $pdf->method('getMargins')->willReturn(['left' => 5, 'right' => 5]);
        $pdf->method('getPageWidth')->willReturn(320);
        $pdf->method('getPageHeight')->willReturn(228);
        $pdf->method('getY')->willReturn(30);
        $pdf->method('endTemplate')->willReturn('month');
        $positions = [];
        $pdf->method('printTemplate')->willReturnCallback(static function ($id, $x, $y, $width) use (&$positions): void {
            $positions[] = [$x, $y, $width];
        });
        foreach (['top' => 30, 'middle' => 40, 'bottom' => 50] as $align => $y) {
            $positions = [];
            $grid->invoke($view, $pdf, 'Year', new DateTimeImmutable('2026-01-01'), [], [], $params, 'L', false, 1, 'A4', 10, 10, 'auto', $align);
            self::assertCount(12, $positions);
            self::assertEquals([5, $y, 70], $positions[0]);
            self::assertEquals([85, $y, 70], $positions[1]);
            self::assertEquals([5, $y + 60, 70], $positions[4]);
        }
    }

    public function testEveryFontChoiceIsAvailableAndLegacyNamesFallBack(): void
    {
        $form = simplexml_load_file(JEM_TEST_ROOT . '/admin/models/forms/settings.xml');
        $fonts = array_keys(JemPdf::getBundledFonts());
        self::assertEqualsCanonicalizing(['helvetica', 'courier', 'times', 'dejavusans'], $fonts);
        foreach (['title', 'header', 'body'] as $role) {
            $field = $form->xpath("//field[@name='pdf_{$role}_font_family']")[0];
            self::assertSame('helvetica', (string) $field['default']);
            self::assertEqualsCanonicalizing($fonts, array_map('strval', $field->xpath('option/@value')));
        }

        foreach (['dejavuserif', 'dejavusansmono', 'freesans', 'freeserif', 'freemono'] as $legacy) {
            self::assertSame('dejavusans', JemPdf::resolveFontFamily($legacy));
        }
    }
}
