<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

declare(strict_types=1);

use PHPUnit\Framework\TestCase;

require_once JEM_TEST_ROOT . '/site/classes/waitinglistpromotion.class.php';

final class WaitingListPromotionTest extends TestCase
{
    /** @return void Event choices override global settings; legacy events retain them. */
    public function testEventModeOverridesAndLegacyFallback(): void
    {
        foreach ([0, 1] as $global) {
            $settings = (object) ['waitinglist_automatic' => $global];
            self::assertSame('automatic', JemWaitingListPromotion::eventMode(
                (object) ['attribs' => '{"waitinglist_promotion":"automatic"}'], $settings
            ));
            self::assertSame('manual', JemWaitingListPromotion::eventMode(
                (object) ['attribs' => ['waitinglist_promotion' => 'manual']], $settings
            ));
            self::assertSame($global ? 'automatic' : 'manual', JemWaitingListPromotion::eventMode(
                (object) ['attribs' => '{}'], $settings
            ));
        }
        self::assertSame('manual', JemWaitingListPromotion::eventMode(
            (object) ['attribs' => ['waitinglist_promotion' => 'unexpected']], (object) []
        ));
    }

    /** @return void New events default to automatic, and partial saves preserve the previous policy. */
    public function testMergeDefaultsAndPreservesExistingSettings(): void
    {
        $data = ['attribs' => ['other' => 5]];
        JemWaitingListPromotion::mergeEventMode($data, null);
        self::assertSame(['other' => 5, 'waitinglist_promotion' => 'automatic'], $data['attribs']);
        $data = ['attribs' => ['waitinglist_promotion' => 'automatic']];
        JemWaitingListPromotion::mergeEventMode($data, (object) [
            'id' => 12, 'attribs' => '{"waitinglist_promotion":"manual"}'
        ]);
        self::assertSame('manual', $data['attribs']['waitinglist_promotion']);
        $data = ['attribs' => []];
        JemWaitingListPromotion::mergeEventMode($data, (object) ['id' => 12, 'attribs' => '{}']);
        self::assertArrayNotHasKey('waitinglist_promotion', $data['attribs']);
        $data = ['waitinglist_promotion' => 'manual', 'attribs' => ['other' => 5]];
        JemWaitingListPromotion::mergeEventMode($data, null);
        self::assertSame('manual', $data['attribs']['waitinglist_promotion']);
        self::assertArrayNotHasKey('waitinglist_promotion', $data);
        self::assertSame(5, $data['attribs']['other']);
    }

    /** @return void Reject a forged editor value instead of silently enabling promotion. */
    public function testInvalidSubmittedModeIsRejected(): void
    {
        $data = ['waitinglist_promotion' => 'anything', 'attribs' => []];
        $this->expectException(InvalidArgumentException::class);
        JemWaitingListPromotion::mergeEventMode($data, null);
    }

    public function testPromotionLoadsCompleteRowsForTheStableIdentityWriter(): void
    {
        $source = (string) file_get_contents(JEM_TEST_ROOT . '/site/classes/waitinglistpromotion.class.php');

        self::assertMatchesRegularExpression(
            '/->select\([\'\"]\*[\'\"]\)\s*->from\(\$db->quoteName\([\'\"]#__jem_register[\'\"]\)\)/',
            $source,
            'saveLocked() requires the complete registration row during promotion.'
        );
    }

    public function testAutomaticSelectionUsesQueueOrderAndOnlyFitsAvailablePlaces(): void
    {
        $queue = array(
            (object) array('id' => 1, 'places' => 2),
            (object) array('id' => 2, 'places' => 1),
            (object) array('id' => 3, 'places' => 1),
        );

        $selected = JemWaitingListPromotion::selectForAvailablePlaces($queue, 2);

        self::assertSame(array(1), array_column($selected, 'id'));
    }

    public function testStrictStrategyStopsWhenTheFirstRequestDoesNotFit(): void
    {
        $queue = array(
            (object) array('id' => 1, 'places' => 3),
            (object) array('id' => 2, 'places' => 1),
            (object) array('id' => 3, 'places' => 1),
        );

        $selected = JemWaitingListPromotion::selectForAvailablePlaces($queue, 2);

        self::assertSame(array(), array_column($selected, 'id'));
    }

    public function testFillStrategyCanTemporarilySkipARequestThatDoesNotFit(): void
    {
        $queue = array(
            (object) array('id' => 1, 'places' => 3),
            (object) array('id' => 2, 'places' => 1),
            (object) array('id' => 3, 'places' => 1),
        );

        $selected = JemWaitingListPromotion::selectForAvailablePlaces(
            $queue,
            2,
            JemWaitingListPromotion::STRATEGY_FILL
        );

        self::assertSame(array(2, 3), array_column($selected, 'id'));
    }

    public function testNoCandidateIsSelectedWithoutCapacity(): void
    {
        $queue = array((object) array('id' => 1, 'places' => 1));

        self::assertSame(array(), JemWaitingListPromotion::selectForAvailablePlaces($queue, 0));
    }
}
