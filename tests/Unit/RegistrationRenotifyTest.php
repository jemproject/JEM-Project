<?php

declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Actual transition, plugin and task bodies with isolated storage and mail transport boundaries. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class RegistrationRenotifyTest extends TestCase
{
    /** @return void Load the checkout code without booting or modifying an installed site. */
    protected function setUp(): void
    {
        require JEM_TEST_ROOT . '/tests/Support/renotify_environment.php';
    }

    /** @return iterable<string, array{int, int}> Persisted attendee statuses with an existing response. */
    public static function statuses(): iterable
    {
        yield 'confirmed' => [1, 0];
        yield 'waiting' => [1, 1];
        yield 'not attending' => [-1, 0];
    }

    /** @return iterable<string, array{int, int, int}> Include 5.1 guest registrations as well as Joomla users. */
    public static function resendCases(): iterable
    {
        foreach (self::statuses() as $name => $state) {
            yield $name => [$state[0], $state[1], 17];
        }
        if (str_contains(file_get_contents(JEM_TEST_ROOT . '/plugins/plg_jem_mailer/mailer.php'), 'private function _deliverPersistedNotification(')) {
            yield 'confirmed guest' => [1, 0, 0];
            yield 'waiting guest' => [1, 1, 0];
        }
    }

    /** @return void Two manual requests send two messages only to their selected owner. */
    #[DataProvider('resendCases')]
    public function testExplicitResendDoesNotReuseASentNotification(int $status, int $waiting, int $uid): void
    {
        $row = fixtureRegistration(41, $status, $waiting, 42, $uid);
        $before = clone $row;
        PipelineBoundary::$notifyAdmin = true;
        PipelineBoundary::$notifyUser = false; // Explicit requests override the automatic recipient preference.
        for ($click = 0; $click < 2; $click++) {
            $transition = JemRegistrationTransition::create($row, $row, 9, 'backend.renotify');
            self::assertTrue(JemRegistrationTransition::dispatchStatusMail(JemFactory::$dispatcher, $row, $transition, true, true, true));
        }
        $email = $uid ? 'attendee@example.invalid' : 'guest@example.invalid';
        self::assertSame([$email, $email], PipelineBoundary::$handoffs);
        self::assertEquals($before, $row);
        if (RENOTIFY_PERSISTENT) {
            self::assertCount(2, JemNotificationService::$rows);
            foreach (JemNotificationService::$rows as $notification) {
                self::assertSame('admin_resend', $notification->source);
                self::assertSame(9, $notification->created_by);
                self::assertSame(1, $notification->revision);
            }
        }
    }

    /** @return void Automatic transitions retain their recipient matrix and 5.1 persistence deduplication. */
    #[DataProvider('statuses')]
    public function testAutomaticTransitionRemainsSeparateFromResending(int $status, int $waiting): void
    {
        $row = fixtureRegistration(41, $status, $waiting);
        $before = clone $row;
        $before->status = 0;
        PipelineBoundary::$notifyAdmin = true;
        for ($call = 0; $call < 2; $call++) {
            $transition = JemRegistrationTransition::create($before, $row, 9, 'automatic');
            self::assertTrue(JemRegistrationTransition::dispatchStatusMail(JemFactory::$dispatcher, $row, $transition));
        }
        $expected = ['attendee@example.invalid', 'organiser@example.invalid'];
        self::assertSame(RENOTIFY_PERSISTENT ? $expected : array_merge($expected, $expected), PipelineBoundary::$handoffs);
        if (RENOTIFY_PERSISTENT) {
            foreach (JemNotificationService::$rows as $notification) {
                self::assertSame('automatic', $notification->source);
            }
        }
    }

    /** @return iterable<string, array{int, string}> Mailer failure paths for both notification hooks. */
    public static function failures(): iterable
    {
        foreach ([0, 1] as $waiting) {
            foreach (['false', 'throw', 'error', 'empty email', 'invalid email'] as $failure) {
                yield "$waiting $failure" => [$waiting, $failure];
            }
        }
    }

    /** @return void A failed or missing handoff must not be reported as a successful resend. */
    #[DataProvider('failures')]
    public function testFailuresAreReturnedToTheCaller(int $waiting, string $failure): void
    {
        $row = fixtureRegistration(41, 1, $waiting);
        $transition = JemRegistrationTransition::create($row, $row, 9, 'backend.renotify');
        if (str_contains($failure, 'email')) {
            PipelineBoundary::$emails[41] = $failure === 'empty email' ? '' : 'invalid';
        } else {
            PipelineBoundary::$failures[41] = $failure;
        }
        self::assertFalse(JemRegistrationTransition::dispatchStatusMail(JemFactory::$dispatcher, $row, $transition, true, true, true));
        self::assertCount(str_contains($failure, 'email') ? 0 : 1, PipelineBoundary::$handoffs);
    }

    /** @return iterable<string, array{array, bool}> Only an explicit positive result is accepted. */
    public static function handlerResults(): iterable
    {
        yield 'no handler' => [[], false];
        yield 'no result' => [[null], false];
        yield 'failure' => [[false], false];
        yield 'success' => [[true], true];
        yield 'another passive plugin' => [[true, null], true];
        yield 'mixed results' => [[true, false], false];
    }

    /** @return void Dispatching a hook alone is not evidence of a successful resend. */
    #[DataProvider('handlerResults')]
    public function testResendRequiresHandlerSuccess(array $results, bool $expected): void
    {
        $row = fixtureRegistration(41);
        $dispatcher = new class ($results) {
            public function __construct(private array $results) {}
            public function triggerEvent($name, $args): array { return $this->results; }
        };
        $transition = JemRegistrationTransition::create($row, $row, 9, 'test');
        self::assertSame($expected, JemRegistrationTransition::dispatchStatusMail($dispatcher, $row, $transition, true, true, true));
        self::assertTrue(JemRegistrationTransition::dispatchStatusMail($dispatcher, $row, $transition, true, true));
    }

    /** @return void Exceptions are reported as resend failures without changing automatic exception handling. */
    public function testExplicitResendCatchesAHandlerException(): void
    {
        $row = fixtureRegistration(41);
        $transition = JemRegistrationTransition::create($row, $row, 9, 'test');
        $dispatcher = new class {
            public function triggerEvent($name, $args): array { throw new LogicException('Fixture handler failure.'); }
        };
        self::assertFalse(JemRegistrationTransition::dispatchStatusMail($dispatcher, $row, $transition, true, true, true));
        self::assertCount(1, JemHelper::$logs);
        $this->expectException(LogicException::class);
        JemRegistrationTransition::dispatchStatusMail($dispatcher, $row, $transition, true, true);
    }

    /** @return iterable<string, array{string, string}> Frontend and backend task outcomes. */
    public static function controllerCases(): iterable
    {
        foreach (['BE', 'FE'] as $side) {
            foreach (['success', 'partial failure', 'all failed', 'disabled', 'invalid email', 'empty', 'token', 'permission'] as $scenario) {
                yield "$side $scenario" => [$side, $scenario];
            }
        }
    }

    /** @return void Tasks deduplicate selections, preserve guards and count only accepted mail handoffs. */
    #[DataProvider('controllerCases')]
    public function testTaskFeedbackMatchesTheActualResult(string $side, string $scenario): void
    {
        $controller = $side === 'BE' ? new BackendController() : new FrontendController();
        $controller->rows = [41 => fixtureRegistration(41), 42 => fixtureRegistration(42, 1, 1)];
        $before = serialize($controller->rows);
        Factory::$app->input->values = ['eventid' => 42, 'cid' => [41, 42, 41], 'registration_ids' => [41, 42, 41], 'Itemid' => 7];
        if ($scenario === 'partial failure') { PipelineBoundary::$failures[42] = 'false'; }
        if ($scenario === 'all failed') { PipelineBoundary::$failures = [41 => 'false', 42 => 'throw']; }
        if ($scenario === 'disabled') { PluginHelper::$enabled = false; }
        if ($scenario === 'invalid email') { PipelineBoundary::$emails = [41 => 'invalid', 42 => '']; }
        if ($scenario === 'empty') { Factory::$app->input->values['cid'] = Factory::$app->input->values['registration_ids'] = []; }
        if ($scenario === 'token') { Session::$valid = false; }
        if ($scenario === 'permission') { ControllerBoundary::$allowed = false; }
        if (in_array($scenario, ['token', 'permission'], true)) {
            try {
                $controller->renotify();
                self::fail('The guard must reject this request.');
            } catch (RuntimeException $error) {
                self::assertSame(403, $error->getCode());
            }
            self::assertSame([], JemFactory::$dispatcher->calls);
            self::assertSame([], PipelineBoundary::$handoffs);
            return;
        }
        $controller->renotify();
        self::assertSame(1, Session::$checks);
        self::assertSame(1, $controller->guardCalls);
        self::assertSame($before, serialize($controller->rows));
        if ($scenario === 'empty') {
            self::assertStringContainsString('JERROR_NO_ITEMS_SELECTED', $controller->redirect[1]);
        } else {
            $sent = $scenario === 'success' ? 2 : ($scenario === 'partial failure' ? 1 : 0);
            self::assertStringContainsString('COM_JEM_ATTENDEE_REGISTRATION_RENOTIFIED_N:' . $sent, $controller->redirect[1]);
            if (in_array($scenario, ['partial failure', 'all failed', 'invalid email'], true)) {
                self::assertStringContainsString('COM_JEM_ATTENDEE_REGISTRATION_RENOTIFY_FAILED_N:' . (2 - $sent), $controller->redirect[1]);
            }
        }
        self::assertSame($scenario === 'success' ? 'message' : 'warning', $controller->redirect[2]);
        self::assertCount(in_array($scenario, ['disabled', 'empty'], true) ? 0 : 2, JemFactory::$dispatcher->calls);
        if ($scenario === 'disabled') {
            self::assertSame([['COM_JEM_GLOBAL_MAILERPLUGIN_DISABLED', 'notice']], Factory::$app->messages);
        }
    }

    /** @return void Backend event scope must not be bypassed by submitting a different registration ID. */
    public function testBackendIgnoresOtherEventRegistrations(): void
    {
        $controller = new BackendController();
        $controller->rows = [41 => fixtureRegistration(41, 1, 0, 99)];
        Factory::$app->input->values = ['eventid' => 42, 'cid' => [41]];
        $controller->renotify();
        self::assertSame([], JemFactory::$dispatcher->calls);
        self::assertStringContainsString('RENOTIFIED_N:0', $controller->redirect[1]);
    }

    /** @return void Invalid reservations and unforced unchanged transitions must not trigger a status resend. */
    public function testInvalidRegistrationAndSilentUnchangedTransition(): void
    {
        foreach ([0, -1] as $id) {
            $row = fixtureRegistration($id);
            $transition = JemRegistrationTransition::create($row, $row, 9, 'test');
            self::assertFalse(JemRegistrationTransition::dispatchStatusMail(JemFactory::$dispatcher, $row, $transition, true, true, true));
        }
        $row = fixtureRegistration(41);
        $transition = JemRegistrationTransition::create($row, $row, 9, 'automatic');
        self::assertFalse(JemRegistrationTransition::dispatchStatusMail(JemFactory::$dispatcher, $row, $transition));
        self::assertSame([], JemFactory::$dispatcher->calls);
    }
}
