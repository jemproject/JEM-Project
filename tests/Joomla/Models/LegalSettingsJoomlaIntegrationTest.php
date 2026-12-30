<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\CMS\Form\Form;
use Joomla\CMS\Language\LanguageFactoryInterface;
use Joomla\Registry\Registry;

require_once dirname(__DIR__) . '/JoomlaTestCase.php';

/** Render the candidate administrator form with Joomla's native fields and help layout. */
final class LegalSettingsJoomlaIntegrationTest extends JoomlaTestCase
{
    protected function setUp(): void
    {
        self::bootJoomlaSite();
    }

    private function form(): Form
    {
        $settings = simplexml_load_file(JEM_TEST_ROOT . '/admin/models/forms/settings.xml');
        $xml = $settings->config->asXML();
        foreach ($settings->xpath('//fieldset[starts-with(@name, "legal_")]') as $group) {
            $xml .= $group->asXML();
        }
        $form = new Form('jem.legal', ['control' => 'jform']);
        self::assertTrue($form->load('<form>' . $xml . '</form>'));

        return $form;
    }

    #[\PHPUnit\Framework\Attributes\RunInSeparateProcess]
    #[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
    public function testEachVisibleFieldHasExactlyOneTranslatedInlineHelpBlock(): void
    {
        require_once JEM_TEST_ROOT . '/site/classes/featurepolicy.class.php';
        $language = Factory::getContainer()->get(LanguageFactoryInterface::class)->createLanguage('en-GB', false);
        Factory::getApplication()->loadLanguage($language);
        Factory::getApplication()->loadDocument();
        Factory::$language = $language;
        self::assertTrue($language->load('com_jem', JEM_TEST_ROOT . '/admin', 'en-GB', true));
        $form = $this->form();
        $data = ['storeip' => '1', 'storeipmode' => 'hash', 'legal_country' => 'ES', 'legal_ip_days' => '30'];
        $form->bind($data);
        self::assertSame('storeip:1', $form->getFieldAttribute('storeipmode', 'showon'));
        foreach (['essential' => 8, 'advanced' => 8, 'ticketing' => 10, 'commerce' => 8] as $profile => $count) {
            $view = new class ($form, (object) $data, new JemFeaturePolicy($profile)) {
                public function __construct(public Form $form, public object $data, public JemFeaturePolicy $featurePolicy)
                {
                }

                public function render(): string
                {
                    ob_start();
                    try {
                        require JEM_TEST_ROOT . '/admin/views/settings/tmpl/default_legal.php';

                        return ob_get_contents();
                    } finally {
                        ob_end_clean();
                    }
                }
            };
            $html = $view->render();
            $dom = new DOMDocument();
            $dom->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($dom);
            self::assertSame($count, $xpath->query('//*[contains(@class,"hide-aware-inline-help")]')->length, $profile);
            foreach ($form->getXml()->xpath('//field') as $field) {
                $name = (string) $field['name'];
                $visible = !str_starts_with($name, 'legal_financial_') || $profile === 'ticketing';
                $help = $xpath->query('//*[@id="jform_' . $name . '-desc" and contains(@class,"d-none")]');
                self::assertSame($visible ? 1 : 0, $help->length, $profile . ' ' . $name);
                if ($visible) {
                    $description = (string) $field['description'];
                    self::assertNotEmpty($description);
                    self::assertTrue($language->hasKey($description), $description);
                    self::assertSame($language->_($description), trim($help->item(0)->textContent));
                }
            }
            self::assertStringNotContainsString('COM_JEM_LEGAL_', $html);
            self::assertSame(1, $xpath->query('//select[@id="jform_storeipmode"]/option[@selected and @value="hash"]')->length);
        }
    }

    public function testOnlyConfiguredChoicesAndInRangePeriodsAreAccepted(): void
    {
        $form = $this->form();
        $valid = [
            'legal_country' => 'ES', 'legal_review_action' => 'review', 'legal_ip_days' => '0',
            'legal_comment_days' => '36500', 'legal_financial_years' => '100', 'legal_financial_basis' => 'year_end',
            'storeip' => '1', 'storeipmode' => 'anonymized',
        ];
        self::assertTrue($form->validate(new Registry($valid)));
        self::assertTrue($form->validate(new Registry(['legal_country' => '', 'storeip' => '0'])));
        foreach ([
            'legal_country' => 'QQ', 'legal_ip_days' => '-1', 'legal_registration_days' => '36501',
            'legal_review_action' => 'purge', 'legal_financial_years' => '101', 'legal_financial_basis' => 'today',
            'storeipmode' => 'unknown',
        ] as $key => $value) {
            self::assertFalse($this->form()->validate(new Registry([$key => $value] + $valid)), $key);
        }
    }
}
