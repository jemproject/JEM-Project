<?php
/**
 * @package JEM
 * @copyright (C) 2013-2026 joomlaeventmanager.net
 * @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;

require_once __DIR__ . '/seatplanvalidator.class.php';
require_once __DIR__ . '/seatplandrawing.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/venueimagepath.class.php';

/** Versioned drawings; published plans remain immutable even when a venue is edited. */
final class JemSeatPlanService
{
    /** @var DatabaseInterface Current Joomla database connection. */
    private DatabaseInterface $db;

    /** @param DatabaseInterface|null $db Optional test/transaction connection. */
    public function __construct(?DatabaseInterface $db = null)
    {
        $this->db = $db ?? Factory::getContainer()->get(DatabaseInterface::class);
    }

    /**
     * List a bounded page of editable layouts; permission uses the stored venue owner.
     * @param int $venueId Optional venue filter.
     * @param string $search Venue or room name.
     * @return array Layout choices, without loading their individual seats.
     */
    public function layouts(int $venueId = 0, string $search = ''): array
    {
        $this->requireFeature();
        $db = $this->db;
        $query = $db->getQuery(true)->select('l.id, l.name, l.revision, l.capacity, s.name AS space_name, '
            . 'v.id AS venue_id, v.venue, v.created_by')
            ->from('#__jem_venue_layouts AS l')
            ->join('INNER', '#__jem_venue_spaces AS s ON s.id = l.venue_space_id')
            ->join('INNER', '#__jem_venues AS v ON v.id = s.venue_id')
            ->where('l.published = 1')->where('s.published = 1')->where('v.published <> -2')
            ->order('v.venue, s.name, l.name, l.revision DESC');
        if ($venueId > 0) {
            $query->where('v.id = ' . $venueId);
        }
        if ($search !== '') {
            $term = $db->quote('%' . $db->escape(mb_substr($search, 0, 100), true) . '%', false);
            $query->where('(v.venue LIKE ' . $term . ' OR s.name LIKE ' . $term . ')');
        }
        $identity = Factory::getApplication()->getIdentity();
        if (!JemHelperBackend::can('venue', 'edit')) {
            $query->where('v.created_by = ' . (int) $identity->id);
        }
        $rows = $db->setQuery($query, 0, 100)->loadObjectList();

        return array_values(array_filter($rows, static fn (object $row): bool =>
            JemHelperBackend::can('venue', 'edit', (object) ['id' => $row->venue_id, 'created_by' => $row->created_by])));
    }

    /**
     * Read overview metadata and counts without downloading sector seats.
     * @param int $layoutId Stored immutable venue layout.
     * @return array Layout, active plan and authoritative area definitions.
     */
    public function overview(int $layoutId): array
    {
        $layout = $this->requireLayout($layoutId);
        $db = $this->db;
        $plan = $db->setQuery('SELECT * FROM #__jem_seat_plans WHERE venue_layout_id = ' . $layoutId
            . ' AND published IN (0, 1) ORDER BY revision DESC', 0, 1)->loadAssoc();
        $areas = $db->setQuery('SELECT id, code, name, capacity, color, image FROM #__jem_venue_capacity_areas'
            . ' WHERE venue_layout_id = ' . $layoutId . ' AND published = 1 ORDER BY ordering, id')->loadAssocList();
        $layout['profile_id'] = (int) $db->setQuery('SELECT ps.venue_profile_id FROM #__jem_venue_profile_spaces AS ps'
            . ' INNER JOIN #__jem_venue_capacity_profiles AS p ON p.id = ps.venue_profile_id'
            . ' WHERE ps.venue_layout_id = ' . $layoutId . ' ORDER BY p.is_default DESC, p.id DESC', 0, 1)->loadResult();
        $layout['background_url'] = $this->background($layout, $layout['image'] ?? '');
        foreach ($areas as &$area) {
            $area['background_url'] = $this->background($layout, $area['image'], (int) $area['id']);
            unset($area['image']);
        }
        unset($area);
        if ($plan) {
            $plan['geometry'] = json_decode($plan['geometry'], true, 32, JSON_THROW_ON_ERROR);
            $counts = $db->setQuery('SELECT area_code, SUM(counts_capacity) AS physical, '
                . 'SUM(counts_capacity * disabled) AS disabled, SUM(1 - counts_capacity) AS auxiliary'
                . ' FROM #__jem_seat_plan_seats WHERE plan_id = ' . (int) $plan['id'] . ' GROUP BY area_code')
                ->loadAssocList('area_code');
            foreach ($areas as &$area) {
                $area['counts'] = $counts[$area['code']] ?? ['physical' => 0, 'disabled' => 0, 'auxiliary' => 0];
            }
            unset($area);
        }

        return ['layout' => $layout, 'plan' => $plan ?: null, 'areas' => $areas];
    }

    /**
     * Read a single sector after verifying the plan belongs to an editable layout.
     * @param int $layoutId Layout selected in the editor.
     * @param int $planId Plan revision to view.
     * @param string $areaCode Stable capacity-area code.
     * @return array Normalised drawing positions for this area only.
     */
    public function area(int $layoutId, int $planId, string $areaCode): array
    {
        $this->requireLayout($layoutId);
        $this->requirePlan($layoutId, $planId);
        $this->requireArea($layoutId, $areaCode);

        return $this->seats($planId, $areaCode);
    }

    /**
     * Create a working revision, cloning the last published plan inside the layout lock.
     * @param int $layoutId Layout whose drawing is being edited.
     * @return array Updated overview, including the editable draft ID/version.
     */
    public function draft(int $layoutId): array
    {
        $this->requireLayout($layoutId);
        $db = $this->db;
        $db->transactionStart();
        try {
            $this->lockLayout($layoutId);
            $previous = $db->setQuery('SELECT * FROM #__jem_seat_plans WHERE venue_layout_id = '
                . $layoutId . ' ORDER BY revision DESC', 0, 1)->loadObject();
            if (!$previous || (int) $previous->published !== 0) {
                $now = Factory::getDate()->toSql();
                $uid = (int) Factory::getApplication()->getIdentity()->id;
                $plan = (object) [
                    'venue_layout_id' => $layoutId, 'revision' => (int) ($previous->revision ?? 0) + 1,
                    'edit_version' => 1, 'published' => 0,
                    'geometry' => $previous->geometry ?? '{"width":1000,"height":700,"areas":{}}',
                    'created' => $now, 'created_by' => $uid, 'modified' => $now, 'modified_by' => $uid,
                ];
                $db->insertObject('#__jem_seat_plans', $plan, 'id');
                if ($previous) {
                    $columns = 'area_code, seat_key, row_label, seat_label, position_x, position_y, '
                        . 'seat_size, seat_type, disabled, counts_capacity';
                    $db->setQuery('INSERT INTO #__jem_seat_plan_seats (plan_id, ' . $columns . ') SELECT '
                        . (int) $plan->id . ', ' . $columns . ' FROM #__jem_seat_plan_seats WHERE plan_id = '
                        . (int) $previous->id)->execute();
                }
            }
            $draft = $plan ?? $previous;
            $geometry = json_decode($draft->geometry, true, 32, JSON_THROW_ON_ERROR);
            $cleanGeometry = $this->pruneInactiveDraftAreas($layoutId, (int) $draft->id, $geometry, $removed);
            if ($removed || $cleanGeometry !== $geometry) {
                $this->updateDraft((int) $draft->id, (int) $draft->edit_version, $cleanGeometry);
            }
            $db->transactionCommit();
        } catch (Throwable $error) {
            $db->transactionRollback();
            throw $error;
        }

        return $this->overview($layoutId);
    }

    /**
     * Replace one sector in a draft after validation and optimistic revision checking.
     * @param int $layoutId Authoritative layout ID.
     * @param int $planId Draft plan ID.
     * @param int $version Version last read by the editor.
     * @param string $areaCode Area whose drawing is replaced.
     * @param array $document Sector canvas, overview polygon and seat positions.
     * @return array New overview and validation diagnostics; invalid drawings are not saved.
     */
    public function saveArea(int $layoutId, int $planId, int $version, string $areaCode, array $document): array
    {
        $layout = $this->requireLayout($layoutId);
        $area = $this->requireArea($layoutId, $areaCode);
        $areaCode = (string) $area['code'];
        if (!is_array($document['seats'] ?? null) || !is_array($document['canvas'] ?? null)) {
            throw new InvalidArgumentException(Text::_('COM_JEM_SEATPLAN_INVALID'));
        }
        $result = JemSeatPlanValidator::validate($document['seats'], (int) $area['capacity'], $document['canvas']);
        if ($result['errors']) {
            return ['saved' => false, 'validation' => $result];
        }
        $polygon = $this->polygon($document['polygon'] ?? []);
        $drawing = JemSeatPlanDrawing::normalise($document);
        $background = $this->background($layout, (string) ($area['image'] ?? ''), (int) $area['id'])
            ?: $this->background($layout, (string) ($layout['image'] ?? ''));
        $background = $background !== '' ? substr($background, strlen(rtrim(Uri::root(), '/') . '/')) : '';
        $db = $this->db;
        $db->transactionStart();
        try {
            $this->lockLayout($layoutId);
            $plan = $this->requireDraft($layoutId, $planId, $version);
            $otherPositions = (int) $db->setQuery('SELECT COALESCE(SUM(s.counts_capacity), 0) FROM #__jem_seat_plan_seats AS s'
                . ' INNER JOIN #__jem_venue_capacity_areas AS a ON a.venue_layout_id = ' . $layoutId
                . ' AND a.code = s.area_code AND a.published = 1 WHERE s.plan_id = ' . $planId
                . ' AND s.area_code <> ' . $db->quote($areaCode))->loadResult();
            $total = $otherPositions + $result['physical'];
            foreach ([[$layout['name'], (int) $layout['capacity']], [$layout['venue'], (int) $layout['venue_capacity']]] as [$name, $limit]) {
                if ($limit > 0 && $total > $limit) {
                    $db->transactionRollback();
                    $result['errors'][] = ['code' => 'capacity', 'seats' => [], 'name' => $name, 'actual' => $total, 'expected' => $limit];
                    return ['saved' => false, 'validation' => $result];
                }
            }
            $geometry = json_decode($plan['geometry'], true, 32, JSON_THROW_ON_ERROR);
            $geometry['areas'][$areaCode] = [
                'width' => (float) $document['canvas']['width'],
                'height' => (float) $document['canvas']['height'], 'polygon' => $polygon, 'drawing' => $drawing,
                'background' => rawurldecode($background),
            ];
            $db->setQuery('DELETE FROM #__jem_seat_plan_seats WHERE plan_id = ' . $planId
                . ' AND area_code = ' . $db->quote($areaCode))->execute();
            foreach (array_chunk($result['seats'], 200) as $chunk) {
                $query = $db->getQuery(true)->insert('#__jem_seat_plan_seats')
                    ->columns(['plan_id', 'area_code', 'seat_key', 'row_label', 'seat_label', 'position_x',
                        'position_y', 'seat_size', 'seat_type', 'disabled', 'counts_capacity']);
                foreach ($chunk as $seat) {
                    $values = [$planId, $areaCode, $seat['key'], $seat['row'], $seat['label'], $seat['x'],
                        $seat['y'], $seat['size'], $seat['type'], (int) $seat['disabled'], (int) $seat['counts_capacity']];
                    $query->values(implode(',', array_map(static fn ($value): string => $db->quote((string) $value), $values)));
                }
                $db->setQuery($query)->execute();
            }
            $geometry = $this->pruneInactiveDraftAreas($layoutId, $planId, $geometry, $removed);
            $this->updateDraft($planId, $version, $geometry);
            $db->transactionCommit();
        } catch (Throwable $error) {
            $db->transactionRollback();
            throw $error;
        }

        return ['saved' => true, 'overview' => $this->overview($layoutId)];
    }

    /**
     * Publish only a complete, valid drawing without altering previous published versions.
     * @param int $layoutId Layout whose area capacities are authoritative.
     * @param int $planId Draft revision.
     * @param int $version Last editor version, guarding against stale publication.
     * @return array Publication result and any area-specific validation errors.
     */
    public function publish(int $layoutId, int $planId, int $version): array
    {
        $layout = $this->requireLayout($layoutId);
        $db = $this->db;
        $db->transactionStart();
        try {
            $this->lockLayout($layoutId);
            $plan = $this->requireDraft($layoutId, $planId, $version);
            $geometry = json_decode($plan['geometry'], true, 32, JSON_THROW_ON_ERROR);
            $areas = $db->setQuery('SELECT code, capacity FROM #__jem_venue_capacity_areas WHERE venue_layout_id = '
                . $layoutId . ' AND published = 1 ORDER BY id')->loadAssocList();
            $obsolete = $db->setQuery('SELECT COUNT(*) FROM #__jem_seat_plan_seats AS s'
                . ' LEFT JOIN #__jem_venue_capacity_areas AS a ON a.venue_layout_id=' . $layoutId
                . ' AND a.code=s.area_code AND a.published=1 WHERE s.plan_id=' . $planId . ' AND a.id IS NULL')->loadResult();
            if ((int) $obsolete > 0) {
                throw new DomainException(Text::_('COM_JEM_SEATPLAN_INACTIVE_AREA_SEATS'));
            }
            $errors = [];
            if ((int) $layout['venue_capacity'] > 0 && (int) $layout['capacity'] > (int) $layout['venue_capacity']) {
                $errors['_plan'][] = ['code' => 'capacity', 'seats' => [], 'name' => $layout['venue'],
                    'expected' => (int) $layout['venue_capacity'], 'actual' => (int) $layout['capacity']];
            }
            if (array_sum(array_map('intval', array_column($areas, 'capacity'))) !== (int) $layout['capacity']) {
                $errors['_plan'][] = ['code' => 'capacity', 'seats' => [], 'expected' => (int) $layout['capacity']];
            }
            foreach ($areas as $area) {
                $canvas = $geometry['areas'][$area['code']] ?? ['width' => 1000, 'height' => 700];
                $result = JemSeatPlanValidator::validate($this->seats($planId, $area['code']), (int) $area['capacity'], $canvas, true);
                if ($result['errors']) {
                    $errors[$area['code']] = $result['errors'];
                }
            }
            if (!$areas || $errors) {
                $db->transactionRollback();

                return ['published' => false, 'errors' => $errors ?: ['_plan' => [['code' => 'capacity', 'seats' => []]]]];
            }
            $db->setQuery('UPDATE #__jem_seat_plans SET published = 1, edit_version = edit_version + 1, modified = '
                . $db->quote(Factory::getDate()->toSql()) . ', modified_by = '
                . (int) Factory::getApplication()->getIdentity()->id . ' WHERE id = ' . $planId)->execute();
            $db->transactionCommit();
        } catch (Throwable $error) {
            $db->transactionRollback();
            throw $error;
        }

        return ['published' => true, 'overview' => $this->overview($layoutId)];
    }

    /**
     * Remove obsolete area positions/metadata from a locked editable draft only.
     * @param int $layoutId Authoritative layout whose lock the caller owns.
     * @param int $planId Draft plan already authorised by the caller.
     * @param array $geometry Existing draft geometry.
     * @param bool|null $removed Whether obsolete positions were removed.
     * @return array Geometry containing only active layout areas; published plans are never changed.
     */
    private function pruneInactiveDraftAreas(int $layoutId, int $planId, array $geometry, ?bool &$removed): array
    {
        $db = $this->db;
        $db->setQuery('DELETE s FROM #__jem_seat_plan_seats AS s'
            . ' INNER JOIN #__jem_seat_plans AS p ON p.id=s.plan_id AND p.published=0 AND p.venue_layout_id=' . $layoutId
            . ' LEFT JOIN #__jem_venue_capacity_areas AS a ON a.venue_layout_id=p.venue_layout_id'
            . ' AND a.code=s.area_code AND a.published=1 WHERE s.plan_id=' . $planId . ' AND a.id IS NULL')->execute();
        $removed = $db->getAffectedRows() > 0;
        $active = $db->setQuery('SELECT code FROM #__jem_venue_capacity_areas WHERE venue_layout_id='
            . $layoutId . ' AND published=1')->loadColumn();
        if (isset($geometry['areas'])) {
            $geometry['areas'] = array_intersect_key($geometry['areas'], array_fill_keys($active, true));
        }

        return $geometry;
    }

    /** @param int $layoutId Stored layout. @return array Layout and venue metadata after ACL checks. */
    private function requireLayout(int $layoutId): array
    {
        $this->requireFeature();
        $row = $this->db->setQuery('SELECT l.*, s.name AS space_name, s.venue_id, v.venue, v.capacity AS venue_capacity, v.created_by AS owner_id'
            . ' FROM #__jem_venue_layouts AS l INNER JOIN #__jem_venue_spaces AS s ON s.id = l.venue_space_id'
            . ' INNER JOIN #__jem_venues AS v ON v.id = s.venue_id WHERE l.id = ' . $layoutId)->loadAssoc();
        if (!$row || !JemHelperBackend::can('venue', 'access')
            || !JemHelperBackend::can('venue', 'edit', (object) ['id' => $row['venue_id'], 'created_by' => $row['owner_id']])) {
            throw new RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }

        return $row;
    }

    /** @return void Require the existing advanced venue capacity feature. */
    private function requireFeature(): void
    {
        if (!JemFeaturePolicy::current()->allows(JemFeaturePolicy::FEATURE_VENUE_CAPACITY)) {
            throw new RuntimeException(Text::_('JERROR_ALERTNOAUTHOR'), 403);
        }
    }

    /**
     * Resolve only an existing local raster already managed by venue image settings.
     * @param array $layout Authoritative layout/space/venue identifiers.
     * @param string $filename Stored image filename, never a submitted URL.
     * @param int $areaId Optional capacity area image.
     * @return string Local public URL or an empty string when no valid background exists.
     */
    private function background(array $layout, string $filename, int $areaId = 0): string
    {
        if ($filename === '' || basename($filename) !== $filename
            || !preg_match('/\.(?:png|jpe?g|webp|gif)$/i', $filename)) {
            return '';
        }
        $venueId = (int) $layout['venue_id'];
        $spaceId = (int) $layout['venue_space_id'];
        $layoutId = (int) $layout['id'];
        $folder = $areaId > 0 ? JemVenueImagePath::areaFolder($venueId, $spaceId, $layoutId, $areaId)
            : JemVenueImagePath::layoutFolder($venueId, $spaceId, $layoutId);
        $path = JemVenueImagePath::imagePath($folder, $filename);
        if (!is_file(JPATH_SITE . '/' . $path)) {
            return '';
        }

        return rtrim(Uri::root(), '/') . '/' . implode('/', array_map('rawurlencode', explode('/', $path)));
    }

    /** @param int $layoutId Layout to serialize. @return void Lock shared by all plan mutations. */
    private function lockLayout(int $layoutId): void
    {
        $this->db->setQuery('SELECT id FROM #__jem_venue_layouts WHERE id = ' . $layoutId . ' FOR UPDATE')->loadResult();
    }

    /** @param int $layoutId Stored layout. @param int $planId Requested revision. @return array Owned plan. */
    private function requirePlan(int $layoutId, int $planId): array
    {
        $plan = $this->db->setQuery('SELECT * FROM #__jem_seat_plans WHERE id = ' . $planId
            . ' AND venue_layout_id = ' . $layoutId)->loadAssoc();
        if (!$plan) {
            throw new RuntimeException(Text::_('COM_JEM_SEATPLAN_INVALID'), 404);
        }

        return $plan;
    }

    /** @param int $layoutId Stored layout. @param int $planId Draft. @param int $version Expected version. @return array Editable plan. */
    private function requireDraft(int $layoutId, int $planId, int $version): array
    {
        $plan = $this->requirePlan($layoutId, $planId);
        if ((int) $plan['published'] !== 0 || (int) $plan['edit_version'] !== $version) {
            throw new RuntimeException(Text::_('COM_JEM_SEATPLAN_STALE'), 409);
        }

        return $plan;
    }

    /** @param int $layoutId Stored layout. @param string $code Area code. @return array Authoritative active area. */
    private function requireArea(int $layoutId, string $code): array
    {
        $area = $this->db->setQuery('SELECT * FROM #__jem_venue_capacity_areas WHERE venue_layout_id = '
            . $layoutId . ' AND code = ' . $this->db->quote($code) . ' AND published = 1')->loadAssoc();
        if (!$area) {
            throw new RuntimeException(Text::_('COM_JEM_SEATPLAN_INVALID'), 404);
        }

        return $area;
    }

    /** @param int $planId Stored plan. @param string $code Area. @return array Sector seats without other areas. */
    private function seats(int $planId, string $code): array
    {
        $rows = $this->db->setQuery('SELECT seat_key AS `key`, row_label AS `row`, seat_label AS label, '
            . 'position_x AS x, position_y AS y, seat_size AS size, seat_type AS type, disabled, counts_capacity'
            . ' FROM #__jem_seat_plan_seats WHERE plan_id = ' . $planId . ' AND area_code = '
            . $this->db->quote($code) . ' ORDER BY id')->loadAssocList();
        $geometry = json_decode((string) $this->db->setQuery('SELECT geometry FROM #__jem_seat_plans WHERE id = ' . $planId)->loadResult(), true);
        $appearance = $geometry['areas'][$code]['drawing']['appearance'] ?? [];
        foreach ($rows as &$row) {
            $row += $appearance[$row['key']] ?? ['angle' => 0, 'fill' => '#dcebf6', 'stroke' => '#315e7c'];
            foreach (['x', 'y', 'size'] as $key) {
                $row[$key] = (float) $row[$key];
            }
            $row['disabled'] = (bool) $row['disabled'];
            $row['counts_capacity'] = (bool) $row['counts_capacity'];
        }
        unset($row);

        return $rows;
    }

    /** @param mixed $points Overview polygon in a fixed 1000 by 700 canvas. @return array Valid points. */
    private function polygon(mixed $points): array
    {
        if (!is_array($points) || (count($points) > 0 && count($points) < 3) || count($points) > 100) {
            throw new InvalidArgumentException(Text::_('COM_JEM_SEATPLAN_INVALID'));
        }
        $result = [];
        foreach ($points as $point) {
            if (!is_array($point) || count($point) !== 2 || !is_numeric($point[0] ?? null)
                || !is_numeric($point[1] ?? null) || !is_finite((float) $point[0]) || !is_finite((float) $point[1])
                || $point[0] < 0 || $point[0] > 1000 || $point[1] < 0 || $point[1] > 700) {
                throw new InvalidArgumentException(Text::_('COM_JEM_SEATPLAN_INVALID'));
            }
            $result[] = [round((float) $point[0], 2), round((float) $point[1], 2)];
        }

        return $result;
    }

    /** @param int $planId Draft. @param int $version Expected version. @param array $geometry Safe geometry. @return void */
    private function updateDraft(int $planId, int $version, array $geometry): void
    {
        $row = (object) [
            'id' => $planId, 'edit_version' => $version + 1,
            'geometry' => json_encode($geometry, JSON_THROW_ON_ERROR),
            'modified' => Factory::getDate()->toSql(), 'modified_by' => (int) Factory::getApplication()->getIdentity()->id,
        ];
        $this->db->updateObject('#__jem_seat_plans', $row, 'id');
    }
}
