<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Log\Log;
use Joomla\CMS\Access\Rules;
use Joomla\CMS\Table\Table;
use Joomla\CMS\Language\Text;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\Registry\Registry;
use Joomla\CMS\Date\Date;
use Joomla\String\StringHelper;
use Joomla\Utilities\ArrayHelper;

/**
 * Category Model
 */
class JemModelCategory extends AdminModel
{
    /**
     * The prefix to use with controller messages.
     * @var string
     */
    protected $text_prefix = 'COM_JEM_CATEGORIES';


    /**
     * Method to test whether a record can be deleted.
     *
     * @param  object $record A record object.
     *
     * @return boolean True if allowed to delete the record. Defaults to the
     *         permission set in the component.
     */
    protected function canDelete($record)
    {
        if (!empty($record->id)) {
            if ($record->published != -2) {
                return;
            }
            $user = JemFactory::getUser();

            return $user->authorise('core.delete', 'com_jem');
        }
    }

    /**
     * Method to test whether a record can have its state changed.
     *
     * @param  object $record A record object.
     *
     * @return boolean True if allowed to change the state of the record.
     *         Defaults to the permission set in the component.
     */
    protected function canEditState($record)
    {
        $user = JemFactory::getUser();

        if ($user->authorise('core.admin', 'com_jem')) {
            return true;
        }

        // Check for existing category.
        if (!empty($record->id)) {
            return $user->authorise('core.edit.state', 'com_jem' . '.category.' . (int) $record->id);
        }
        // New category, so check against the parent.
        elseif ((int) ($record->parent_id ?? 1) > 1) {
            return $user->authorise('core.edit.state', 'com_jem' . '.category.' . (int) $record->parent_id);
        }
        // Default to component settings if neither category nor parent known.
        else {
            return $user->authorise('core.edit.state', 'com_jem');
        }
    }

    /**
     * Auto-populate the model state.
     *
     * @Note Calling getState in this method will result in recursion.
     */
    protected function populateState()
    {
        $app = Factory::getApplication('administrator');

        $parentId = $app->input->getInt('parent_id', 0);
        $this->setState('category.parent_id', $parentId);

        // Load the User state.
        $pk = (int) $app->input->getInt('id', 0);
        $this->setState($this->getName() . '.id', $pk);

        // Load the parameters.
        $params = ComponentHelper::getParams('com_jem');
        $this->setState('params', $params);
    }

    /**
     * Method to get a table object, load it if necessary.
     *
     * @param  string $type   The table name. Optional.
     * @param  string $prefix The class prefix. Optional.
     * @param  array  $config Configuration array for model. Optional.
     *
     * @return Table A Table object
     */
    public function getTable($type = 'Category', $prefix = 'JemTable', $config = array())
    {
        return Table::getInstance($type, $prefix, $config);
    }

    /**
     * Method to get a category.
     *
     * @param  integer $pk An optional id of the object to get, otherwise the id
     *                     from the model state is used.
     *
     * @return mixed Category data object on success, false on failure.
     */
    public function getItem($pk = null)
    {
        if ($result = parent::getItem($pk))
        {
            // Prime required properties.
            if (empty($result->id)) {
                $result->parent_id = $this->getState('category.parent_id');
            }

            // Convert the metadata field to an array.
            $registry = new Registry();
            $registry->loadString($result->metadata ?? '{}');
            $result->metadata = $registry->toArray();

            // Convert the created and modified dates to the site timezone
            // for display in the form.
            $tz = new DateTimeZone((string) Factory::getApplication()->get('offset', 'UTC'));

            if (intval($result->created_time)) {
                $date = new Date($result->created_time);
                $date->setTimezone($tz);
                $result->created_time = $date->toSql(true);
            }
            else {
                $result->created_time = null;
            }

            if (intval($result->modified_time)) {
                $date = new Date($result->modified_time);
                $date->setTimezone($tz);
                $result->modified_time = $date->toSql(true);
            }
            else {
                $result->modified_time = null;
            }
        }

        return $result;
    }

    /**
     * Method to get the row form.
     *
     * @param  array   $data     Data for the form.
     * @param  boolean $loadData True if the form is to load its own data
     *                           (default case), false if not.
     *
     * @return mixed A JForm object on success, false on failure
     */
    public function getForm($data = array(), $loadData = true)
    {
        // Get the form.
        $form = $this->loadForm('com_jem.category', 'category',
                                array('control' => 'jform', 'load_data' => $loadData));

        if (empty($form)) {
            return false;
        }

        $parentId = $data['parent_id'] ?? $form->getValue('parent_id', null, $this->getState('category.parent_id'));
        $record = (object) [
            'id' => (int) ($data['id'] ?? $this->getState('category.id')),
            'parent_id' => max(1, (int) $parentId),
        ];
        if (!$this->canEditState($record)) {
            $form->setFieldAttribute('published', 'disabled', 'true');
            $form->setFieldAttribute('published', 'filter', 'unset');
            if (!$record->id) {
                $form->setValue('published', null, 0);
            }
        }

        if (!JemFactory::getUser()->authorise('core.admin', 'com_jem')) {
            $form->setFieldAttribute('created_user_id', 'disabled', 'true');
            $form->setFieldAttribute('created_user_id', 'filter', 'unset');
        }

        return $form;
    }

    /**
     * Method to get the data that should be injected in the form.
     *
     * @return mixed The data for the form.
     */
    protected function loadFormData()
    {
        // Check the session for previously entered form data.
        $data = Factory::getApplication()->getUserState('com_jem.edit.category.data', array());

        if (empty($data)) {
            $data = $this->getItem();
        }

        return $data;
    }

    /**
     * Keep the stored owner and moderation decision on ordinary backend edits.
     * Moving a category requires edit state on the source and create on the destination.
     */
    private function prepareBackendCategory(array &$data, ?object $stored): bool
    {
        $user = JemFactory::getUser();
        $isAdmin = $user->authorise('core.admin', 'com_jem');
        if (!$isAdmin) {
            unset($data['rules'], $data['created_user_id']);
        }

        $parentId = (int) ($data['parent_id'] ?? $stored->parent_id ?? 1);
        $data['parent_id'] = $parentId;
        $canChangeState = $this->canEditState($stored ?? (object) ['id' => 0, 'parent_id' => $parentId]);
        if (!$canChangeState || !isset($data['published'])) {
            $data['published'] = (int) ($stored->published ?? 0);
        }

        if ($stored && $parentId === (int) $stored->parent_id) {
            return true;
        }

        $asset = $parentId > 1 ? 'com_jem.category.' . $parentId : 'com_jem';
        $canCreate = $isAdmin || $user->authorise('core.create', $asset);
        if (!$canCreate || ($stored && !$canChangeState)) {
            $this->setError(Text::_('JERROR_ALERTNOAUTHOR'));

            return false;
        }

        $parent = $this->getTable();
        if ($parentId < 1 || !$parent->load($parentId)
            || ($stored && $parent->lft >= $stored->lft && $parent->rgt <= $stored->rgt)) {
            $this->setError(Text::_('JLIB_DATABASE_ERROR_INVALID_PARENT_ID'));

            return false;
        }

        return true;
    }

    /**
     * Method to save the form data.
     *
     * @param  array $data The form data.
     *
     * @return boolean True on success.
     *
     * @since 1.6
     */
    public function save($data)
    {
        // Initialise variables;
        $dispatcher = JemFactory::getDispatcher();
        $table = $this->getTable();
        $jinput = Factory::getApplication()->input;

        // Save as Copy explicitly passes zero even when the source is still in model state.
        $pk = (int) ($data['id'] ?? $this->getState($this->getName() . '.id'));
        $data['id'] = $pk;
        $isNew = $pk === 0;

        // Include the content plugins for the on save events.
        PluginHelper::importPlugin('content');

        // Load the row if saving an existing category.
        if ($pk < 0 || (!$isNew && !$table->load($pk))) {
            $this->setError(Text::_('JERROR_ALERTNOAUTHOR'));

            return false;
        }

        if (Factory::getApplication()->isClient('administrator')
            && !$this->prepareBackendCategory($data, $isNew ? null : $table)) {
            return false;
        }


        // Set the new parent id if parent id not matched OR while New/Save as
        // Copy .
        if ($table->parent_id != $data['parent_id'] || $data['id'] == 0) {
            $table->setLocation($data['parent_id'], 'last-child');
        }
        $data['title'] = $data['title'] ?? '';
        $data['note'] = $data['note'] ?? '';
        $data['language'] = $data['language'] ?? '';
        $data['path'] = $data['path'] ?? '';
        $data['metadata'] = $data['metadata'] ?? '';

        if ((int) ($data['article_create_mode'] ?? 0) === 1 && empty($data['article_category_id'])) {
            $this->setError(Text::_('COM_JEM_CATEGORY_ARTICLE_AUTO_REQUIRES_CATEGORY'));

            return false;
        }

        // Alter the title for save as copy
        if ($jinput->get('task', '') == 'save2copy') {
            list ($title, $alias) = $this->generateNewTitle($data['parent_id'], $data['alias'], $data['catname']);
            $data['catname'] = $title;
            $data['title'] = $title;
            $data['alias'] = $alias;

            // also reset creation date, modification fields, hit counter, version
            unset($data['created_time']);
            unset($data['modified_time']);
            unset($data['modified_user_id']);
        }

        $groupid = $jinput->get('groupid', '', 'int');
        $table->groupid = $groupid;

        $color = $jinput->get('color', '', 'html');

        if (!preg_match('/^#[0-9A-Fa-f]{6}$/', $color)) {
            $color = '';
        }
        $table->color = $color;

        // Bind the data.
        if (!$table->bind($data)) {
            $this->setError($table->getError());
            return false;
        }

        // Bind the rules.
        if (isset($data['rules'])) {
            $rules = new Rules($data['rules']);
            $table->setRules($rules);
        }

        // Check the data.
        if (!$table->check()) {
            $this->setError($table->getError());
            return false;
        }

        // Trigger the onContentBeforeSave event.
        // $result = $dispatcher->triggerEvent($this->event_before_save, array($this->option . '.' . $this->name, &$table, $isNew));
        $result = $dispatcher->triggerEvent($this->event_before_save, array($this->option . '.' . $this->name, &$table, $isNew,''));

        if (in_array(false, $result, true)) {
            $this->setError($table->getError());
            return false;
        }

        // Store the data.
        if (!$table->store()) {

            $this->setError($table->getError());
            return false;
        }

        // Copy category image to events folder whenever image_as_default is enabled.
        $newImageAsDefault = (int) ($data['image_as_default'] ?? 0);
        $catImage = trim((string) ($data['image'] ?? ''));
        if ($newImageAsDefault === 1 && $catImage !== '') {
            $srcPath = JPATH_ROOT . '/images/jem/categories/' . $catImage;
            $dstPath = JPATH_ROOT . '/images/jem/events/category_' . $catImage;
            if (is_file($srcPath)) {
                @copy($srcPath, $dstPath);
            }
        }

        // Trigger the onContentAfterSave event.
        $dispatcher->triggerEvent($this->event_after_save, array($this->option . '.' . $this->name, &$table, $isNew));

        // Rebuild the path for the category:
        if (!$table->rebuildPath($table->id)) {
            $this->setError($table->getError());
            return false;
        }

        // Rebuild the paths of the category's children:
        if (!$table->rebuild($table->id, $table->lft, $table->level, $table->path)) {
            $this->setError($table->getError());
            return false;
        }

        $this->setState($this->getName() . '.id', $table->id);

        // Clear the cache
        $this->cleanCache();

        return true;
    }

    /**
     * Method to change the published state of one or more records.
     *
     * @param  array   &$pks  A list of the primary keys to change.
     * @param  integer $value The value of the published state.
     *
     * @return boolean True on success.
     */
    public function publish(&$pks, $value = 1)
    {
        if (parent::publish($pks, $value)) {
            // Initialise variables.
            $dispatcher = JemFactory::getDispatcher();
            $extension = 'com_jem';

            // Include the content plugins for the change of category state
            // event.
            PluginHelper::importPlugin('content');

            // Trigger the onCategoryChangeState event.
            $dispatcher->triggerEvent('onCategoryChangeState', array($extension, $pks, $value));

            return true;
        }
    }

    /**
     * Method rebuild the entire nested set tree.
     *
     * @return boolean False on failure or error, true otherwise.
     */
    public function rebuild()
    {
        // Get an instance of the table object.
        $table = $this->getTable();

        if (!$table->rebuild()) {
            $this->setError($table->getError());
            return false;
        }

        // Clear the cache
        $this->cleanCache();

        return true;
    }

    /**
     * Method to save the reordered nested set tree.
     * First we save the new order values in the lft values of the changed ids.
     * Then we invoke the table rebuild to implement the new ordering.
     *
     * @param  array   $idArray   An array of primary key ids.
     * @param  integer $lft_array The lft value
     *
     * @return boolean False on failure or error, True otherwise
     */
    public function saveorder($idArray = null, $lft_array = null)
    {
        // Get an instance of the table object.
        $table = $this->getTable();

        if (!$table->saveorder($idArray, $lft_array)) {
            $this->setError($table->getError());
            return false;
        }

        // Clear the cache
        $this->cleanCache();

        return true;
    }

    /**
     * Batch copy categories to a new category.
     *
     * @param  integer $value    The new category.
     * @param  array   $pks      An array of row IDs.
     * @param  array   $contexts An array of item contexts.
     *
     * @return mixed An array of new IDs on success, boolean false on failure.
     */
    protected function batchCopy($value, $pks, $contexts)
    {
        return $this->batchCategories((int) $value, $pks, true);
    }

    protected function batchMove($value, $pks, $contexts)
    {
        return $this->batchCategories((int) $value, $pks, false);
    }

    /**
     * Read the JEM subtree once, before nested-set writes change its bounds.
     * Joomla expects a source-to-copy ID map for the selected rows only.
     */
    private function batchCategories(int $parentId, array $pks, bool $copy)
    {
        $ids = array_unique(array_map('intval', $pks));
        if (!$ids || min($ids) < 1) {
            $this->setError(Text::_('COM_JEM_CATEGORIES_NO_ITEM_SELECTED'));

            return false;
        }

        try {
            $parent = $this->getTable();
            if (!$parentId) {
                $parentId = (int) $parent->getRootId();
            }
            if ($parentId < 1 || !$parent->load($parentId)) {
                $this->setError(Text::_('JLIB_APPLICATION_ERROR_BATCH_MOVE_CATEGORY_NOT_FOUND'));

                return false;
            }

            $db = $this->getDatabase();
            $query = $db->getQuery(true)
                ->select('DISTINCT c.id, c.parent_id, c.lft, c.rgt')
                ->from('#__jem_categories AS c')
                ->join('INNER', '#__jem_categories AS p ON c.lft >= p.lft AND c.rgt <= p.rgt')
                ->where('p.id IN (' . implode(',', $ids) . ')')
                ->order('c.lft ASC');
            $rows = $db->setQuery($query)->loadObjectList('id');
            if (!$rows || array_diff($ids, array_keys($rows))) {
                $this->setError(Text::_('COM_JEM_CATEGORIES_NOT_FOUND'));

                return false;
            }

            $user = JemFactory::getUser();
            $destination = ['parent_id' => $parentId];
            if (!$this->prepareBackendCategory($destination, null)) {
                return false;
            }

            // Validate every selected source before moving any of them.
            foreach ($ids as $id) {
                $row = $rows[$id];
                if (!$row->parent_id || (!$copy && isset($rows[$parentId]))) {
                    $this->setError(Text::_('JLIB_DATABASE_ERROR_INVALID_PARENT_ID'));

                    return false;
                }

                if (!$copy && !$user->authorise('core.admin', 'com_jem')
                    && !$user->authorise('core.edit', 'com_jem.category.' . $id)) {
                    $this->setError(Text::_('JLIB_APPLICATION_ERROR_BATCH_CANNOT_EDIT'));

                    return false;
                }

                if (!$copy && !isset($rows[$row->parent_id]) && !$this->prepareBackendCategory($destination, $row)) {
                    return false;
                }
            }

            $copies = [];
            foreach ($rows as $id => $row) {
                // A move already relocates descendants, including selected children.
                if (!$copy && isset($rows[$row->parent_id])) {
                    continue;
                }

                $table = $this->getTable();
                if (!$table->load($id)) {
                    $this->setError(Text::_('COM_JEM_CATEGORIES_NOT_FOUND'));

                    return false;
                }

                $target = $copies[$row->parent_id] ?? $parentId;
                if ($copy) {
                    $data = ['parent_id' => $target, 'published' => $table->published];
                    if (!$this->prepareBackendCategory($data, null)) {
                        return false;
                    }

                    $table->id = 0;
                    if (property_exists($table, 'asset_id')) {
                        $table->asset_id = 0;
                    }
                    $table->published = $data['published'];
                    $table->level = $table->lft = $table->rgt = null;
                    [$table->catname, $table->alias] = $this->generateNewTitle($target, $table->alias, $table->catname);
                    $table->title = $table->catname;
                }

                $table->parent_id = $target;
                $table->setLocation($target, 'last-child');
                if (!$table->store()) {
                    $this->setError($table->getError() ?: Text::_('COM_JEM_DATABASE_OPERATION_FAILED'));

                    return false;
                }

                if ($copy) {
                    $copies[$id] = (int) $table->id;
                }
            }

            foreach ($copy ? $copies : array_keys($rows) as $id) {
                if (!$table->rebuildPath($id)) {
                    $this->setError($table->getError() ?: Text::_('COM_JEM_DATABASE_OPERATION_FAILED'));

                    return false;
                }
            }

            return $copy ? array_intersect_key($copies, array_flip($ids)) : true;
        } catch (RuntimeException $e) {
            Log::add(__METHOD__ . ': ' . $e->getMessage(), Log::ERROR, 'JEM');
            $this->setError(Text::_('COM_JEM_DATABASE_OPERATION_FAILED'));

            return false;
        }
    }

    /**
     * Custom clean the cache of com_content and content modules
     *
     * TODO: Should this clean caches of JEM, e.g. com_jem and mod_jem* ?
     */
    protected function cleanCache($group = null, $client_id = 0)
    {
        $extension = Factory::getApplication()->input->getCmd('extension', '');
        switch ($extension)
        {
            case 'com_content':
                parent::cleanCache('com_content');
                parent::cleanCache('mod_articles_archive');
                parent::cleanCache('mod_articles_categories');
                parent::cleanCache('mod_articles_category');
                parent::cleanCache('mod_articles_latest');
                parent::cleanCache('mod_articles_news');
                parent::cleanCache('mod_articles_popular');
                break;
            default:
                parent::cleanCache($extension);
                break;
        }
    }

    /**
     * Method to change the title & alias.
     *
     * @param  integer $parent_id The id of the parent.
     * @param  string  $alias     The alias.
     * @param  string  $title     The title.
     *
     * @return array Contains the modified title and alias.
     */
    protected function generateNewTitle($parent_id, $alias, $title)
    {
        // Alter the title & alias
        $table = $this->getTable();
        while ($table->load(array('alias' => $alias, 'parent_id' => $parent_id))) {
            $title = StringHelper::increment($title);
            $alias = StringHelper::increment($alias, 'dash');
        }

        return array($title, $alias);
    }

    /**
     * Method to get the group data
     *
     * @access public
     * @return boolean on success
     */
    public function getGroups()
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = 'SELECT id AS value, name AS text'
               . ' FROM #__jem_groups'
               . ' ORDER BY name';
        $db->setQuery($query);

        $groups = $db->loadObjectList('value');

        return $groups;
    }

    /**
     * Method to remove a category
     *
     * @todo: check if finder-plugin is being triggered
     * move to Candelete function
     *
     * @access public
     * @return string|false Success message or false on failure.
     */
    public function delete(&$cids)
    {
        try {
            return $this->deleteCategories($cids);
        } catch (RuntimeException $e) {
            Log::add(__METHOD__ . ': ' . $e->getMessage(), Log::ERROR, 'JEM');
            $this->setError(Text::_('COM_JEM_DATABASE_OPERATION_FAILED'));

            return false;
        }
    }

    private function deleteCategories(array $cids)
    {
        $requestedIds = array_values(array_unique(array_filter(array_map('intval', $cids))));
        if (!$requestedIds || min($requestedIds) < 1) {
            $this->setError(Text::_('COM_JEM_CATEGORIES_NO_ITEM_SELECTED'));

            return false;
        }

        $ids = $this->getDeleteCategoryIds($requestedIds);
        if (!$ids) {
            return false;
        }

        $cids = implode(',', $ids);

        $query = 'SELECT c.id, c.catname, COUNT( e.catid ) AS numcat'
               . ' FROM #__jem_categories AS c'
               . ' LEFT JOIN #__jem_cats_event_relations AS e ON e.catid = c.id'
               . ' WHERE c.id IN (' . $cids .')' . ' GROUP BY c.id';
        $this->_db->setQuery($query);

        $rows = $this->_db->loadObjectList();
        if (!$rows || count($rows) !== count($ids)) {
            $this->setError(Text::_('COM_JEM_CATEGORIES_NOT_FOUND'));

            return false;
        }

        $err = array();
        $cid = array();

        // TODO: Categories and its childs without assigned items will not be
        // deleted if another tree has any item entry
        foreach ($rows as $row) {
            if ($row->numcat == 0) {
                $cid[] = $row->id;
            }
            else {
                $err[] = $row->catname;
            }
        }

        if (count($cid) && count($err) == 0) {
            require_once JPATH_ADMINISTRATOR . '/components/com_jem/helpers/helper.php';
            $cids = implode(',', $cid);
            $query = 'DELETE FROM #__jem_categories'
                   . ' WHERE id IN (' . $cids . ')';

            $this->_db->setQuery($query);

            if ($this->_db->execute() === false) {
                $this->setError(Text::_('COM_JEM_DATABASE_OPERATION_FAILED'));
                return false;
            }
        }

        if (count($err)) {
            $cids = implode(', ', $err);
            $this->setError(Text::sprintf('COM_JEM_EVENT_ASSIGNED_CATEGORY', $cids));

            return false;
        }

        JemHelperBackend::notifyDeleted('com_jem.category', $rows);

        return Text::plural('COM_JEM_CATEGORIES_N_ITEMS_DELETED', count($cid));
    }

    /**
     * Return selected categories and every descendant affected by deletion.
     */
    public function getDeleteCategoryIds(array $categoryIds)
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $categoryIds))));
        $pending = $ids;
        $db = $this->getDatabase();

        try {
            while ($pending) {
                $query = 'SELECT id FROM #__jem_categories WHERE parent_id IN (' . implode(',', $pending) . ')';
                $children = $db->setQuery($query)->loadColumn();
                $pending = array_diff(array_map('intval', $children), $ids);
                $ids = array_merge($ids, $pending);
            }
        } catch (RuntimeException $e) {
            Log::add(__METHOD__ . ': ' . $e->getMessage(), Log::ERROR, 'JEM');
            $this->setError(Text::_('COM_JEM_DATABASE_OPERATION_FAILED'));

            return [];
        }

        return $ids;
    }
}
