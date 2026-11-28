<?php
/**
 * @package JEM
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Model\ListModel;

/** Read-only, paginated inventory of venue configurations. */
class JemModelVenueprofiles extends ListModel
{
    /**
     * Populate search and state filters independently from the venues list.
     * @param string|null $ordering Default ordering (fixed for this inventory).
     * @param string|null $direction Default direction.
     * @return void
     */
    protected function populateState($ordering = null, $direction = null)
    {
        $this->setState('filter.search', $this->getUserStateFromRequest($this->context . '.search', 'filter_search', '', 'string'));
        $this->setState('filter.state', $this->getUserStateFromRequest($this->context . '.state', 'filter_state', '', 'string'));
        parent::populateState('v.venue', 'asc');
    }

    /**
     * Include filters in the list cache identity.
     * @param string $id Optional cache prefix.
     * @return string Filter-specific identity.
     */
    protected function getStoreId($id = '')
    {
        return parent::getStoreId($id . ':' . $this->getState('filter.search') . ':' . $this->getState('filter.state'));
    }

    /**
     * Read profile metadata, without loading layout geometry or seat inventories.
     * @return \Joomla\Database\DatabaseQuery Query for the current list and count.
     */
    protected function getListQuery()
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select('p.id, p.venue_id, p.name, p.revision, p.capacity, p.published, p.is_default, v.venue, v.created_by')
            ->select('(SELECT COUNT(*) FROM #__jem_venue_profile_spaces AS ps WHERE ps.venue_profile_id = p.id) AS space_count')
            ->from('#__jem_venue_capacity_profiles AS p')
            ->join('INNER', '#__jem_venues AS v ON v.id = p.venue_id')
            ->order('v.venue ASC, v.id ASC, p.published DESC, p.ordering ASC, p.name ASC, p.id ASC');
        $state = (string) $this->getState('filter.state', '');
        if (in_array($state, ['0', '1'], true)) {
            $query->where('p.published = ' . (int) $state);
        }
        $search = trim((string) $this->getState('filter.search', ''));
        if ($search !== '') {
            $term = $db->quote('%' . $db->escape(mb_substr($search, 0, 200), true) . '%', false);
            $query->where('(v.venue LIKE ' . $term . ' OR p.name LIKE ' . $term . ')');
        }

        return $query;
    }
}
