<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

final class RecurringEventLinksContractsTest extends TestCase
{
    public function testRegularRecurrencesStoreAndCopyLinksInTheRequiredOrder(): void
    {
        $model = file_get_contents(JEM_TEST_ROOT . '/admin/models/event.php');
        $helper = file_get_contents(JEM_TEST_ROOT . '/site/helpers/helper.php');

        $validation = strpos($model, "isset(\$data['event_links']) && !\$this->validateLinkData");
        $recurrenceBranch = strpos($model, 'if($isInitialEvent)');
        $rootSave = strpos($model, "saveLinks(\$pk, \$data['event_links'])");
        $cleanup = strpos($model, 'JemHelper::cleanup(2, (int) $pk)');

        self::assertIsInt($validation);
        self::assertIsInt($recurrenceBranch);
        self::assertIsInt($rootSave);
        self::assertIsInt($cleanup);
        self::assertLessThan($recurrenceBranch, $validation);
        self::assertLessThan($cleanup, $rootSave);
        self::assertStringContainsString("saveLinks((int) \$event['id'], \$event['event_links'])", $model);
        self::assertStringContainsString('static public function copyEventLinks($sourceEventId, $targetEventId)', $helper);
        self::assertStringContainsString("'INSERT INTO ' . \$db->quoteName('#__jem_links')", $helper);
        self::assertStringContainsString("' WHERE ' . \$db->quoteName('event_id') . ' = ' . \$sourceEventId", $helper);
        self::assertStringContainsString('self::copyEventLinks((int) $ref_event->id, (int) $new_event->id)', $helper);
    }

    public function testNewOccurrencesCopyOnlyJoomlaEventFieldValues(): void
    {
        $helper = file_get_contents(JEM_TEST_ROOT . '/site/helpers/helper.php');
        $start = strpos($helper, 'static public function copyEventLinks(');
        $method = substr($helper, $start, strpos($helper, "\n    }", $start) - $start);
        self::assertStringContainsString('INSERT INTO #__fields_values (field_id, item_id, value)', $method);
        self::assertStringContainsString('INNER JOIN #__fields AS f ON f.id = v.field_id', $method);
        self::assertStringContainsString("f.context = ' . \$db->quote('com_jem.event')", $method);
        self::assertStringContainsString('v.item_id = \' . $db->quote((string) $sourceEventId)', $method);
    }

    public function testRecurrenceCopiesDoNotLockTheirSourceTables(): void
    {
        $helper = file_get_contents(JEM_TEST_ROOT . '/site/helpers/helper.php');
        $start = strpos($helper, 'static public function copyEventLinks(');
        $end = strpos($helper, 'static public function cleanup(', $start);
        $links = substr($helper, $start, $end - $start);
        self::assertStringContainsString('->loadRowList()', $links);
        self::assertStringNotContainsString("' SELECT ' . \$targetEventId", $links);
        self::assertStringContainsString('SELECT catid FROM #__jem_cats_event_relations', $helper);
        self::assertStringContainsString('INSERT INTO #__jem_cats_event_relations (itemid, catid) VALUES', $helper);
    }

    public function testNewDateLimitedSeriesUseTheSeriesTransaction(): void
    {
        $model = file_get_contents(JEM_TEST_ROOT . '/admin/models/event.php');
        $guard = strpos($model, 'if ($generatesDates ||');
        self::assertIsInt($guard);
        $start = strpos($model, '$seriesDb->transactionStart()', $guard);
        $save = strpos($model, 'parent::save($data)', $guard);
        $generate = strpos($model, 'JemHelper::cleanup(2, (int) $pk)', $guard);
        $commit = strpos($model, '$seriesDb->transactionCommit()', $guard);
        foreach ([$start, $save, $generate, $commit] as $position) {
            self::assertIsInt($position);
        }
        self::assertTrue($start < $save && $save < $generate && $generate < $commit);
    }

    public function testCustomSeriesCopyAndSynchroniseLinks(): void
    {
        $model = file_get_contents(JEM_TEST_ROOT . '/admin/models/event.php');

        self::assertStringContainsString('JemHelper::copyEventLinks($rootEventId, (int) $copy->id)', $model);
        self::assertStringContainsString('JemHelper::copyEventLinks($sourceEventId, (int) $event->id)', $model);
        self::assertStringContainsString("saveLinks(\$eventId, \$data['event_links'])", $model);
    }

    public function testFrontendUsesTheSharedEventSaveModel(): void
    {
        $frontendModel = file_get_contents(JEM_TEST_ROOT . '/site/models/editevent.php');

        self::assertStringContainsString("require_once JPATH_ADMINISTRATOR . '/components/com_jem/models/event.php';", $frontendModel);
        self::assertStringContainsString('class JemModelEditevent extends JemModelEvent', $frontendModel);
    }
}
