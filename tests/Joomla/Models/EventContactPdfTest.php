<?php

declare(strict_types=1);

use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class EventContactPdfTest extends TestCase
{
    public function testPdfContactFieldsFollowEventSettings(): void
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
        class_alias(EventContactPdfText::class, Joomla\CMS\Language\Text::class);
        require_once JEM_TEST_ROOT . '/site/helpers/helper.php';
        require_once JEM_TEST_ROOT . '/site/views/event/view.raw.php';

        $view = (new ReflectionClass(JemViewEvent::class))->newInstanceWithoutConstructor();
        $method = new ReflectionMethod($view, 'buildPdfContactsHtml');
        $contact = (object) [
            'conname' => 'Taylor & Jordan',
            'conposition' => 'Coordinator',
            'contelephone' => '111111111',
            'conmobile' => '222222222',
            'conemail' => 'contact@example.invalid',
            'conwebsite' => 'https://example.invalid',
            'conaddress' => 'Sample Street',
            'concity' => 'Sample City',
            'constate' => 'Sample State',
            'concountry' => 'Sample Country',
        ];

        foreach ([
            [[], 'Coordinator | https://example.invalid | Sample Country'],
            [['contact_fields' => ['none']], ''],
            [['contact_fields' => []], ''],
            [['contact_fields' => ''], ''],
            [['contact_fields' => 'phone, mobile, email'], '111111111 | 222222222 | contact@example.invalid'],
            [['contact_fields' => ['email']], 'contact@example.invalid'],
            [['contact_fields' => ['email', 'none']], ''],
            [['contact_fields' => ['unknown', 'conmobile']], ''],
            [['contact_fields' => ['city', 'address', 'state', 'city']], 'Sample Street | Sample City | Sample State'],
        ] as [$options, $expected]) {
            $html = $method->invoke($view, [$contact], new Registry($options));
            $line = '<strong>Taylor &amp; Jordan</strong>' . ($expected === '' ? '' : '<br />' . $expected);
            self::assertStringContainsString('<li>' . $line . '</li>', $html);
        }

        self::assertSame('', $method->invoke($view, [(object) ['conname' => '']], new Registry()));
        self::assertSame('', $method->invoke($view, [], new Registry()));
    }
}

final class EventContactPdfText
{
    public static function _(string $key): string
    {
        return $key;
    }
}
