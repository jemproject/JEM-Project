<?php

declare(strict_types=1);

use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EventContactLinkTest extends TestCase
{
    public function testSettingsAndEventExposeOneLinkOption(): void
    {
        foreach (['settings', 'event'] as $name) {
            $form = simplexml_load_file(JEM_TEST_ROOT . '/admin/models/forms/' . $name . '.xml');
            self::assertNotFalse($form);
            self::assertCount(0, $form->xpath("//field[@name='event_show_contact_link']"));
            $field = $form->xpath("//field[@name='event_link_contact']");
            self::assertCount(1, $field);
            if ($name === 'event') {
                self::assertSame('event_show_contact!:0', (string) $field[0]['showon']);
                self::assertSame(['', '0', '1'], array_map('strval', $field[0]->xpath('option/@value')));
            }
        }
    }

    /** Render the contact block of each checkout layout with the same Registry merge used by the event model. */
    public function testContactLinkSettings(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!is_file($root . '/libraries/vendor/autoload.php')) {
            self::markTestSkipped('Requires a Joomla test site.');
        }
        $loader = require $root . '/libraries/vendor/autoload.php';
        $loader->addPsr4('Joomla\\CMS\\', $root . '/libraries/src');
        require_once JEM_TEST_ROOT . '/tests/Support/recurrence_source_stream.php';
        stream_wrapper_register('jemrecurrence', RecurrenceSourceStream::class);
        define('JPATH_SITE', 'jemrecurrence://site');
        define('JPATH_ADMINISTRATOR', JPATH_SITE . '/administrator');
        define('JPATH_COMPONENT_SITE', JPATH_SITE . '/components/com_jem');
        define('JPATH_ROOT', $root);
        define('JPATH_BASE', $root);
        class_alias(EventContactLinkView::class, Joomla\CMS\Component\ComponentHelper::class);
        class_alias(EventContactLinkView::class, 'Route');
        class_alias(EventContactLinkView::class, 'Text');
        require_once JEM_TEST_ROOT . '/site/helpers/helper.php';

        $view = new EventContactLinkView();
        foreach (['default', 'responsive/default'] as $layout) {
            $template = file_get_contents(JEM_TEST_ROOT . '/site/views/event/tmpl/' . $layout . '.php');
            $start = strpos($template, '<!-- CONTACTS -->');
            self::assertNotFalse($start);
            $end = strpos($template, '<?php $this->attachments =', $start);
            self::assertNotFalse($end);
            $block = explode('<?php require JPATH_SITE', substr($template, $start, $end - $start))[0];
            foreach (['0', '1'] as $global) {
                foreach ([null, '0', '1'] as $form) {
                    $settings = [
                        'event_show_contact' => '1',
                        'event_link_contact' => $global,
                        'event_show_contact_link' => $form,
                        'contact_fields' => ['none'],
                    ];
                    foreach ([null, '', '0', '1', 0, 1] as $choice) {
                        $attribs = $choice === null ? (object) [] : (object) ['event_link_contact' => $choice];
                        $html = $view->render($block, $settings, $attribs);
                        $context = $layout . ' ' . json_encode([$global, $form, $choice]);
                        $enabled = $choice === null || $choice === '' ? (bool) $global : (bool) $choice;
                        self::assertSame((int) $enabled, substr_count($html, 'view=contact&id=37'), $context);
                        self::assertSame(1, substr_count($html, 'One &amp; Two'), $context);
                    }
                }
            }

            $settings['event_show_contact'] = '0';
            self::assertStringNotContainsString('One &amp; Two', $view->render($block, $settings, (object) []));
            $settings['event_show_contact'] = '1';
            self::assertStringNotContainsString('view=contact', $view->render($block, $settings, (object) [], 0));
        }
    }
}

final class EventContactLinkView
{
    public array $contacts;

    public static function isEnabled(string $component): bool
    {
        return $component === 'com_contact';
    }

    public static function _(string $text): string
    {
        return $text;
    }

    public function escape(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES, 'UTF-8');
    }

    public function render(string $block, array $settings, object $attribs, int $id = 37): string
    {
        $this->contacts = [(object) ['conid' => $id, 'conname' => 'One & Two']];
        $params = new Registry($settings);
        $params->merge(new Registry($attribs));
        ob_start();
        try {
            eval('?>' . $block);
            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }
}
