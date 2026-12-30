<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class SettingsContactFieldsLayoutTest extends TestCase
{
    public function testSettingsAdaptToThePanelAndIndividualFieldWidths(): void
    {
        $css = (string) file_get_contents(JEM_TEST_ROOT . '/media/css/backend.css');
        $template = (string) file_get_contents(JEM_TEST_ROOT . '/admin/views/settings/tmpl/default.php');
        self::assertStringContainsString('class="row g-0 align-items-start"', $template);
        self::assertStringContainsString('class="col-12 col-xl-6"', $template);
        self::assertStringContainsString('container: jem-settings-panel / inline-size', $css);
        self::assertStringContainsString('@container jem-settings-panel', $css);
        self::assertStringContainsString('.jem-settings-form .adminform > .row.g-0 > .col-xl-6', $css);
        self::assertStringContainsString('.jem-settings-form .adminform > .width-50', $css);
        self::assertStringContainsString('container: jem-setting / inline-size', $css);
        self::assertStringContainsString('@container jem-setting (max-width: 30rem)', $css);
    }

    public function testSettingsFormOwnsContentAwareResponsiveRows(): void
    {
        $template = (string) file_get_contents(JEM_TEST_ROOT . '/admin/views/settings/tmpl/default.php');
        self::assertStringContainsString('form-validate jem-settings-form', $template);

        $file = 'backend.css';
        $css = (string) file_get_contents(JEM_TEST_ROOT . '/media/css/' . $file);
        self::assertStringContainsString('.jem-settings-form ul.adminformlist > li', $css, $file);
        self::assertStringContainsString('.jem-settings-form .label-form > .control-group', $css, $file);
        self::assertStringContainsString('.jem-settings-form .label-form .controls', $css, $file);
        self::assertStringContainsString('height: auto;', $css, $file);
        self::assertStringContainsString('.jem-settings-form .label-form select[multiple]', $css, $file);
        self::assertStringContainsString('@media (max-width: 767.98px)', $css, $file);
    }
}
