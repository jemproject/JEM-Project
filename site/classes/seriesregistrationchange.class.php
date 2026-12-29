<?php
/**
 * @package JEM
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

/** Compare the stored dates with attendees inside the series save transaction. */
final class JemSeriesRegistrationChange
{
    private array $before;

    public function __construct(private $db, private int $rootId, private int $seriesId)
    {
        $this->before = $this->snapshot();
    }

    /** Existing changed event IDs mapped to whether reconciliation is needed. */
    public function changes(): array
    {
        $changed = [];
        if ($this->before) {
            foreach ($this->snapshot() as $id => $row) {
                if (isset($this->before[$id]) && $this->before[$id]['content'] !== $row['content']) {
                    $changed[$id] = $row['waiting'];
                }
            }
        }

        return $changed;
    }

    private function snapshot(): array
    {
        $scope = $this->seriesId > 0
            ? 'e.series_id = ' . $this->seriesId
            : '(e.id = ' . $this->rootId . ' OR e.recurrence_first_id = ' . $this->rootId . ')';
        $query = $this->db->getQuery(true)
            ->select('e.*, (SELECT MAX(w.waiting) FROM #__jem_register AS w'
                . ' WHERE w.event = e.id AND w.status = 1) AS has_waiting')
            ->from('#__jem_events AS e')
            ->where($scope)
            ->where('EXISTS (SELECT 1 FROM #__jem_register AS r WHERE r.event = e.id AND r.status = 1)')
            ->order('e.dates, e.times, e.id');

        $rows = [];
        foreach ($this->db->setQuery($query)->loadAssocList() as $row) {
            // Saving the series can also rewrite unchanged rows and internal inheritance metadata.
            $id = (int) $row['id'];
            $waiting = (bool) $row['has_waiting'];
            unset(
                $row['has_waiting'], $row['modified'], $row['modified_by'], $row['version'],
                $row['checked_out'], $row['checked_out_time'], $row['hits'], $row['last_visit'],
                $row['author_ip'], $row['series_order'], $row['inherit'], $row['metadata']
            );
            $settings = (array) json_decode((string) ($row['attribs'] ?? ''), true);
            // Inheritance may materialise default values even when nothing visible changed.
            $row['attribs'] = [
                'article_usage' => $settings['article_usage'] ?? 'information',
                'online_meeting_access' => (int) ($settings['online_meeting_access'] ?? 1),
                'online_meeting_registered' => (int) ($settings['online_meeting_registered'] ?? 0),
                'waitinglist_promotion' => $settings['waitinglist_promotion'] ?? null,
            ];
            $rows[$id] = ['content' => $row, 'waiting' => $waiting];
        }
        if (!$rows) {
            return [];
        }

        $ids = implode(',', array_keys($rows));
        $categories = 'SELECT itemid, catid FROM #__jem_cats_event_relations WHERE itemid IN (' . $ids . ') ORDER BY catid';
        foreach ($this->db->setQuery($categories)->loadRowList() as [$id, $category]) {
            $rows[$id]['content']['categories'][] = (int) $category;
        }
        $links = 'SELECT event_id, type, title, url, description, params, state FROM #__jem_links'
            . ' WHERE event_id IN (' . $ids . ') ORDER BY ordering, id';
        foreach ($this->db->setQuery($links)->loadAssocList() as $link) {
            $rows[$link['event_id']]['content']['links'][] = $link;
        }

        // Do not keep full event descriptions and venue snapshots in memory during the save.
        foreach ($rows as $id => $row) {
            $rows[$id]['content'] = hash('sha256', serialize($row['content']));
        }

        return $rows;
    }
}
