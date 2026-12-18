<?php
declare(strict_types=1);

use JemProject\Tests\AttendeeBatch\Application;
use JemProject\Tests\AttendeeBatch\Controller;
use JemProject\Tests\AttendeeBatch\Dispatcher;
use JemProject\Tests\AttendeeBatch\JemHelper;
use JemProject\Tests\AttendeeBatch\Model;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Actual batch controller and Joomla message typing; persistence and delivery are controlled. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class AttendeeBatchFeedbackTest extends TestCase
{
    /** @return void Load current checkout with installed Joomla libraries, without site writes. */
    protected function setUp(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!is_file($root . '/libraries/vendor/autoload.php')) {
            self::markTestSkipped('Set JEM_TEST_JOOMLA_ROOT to installed Joomla libraries.');
        }
        $loader = require $root . '/libraries/vendor/autoload.php';
        $loader->addPsr4('Joomla\\CMS\\', $root . '/libraries/src');
        require JEM_TEST_ROOT . '/tests/Support/attendee_batch_environment.php';
        JemProject\Tests\AttendeeBatch\bootstrap($root);
    }

    /** @param array $ids Selected IDs. @param string $task Action. @return Controller */
    private function controller(array $ids, string $task = 'setAttending'): Controller
    {
        Factory::$application = new Application(['eventid' => 1, 'cid' => $ids, 'task' => $task]);
        $model = new Model();
        $model->rows = [3 => ['id' => 3, 'event' => 1, 'uid' => 103, 'status' => -1, 'waiting' => 0, 'places' => 2]];
        return new Controller($model);
    }

    /** @return iterable Model errors can be translated keys or already composed text. */
    public static function failures(): iterable
    {
        yield 'plain message' => ['Event capacity would be exceeded.'];
        yield 'language key' => ['COM_JEM_ATTENDEES_STATUS_UNKNOWN'];
    }

    /** @param string $error Store error. @return void A rejected operation has one warning and no success side effects. */
    #[DataProvider('failures')]
    public function testModelFailureIsShownOnceAsWarning(string $error): void
    {
        $controller = $this->controller([3]);
        $controller->model->error = $error;
        $controller->setStatus();
        self::assertSame('index.php?option=com_jem&view=attendees&eventid=1', $controller->finish());
        self::assertSame([['text' => Text::_($error), 'type' => 'warning']], Factory::getApplication()->messages);
        self::assertSame(1, $controller->model->calls);
        self::assertSame([], Dispatcher::$events);
        self::assertSame([], JemHelper::$reconciled);
    }

    /** @return void Empty selection also has exactly one warning, without calling the model. */
    public function testEmptySelectionIsShownOnceAsWarning(): void
    {
        $controller = $this->controller([]);
        $controller->setStatus();
        $controller->finish();
        self::assertSame([['text' => Text::_('JERROR_NO_ITEMS_SELECTED'), 'type' => 'warning']], Factory::getApplication()->messages);
        self::assertSame(0, $controller->model->calls);
        self::assertSame([], Dispatcher::$events);
    }

    /** @return iterable Successful batch status operations retain their established feedback. */
    public static function successes(): iterable
    {
        yield ['setAttending', 'COM_JEM_ATTENDEES_N_ITEMS_ATTENDING'];
        yield ['setInvited', 'COM_JEM_ATTENDEES_N_ITEMS_INVITED'];
        yield ['setWaitinglist', 'COM_JEM_ATTENDEES_N_ITEMS_WAITINGLIST'];
    }

    /** @param string $task Action. @param string $key Success translation. @return void */
    #[DataProvider('successes')]
    public function testSuccessKeepsSingleMessageAndNotifications(string $task, string $key): void
    {
        $controller = $this->controller([3], $task);
        $controller->model->success = true;
        $controller->setStatus();
        $controller->finish();
        self::assertSame([['text' => Text::plural($key, 1), 'type' => 'message']], Factory::getApplication()->messages);
        self::assertSame(1, $controller->model->calls);
        self::assertCount(2, Dispatcher::$events);
        self::assertSame('onJemAfterAttendeeStatusChange', Dispatcher::$events[1][0]);
    }

    /** @return void Already-confirmed selections do not generate new writes or mail. */
    public function testUnchangedSelectionDoesNotNotify(): void
    {
        $controller = $this->controller([3]);
        $controller->model->rows[3]['status'] = 1;
        $controller->setStatus();
        $controller->finish();
        self::assertSame(0, $controller->model->calls);
        self::assertSame([], Dispatcher::$events);
        self::assertCount(1, Factory::getApplication()->messages);
        self::assertSame('message', Factory::getApplication()->messages[0]['type']);
    }

    /** @return void Foreign-event selection still fails before any mutation or notification. */
    public function testForeignEventSelectionRemainsRejected(): void
    {
        $controller = $this->controller([3]);
        $controller->model->rows[3]['event'] = 2;
        try {
            $controller->setStatus();
            self::fail('Foreign-event selection must be rejected.');
        } catch (Exception $e) {
            self::assertSame(403, $e->getCode());
        }
        self::assertSame(0, $controller->model->calls);
        self::assertSame([], Dispatcher::$events);
    }
}
