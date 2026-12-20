<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\CMS\Table\Table;
use Joomla\Database\DatabaseInterface;
use Joomla\Registry\Registry;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use PHPUnit\Framework\TestCase;

/** Exercise the category editor against disposable rows, with explicit per-asset grants. */
#[RunTestsInSeparateProcesses]
#[PreserveGlobalState(false)]
final class CategoryEditPolicyTest extends TestCase
{
    private DatabaseInterface $db;
    private object $user;
    private object $model;

    protected function setUp(): void
    {
        $root = rtrim((string) getenv('JEM_TEST_JOOMLA_ROOT'), '/\\');
        if (!is_file($root . '/libraries/vendor/autoload.php') || !extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires Joomla libraries and pdo_sqlite. No installation is modified.');
        }

        $loader = require $root . '/libraries/vendor/autoload.php';
        $loader->addPsr4('Joomla\\CMS\\', $root . '/libraries/src');
        require_once JEM_TEST_ROOT . '/tests/Support/recurrence_source_stream.php';
        stream_wrapper_register('jemrecurrence', RecurrenceSourceStream::class);
        define('JPATH_SITE', 'jemrecurrence://site');
        define('JPATH_ADMINISTRATOR', JPATH_SITE . '/administrator');
        define('JPATH_ROOT', JPATH_SITE);
        define('JPATH_BASE', JPATH_ADMINISTRATOR);
        require_once JEM_TEST_ROOT . '/site/factory.php';
        require_once JEM_TEST_ROOT . '/admin/models/category.php';

        $this->db = new class (['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 't_']) extends \Joomla\Database\Sqlite\SqliteDriver {
            public static function isSupported() { return extension_loaded('pdo_sqlite'); }
            public function escape($text, $extra = false)
            {
                $this->connect();
                return substr($this->connection->quote((string) $text), 1, -1);
            }
        };
        $this->db->setQuery('CREATE TABLE t_jem_config (keyname TEXT, value TEXT)')->execute();
        $this->db->setQuery('CREATE TABLE t_jem_categories (
            id INTEGER PRIMARY KEY, parent_id INTEGER, catname TEXT, published INTEGER, created_user_id INTEGER,
            lft INTEGER, rgt INTEGER, level INTEGER, path TEXT, image TEXT, image_metadata TEXT, image_path TEXT,
            alias TEXT, metadata TEXT, color TEXT, groupid INTEGER, custom_fields TEXT
        )')->execute();
        foreach ([[1, 0, 0, 11], [2, 1, 1, 8], [3, 2, 2, 5], [4, 3, 3, 4], [5, 2, 6, 7], [6, 1, 9, 10]] as [$id, $parent, $lft, $rgt]) {
            $row = (object) ['id' => $id, 'parent_id' => $parent, 'catname' => 'Category ' . $id,
                'published' => $id === 3 ? 0 : 1, 'lft' => $lft, 'rgt' => $rgt, 'created_user_id' => 17];
            $this->db->insertObject('#__jem_categories', $row);
        }
        $container = new \Joomla\DI\Container();
        $container->set('DatabaseDriver', $this->db, true);
        $container->alias(DatabaseInterface::class, 'DatabaseDriver');
        (new ReflectionProperty(Factory::class, 'container'))->setValue(null, $container);
        (new ReflectionProperty(\Joomla\CMS\Plugin\PluginHelper::class, 'plugins'))->setValue(null, []);
        Factory::$language = (new ReflectionClass(\Joomla\CMS\Language\Language::class))->newInstanceWithoutConstructor();

        $this->user = new class extends JemUser {
            public array $grants = ['com_jem' => ['jem.categories.access'], 'com_jem.category.3' => ['core.edit']];

            public function __construct() { $this->id = 17; }
            public function authorise($action, $assetname = null)
            {
                return in_array($action, $this->grants[$assetname] ?? [], true);
            }
        };
        (new ReflectionProperty(JemUserAbstract::class, 'instances_jemuser'))->setValue(null, [17 => $this->user]);
        Factory::$application = new class ($this->user) {
            public \Joomla\Input\Input $input;
            public function __construct(private object $user) { $this->input = new \Joomla\Input\Input(); }
            public function getSession() { return $this; }
            public function get($name, $default = null) { return $name === 'user' ? $this->user : $default; }
            public function getIdentity() { return $this->user; }
            public function isClient($name) { return $name === 'administrator'; }
            public function triggerEvent($event, $args) { return []; }
            public function getDispatcher() { return new \Joomla\Event\Dispatcher(); }
        };

        $this->model = new class ($this->db) extends JemModelCategory {
            public function __construct($db)
            {
                $this->name = 'category';
                $this->option = 'com_jem';
                $this->state = new Registry();
                $this->__state_set = true;
                $this->setDatabase($db);
            }

            public function getTable($type = 'Category', $prefix = 'JemTable', $config = [])
            {
                // SQL load/bind/store are native. Tree rebuilding and image processing are separate concerns.
                return new class ('#__jem_categories', 'id', $this->getDatabase()) extends Table {
                    public function setLocation($id, $position) { $this->parent_id = $id; }
                    public function rebuildPath($id) { return true; }
                    public function rebuild(...$args) { return true; }
                };
            }

            protected function loadForm($name, $source = null, $options = [], $clear = false, $xpath = null)
            {
                $form = new \Joomla\CMS\Form\Form($name);
                $form->load(file_get_contents(JEM_TEST_ROOT . '/admin/models/forms/category.xml'));
                return $form;
            }

            protected function prepareImage(array &$data, array &$uploadedPaths) { return true; }
            protected function cleanCache($group = null, $client_id = 0) {}
        };
    }

    private function row(int $id): object
    {
        return $this->db->setQuery('SELECT * FROM #__jem_categories WHERE id = ' . $id)->loadObject();
    }

    private function save(int $id, int $parent, int $state = 1): bool
    {
        return $this->model->save(['id' => $id, 'parent_id' => $parent, 'catname' => 'Revised',
            'alias' => 'updated', 'published' => $state]);
    }

    public function testEditorKeepsStoredDecisionAndCanStillRename(): void
    {
        $this->user->grants['com_jem.category.2'] = ['core.edit.state'];
        foreach ([0, 1, 2, -2] as $state) {
            $this->db->setQuery('UPDATE #__jem_categories SET published = ' . $state . ' WHERE id = 3')->execute();
            self::assertTrue($this->save(3, 2, $state === 1 ? 0 : 1));
            self::assertSame($state, (int) $this->row(3)->published);
            self::assertSame('Revised', $this->row(3)->catname);
        }
    }

    public function testChildUsesItsOwnPublicationPermission(): void
    {
        $this->user->grants['com_jem.category.3'][] = 'core.edit.state';
        self::assertTrue($this->save(3, 2));
        self::assertSame(1, (int) $this->row(3)->published);
    }

    public function testNewCategoryUsesTheSelectedParentOrComponent(): void
    {
        $this->user->grants['com_jem'][] = 'core.create';
        $this->user->grants['com_jem.category.2'] = ['core.create', 'core.edit.state'];
        $this->user->grants['com_jem.category.6'] = ['core.create'];
        foreach ([2 => 1, 6 => 0, 1 => 0] as $parent => $expected) {
            self::assertTrue($this->save(0, $parent));
            $new = $this->row((int) $this->model->getState('category.id'));
            self::assertSame($expected, (int) $new->published);
            self::assertSame($parent, (int) $new->parent_id);
        }
    }

    public function testMoveRequiresStateOnSourceAndCreateOnDestination(): void
    {
        self::assertFalse($this->save(3, 6));
        $this->user->grants['com_jem.category.6'] = ['core.create'];
        self::assertFalse($this->save(3, 6));
        self::assertSame(2, (int) $this->row(3)->parent_id);
        $this->user->grants['com_jem.category.3'][] = 'core.edit.state';
        self::assertFalse($this->save(3, 5));
        self::assertTrue($this->save(3, 6));
        self::assertSame(6, (int) $this->row(3)->parent_id);
    }

    public function testCopyUsesDestinationAndLeavesSourceUntouched(): void
    {
        $this->user->grants['com_jem.category.3'][] = 'core.edit.state';
        $this->user->grants['com_jem.category.6'] = ['core.create'];
        Factory::$application->input->set('task', 'save2copy');
        $this->model->setState('category.id', 3);
        $before = $this->row(3);
        self::assertTrue($this->save(0, 6));
        $copy = $this->row((int) $this->model->getState('category.id'));
        self::assertNotSame(3, (int) $copy->id);
        self::assertSame(0, (int) $copy->published);
        self::assertEquals($before, $this->row(3));
    }
}
