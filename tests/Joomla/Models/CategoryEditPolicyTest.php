<?php

declare(strict_types=1);

use Joomla\CMS\Factory;
use Joomla\CMS\Table\Nested;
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
            public static function isSupported()
            {
                return extension_loaded('pdo_sqlite');
            }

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
            alias TEXT, metadata TEXT, color TEXT, groupid INTEGER, custom_fields TEXT,
            created_time TEXT, modified_time TEXT, title TEXT
        )')->execute();
        $tree = [
            [1, 0, 0, 11, 0], [2, 1, 1, 8, 1], [3, 2, 2, 5, 2],
            [4, 3, 3, 4, 3], [5, 2, 6, 7, 2], [6, 1, 9, 10, 1],
        ];
        foreach ($tree as [$id, $parent, $lft, $rgt, $level]) {
            $row = (object) [
                'id' => $id,
                'parent_id' => $parent,
                'catname' => 'Category ' . $id,
                'alias' => 'category-' . $id,
                'published' => $id === 3 ? 0 : 1,
                'lft' => $lft,
                'rgt' => $rgt,
                'level' => $level,
                'created_user_id' => 17,
            ];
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

            public function __construct()
            {
                $this->id = 17;
            }

            public function authorise($action, $assetname = null)
            {
                return in_array($action, $this->grants[$assetname] ?? [], true);
            }
        };
        (new ReflectionProperty(JemUserAbstract::class, 'instances_jemuser'))->setValue(null, [17 => $this->user]);
        Factory::$application = new class ($this->user) {
            public \Joomla\Input\Input $input;

            public function __construct(private object $user)
            {
                $this->input = new \Joomla\Input\Input();
            }

            public array $messages = [];
            public array $deletions = [];

            public function enqueueMessage($text, $type = 'message')
            {
                $this->messages[] = [$text, $type];
            }

            public function getSession()
            {
                return $this;
            }

            public function get($name, $default = null)
            {
                return $name === 'user' ? $this->user : $default;
            }

            public function getIdentity()
            {
                return $this->user;
            }

            public function isClient($name)
            {
                return $name === 'administrator';
            }

            public function triggerEvent($event, $args)
            {
                if ($event === 'onContentAfterDelete') {
                    $item = $args['subject'];
                    $this->deletions[] = [$args['context'], (int) $item->id, $item->catname ?? $item->name];
                }

                return [];
            }

            public function getDispatcher()
            {
                return new \Joomla\Event\Dispatcher();
            }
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
                // Use Joomla nested-set writes and path rebuilding with an in-memory database.
                return new class ('#__jem_categories', 'id', $this->getDatabase()) extends Nested {
                    public function store($updateNulls = false)
                    {
                        // SQLite requires NULL for auto-increment, whereas MySQL accepts zero.
                        if (empty($this->id)) {
                            $this->id = null;
                        }

                        return parent::store($updateNulls);
                    }
                };
            }

            protected function loadForm($name, $source = null, $options = [], $clear = false, $xpath = null)
            {
                $form = new \Joomla\CMS\Form\Form($name);
                $form->load(file_get_contents(JEM_TEST_ROOT . '/admin/models/forms/category.xml'));

                return $form;
            }

            protected function prepareImage(array &$data, array &$uploadedPaths)
            {
                return true;
            }

            protected function cleanCache($group = null, $client_id = 0)
            {
            }
        };
    }

    private function row(int $id): object
    {
        return $this->db->setQuery('SELECT * FROM #__jem_categories WHERE id = ' . $id)->loadObject();
    }

    private function save(int $id, int $parent, int $state = 1): bool
    {
        return $this->model->save([
            'id' => $id,
            'parent_id' => $parent,
            'catname' => 'Revised',
            'alias' => 'updated',
            'published' => $state,
        ]);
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
        $states = [0, 1, 2, -2];
        foreach ([false, true] as $canPublish) {
            $this->user->grants['com_jem.category.3'] = $canPublish ? ['core.edit', 'core.edit.state'] : ['core.edit'];
            foreach ($states as $before) {
                foreach ($states as $requested) {
                    $this->db->setQuery('UPDATE #__jem_categories SET published = ' . $before . ' WHERE id = 3')->execute();
                    self::assertTrue($this->save(3, 2, $requested));
                    self::assertSame($canPublish ? $requested : $before, (int) $this->row(3)->published);
                }
            }
        }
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
        self::assertGreaterThan(6, (int) $copy->id);
        self::assertSame(0, (int) $copy->published);
        self::assertEquals($before, $this->row(3));
    }

    public function testFormReflectsRecordAndParentPermissions(): void
    {
        $this->user->grants['com_jem.category.2'] = ['core.create', 'core.edit.state'];
        $edit = $this->model->getForm(['id' => 3, 'parent_id' => 2]);
        self::assertSame('true', $edit->getFieldAttribute('published', 'disabled'));
        self::assertSame('unset', $edit->getFieldAttribute('published', 'filter'));
        self::assertSame('true', $edit->getFieldAttribute('created_user_id', 'disabled'));
        self::assertSame('true', $edit->getFieldAttribute('parent_id', 'parent'));
        $new = $this->model->getForm(['id' => 0, 'parent_id' => 2]);
        self::assertNull($new->getFieldAttribute('published', 'disabled'));
        $new = $this->model->getForm(['id' => 0, 'parent_id' => 1]);
        self::assertSame(0, (int) $new->getValue('published', null, 1));
        $this->user->grants['com_jem'][] = 'core.admin';
        $admin = $this->model->getForm(['id' => 3, 'parent_id' => 2]);
        self::assertNull($admin->getFieldAttribute('created_user_id', 'disabled'));
        self::assertNull($admin->getFieldAttribute('published', 'disabled'));
    }

    public function testCurrentParentRemainsAvailableWhileInvalidDestinationsAreExcluded(): void
    {
        require_once JEM_TEST_ROOT . '/admin/models/fields/categoryedit.php';
        Factory::$application->input->set('id', 3);
        $form = $this->model->getForm(['id' => 3, 'parent_id' => 2]);
        $form->setValue('parent_id', null, 2);
        $field = new class extends JFormFieldCategoryEdit {
            public function choices(): array
            {
                return array_map('intval', array_column($this->getOptions(), 'value'));
            }
        };
        $field->setForm($form);
        $field->setup($form->getXml()->xpath('//field[@name="parent_id"]')[0], 2);
        $this->user->grants['com_jem'][] = 'core.create';
        $this->user->grants['com_jem.category.4'] = ['core.create'];
        $this->user->grants['com_jem.category.6'] = ['core.create'];
        self::assertSame([2], $field->choices());
        $this->user->grants['com_jem.category.3'][] = 'core.edit.state';
        self::assertSame([1, 2, 6], $field->choices());
    }

    public function testOwnershipAndOmittedStateRemainStable(): void
    {
        $this->user->grants['com_jem.category.3'][] = 'core.edit.state';
        $data = ['id' => 3, 'catname' => 'Revised', 'created_user_id' => 18];
        self::assertTrue($this->model->save($data));
        self::assertSame(17, (int) $this->row(3)->created_user_id);
        self::assertSame(2, (int) $this->row(3)->parent_id);
        self::assertSame(0, (int) $this->row(3)->published);
        $this->user->grants['com_jem'][] = 'core.admin';
        self::assertTrue($this->model->save($data));
        self::assertSame(18, (int) $this->row(3)->created_user_id);
    }

    public function testAdminCanPublishAtRootButCannotBuildCyclesOrUseMissingRows(): void
    {
        $this->user->grants['com_jem'] = ['core.admin'];
        $before = $this->row(3);
        foreach ([0, 3, 4, 99] as $parent) {
            self::assertFalse($this->save(3, $parent));
            self::assertEquals($before, $this->row(3));
        }
        self::assertFalse($this->save(99, 2));
        self::assertTrue($this->save(3, 1));
        self::assertSame(1, (int) $this->row(3)->parent_id);
        self::assertSame(1, (int) $this->row(3)->published);
    }

    public function testCreateRequiresDestinationPermissionAndUsesRootState(): void
    {
        self::assertFalse($this->save(0, 2));
        $this->user->grants['com_jem'] = ['jem.categories.access', 'core.create', 'core.edit.state'];
        self::assertTrue($this->save(0, 1));
        $new = $this->row((int) $this->model->getState('category.id'));
        self::assertGreaterThan(6, (int) $new->id);
        self::assertSame(1, (int) $new->published);
    }

    public function testDeleteRejectsEmptyMissingAndMixedSelectionsWithoutRemovingRows(): void
    {
        $this->db->setQuery('CREATE TABLE t_jem_cats_event_relations (catid INTEGER)')->execute();
        $this->user->grants['com_jem'][] = 'core.admin';
        foreach ([[], [0], [999999], [2, 999999]] as $ids) {
            self::assertFalse($this->model->delete($ids));
            self::assertSame(
                $ids && $ids !== [0] ? 'COM_JEM_CATEGORIES_NOT_FOUND' : 'COM_JEM_CATEGORIES_NO_ITEM_SELECTED',
                $this->model->getError()
            );
        }
        self::assertSame(6, (int) $this->db->setQuery('SELECT COUNT(*) FROM t_jem_categories')->loadResult());
    }

    public function testDeleteReportsQueryFailureWithoutExposingDatabaseDetails(): void
    {
        // The relations table is deliberately absent.
        $ids = [2];
        self::assertFalse($this->model->delete($ids));
        self::assertSame('COM_JEM_DATABASE_OPERATION_FAILED', $this->model->getError());
        self::assertSame(3, (int) $this->row(4)->parent_id);
    }

    public function testAssignedCategoryReportsAnErrorAndPreventsPartialDeletion(): void
    {
        $this->db->setQuery('CREATE TABLE t_jem_cats_event_relations (catid INTEGER)')->execute();
        $this->db->setQuery('INSERT INTO t_jem_cats_event_relations VALUES (4)')->execute();
        $this->user->grants['com_jem'][] = 'core.admin';
        foreach ([[4], [2, 3], [4, 6]] as $ids) {
            self::assertFalse($this->model->delete($ids));
            self::assertSame('COM_JEM_EVENT_ASSIGNED_CATEGORY', $this->model->getError());
            self::assertSame([], Factory::$application->deletions);
            self::assertSame(6, (int) $this->db->setQuery('SELECT COUNT(*) FROM t_jem_categories')->loadResult());
        }
    }

    public function testDeletionNotifiesOncePerCategoryIncludingImplicitDescendants(): void
    {
        $this->db->setQuery('CREATE TABLE t_jem_cats_event_relations (catid INTEGER)')->execute();
        $this->user->grants['com_jem'][] = 'core.admin';
        $ids = [3, 2, 4, 3];
        self::assertNotFalse($this->model->delete($ids));
        $deleted = Factory::$application->deletions;
        sort($deleted);
        self::assertSame([
            ['com_jem.category', 2, 'Category 2'],
            ['com_jem.category', 3, 'Category 3'],
            ['com_jem.category', 4, 'Category 4'],
            ['com_jem.category', 5, 'Category 5'],
        ], $deleted);
        self::assertSame([1, 6], array_map('intval', $this->db->setQuery('SELECT id FROM t_jem_categories ORDER BY id')->loadColumn()));
    }

    public function testDeletionRetainsNotificationsForCompletedTreesWhenAnotherFails(): void
    {
        $this->db->setQuery('CREATE TABLE t_jem_cats_event_relations (catid INTEGER)')->execute();
        $this->db->setQuery("CREATE TRIGGER refuse_delete BEFORE DELETE ON t_jem_categories
            WHEN OLD.id = 6 BEGIN SELECT RAISE(ABORT, 'Deletion refused'); END")->execute();
        $this->user->grants['com_jem'][] = 'core.admin';
        $ids = [3, 6];
        self::assertFalse($this->model->delete($ids));
        self::assertSame([
            ['com_jem.category', 3, 'Category 3'],
            ['com_jem.category', 4, 'Category 4'],
        ], Factory::$application->deletions);
        self::assertSame('Category 6', $this->row(6)->catname);
    }

    public function testBatchCopyUsesJemTreeAndMapsOnlySelectedIds(): void
    {
        $this->user->grants['com_jem'][] = 'core.admin';
        $copy = new ReflectionMethod($this->model, 'batchCopy');
        $ids = $copy->invoke($this->model, 0, [4, 2], []);
        self::assertIsArray($ids, $this->model->getError() ?: '');
        self::assertSame([2, 4], array_keys($ids));
        self::assertSame(10, (int) $this->db->setQuery('SELECT COUNT(*) FROM t_jem_categories')->loadResult());
        self::assertSame(1, (int) $this->row($ids[2])->parent_id);
        self::assertNotSame('Category 2', $this->row($ids[2])->catname);
        self::assertNotSame('category-2', $this->row($ids[2])->alias);
        $child = $this->row((int) $this->row($ids[4])->parent_id);
        self::assertSame($ids[2], (int) $child->parent_id);
        self::assertSame('Category 3', $child->catname);
        self::assertSame($child->path . '/category-4', $this->row($ids[4])->path);
        self::assertLessThan($child->lft, $this->row($ids[2])->lft);
        self::assertGreaterThan($child->rgt, $this->row($ids[2])->rgt);
        self::assertSame(3, (int) $this->row(4)->parent_id);
    }

    public function testBatchValidatesDestinationAndKeepsSelectedDescendantsTogether(): void
    {
        $move = new ReflectionMethod($this->model, 'batchMove');
        $copy = new ReflectionMethod($this->model, 'batchCopy');
        self::assertFalse($copy->invoke($this->model, 6, [3], []));
        self::assertFalse($move->invoke($this->model, 6, [3], []));
        $this->user->grants['com_jem'][] = 'core.admin';
        self::assertFalse($copy->invoke($this->model, 999999, [3], []));
        self::assertFalse($move->invoke($this->model, 4, [3], []));
        self::assertFalse($move->invoke($this->model, 6, [3, 999999], []));
        self::assertSame(2, (int) $this->row(3)->parent_id);
        self::assertTrue($move->invoke($this->model, 6, [4, 3], []));
        self::assertSame(6, (int) $this->row(3)->parent_id);
        self::assertSame(3, (int) $this->row(4)->parent_id);
        self::assertStringEndsWith('category-6/category-3/category-4', $this->row(4)->path);
    }

    public function testFailureRemovingMembersRollsBackGroupDeletion(): void
    {
        require_once JEM_TEST_ROOT . '/admin/models/groups.php';
        $groups = (new ReflectionClass(JemModelGroups::class))->newInstanceWithoutConstructor();
        $groups->setDatabase($this->db);
        $this->db->setQuery('CREATE TABLE t_jem_groups (id INTEGER PRIMARY KEY, name TEXT)')->execute();
        $this->db->setQuery("INSERT INTO t_jem_groups VALUES (2, 'Editors'), (3, 'Staff')")->execute();
        self::assertFalse($groups->delete([2]));
        self::assertSame([], Factory::$application->deletions);
        self::assertSame('COM_JEM_DATABASE_OPERATION_FAILED', $groups->getError());
        self::assertSame(2, (int) $this->db->setQuery('SELECT COUNT(*) FROM t_jem_groups')->loadResult());
        $this->db->setQuery('CREATE TABLE t_jem_groupmembers (group_id INTEGER)')->execute();
        $this->db->setQuery('INSERT INTO t_jem_groupmembers VALUES (2), (3)')->execute();
        self::assertTrue($groups->delete([2, 2, 999999]));
        self::assertTrue($groups->delete([2]));
        self::assertSame([['com_jem.group', 2, 'Editors']], Factory::$application->deletions);
        self::assertSame(3, (int) $this->db->setQuery('SELECT id FROM t_jem_groups')->loadResult());
        self::assertSame(3, (int) $this->db->setQuery('SELECT group_id FROM t_jem_groupmembers')->loadResult());
    }

    public function testCategoryFieldReturnsEmptyOptionsOnQueryFailure(): void
    {
        require_once JEM_TEST_ROOT . '/admin/models/fields/categoryedit.php';
        $form = $this->model->getForm(['id' => 3, 'parent_id' => 2]);
        $field = new class extends JFormFieldCategoryEdit {
            public function choices(): array
            {
                return $this->getOptions();
            }
        };
        $field->setForm($form);
        $field->setup($form->getXml()->xpath('//field[@name="parent_id"]')[0], 2);
        $this->db->setQuery('DROP TABLE t_jem_categories')->execute();
        self::assertSame([], $field->choices());
        self::assertSame([['COM_JEM_DATABASE_OPERATION_FAILED', 'warning']], Factory::$application->messages);
    }

    public function testAttendeeBindFailureReportsTheTableError(): void
    {
        require_once JEM_TEST_ROOT . '/site/models/attendee.php';
        $model = new class extends JemModelAttendee {
            public function __construct()
            {
            }

            public function getTable($type = '', $prefix = '', $config = [])
            {
                return new class {
                    public function bind($data) { return false; }
                    public function getError() { return 'Registration binding failed'; }
                };
            }
        };
        self::assertFalse($model->store([]));
        self::assertSame('Registration binding failed', $model->getError());
        self::assertSame([['Registration binding failed', 'error']], Factory::$application->messages);
    }

    public function testEventHitsHandleMissingTableAndUpdateExistingEvent(): void
    {
        (new ReflectionProperty(Factory::$language, 'metadata'))->setValue(Factory::$language, ['tag' => 'en-GB']);
        require_once JEM_TEST_ROOT . '/site/models/event.php';
        $model = (new ReflectionClass(JemModelEvent::class))->newInstanceWithoutConstructor();
        self::assertFalse($model->hit(11));
        self::assertSame('COM_JEM_DATABASE_OPERATION_FAILED', $model->getError());
        $this->db->setQuery('CREATE TABLE t_jem_events (id INTEGER, hits INTEGER, last_visit TEXT)')->execute();
        $this->db->setQuery('INSERT INTO t_jem_events VALUES (11, 3, NULL)')->execute();
        self::assertTrue($model->hit(11));
        self::assertSame(4, (int) $this->db->setQuery('SELECT hits FROM t_jem_events WHERE id = 11')->loadResult());
    }
}
