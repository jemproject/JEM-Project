<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class Joomla6CompatibilityTest extends TestCase
{
    public function testPackageManifestTargetsJoomla5InstallerSchema(): void
    {
        $manifest = simplexml_load_file(JEM_TEST_ROOT . '/package/pkg_jem.xml');

        self::assertNotFalse($manifest);
        self::assertSame('5.0', (string) $manifest['version']);
    }

    public function testSharedUpdateFeedContainsPublishedReleaseLines(): void
    {
        $updates = simplexml_load_file(JEM_TEST_ROOT . '/updatecheck/update_pkg_jem.xml');

        self::assertNotFalse($updates);
        self::assertSame('1.0', (string) $updates['version']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}$/', (string) $updates['published']);

        $expected = array(
            '2.3.6' => array(
                'platform' => '^(2\.5|3\.(?:[2-9]|10))$',
                'changelog' => 'https://www.joomlaeventmanager.net/project/changelog-jem#jem2-tab',
                'note_link' => '[JEM 2.x changelog](https://www.joomlaeventmanager.net/project/changelog-jem#jem2-tab)',
            ),
            '4.5.0' => array(
                'platform' => '^(4\..*|5\..*)$',
                'changelog' => 'https://www.joomlaeventmanager.net/project/changelog-jem#jem4-tab',
                'note_link' => '[JEM 4.x changelog](https://www.joomlaeventmanager.net/project/changelog-jem#jem4-tab)',
            ),
            '5.0.2' => array(
                'platform' => '^(5\.[4-9].*|6\..*)$',
                'changelog' => 'https://www.joomlaeventmanager.net/project/changelog-jem#jem5-tab',
                'note_link' => '[JEM 5.x changelog](https://www.joomlaeventmanager.net/project/changelog-jem#jem5-tab)',
            ),
        );
        $found = array();

        foreach ($updates->update as $update) {
            $version = (string) $update->version;

            self::assertArrayHasKey($version, $expected, "Unexpected JEM $version update entry.");
            self::assertSame($expected[$version]['platform'], (string) $update->targetplatform['version']);
            self::assertSame($expected[$version]['changelog'], (string) $update->infourl);
            self::assertSame($expected[$version]['changelog'], (string) $update->stablechangelog);
            self::assertStringEndsWith($expected[$version]['note_link'], trim((string) $update->notes));
            self::assertNotSame('', trim((string) $update->changes));

            $found[] = $version;
        }

        self::assertSame(array_keys($expected), $found);
        self::assertSame('8.3', (string) $updates->update[2]->php_minimum);
    }

    public function testBetaReleaseNotesAreStoredInTheComponentAndPackageManifests(): void
    {
        foreach (array('/jem.xml', '/package/pkg_jem.xml') as $relativePath) {
            $manifest = simplexml_load_file(JEM_TEST_ROOT . $relativePath);

            self::assertNotFalse($manifest);
            self::assertSame('5.1.0beta11', (string) $manifest->version);
            self::assertCount(38, explode(';', (string) $manifest->notes));
            self::assertStringContainsString('guided, non-overwriting migration', (string) $manifest->notes);
            self::assertStringContainsString('Issue #2320', (string) $manifest->notes);
            self::assertStringContainsString('profile-independent JSON-LD entity', (string) $manifest->notes);
            self::assertStringContainsString('parent event programmes and nested venue hierarchies', (string) $manifest->notes);
            self::assertStringContainsString('Issue #2242', (string) $manifest->notes);
            self::assertStringContainsString('Issue #2257', (string) $manifest->notes);
            self::assertStringContainsString('Issue #2263', (string) $manifest->notes);
            self::assertStringContainsString('Issue #2288', (string) $manifest->notes);
            self::assertStringContainsString('Issue #2280', (string) $manifest->notes);
            self::assertStringContainsString('Issue #2287', (string) $manifest->notes);
            self::assertStringContainsString('Commit 1e82bf8', (string) $manifest->notes);
            self::assertStringContainsString('Commit f199043', (string) $manifest->notes);
            self::assertStringContainsString('Issue #2313', (string) $manifest->notes);
        }
    }

    public function testExtensionManifestsUseJem5Version(): void
    {
        $manifestPaths = array_merge(
            array(JEM_TEST_ROOT . '/jem.xml', JEM_TEST_ROOT . '/package/pkg_jem.xml'),
            glob(JEM_TEST_ROOT . '/modules/*/*.xml') ?: array(),
            glob(JEM_TEST_ROOT . '/plugins/*/*.xml') ?: array()
        );

        $wrong = array();

        foreach ($manifestPaths as $path) {
            $manifest = simplexml_load_file($path);

            if ($manifest === false || (string) $manifest->version === '') {
                continue;
            }

            if (str_starts_with((string) $manifest->version, '5.') === false) {
                $wrong[] = $this->relativePath($path) . ':' . (string) $manifest->version;
            }
        }

        self::assertSame(array(), $wrong, "Joomla 5.4/6 package manifests should use JEM 5.x versions:\n" . implode("\n", $wrong));
    }

    public function testReleaseManifestsUseCurrentJemVersion(): void
    {
        $rootManifest = simplexml_load_file(JEM_TEST_ROOT . '/jem.xml');
        self::assertNotFalse($rootManifest);

        $expectedVersion = (string) $rootManifest->version;
        $manifestPaths = array_merge(
            array(JEM_TEST_ROOT . '/jem.xml', JEM_TEST_ROOT . '/package/pkg_jem.xml'),
            glob(JEM_TEST_ROOT . '/modules/*/*.xml') ?: array(),
            glob(JEM_TEST_ROOT . '/plugins/*/*.xml') ?: array()
        );

        $wrong = array();

        foreach ($manifestPaths as $path) {
            $manifest = simplexml_load_file($path);

            if ($manifest === false || (string) $manifest->version === '') {
                continue;
            }

            if ((string) $manifest->version !== $expectedVersion) {
                $wrong[] = $this->relativePath($path) . ':' . (string) $manifest->version;
            }
        }

        self::assertSame(array(), $wrong, "JEM release manifests should use $expectedVersion:\n" . implode("\n", $wrong));
    }

    public function testInstallerScriptsGuardJoomla54AndJoomla6Runtime(): void
    {
        $scriptPaths = array_merge(
            array(
                JEM_TEST_ROOT . '/script.php',
                JEM_TEST_ROOT . '/package/pkg_install.php',
            ),
            glob(JEM_TEST_ROOT . '/modules/*/script.php') ?: array(),
            glob(JEM_TEST_ROOT . '/plugins/*/script.php') ?: array()
        );

        $missingMinimum = array();
        $missingMaximum = array();

        foreach ($scriptPaths as $path) {
            $code = file_get_contents($path);
            self::assertIsString($code);

            if (strpos($code, "version_compare(JVERSION, '5.4.0'") === false) {
                $missingMinimum[] = $this->relativePath($path);
            }

            if (strpos($code, "version_compare(JVERSION, '7.0.0'") === false && strpos($code, 'Version::MAJOR_VERSION > 6') === false) {
                $missingMaximum[] = $this->relativePath($path);
            }
        }

        self::assertSame(array(), $missingMinimum, "Installer scripts must require Joomla 5.4.0 or newer:\n" . implode("\n", $missingMinimum));
        self::assertSame(array(), $missingMaximum, "Installer scripts must reject Joomla 7 or newer until tested:\n" . implode("\n", $missingMaximum));
    }

    public function testPackageInstallerUsesJoomlaFrameworkFilesystemClasses(): void
    {
        $installer = (string) file_get_contents(JEM_TEST_ROOT . '/package/pkg_install.php');

        self::assertStringContainsString('use Joomla\\Filesystem\\File;', $installer);
        self::assertStringContainsString('use Joomla\\Filesystem\\Folder;', $installer);
        self::assertStringNotContainsString('use Joomla\\CMS\\Filesystem\\File;', $installer);
        self::assertStringNotContainsString('use Joomla\\CMS\\Filesystem\\Folder;', $installer);
    }

    public function testComponentInstallerAllowsFreshInstallWhenUpdatePreflightHasNoInstalledVersion(): void
    {
        $code = (string) file_get_contents(JEM_TEST_ROOT . '/script.php');

        self::assertStringContainsString('$this->oldRelease = $this->getParam(\'version\');', $code);
        self::assertStringContainsString('$this->oldRelease !== \'\' && version_compare($this->oldRelease, $minUpgradeVersion, \'lt\')', $code);
        self::assertStringContainsString('$this->oldRelease !== \'\' && version_compare($this->newRelease, $this->oldRelease, \'lt\')', $code);
        self::assertMatchesRegularExpression(
            '/if\s*\(\$this->oldRelease\s*!==\s*\'\'\)\s*\{[^}]*\$this->deleteObsoleteFiles\(\);[^}]*\$this->checkColumnsIntoDatabase\(\);[^}]*\$this->makeFilesWritable\(\);[^}]*\$this->initializeSchema\(\$this->oldRelease\);/s',
            $code,
            'Update-only cleanup and schema checks must not run when Joomla calls update preflight for a fresh package install with no installed JEM version.'
        );
    }

    public function testJoomlaIntegrationTestsExpectJoomla5Or6(): void
    {
        $testPaths = array();
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(JEM_TEST_ROOT . '/tests/Joomla'));

        foreach ($iterator as $file) {
            if ($file instanceof SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                $testPaths[] = $file->getPathname();
            }
        }

        $offenders = array();

        foreach ($testPaths as $path) {
            $code = file_get_contents($path);
            self::assertIsString($code);

            if (preg_match('/assertSame\(\s*4\s*,\s*Version::MAJOR_VERSION|\/\^4\\\\\.\//', $code) === 1) {
                $offenders[] = $this->relativePath($path);
            }
        }

        self::assertSame(array(), $offenders, "Joomla integration tests must target Joomla 5.4 or Joomla 6:\n" . implode("\n", $offenders));
    }

    private function relativePath(string $path): string
    {
        return str_replace('\\', '/', substr($path, strlen(JEM_TEST_ROOT) + 1));
    }

    public function testDatabaseErrorPathsUseSupportedJoomlaMethods(): void
    {
        foreach ([
            'admin/models/attendee.php', 'admin/models/attendees.php', 'admin/models/category.php',
            'admin/models/fields/categoryedit.php', 'admin/models/groups.php', 'admin/tables/category.php',
            'site/models/attendee.php', 'site/models/attendees.php', 'site/models/event.php',
        ] as $file) {
            $code = php_strip_whitespace(JEM_TEST_ROOT . '/' . $file);
            self::assertDoesNotMatchRegularExpression('/->\s*(stderr|getErrorMsg|getErrorNum)\s*\(/i', $code, $file);
            self::assertDoesNotMatchRegularExpression('/\$(this->_db|db|parentId|count)->getError\s*\(/i', $code, $file);
        }
    }
}
