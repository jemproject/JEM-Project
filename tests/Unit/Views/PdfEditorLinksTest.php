<?php

declare(strict_types=1);

namespace JemProject\Tests\Unit\Views;

use ErrorException;
use Joomla\CMS\Uri\Uri;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

final class PdfEditorLinksTest extends TestCase
{
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testEditorLinksAndImagesAreNormalisedWithoutWarnings(): void
    {
        class_alias(PdfEditorUri::class, Uri::class);
        require_once JEM_TEST_ROOT . '/site/classes/pdfview.class.php';

        $normalise = new ReflectionMethod(\JemPdfView::class, 'normaliseEditorHtmlForPdf');
        $cases = [
            '<a href="tel:+31201234567">Call</a>',
            '<a href="TEL:+123">Call</a>',
            '<a href="mailto:info@example.org">Email</a>',
            '<a href="#top">Top</a>',
            '<a href="https://example.org/a?x=1&amp;y=2">Web</a>',
            '<a href="//example.org/info">Info</a>',
            '<a href="">Empty</a>',
            '<img src="data:image/png;base64,AA==">',
        ];

        // HTTPS links could look correct even when preg_match() failed.
        set_error_handler(static function (int $level, string $message): never {
            throw new ErrorException($message, 0, $level);
        }, E_WARNING);

        try {
            foreach ($cases as $html) {
                self::assertSame($html, $normalise->invoke(null, $html), $html);
            }

            self::assertSame(
                '<img src="https://example.test/joomla/images/logo.png">',
                $normalise->invoke(null, '<img src="images/logo.png">')
            );
        } finally {
            restore_error_handler();
        }
    }
}

final class PdfEditorUri
{
    public static function root(): string
    {
        return 'https://example.test/joomla/';
    }
}
