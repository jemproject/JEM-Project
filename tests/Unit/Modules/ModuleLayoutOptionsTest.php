<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Exercise shipped module layouts with controlled presentation data and Joomla services. */
final class ModuleLayoutOptionsTest extends TestCase
{
    /**
     * Verify article visibility, presentation mode and optional title in every Basic layout.
     *
     * @param string $layout Shipped Basic layout.
     * @return void
     */
    #[DataProvider('basicLayouts')]
    public function testMoreInformation(string $layout): void
    {
        foreach (['0' => '', '1' => 'link', '2' => 'button', 'link' => 'link', 'button' => 'button'] as $value => $mode) {
            foreach ([0, 1] as $title) {
                $dom = $this->render('mod_jem', $layout, [
                    'show_more_information' => $value, 'show_more_information_title' => $title,
                ]);
                $links = $dom->query('//a[@href="/article"]');
                self::assertSame($mode === '' ? 0 : 1, $links->length);
                if ($mode !== '') {
                    self::assertSame($mode === 'button', str_contains($links->item(0)->getAttribute('class'), 'btn'));
                    self::assertSame((bool) $title, str_contains($links->item(0)->textContent, 'Test article'));
                    if ($layout === 'acymailing' && $mode === 'button') {
                        self::assertStringContainsString('border:', $links->item(0)->getAttribute('style'));
                    }
                }
            }
        }

        $dom = $this->render('mod_jem', $layout, ['_item' => ['articlelink' => '', 'articletitle' => 'Private article']]);
        self::assertSame(0, $dom->query('//a[contains(@class,"more-information")]')->length);
        self::assertStringNotContainsString('Private article', $dom->document->textContent);
        $dom = $this->render('mod_jem', $layout, ['_item' => ['articletitle' => '']]);
        self::assertSame('MOD_JEM_MORE_INFORMATION', trim($dom->query('//a[@href="/article"]')->item(0)->textContent));
    }

    /** @return iterable<string, array{string}> All Basic layouts. */
    public static function basicLayouts(): iterable
    {
        foreach (['default', 'responsive', 'table', 'table-style', 'table-advanced', 'acymailing'] as $layout) {
            yield $layout => [$layout];
        }
    }

    /**
     * Match all advanced-table headers to their cells, including hidden and missing data.
     *
     * @param int $order Configured order of title, dates and venue.
     * @param array $groups Expected visible groups before optional columns.
     * @return void
     */
    #[DataProvider('orders')]
    public function testAdvancedTableOrder(int $order, array $groups): void
    {
        foreach ([0, 1] as $title) {
            foreach ([0, 1] as $venue) {
                foreach ([0, 1] as $category) {
                    $expected = [];
                    $cells = [];
                    foreach ($groups as $group) {
                        if ($group === 'title' && $title) {
                            $expected[] = 'COM_JEM_EVENT';
                            $cells[] = 'Test event';
                        } elseif ($group === 'venue' && $venue) {
                            $expected[] = 'COM_JEM_VENUE';
                            $cells[] = 'Test venue';
                        } elseif ($group === 'date') {
                            array_push($expected, 'COM_JEM_STARTDATE', 'COM_JEM_STARTTIME', 'COM_JEM_ENDDATE', 'COM_JEM_ENDTIME');
                            array_push($cells, '2026-12-01', '19:00', '2026-12-02', '21:00');
                        }
                    }
                    if ($category) {
                        $expected[] = 'COM_JEM_CATEGORY';
                        $cells[] = 'Test category';
                    }
                    $expected[] = 'COM_JEM_LINK';
                    $cells[] = '1 December 2026 19:00 - 21:00';
                    $dom = $this->render('mod_jem', 'table-advanced', [
                        'display_order' => $order, 'showtitle' => $title, 'showvenue' => $venue,
                        'showcategory' => $category, 'show_more_information' => 0,
                        '_items' => [[], ['eventid' => 43, 'venue' => '', 'venueurl' => '']],
                    ]);
                    self::assertSame($expected, $this->texts($dom, '//thead/tr/th'));
                    self::assertSame($cells, $this->texts($dom, '//tbody/tr[1]/td'));
                    self::assertSame(count($expected), $dom->query('//tbody/tr[2]/td')->length);
                }
            }
        }
    }

    /** @return iterable<string, array{int, array}> Documented display orders and the fallback. */
    public static function orders(): iterable
    {
        foreach ([['title', 'date', 'venue'], ['title', 'venue', 'date'], ['venue', 'title', 'date'],
            ['venue', 'date', 'title'], ['date', 'title', 'venue'], ['date', 'venue', 'title']] as $order => $groups) {
            yield (string) $order => [$order, $groups];
        }
        yield 'invalid' => [99, ['title', 'date', 'venue']];
    }

    /**
     * Render multiple module instances and keep action identifiers distinct.
     *
     * @param string $layout Shipped Basic layout.
     * @return void
     */
    #[DataProvider('basicLayouts')]
    public function testMultipleInstancesAndEscapedArticleLinks(string $layout): void
    {
        $dom = $this->render('mod_jem', $layout, [
            '_module_ids' => [123, 124],
            '_item' => ['articlelink' => '/article?a=1&b="quoted"', 'articletitle' => '&lt;script&gt;Title&lt;/script&gt;'],
        ]);
        $links = $dom->query('//a[contains(@class,"more-information-link")]');
        self::assertSame(2, $links->length);
        self::assertNotSame($links->item(0)->getAttribute('id'), $links->item(1)->getAttribute('id'));
        foreach ($links as $link) {
            self::assertSame('/article?a=1&b="quoted"', $link->getAttribute('href'));
            self::assertStringContainsString('<script>Title</script>', $link->textContent);
        }
        self::assertSame(0, $dom->query('//script')->length);
    }

    /**
     * Keep both featured row styling and icons conditional on the module option.
     *
     * @param string $suffix Responsive variant, including a hidden title.
     * @return void
     */
    #[DataProvider('wideVariants')]
    public function testWideHighlight(string $suffix): void
    {
        foreach ([0, 1] as $link) {
            foreach ([0, 1] as $enabled) {
                foreach ([0, 1] as $featured) {
                    $dom = $this->render('mod_jem_wide', 'responsive', [
                        'moduleclass_sfx' => $suffix, 'highlight_featured' => $enabled,
                        'linkevent' => $link, '_item' => ['featured' => $featured],
                    ]);
                    $expected = $enabled && $featured ? 1 : 0;
                    self::assertSame($expected, $dom->query('//li[contains(concat(" ",normalize-space(@class)," ")," jem-featured ")]')->length);
                    self::assertSame($expected, $dom->query('//i[contains(@class,"jem-featured-icon")]')->length);
                }
            }
        }
    }

    /** @return iterable<array{string}> Wide responsive branches. */
    public static function wideVariants(): iterable
    {
        yield [''];
        yield ['jem-tablestyle'];
        yield ['jem-tablestyle jem-notitle'];
    }

    /**
     * Render type names only when enabled, using the helper-provided link if present.
     *
     * @param string $layout Banner layout.
     * @return void
     */
    #[DataProvider('bannerLayouts')]
    public function testBannerType(string $layout): void
    {
        foreach ([0, 1] as $show) {
            foreach ([0, 1] as $link) {
                $dom = $this->render('mod_jem_banner', $layout, ['showtype' => $show, 'linktype' => $link]);
                self::assertSame((bool) $show, str_contains($dom->document->textContent, 'Test type'));
                self::assertSame($show && $link ? 1 : 0, $dom->query('//a[@href="/type"]')->length);
            }
        }
        $dom = $this->render('mod_jem_banner', $layout, ['_item' => ['typename' => '']]);
        self::assertSame(0, $dom->query('//a[@href="/type"]')->length);
    }

    /** @return iterable<array{string}> All shipped Banner layouts. */
    public static function bannerLayouts(): iterable
    {
        foreach (['default', 'responsive', 'cards', 'table-advanced', 'cards-places'] as $layout) {
            yield [$layout];
        }
    }

    /** @return void Check independent Cards places controls without losing availability. */
    public function testCardsPlacesContentAndLinks(): void
    {
        foreach ([0, 1] as $enabled) {
            $dom = $this->render('mod_jem_banner', 'cards-places', [
                'showflyer' => $enabled, 'showdesc' => $enabled, 'linkvenue' => $enabled,
                'show_more_information' => $enabled, 'readmore' => $enabled,
            ]);
            self::assertSame($enabled, $dom->query('//img')->length);
            self::assertSame((bool) $enabled, str_contains($dom->document->textContent, 'Test description'));
            self::assertSame($enabled, $dom->query('//a[@href="/venue"]')->length);
            self::assertSame($enabled, $dom->query('//a[@href="/article"]')->length);
            self::assertSame($enabled, $dom->query('//a[contains(@class,"jem-readmore-link")]')->length);
            self::assertSame('70', trim($dom->query('//div[@class="jem-banner-card-places-count"]/strong')->item(0)->textContent));
        }
        foreach ([1, 2] as $mode) {
            $dom = $this->render('mod_jem_banner', 'cards-places', [
                'showdesc' => 0, 'show_more_information' => $mode, 'readmore' => $mode,
                'show_more_information_title' => 0,
            ]);
            foreach (['jem-readmore-link', 'jem-more-information-link'] as $class) {
                $link = $dom->query('//a[contains(@class,"' . $class . '")]')->item(0);
                self::assertNotNull($link);
                self::assertSame($mode === 2, str_contains($link->getAttribute('class'), 'btn'));
            }
            self::assertStringNotContainsString('Test article', $dom->document->textContent);
        }
        $dom = $this->render('mod_jem_banner', 'cards-places', [
            '_item' => ['articlelink' => '', 'venuelink' => '', 'typelink' => '', 'link' => ''],
        ]);
        self::assertSame(0, $dom->query('//a[@href="/venue" or @href="/type" or @href="/article" or @href=""]')->length);
        self::assertSame(0, $dom->query('//a[contains(@class,"jem-readmore-link")]')->length);
        self::assertStringContainsString('Test venue', $dom->document->textContent);
        self::assertStringContainsString('Test type', $dom->document->textContent);
    }

    /** @return void Hiding the calendar sheet retains a complete textual date. */
    public function testCardsCalendarSheet(): void
    {
        foreach ([0, 1] as $enabled) {
            $dom = $this->render('mod_jem_banner', 'cards', ['showcalendar' => $enabled]);
            self::assertSame($enabled, $dom->query('//div[@class="date-box"]')->length);
            self::assertStringContainsString($enabled ? 'Tuesday' : '1 December 2026', $dom->document->textContent);
            self::assertStringContainsString('19:00 - 21:00', $dom->document->textContent);
        }
    }

    /**
     * Empty result sets render without attempting to read event or article properties.
     *
     * @param string $layout Basic layout.
     * @return void
     */
    #[DataProvider('basicLayouts')]
    public function testEmptyList(string $layout): void
    {
        $dom = $this->render('mod_jem', $layout, ['_items' => []]);
        self::assertStringContainsString('MOD_JEM_NO_EVENTS', $dom->document->textContent);
        self::assertSame(0, $dom->query('//a')->length);
    }

    /** @return void Explain the intentional calendar-sheet exception in bundled English. */
    public function testCardsPlacesHelp(): void
    {
        $ini = parse_ini_file(JEM_TEST_ROOT . '/modules/mod_jem_banner/language/en-GB/mod_jem_banner.ini');
        foreach (['SHOWCALENDAR_DESC', 'COLOR_DESC', 'FALLBACK_COLOR_DESC'] as $key) {
            self::assertStringContainsString('Not used by the Cards places layout', $ini['MOD_JEM_BANNER_' . $key]);
        }
    }

    /**
     * Execute a real template in an isolated PHP process and parse its HTML.
     *
     * @param string $module Module directory name.
     * @param string $layout Layout filename without extension.
     * @param array $options Parameters and prepared-data overrides.
     * @return DOMXPath Rendered document query object.
     */
    private function render(string $module, string $layout, array $options): DOMXPath
    {
        $process = proc_open([
            PHP_BINARY, JEM_TEST_ROOT . '/tests/Support/module_layout_options_probe.php',
            JEM_TEST_ROOT, $module, $layout, json_encode($options, JSON_THROW_ON_ERROR),
        ], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        $output = stream_get_contents($pipes[1]);
        $errors = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), $errors . substr($output, 0, 500));
        $result = json_decode($output, true, 512, JSON_THROW_ON_ERROR);
        self::assertArrayNotHasKey('error', $result);
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        try {
            $document->loadHTML('<meta charset="UTF-8">' . $result['html']);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        return new DOMXPath($document);
    }

    /**
     * Read normalized text from cells or headers for semantic ordering assertions.
     *
     * @param DOMXPath $dom Rendered module document.
     * @param string $expression XPath selecting the ordered cells.
     * @return array<string> Cell contents in document order.
     */
    private function texts(DOMXPath $dom, string $expression): array
    {
        $values = [];
        foreach ($dom->query($expression) as $node) {
            $values[] = trim(preg_replace('/\s+/', ' ', $node->textContent));
        }
        return $values;
    }
}
