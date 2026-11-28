<?php

declare(strict_types=1);

use JemProject\Tests\Support\PhpClassContract;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AdminCodeContractsTest extends TestCase
{
    /** @var array<string, array{string, string}> Approved format bridges and their targets. */
    private const CONTROLLER_BRIDGES = [
        'seating.raw.php' => ['seating.php', 'JemControllerSeating'],
        'seatplans.json.php' => ['seatplans.php', 'JemControllerSeatplans'],
        'attendee.json.php' => ['attendee.php', 'JemControllerAttendee'],
        'event.json.php' => ['event.php', 'JemControllerEvent'],
        'tickets.raw.php' => ['tickets.php', 'JemControllerTickets'],
        'ticketsale.raw.php' => ['ticketsale.php', 'JemControllerTicketsale'],
        'imagehandler.json.php' => ['imagehandler.php', 'JemControllerImagehandler'],
        'jedreview.json.php' => ['jedreview.php', 'JemControllerJedreview'],
    ];

    /**
     * @return iterable<string, array{string}>
     */
    public static function adminCodeProvider(): iterable
    {
        yield from self::phpFilesIn(JEM_TEST_ROOT . '/admin/controllers');
        yield from self::phpFilesIn(JEM_TEST_ROOT . '/admin/models');
        yield from self::phpFilesIn(JEM_TEST_ROOT . '/admin/helpers');
    }

    #[DataProvider('adminCodeProvider')]
    public function testAdminCodeFilesBlockDirectAccess(string $path): void
    {
        self::assertMatchesRegularExpression(
            '/defined\s*\(\s*[\'"](?:_JEXEC|JPATH_BASE|JPATH_PLATFORM)[\'"]\s*\)\s*or\s+die\s*;?/i',
            self::read($path),
            self::relativePath($path) . ' should block direct access with a Joomla guard.'
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function adminControllerProvider(): iterable
    {
        foreach (self::rootPhpFilesWithExpectedClass(JEM_TEST_ROOT . '/admin/controllers', 'JemController') as $name => $case) {
            if (!isset(self::CONTROLLER_BRIDGES[basename($case[0])])) {
                yield $name => $case;
            }
        }
    }

    #[DataProvider('adminControllerProvider')]
    public function testAdminControllersKeepExpectedClassName(string $path, string $expectedClass): void
    {
        $this->assertExpectedClassByPrefix($path, $expectedClass);
    }

    /**
     * List approved bridges independently of discovery so missing files still fail.
     *
     * @return iterable<string, array{string, string, string}>
     */
    public static function adminControllerBridgeProvider(): iterable
    {
        foreach (self::CONTROLLER_BRIDGES as $bridge => [$target, $class]) {
            $directory = JEM_TEST_ROOT . '/admin/controllers/';
            yield $bridge => [$directory . $bridge, $directory . $target, $class];
        }
    }

    /**
     * Verify that an approved JSON bridge delegates to the expected controller.
     *
     * @param string $bridge        Bridge file path.
     * @param string $target        Expected implementation path.
     * @param string $expectedClass Controller class required by Joomla.
     * @return void
     */
    #[DataProvider('adminControllerBridgeProvider')]
    public function testAdminControllerBridgesLoadExpectedClass(string $bridge, string $target, string $expectedClass): void
    {
        PhpClassContract::assertBridge($bridge, $target, $expectedClass);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function adminModelProvider(): iterable
    {
        yield from self::rootPhpFilesWithExpectedClass(JEM_TEST_ROOT . '/admin/models', 'JemModel');
    }

    #[DataProvider('adminModelProvider')]
    public function testAdminModelsKeepExpectedClassName(string $path, string $expectedClass): void
    {
        $this->assertExpectedClassByPrefix($path, $expectedClass);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function adminFormFieldProvider(): iterable
    {
        yield from self::phpFilesIn(JEM_TEST_ROOT . '/admin/models/fields');
        yield from self::phpFilesIn(JEM_TEST_ROOT . '/admin/models/links');
    }

    #[DataProvider('adminFormFieldProvider')]
    public function testAdminFormFieldsDefineJFormFieldClass(string $path): void
    {
        // Shared image fields use a backend bridge instead of duplicating a class.
        if (in_array(basename($path), ['imageselectcategory.php', 'imageselectevent.php', 'jemimagefile.php', 'jemimagemetadata.php'], true)) {
            self::assertStringContainsString(
                "JPATH_SITE . '/components/com_jem/models/fields/" . basename($path) . "'",
                self::read($path)
            );
            $path = JEM_TEST_ROOT . '/site/models/fields/' . basename($path);
        }

        self::assertMatchesRegularExpression(
            '/class\s+JFormField[A-Za-z0-9_]+\s+extends\s+[A-Za-z0-9_\\\\]+/',
            self::read($path),
            self::relativePath($path) . ' should define a JFormField class.'
        );
    }

    public function testFrontendMenuGeneratorUsesAliasThatDoesNotCollideWithExistingMainMenuItems(): void
    {
        $code = self::read(JEM_TEST_ROOT . '/admin/controllers/frontendmenu.php');

        self::assertStringContainsString("array('JEM'), 'JEM', 'jem-frontend'", $code);
        self::assertStringContainsString("array('jem')", $code);
        self::assertStringContainsString('array_merge(array($alias), $legacyAliases)', $code);
        self::assertStringContainsString("->where(\$db->quoteName('alias') . ' IN ('", $code);
    }

    public function testFrontendMenuGeneratorIncludesMapViews(): void
    {
        $code = self::read(JEM_TEST_ROOT . '/admin/controllers/frontendmenu.php');

        self::assertStringContainsString("'Events Map', 'events-map', 'index.php?option=com_jem&view=eventsmap', \$groups['events']", $code);
        self::assertStringContainsString("'Venues Map', 'venues-map', 'index.php?option=com_jem&view=venuesmap', \$groups['venues']", $code);
    }

    public function testFrontendMenuGeneratorDoesNotCreateSampleCategoryLinksToRootCategory(): void
    {
        $code = self::read(JEM_TEST_ROOT . '/admin/controllers/frontendmenu.php');

        self::assertStringContainsString('$category = $this->getRandomCategoryRecord();', $code);
        self::assertStringContainsString('protected function getRandomCategoryRecord()', $code);
        self::assertStringContainsString("->from(\$db->quoteName('#__jem_categories'))", $code);
        self::assertStringContainsString("->where(\$db->quoteName('id') . ' > 1')", $code);
        self::assertStringContainsString("->where(\$db->quoteName('alias') . ' <> ' . \$db->quote('root'))", $code);
        self::assertStringContainsString("->where(\$db->quoteName('catname') . ' <> ' . \$db->quote('root'))", $code);
        self::assertStringContainsString("'Sample Event', 'event', 'index.php?option=com_jem&view=event&id='", $code);
        self::assertStringContainsString("'Sample Venue', 'venue', 'index.php?option=com_jem&view=venue&id='", $code);
        self::assertStringContainsString("'Sample Category', 'category', 'index.php?option=com_jem&view=category&id='", $code);
        self::assertStringContainsString("\$this->keepExistingGeneratedMenuItems(\$menutype, array('category', 'sample-category-calendar', 'category-calendar'));", $code);
        self::assertStringNotContainsString('renameLegacyMenuAlias', $code);
        self::assertStringContainsString("'index.php?option=com_jem&view=category&layout=calendar&id=' . \$this->slug(\$category)", $code);
    }

    public function testFrontendMenuGeneratorIncludesAllStandaloneFrontendViews(): void
    {
        $code = self::read(JEM_TEST_ROOT . '/admin/controllers/frontendmenu.php');

        self::assertStringContainsString("'Day Timeline', 'day-timeline', 'index.php?option=com_jem&view=day&layout=timeline&id=0', \$groups['calendars']", $code);
        self::assertStringContainsString("'Venues', 'venues-overview', 'index.php?option=com_jem&view=venues', \$groups['venues']", $code);
        self::assertStringContainsString("'My Timeline', 'my-timeline', 'index.php?option=com_jem&view=mytimeline', \$groups['user']", $code);
        self::assertStringContainsString("'My Attendances Timeline', 'my-attendances-timeline', 'index.php?option=com_jem&view=myattendances&layout=timeline', \$groups['user']", $code);
        self::assertStringContainsString("'Submit Category', 'submit-category', 'index.php?option=com_jem&view=editcategory', \$groups['categories']", $code);
    }

    public function testFrontendMenuGeneratorAddsVenueCalendarLastWithSelectorEnabled(): void
    {
        $code = self::read(JEM_TEST_ROOT . '/admin/controllers/frontendmenu.php');

        self::assertStringContainsString("'Venue Calendar',", $code);
        self::assertStringContainsString("'venue-calendar',", $code);
        self::assertStringContainsString("'index.php?option=com_jem&view=venue&layout=calendar&id=' . \$this->slug(\$venue)", $code);
        self::assertStringContainsString("array('show_venue_selector' => '1')", $code);
        self::assertStringContainsString('// Keep the Venue view (with Venue Calendar) last in the Calendars group.', $code);
        self::assertStringContainsString('$items[] = $venueCalendarItem;', $code);
        self::assertStringContainsString("if (\$item[2] === 'venue-calendar')", $code);
        self::assertStringContainsString("\$this->moveMenuItemToLastChild(\$parentId === \$groups['calendars'] ? \$menuItemId : \$parentId, \$groups['calendars']);", $code);
        self::assertStringContainsString('protected function moveMenuItemToLastChild($id, $parentId)', $code);

        self::assertGreaterThan(
            strpos($code, "'Category Calendar', 'category-calendar'"),
            strpos($code, '$items[] = $venueCalendarItem;')
        );
    }

    public function testFrontendMenuGeneratorUsesTheDefaultSiteLanguageWithEnglishFallback(): void
    {
        $code = self::read(JEM_TEST_ROOT . '/admin/controllers/frontendmenu.php');

        self::assertStringContainsString("ComponentHelper::getParams('com_languages')->get('site', 'en-GB')", $code);
        self::assertStringContainsString("Factory::getContainer()->get(LanguageFactoryInterface::class)", $code);
        self::assertStringContainsString("->load('com_jem.sys', JPATH_ADMINISTRATOR, \$siteTag, true, false)", $code);
        self::assertStringContainsString("->load('com_jem.sys', JPATH_ADMINISTRATOR, 'en-GB', true, false)", $code);
        self::assertStringContainsString("if (\$hasSystemPack || \$hasComponentPack)", $code);
    }

    public function testFrontendMenuGeneratorPreservesCustomExistingTitles(): void
    {
        $code = self::read(JEM_TEST_ROOT . '/admin/controllers/frontendmenu.php');

        self::assertStringContainsString('(string) $table->title === (string) $defaultTitle', $code);
        self::assertStringContainsString("\$data['title'] = \$title;", $code);
        self::assertStringNotContainsString("'language'     => \$siteTag", $code);
        self::assertStringContainsString("'language'     => '*'", $code);
    }

    public function testFrontendMenuGeneratorPrimaryTitleKeysExistInEnglish(): void
    {
        $code = self::read(JEM_TEST_ROOT . '/admin/controllers/frontendmenu.php');
        $language = self::read(JEM_TEST_ROOT . '/admin/language/en-GB/com_jem.sys.ini');

        preg_match_all("/array\\('(COM_JEM_FRONTEND_MENU_[A-Z_]+)'/", $code, $matches);
        $keys = array_values(array_unique($matches[1] ?? array()));

        self::assertNotEmpty($keys);
        foreach ($keys as $key) {
            self::assertMatchesRegularExpression('/^' . preg_quote($key, '/') . '=/m', $language, $key);
        }
    }

    public function testFrontendMenuGeneratorRepairsExistingGeneratedAliasesAcrossTheMenuType(): void
    {
        $code = self::read(JEM_TEST_ROOT . '/admin/controllers/frontendmenu.php');

        self::assertStringContainsString('$existing = (int) $db->loadResult();', $code);
        self::assertMatchesRegularExpression(
            '/if\s*\(\$existing\)\s*\{\s*return\s+\$existing;\s*\}/',
            $code
        );
        self::assertMatchesRegularExpression(
            '/->where\(\$db->quoteName\(\'menutype\'\).*?->where\(\$db->quoteName\(\'alias\'\).*?->where\(\$db->quoteName\(\'client_id\'\).*?\$db->setQuery\(\$query,\s*0,\s*1\);/s',
            $code
        );
    }

    public function testDeletePathsForCategoriesVenuesAndTypesAvoidLegacyInputFilterNamespace(): void
    {
        foreach (array(
            'admin/controllers/categories.php',
            'admin/models/category.php',
            'admin/tables/category.php',
            'admin/controllers/venues.php',
            'admin/models/venue.php',
            'admin/tables/venue.php',
            'admin/controllers/types.php',
            'admin/models/type.php',
            'admin/tables/jem_types.php',
        ) as $relativePath) {
            $code = self::read(JEM_TEST_ROOT . '/' . $relativePath);

            self::assertStringNotContainsString(
                'use Joomla\Filter\InputFilter;',
                $code,
                $relativePath . ' must not use the Joomla 6-incompatible InputFilter namespace.'
            );
            self::assertStringNotContainsString(
                'Joomla\Filter\InputFilter::getInstance',
                $code,
                $relativePath . ' must not call the Joomla 6-incompatible InputFilter factory.'
            );
        }
    }

    public function testEventsToolbarShowsStateActionsForDedicatedEventStatePermission(): void
    {
        $code = self::read(JEM_TEST_ROOT . '/admin/views/events/view.html.php');

        self::assertStringContainsString("\$canChangeState = JemHelperBackend::canManageAnyEvent('edit.state');", $code);
        self::assertStringContainsString("\$toolbar = Toolbar::getInstance('toolbar');", $code);
        self::assertStringContainsString("\$dropdown = \$toolbar->dropdownButton('status-group')", $code);
        self::assertStringContainsString("\$childBar->publish('events.publish')->listCheck(true);", $code);
        self::assertStringContainsString("\$childBar->checkin('events.checkin')->listCheck(true);", $code);
        self::assertStringContainsString("\$childBar->trash('events.trash')->listCheck(true);", $code);
    }

    public function testEventsTableShowsSortableHitsColumn(): void
    {
        $code = self::read(JEM_TEST_ROOT . '/admin/views/events/tmpl/default.php');

        self::assertStringContainsString(
            "HTMLHelper::_('searchtools.sort', 'COM_JEM_HITS', 'a.hits', \$listDirn, \$listOrder)",
            $code
        );
        self::assertStringContainsString('<?php echo (int) $row->hits; ?>', $code);
        self::assertStringContainsString(
            "HTMLHelper::_('searchtools.sort', 'COM_JEM_LAST_VISIT', 'a.last_visit', \$listDirn, \$listOrder)",
            $code
        );
        self::assertStringContainsString('$row->last_visit', $code);
    }

    public function testCopiedEventsPreserveTheirTitleAndAliasWhileVenueCopiesRemainUnique(): void
    {
        $helper = self::read(JEM_TEST_ROOT . '/admin/models/admin.php');
        $event = self::read(JEM_TEST_ROOT . '/admin/models/event.php');
        $venue = self::read(JEM_TEST_ROOT . '/admin/models/venue.php');

        self::assertStringContainsString(
            "protected function generateCopyTitleAndAlias(\$title, \$alias, \$titleField = 'title')",
            $helper
        );
        self::assertStringNotContainsString('generateCopyTitleAndAlias(', $event);
        self::assertStringContainsString('Keep the title and alias; the new record ID distinguishes the copy.', $event);
        self::assertMatchesRegularExpression(
            '/generateCopyTitleAndAlias\(\s*\$data\[\'venue\'\].*?\'venue\'\s*\)/s',
            $venue
        );
    }

    /**
     * @return iterable<string, array{string}>
     */
    private static function phpFilesIn(string $directory): iterable
    {
        if (!is_dir($directory)) {
            return;
        }

        $files = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS)
        );

        foreach ($files as $file) {
            if ($file->isFile() && strtolower($file->getExtension()) === 'php') {
                yield self::relativePath($file->getPathname()) => array($file->getPathname());
            }
        }
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    private static function rootPhpFilesWithExpectedClass(string $directory, string $prefix): iterable
    {
        foreach (new DirectoryIterator($directory) as $file) {
            if (!$file->isFile() || strtolower($file->getExtension()) !== 'php') {
                continue;
            }

            $expectedClass = $prefix . self::classSuffixFromFilename($file->getBasename('.php'));
            yield self::relativePath($file->getPathname()) => array($file->getPathname(), $expectedClass);
        }
    }

    private static function classSuffixFromFilename(string $filename): string
    {
        return implode('', array_map('ucfirst', preg_split('/[^A-Za-z0-9]+/', strtolower($filename)) ?: array()));
    }

    private static function read(string $path): string
    {
        self::assertFileExists($path);

        return (string) file_get_contents($path);
    }

    private static function relativePath(string $path): string
    {
        return str_replace('\\', '/', substr($path, strlen(JEM_TEST_ROOT) + 1));
    }

    /**
     * Validate the expected class without assuming it is the first declaration.
     *
     * @param string $path          PHP implementation path.
     * @param string $expectedClass Class name derived from the file and prefix.
     * @return void
     */
    private function assertExpectedClassByPrefix(string $path, string $expectedClass): void
    {
        PhpClassContract::assertClass($path, $expectedClass);
    }

}
