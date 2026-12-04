<?php

declare(strict_types=1);

use Joomla\CMS\Factory;

require_once __DIR__ . '/JoomlaTestCase.php';

/** Render the status controls with Joomla's HTML and language helpers. */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
#[\PHPUnit\Framework\Attributes\PreserveGlobalState(false)]
final class AttendeeStatusTooltipTest extends JoomlaTestCase
{
    /** @return void Read-only and actionable icons expose plain, translated tooltip text. */
    public function testStatusTooltipIsReadableWithAndWithoutAStatusAction(): void
    {
        self::bootJoomlaSite();
        require_once JPATH_SITE . '/components/com_jem/helpers/helper.php';
        require_once JEM_TEST_ROOT . '/admin/helpers/html/jemhtml.php';
        $language = new \Joomla\CMS\Language\Language('en-GB');
        Factory::getApplication()->loadLanguage($language);
        Factory::getApplication()->loadDocument();
        Factory::$language = $language;
        $language->load('com_jem', JPATH_ADMINISTRATOR, 'en-GB', true);

        foreach ([[1, false, 'COM_JEM_ATTENDING'], [1, true, 'COM_JEM_ATTENDING_MOVE_TO_WAITINGLIST'],
            [2, true, 'COM_JEM_ON_WAITINGLIST_MOVE_TO_ATTENDING'], [-1, false, 'COM_JEM_NOT_ATTENDING']] as [$state, $editable, $key]) {
            $document = new DOMDocument();
            $document->loadHTML(JemHtml::toggleAttendanceStatus(1, $state, $editable));
            $xpath = new DOMXPath($document);
            $tooltip = $xpath->evaluate('string(//*[@data-bs-toggle="tooltip"]/@title)');
            $expected = trim(preg_replace('~\s*<br\s*/?>\s*~i', ' ', $language->_($key)));
            self::assertNotSame($key, $expected);
            self::assertStringContainsString($expected, $tooltip);
            self::assertSame(strip_tags($tooltip), $tooltip);
            self::assertStringNotContainsString('&nbsp', $tooltip);
        }
    }
}
