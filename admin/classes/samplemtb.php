<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

require_once JPATH_SITE . '/components/com_jem/classes/gpx.class.php';

/** Fictional training events. No official tracks or real competition data. */
final class JemSampleMtb
{
    /** Called within the Sample Data transaction, before UTC and asset initialisation. */
    public static function create(object $db, int $owner): array
    {
        $insert = static function (string $table, array $values) use ($db): int {
            $row = (object) $values;
            $db->insertObject('#__jem_' . $table, $row, 'id');

            return (int) $row->id;
        };
        $read = static fn ($query) => $db->setQuery($query)->loadResult();
        $alias = 'jem-pal-arinsal-mtb';
        if ($read("SELECT id FROM #__jem_events WHERE alias='jem-pal-arinsal-mtb'")) {
            throw new RuntimeException('JEM MTB sample already exists.');
        }
        $now = gmdate('Y-m-d H:i:s');
        $zone = new DateTimeZone('Europe/Andorra');
        $date = (new DateTimeImmutable('+42 days', $zone))->format('Y-m-d');
        $base = ['created_by' => $owner, 'created' => $now, 'published' => 1];
        $public = ['access' => 1, 'language' => '*'];
        $right = (int) $read('SELECT rgt FROM #__jem_categories WHERE id=1 FOR UPDATE');
        $db->setQuery('UPDATE #__jem_categories SET rgt=rgt+2 WHERE id=1')->execute();
        $category = $insert('categories', $public + [
            'parent_id' => 1, 'catname' => 'Mountain biking', 'alias' => 'jem-mountain-biking',
            'title' => 'Mountain biking', 'lft' => $right, 'rgt' => $right + 1, 'level' => 1,
            'created_user_id' => $owner, 'created_time' => $now, 'published' => 1, 'color' => '#087660',
        ]);
        $venue = $insert('venues', $base + $public + [
            'venue' => 'Pal Arinsal · La Caubella', 'alias' => $alias, 'capacity' => 600,
            'city' => 'La Massana', 'country' => 'AD', 'timezone' => 'Europe/Andorra', 'map' => 1,
            'latitude' => '42.53612', 'longitude' => '1.49180', 'street' => 'Carretera de la Caubella',
            'locdescription' => '<p>Pal Arinsal, Andorra, hosted the 2024 UCI Mountain Bike World Championships. The meeting point and the rides below are fictional JEM training examples.</p>',
        ]);
        $tax = (int) $read("SELECT id FROM #__jem_tax_rates WHERE code='jem-demo-mtb-exempt'");
        if (!$tax) {
            $tax = $insert('tax_rates', ['code' => 'jem-demo-mtb-exempt', 'name' => 'MTB demo only',
                'tax_type' => 'exempt', 'rate' => 0, 'country_code' => 'AD']);
        }
        $warning = '<p><em>JEM Sample Data only. Fictional courses, elevations, dates and prices. Do not follow these routes or use the files for navigation.</em></p>';
        $common = $base + $public + [
            'locid' => $venue, 'dates' => $date, 'timezone_mode' => 'custom', 'timezone' => 'Europe/Andorra',
            'created_by_alias' => '', 'metadata' => '{}', 'fulltext' => $warning, 'currency' => 'EUR',
            'event_status' => 'scheduled', 'show_in_calendar' => 1, 'publish_up' => $now,
            'attribs' => '{"event_show_mapserv":"5","event_show_author":"0","ticket_qr_mode":"reservation"}',
        ];
        $parent = $insert('events', $common + [
            'title' => 'Pal Arinsal MTB Festival · Andorra', 'alias' => $alias, 'times' => '08:00:00',
            'endtimes' => '16:00:00', 'registra' => 0, 'type_id' => $read("SELECT id FROM #__jem_types WHERE alias='festival' AND entity=1 LIMIT 1"),
            'introtext' => '<p>One mountain, three rides. Compare the green, blue and red courses, then open a ride to book your place. Each ride has its own capacity and ticket.</p>',
        ]);
        $ids = [$parent];
        $rides = [
            ['Family loop', 'Easy', '#087660', '10:00', '11:00', 150, 0, [
                [42.53612,1.49180,1900],[42.53530,1.48810,1920],[42.53410,1.48610,1950],
                [42.53235,1.48780,1975],[42.53151,1.49122,1950],[42.53342,1.49320,1910],[42.53612,1.49180,1900],
            ]],
            ['Forest circuit', 'Intermediate', '#1359b5', '09:30', '12:00', 300, 15, [
                [42.53612,1.49180,1900],[42.53755,1.48731,1925],[42.53641,1.48185,1980],
                [42.53485,1.47751,2040],[42.53255,1.47242,2110],[42.52907,1.47430,2070],
                [42.52741,1.47917,2050],[42.52914,1.48402,2000],[42.53042,1.48948,1955],
                [42.53341,1.49476,1920],[42.53612,1.49180,1900],
            ]],
            ['Ridge challenge', 'Advanced', '#be3728', '09:00', '13:00', 100, 25, [
                [42.53612,1.49180,1900],[42.53871,1.48904,1920],[42.53915,1.48210,1955],
                [42.53747,1.47653,2010],[42.53598,1.46951,2080],[42.53242,1.46270,2140],
                [42.52818,1.46118,2175],[42.52402,1.46516,2140],[42.52162,1.47276,2200],
                [42.52242,1.48160,2100],[42.52612,1.48644,2040],[42.52656,1.49357,2010],
                [42.53013,1.49752,1975],[42.53471,1.49610,1925],[42.53612,1.49180,1900],
            ]],
        ];
        foreach ($rides as $i => [$name, $level, $colour, $start, $end, $places, $price, $points]) {
            $id = $insert('events', $common + [
                'title' => 'Pal Arinsal · ' . $name, 'parent_event_id' => $parent, 'alias' => $alias . '-' . ($i + 1),
                'event_tree_order' => $i + 1, 'times' => $start . ':00', 'endtimes' => $end . ':00',
                'introtext' => '<p>' . $level . ' MTB ride from La Caubella. Meet 15 minutes before departure. '
                    . ($price ? 'Pay at the demo ticket desk before check-in.' : 'Free registration. Go straight to check-in.') . '</p>',
                'registra' => 1, 'unregistra' => 1, 'waitinglist' => 1, 'maxplaces' => $places,
                'minbookeduser' => 1, 'maxbookeduser' => 4, 'pricing_mode' => $price ? 'single' : 'classic',
                'pricing_revision' => 1, 'pricing_country_code' => 'AD', 'prices_include_tax' => 1,
            ]);
            $ids[] = $id;
            if ($price) {
                $insert('event_prices', $base + ['event_id' => $id, 'name' => 'Rider pass', 'code' => 'mtb-rider',
                    'amount' => $price, 'tax_rate_id' => $tax, 'is_default' => 1, 'access_level_id' => 1]);
            }
            $stop = $points[intdiv(count($points), 2)];
            $xml = JemGpx::encode(['segments' => [$points], 'waypoints' => [
                [$stop[0], $stop[1], $i ? 'Demo feed station' : 'Demo rest stop'],
            ]], 'DEMO ONLY - ' . $name);
            $insert('event_routes', [
                'created_by' => $owner, 'event_id' => $id, 'title' => $name,
                'settings' => json_encode(['visible' => 1, 'meeting' => 1, 'ends' => 1, 'stats' => 1,
                    'download' => 1, 'access' => 0, 'download_access' => 1, 'colour' => $colour,
                    'difficulty' => $level, 'duration' => ['1 h', '2 h 30 min', '4 h'][$i]], JSON_THROW_ON_ERROR),
                'original' => base64_encode($xml), 'geometry' => json_encode(JemGpx::parse($xml), JSON_THROW_ON_ERROR),
            ]);
        }
        foreach ($ids as $id) {
            $insert('cats_event_relations', ['catid' => $category, 'itemid' => $id]);
        }

        return $ids;
    }
}
