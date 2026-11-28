<?php
/** Isolated session, ACL and notification boundaries for the actual batch methods. */
declare(strict_types=1);

namespace JemProject\Tests\AttendeeBatch;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Language;
use Joomla\CMS\MVC\Controller\BaseController;
use Joomla\Input\Input;

/** Synthetic administrator request; no installed Joomla site is bootstrapped. */
final class Application
{
    public Input $input;
    public array $messages = [];

    /** @param array $request Synthetic submitted task and registration IDs. */
    public function __construct(array $request = [])
    {
        $this->input = new Input($request);
    }

    /** @return object Authenticated test administrator. */
    public function getIdentity(): object
    {
        return (object) ['id' => 99];
    }

    /** @return Language Real Joomla language and checkout translations. */
    public function getLanguage(): Language
    {
        return Factory::$language;
    }

    /** @param string $text Message. @param string $type Severity. @return void */
    public function enqueueMessage($text, $type = 'message'): void
    {
        $this->messages[] = ['text' => $text, 'type' => $type];
    }
}

/** Controlled store boundary for feedback tests, also the model extraction shell. */
class Model
{
    public array $rows = [];
    public string $error = '';
    public bool $success = false;
    public int $calls = 0;
    private int $id = 0;

    /** @param int $id Selected registration. @return void */
    public function setId($id): void { $this->id = (int) $id; }
    /** @return object Stored row or an empty result for an invalid selection. */
    public function getData(): object { return (object) ($this->rows[$this->id] ?? []); }
    /** @param string $error Model failure. @return void */
    public function setError($error): void { $this->error = (string) $error; }
    /** @return string Current model error. */
    public function getError(): string { return $this->error; }
    /** @param array $pks Selection. @param int $value Status. @param int $eventId Event. @return bool */
    public function setStatus($pks, $value = 1, $eventId = 0)
    {
        ++$this->calls;
        return $this->success;
    }
}

/** Uses Joomla's real redirect setter; authentication and HTTP transport are boundaries. */
class ControllerShell extends BaseController
{
    public Model $model;

    /** @param Model $model Controlled persistence result. */
    public function __construct(Model $model)
    {
        $this->model = $model;
        $this->task = Factory::getApplication()->input->getCmd('task', 'setAttending');
    }

    /** @return void This fixture represents an authorised administrator. */
    protected function assertCanManageAttendees(): void {}
    /** @param int $id Event. @return void Pricing permission is outside feedback scope. */
    protected function assertCommerceMutationAllowedForEvent($id): void {}
    /** @param string $name Model. @param string $prefix Prefix. @param array $config Options. @return Model */
    public function getModel($name = '', $prefix = '', $config = []) { return $this->model; }

    /** @return string Deliver the stored redirect message without an HTTP request. */
    public function finish(): string
    {
        if ($this->message !== null && $this->message !== '') {
            Factory::getApplication()->enqueueMessage($this->message, $this->messageType);
        }
        return $this->redirect;
    }
}

final class Session
{
    /** @return bool Valid authenticated request in this fixture. */
    public static function checkToken(): bool { return true; }
}
final class Route
{
    /** @param string $url Redirect destination. @param bool $xhtml Escape flag. @return string */
    public static function _($url, $xhtml = true): string { return $url; }
}
final class Log
{
    public const ERROR = 3;
    public const DEBUG = 7;
}
final class JemHelper
{
    public static array $reconciled = [];
    /** @param mixed ...$args Log arguments. @return void No installed log targets. */
    public static function addLogEntry(...$args): void {}
    /** @param mixed ...$args Released capacity. @return void Record without actual promotions. */
    public static function reconcileWaitingList(...$args): void { self::$reconciled[] = $args; }
}
final class PluginHelper
{
    /** @param mixed ...$args Plugin group. @return void No external notifications. */
    public static function importPlugin(...$args): void {}
}
final class Dispatcher
{
    public static array $events = [];
    /** @return self Controlled delivery boundary. */
    public static function getDispatcher(): self { return new self(); }
    /** @param string $name Event name. @param array $args Payload. @return void */
    public function triggerEvent($name, $args): void { self::$events[] = [$name, $args]; }
}

/** @param string $class Source class. @return string Unchanged setStatus method from this checkout. */
function statusMethod(string $class): string
{
    $method = new \ReflectionMethod($class, 'setStatus');
    $lines = preg_split('/\r\n|\n|\r/', file_get_contents($method->getFileName()));
    return implode("\n", array_slice($lines, $method->getStartLine() - 1,
        $method->getEndLine() - $method->getStartLine() + 1));
}

/** @return void Load actual JEM methods with isolated infrastructure boundaries. */
function loadMethods(): void
{
    require_once JEM_TEST_ROOT . '/admin/controllers/attendees.php';
    require_once JEM_TEST_ROOT . '/admin/models/attendee.php';
    require_once JEM_TEST_ROOT . '/site/classes/registrationtransition.class.php';
    require_once JEM_TEST_ROOT . '/site/classes/registrationaccesspolicy.class.php';
    $imports = 'namespace JemProject\\Tests\\AttendeeBatch;
        use Joomla\\CMS\\Factory;
        use Joomla\\CMS\\Language\\Text;
        use Joomla\\Utilities\\ArrayHelper;
        use JemRegistrationTransition;
        use JemRegistrationAccessPolicy;
        use JemProject\\Tests\\AttendeeBatch\\Dispatcher as JemFactory;
        use RuntimeException;
        use Exception;
        use Throwable;';
    eval($imports . 'class Controller extends ControllerShell {' . statusMethod('JemControllerAttendees') . '}');
    eval($imports . 'class StoredModel extends Model {' . statusMethod('JemModelAttendee') . '}');
}

/** @param string $root Installed Joomla library location. @return void Read-only framework setup. */
function bootstrap(string $root): void
{
    $loader = require $root . '/libraries/vendor/autoload.php';
    $loader->addPsr4('Joomla\\CMS\\', $root . '/libraries/src');
    define('JPATH_ROOT', $root);
    define('JPATH_BASE', $root . '/administrator');
    define('JPATH_CACHE', sys_get_temp_dir());
    define('JDEBUG', false);
    Factory::$application = new Application();
    Factory::$language = new Language('en-GB', false);
    Factory::$language->load('joomla', $root . '/administrator', 'en-GB', true);
    Factory::$language->load('com_jem', JEM_TEST_ROOT . '/admin', 'en-GB', true);
    loadMethods();
}
