<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;
use Joomla\CMS\MVC\Model\ListModel;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\Utilities\ArrayHelper;

/**
 * JEM Component Groups Model
 */
class JemModelGroups extends ListModel
{
    /**
     * Constructor.
     *
     * @param  array An optional associative array of configuration settings.
     * @see    AdminController
     */
    public function __construct($config = array())
    {
        if (empty($config['filter_fields'])) {
            $config['filter_fields'] = array(
                'id', 'a.id',
                'name', 'a.name',
                'published', 'a.published',
                'search', 'state',
            );
        }

        parent::__construct($config);
    }

    /**
     * Method to auto-populate the model state.
     *
     * @Note Calling getState in this method will result in recursion.
     */
    protected function populateState($ordering = null, $direction = null)
    {
        $app = Factory::getApplication();

        $search = $this->getUserStateFromRequest($this->context.'.filter_search', 'filter_search');
        $this->setState('filter_search', $search);
        $this->setState('filter.search', $search);

        $published = $this->getUserStateFromRequest($this->context.'.filter_state', 'filter_state', '', 'string');
        $this->setState('filter_state', $published);
        $this->setState('filter.state', $published);

    //    $filterfield = $this->getUserStateFromRequest($this->context.'.filter_type', 'filter_type', 0, 'int');
    //    $this->setState('filter_type', $filterfield);

        // Load the parameters.
        $params = ComponentHelper::getParams('com_jem');
        $this->setState('params', $params);

        // List state information.
        parent::populateState('a.name', 'asc');
        $this->normaliseListOrdering();

        $this->syncLegacyFilterState($app);
    }

    /**
     * Normalize ordering independently of Search Tools filter identifiers.
     *
     * Read state directly to avoid populateState recursion. Normalize before
     * cache/form use, and again at the query boundary for direct state callers.
     *
     * @return array{string, string} SQL column and ASC/DESC direction.
     */
    private function normaliseListOrdering(): array
    {
        $columns = [
            'id' => 'a.id', 'a.id' => 'a.id',
            'name' => 'a.name', 'a.name' => 'a.name',
            'published' => 'a.published', 'a.published' => 'a.published',
        ];
        $ordering = $this->state->get('list.ordering');
        $direction = $this->state->get('list.direction');
        $ordering = is_string($ordering) ? trim($ordering) : '';
        $ordering = $columns[$ordering] ?? 'a.name';
        $direction = is_string($direction) && strtoupper(trim($direction)) === 'DESC' ? 'DESC' : 'ASC';

        $this->setState('list.ordering', $ordering);
        $this->setState('list.direction', $direction);
        $this->setState('list.fullordering', $ordering . ' ' . $direction);

        return [$ordering, $direction];
    }

    /**
     * Keep existing flat filter URLs compatible with Joomla Search Tools.
     *
     * @param  Joomla\CMS\Application\CMSApplication  $app  Application object.
     *
     * @return void
     */
    private function syncLegacyFilterState($app)
    {
        $filters = array(
            'search' => array('filter_search', 'filter_search', ''),
            'state'  => array('filter_state', 'filter_state', ''),
        );

        foreach ($filters as $name => $filter) {
            [$legacyState, $requestName, $default] = $filter;

            if ($app->getInput()->exists($requestName)) {
                $value = $this->state->get($legacyState, $default);
                $this->setState('filter.' . $name, $value);
                $app->setUserState($this->context . '.filter.' . $name, $value);
            }

            $this->setState($legacyState, $this->state->get('filter.' . $name, $default));
        }
    }

    /**
     * Method to get a store id based on model configuration state.
     *
     * This is necessary because the model is used by the component and
     * different modules that might need different sets of data or different
     * ordering requirements.
     *
     * @param  string $id A prefix for the store id.
     * @return string A store id.
     *
     */
    protected function getStoreId($id = '')
    {
        // Compile the store id.
        $id .= ':' . $this->getState('filter_search');
        $id .= ':' . $this->getState('filter_state');
    //    $id .= ':' . $this->getState('filter_type');

        return parent::getStoreId($id);
    }

    /**
     * Build an SQL query to load the list data.
     *
     * @return JDatabaseQuery
     *
     */
    protected function getListQuery()
    {
        // Create a new query object.
        $db    = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true);

        // Select the required fields from the table.
        $query->select($this->getState('list.select', 'a.*'));
        $query->from($db->quoteName('#__jem_groups').' AS a');

        // Join over the users for the checked out user.
        $query->select('uc.name AS editor');
        $query->join('LEFT', '#__users AS uc ON uc.id = a.checked_out');

        // Filter by published state
        $published = $this->getState('filter_state');
        if (is_numeric($published) && $published !== '') {
            $query->where('a.published = ' . (int) $published);
        } elseif ($published === '') {
            $query->where('(a.published IN (0, 1))');
        }
        // $published === '*' → keine WHERE-Bedingung, alle Stati

        // Filter by search
        $search = $this->getState('filter_search');

        if (trim((string) $search) !== '') {
            if (stripos($search, 'id:') === 0) {
                $query->where('a.id = '.(int) substr($search, 3));
            } else {
                $search = $db->Quote('%'.$db->escape($search, true).'%');

                /* search category */
                if ($search) {
                    $query->where('a.name LIKE '.$search);
                }
            }
        }
        // $query->group('a.id');

        // Add the list ordering clause.
        [$orderCol, $orderDirn] = $this->normaliseListOrdering();
        $query->order($db->escape($orderCol.' '.$orderDirn));
        if ($orderCol !== 'a.id') {
            $query->order('a.id ASC');
        }

        return $query;
    }

    /**
     * Method to get the userinformation of edited/submitted venues
     *
     * @access private
     * @return object
     *
     */
    public function getItems()
    {
        return parent::getItems();
    }

    /**
     * Method to publish/unpublish/archive/trash groups
     */
    public function publish(&$pks, $value = 1)
    {
        $db    = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true);

        ArrayHelper::toInteger($pks);

        $query->update($db->quoteName('#__jem_groups'))
              ->set($db->quoteName('published') . ' = ' . (int) $value)
              ->where($db->quoteName('id') . ' IN (' . implode(',', $pks) . ')');

        $db->setQuery($query);
        $db->execute();

        return true;
    }

    /**
     * Method to remove a group
     *
     * @access public
     * @return boolean True on success
     *
     */
    public function delete($cid = array())
    {
        if (is_array($cid) && count($cid)) {
            require_once JPATH_ADMINISTRATOR . '/components/com_jem/helpers/helper.php';

            ArrayHelper::toInteger($cid);
            $cids = implode(',', $cid);

            $db = $this->getDatabase();
            try {
                $db->transactionStart();
                try {
                    // Capture the names before removal and notify only after both deletes commit.
                    $query = 'SELECT id, name FROM #__jem_groups WHERE id IN (' . $cids . ')';
                    if ($db->getServerType() === 'mysql') {
                        $query .= ' FOR UPDATE';
                    }
                    $groups = $db->setQuery($query)->loadObjectList();

                    $db->setQuery('DELETE FROM #__jem_groups WHERE id IN (' . $cids . ')');
                    if ($db->execute() === false) {
                        throw new RuntimeException('Failed to delete groups.');
                    }

                    $db->setQuery('DELETE FROM #__jem_groupmembers WHERE group_id IN (' . $cids . ')');
                    if ($db->execute() === false) {
                        throw new RuntimeException('Failed to delete group members.');
                    }

                    $db->transactionCommit();
                } catch (Throwable $e) {
                    $db->transactionRollback();
                    throw $e;
                }
            } catch (RuntimeException $e) {
                Log::add(__METHOD__ . ': ' . $e->getMessage(), Log::ERROR, 'JEM');
                $this->setError(Text::_('COM_JEM_DATABASE_OPERATION_FAILED'));

                return false;
            }

            JemHelperBackend::notifyDeleted('com_jem.group', $groups);
        }
        return true;
    }
}
