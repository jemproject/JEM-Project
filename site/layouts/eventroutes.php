<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;

require_once JPATH_SITE . '/components/com_jem/classes/eventroutes.class.php';
$jemRouteMap = false;
$routes = JemEventRoutes::visible($this->item);
if (!$routes) {
    return;
}

$escapeRoute = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$labelRoute = static fn ($key) => htmlspecialchars(Text::_('COM_JEM_GPX_' . $key), ENT_QUOTES, 'UTF-8');
$wa = JemHelper::loadCss('routes');
$jemRouteMap = (int) $params->get('event_show_mapserv', 0) > 0;
$meetingPoint = !empty($this->item->locid) && !empty($this->item->user_has_access_venue)
    && $params->get('event_show_venue', 1) && $params->get('event_show_detailsadress', 1)
    && is_numeric($this->item->latitude ?? null) && is_numeric($this->item->longitude ?? null)
    && ((float) $this->item->latitude || (float) $this->item->longitude)
    && in_array(1, array_column($routes, 'meeting'), true);
$centre = $meetingPoint ? [$this->item->latitude, $this->item->longitude] : $routes[0]['segments'][0][0];
?>
<section class="jem-routes jr-public" aria-label="<?= $labelRoute('ROUTES') ?>">
    <h3><?= $labelRoute('ROUTES') ?></h3>
    <?php if ($jemRouteMap) : ?>
        <?php
        $canvas = JemOutput::osmMapCanvas($centre[0], $centre[1], '420px', 14, '', 'jr-map');
        $wa->registerAndUseScript('jem.routepoints', 'media/com_jem/js/routepoints.js', ['version' => (string) filemtime(JPATH_ROOT . '/media/com_jem/js/routepoints.js')], ['defer' => true]);
        $wa->registerAndUseScript('jem.routes', 'media/com_jem/js/routes.js', ['version' => (string) filemtime(JPATH_ROOT . '/media/com_jem/js/routes.js')], ['defer' => true], ['jem.osm-map', 'jem.routepoints']);
        $mapData = ['routes' => $routes, 'meeting' => $meetingPoint];
        foreach (['START','END','LOOP','MEETING'] as $label) {
            $mapData[$label] = Text::_('COM_JEM_GPX_' . $label);
        }
        ?>
        <div data-jem-routes="<?= $escapeRoute(json_encode($mapData, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) ?>">
            <?= $canvas ?>
        </div>
    <?php endif; ?>
    <div class="jr-list">
        <?php foreach ($routes as $index => $route) : ?>
            <article class="jr-card" style="--jr-color:<?= $escapeRoute($route['colour']) ?>">
                <header class="jr-tools">
                    <?php if ($jemRouteMap) : ?>
                        <input type="checkbox" checked data-toggle-route="<?= $index ?>" aria-label="<?= $escapeRoute($route['title']) ?>">
                        <button type="button" class="jr-name" data-fit-route="<?= $index ?>"><?= $escapeRoute($route['title']) ?></button>
                    <?php else : ?>
                        <strong><?= $escapeRoute($route['title']) ?></strong>
                    <?php endif; ?>
                    <?php if ($route['url']) : ?>
                        <a class="jr-download" href="<?= $escapeRoute($route['url']) ?>" download><?= $labelRoute('DOWNLOAD') ?></a>
                    <?php endif; ?>
                </header>
                <?php if ($route['child']) : ?>
                    <a class="jr-ride" href="<?= $escapeRoute($route['eventUrl']) ?>"><?= $escapeRoute($route['child']) ?></a>
                <?php endif; ?>
                <?php if ($route['stats']) : ?>
                    <div class="jr-stats">
                        <strong><?= $escapeRoute(round($route['metres'] / 1000, 2)) ?> km</strong>
                        <span><?= $labelRoute($route['circular'] ? 'ROUND' : 'OPEN') ?></span>
                        <?php foreach (['difficulty','duration'] as $field) : ?>
                            <?php if ($route[$field] !== '') : ?><span><?= $escapeRoute($route[$field]) ?></span><?php endif; ?>
                        <?php endforeach; ?>
                        <?php if ($height = $route['elevation']) : ?>
                            <span><?= $labelRoute('UP') ?> +<?= (int) $height['ascent'] ?> m</span>
                            <span><?= $labelRoute('DOWN') ?> −<?= (int) $height['descent'] ?> m</span>
                            <span><?= (int) $height['low'] ?> – <?= (int) $height['high'] ?> m</span>
                        <?php endif; ?>
                    </div>
                    <?php if ($height && $jemRouteMap) : ?>
                        <div class="jr-terrain" data-heights="<?= $index ?>" role="group" aria-label="<?= $labelRoute('PROFILE') ?>">
                            <?php foreach (['LOW', 'HIGH', 'PEAKS', 'VALLEYS'] as $tool) : ?>
                                <button type="button" class="btn btn-sm btn-outline-primary" data-terrain="<?= strtolower($tool) ?>"
                                    aria-pressed="false"><?= $labelRoute($tool) ?></button>
                            <?php endforeach; ?>
                        </div>
                        <details><summary><?= $labelRoute('PROFILE') ?></summary>
                            <svg data-profile="<?= $index ?>" role="img" aria-label="<?= $labelRoute('PROFILE') ?>" viewBox="0 0 600 100"></svg>
                        </details>
                    <?php endif; ?>
                <?php endif; ?>
            </article>
        <?php endforeach; ?>
    </div>
</section>
