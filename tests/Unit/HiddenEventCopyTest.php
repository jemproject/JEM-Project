<?php
/**
 * @package    JEM
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

declare(strict_types=1);

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class HiddenEventCopyTest extends TestCase
{
    protected function setUp(): void
    {
        class_alias(EventCopySettings::class, 'JemHelper');
        require_once JEM_TEST_ROOT . '/site/classes/customfields.class.php';
    }

    public function testBothEditorsRestoreOnlyTheFieldsMissingDueToVisibility(): void
    {
        $source = (object) ['custom7' => 'seven', 'custom8' => 'eight', 'custom9' => 'disabled'];
        foreach ([true, false] as $backend) {
            $scope = $backend ? 'backend' : 'frontend_edit';
            $fields = JemCustomFields::getOrderedFields('event', $scope);
            $data = array_intersect_key((array) $source, array_flip($fields));
            self::assertSame([$backend ? 'custom8' : 'custom7'], array_keys($data));

            $copied = JemCustomFields::copyHiddenEventValues($data, $source, $backend);
            self::assertSame([$backend ? 'custom7' : 'custom8'], $copied);
            self::assertSame('seven', $data['custom7']);
            self::assertSame('eight', $data['custom8']);
            self::assertArrayNotHasKey('custom9', $data);
        }
    }

    public function testEditsAndExplicitClearsWinWhileHiddenValuesComeOnlyFromTheSource(): void
    {
        $source = (object) ['custom1' => 'first', 'custom7' => '0', 'custom8' => 'eight', 'custom10' => ''];
        $data = ['custom1' => 'updated', 'custom7' => 'ignore', 'custom8' => '', 'custom9' => 'disabled', 'custom10' => 'ignore'];
        $copied = JemCustomFields::copyHiddenEventValues($data, $source, true);

        self::assertSame(['custom7'], $copied);
        self::assertSame('updated', $data['custom1']);
        self::assertSame('', $data['custom8']);
        self::assertSame('0', $data['custom7']);
        self::assertArrayNotHasKey('custom9', $data);
        self::assertArrayNotHasKey('custom10', $data);
        self::assertSame('eight', $source->custom8);
    }

    public function testMissingOrEmptySourceValuesDoNotTriggerANotice(): void
    {
        $data = ['custom8' => 'new'];
        self::assertSame([], JemCustomFields::copyHiddenEventValues($data, (object) ['custom7' => ''], true));
        self::assertSame(['custom8' => 'new'], $data);
    }

    public function testDestinationSelectionAppliesToRestoredFieldsIncludingMultipleCategories(): void
    {
        require_once JEM_TEST_ROOT . '/site/classes/categorycustomfields.class.php';
        $categories = new ReflectionProperty(JemCategoryCustomFields::class, 'categoryConfigurations');
        $categories->setValue(null, [
            1 => ['mode' => 'none'],
            2 => ['mode' => 'selection', 'jem_field_ids' => [7]],
            3 => ['mode' => 'global'],
        ]);
        $source = (object) ['custom7' => 'seven', 'custom8' => 'eight'];
        foreach ([[[1], []], [[1, 2], ['custom7']], [[3], ['custom7', 'custom8']]] as [$ids, $expected]) {
            $data = ['custom8' => 'eight'];
            JemCustomFields::copyHiddenEventValues($data, $source, true);
            JemCategoryCustomFields::filterEventData($data, $ids);
            ksort($data);
            self::assertSame($expected, array_keys($data));
        }
    }
}

final class EventCopySettings
{
    public static function config(): object
    {
        return (object) ['custom_fields_config' => ['event' => [
            'custom7' => ['show_backend' => 0],
            'custom8' => ['show_frontend_edit' => 0],
            'custom9' => ['enabled' => 0],
            'custom10' => ['show_backend' => 0, 'show_frontend_edit' => 0],
        ]]];
    }
}
