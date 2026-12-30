<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;

require_once JPATH_SITE . '/components/com_jem/classes/eventroutes.class.php';
if (!JemEventRoutes::enabled()) {
    return;
}
$app = Factory::getApplication();
$eventId = (int) ($this->item->id ?? 0);
$existing = JemEventRoutes::editing($eventId);
$routeDraft = $app->getUserState('com_jem.edit.event.data', [])['jem_gpx_changes'] ?? [];
$library = JemEventRoutes::library();
$defaults = JemEventRoutes::defaults();
$wa = JemHelper::loadCss('routes');
JemHelper::loadCss('leaflet');
$wa->registerAndUseScript('leaflet', 'media/com_jem/js/leaflet.js', ['version' => 'auto'], ['defer' => true]);
$wa->registerAndUseScript('jem.routepoints', 'media/com_jem/js/routepoints.js', ['version' => (string) filemtime(JPATH_ROOT . '/media/com_jem/js/routepoints.js')], ['defer' => true]);
$wa->registerAndUseScript('jem.routeeditor', 'media/com_jem/js/routeeditor.js', ['version' => (string) filemtime(JPATH_ROOT . '/media/com_jem/js/routeeditor.js')], ['defer' => true], ['jem.routepoints', 'leaflet']);
$escape = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$t = static fn ($key) => htmlspecialchars(Text::_('COM_JEM_GPX_' . $key), ENT_QUOTES, 'UTF-8');
$words = [];
foreach ([
    'RESELECT', 'INVALID', 'POINT', 'QUESTION', 'REPLACE', 'LIMIT', 'LOADING', 'UNSAVED', 'SEGMENT', 'WAYPOINT',
    'KM_DUPLICATE', 'KM_EMPTY', 'KM_FULL', 'KM_PLACE', 'KM_ADDED', 'NO_HEIGHT',
    'MOVE_HELP', 'MODIFY_HELP', 'TRACE_HELP', 'POI_HELP', 'CONFIRM_SEGMENT', 'SELECT', 'PREVIEWS',
    'SAVE_PREVIEW', 'APPLY', 'SHORT', 'MOVED', 'PARTIAL', 'NO_MARKERS', 'PEAK', 'VALLEY', 'LOW', 'HIGH',
    'UP', 'DOWN', 'KM_PREVIEW', 'EDIT_ONLY',
] as $key) {
    $words[$key] = Text::_('COM_JEM_GPX_' . $key);
}
$levels = HTMLHelper::_('access.assetgroups');
$icons = [
    'MODIFY' => 'M4 20l5-1L21 7l-4-4L5 15zM14 6l4 4',
    'DELETE' => 'M3 6h18M9 6V3h6v3M5 6l1 15h12l1-15M10 10v7m4-7v7',
    'DELETE_SEGMENT' => 'M3 19 10 5M14 19l7-14M9 10l6 5M9 15l6-5',
    'STYLE' => 'M3 6h7m4 0h7M3 12h2m4 0h12M3 18h11m4 0h3M10 4h4v4h-4zM5 10h4v4H5zM14 16h4v4h-4z',
    'STOP' => 'M5 10V6a1.5 1.5 0 0 1 3 0v5-8a1.5 1.5 0 0 1 3 0v8-7a1.5 1.5 0 0 1 3 0v7-5a1.5 1.5 0 0 1 3 0v6l2-3q3-2 2 2l-4 9H9L5 14Z',
    'DRAW' => 'M3 19 10 5l5 8M14 18h8m-4-4v8M2 19h2M9 5h2',
    'SEGMENT' => 'M2 19l6-8 3 2M14 9l4-5M18 13v8M14 17h8',
    'WAYPOINT' => 'M12 22S4 14 4 9a8 8 0 1 1 16 0c0 5-8 13-8 13ZM9 9h6m-3-3v6',
    'KM_AUTO' => 'M5 12h14M12 5v14',
    'KM_PIN' => 'M12 22S4 14 4 9a8 8 0 1 1 16 0c0 5-8 13-8 13ZM9 9a3 3 0 1 0 6 0 3 3 0 1 0-6 0',
    'LOW' => 'M4 20h16M12 3v13m-5-5 5 5 5-5',
    'HIGH' => 'M4 4h16M12 21V8m-5 5 5-5 5 5',
    'PEAKS' => 'M2 19 9 5l5 10 3-6 5 10ZM6 11l3 1 3-1',
    'VALLEYS' => 'M2 6l6 12 4-9 4 9 6-12',
    'UNDO' => 'M9 5 3 11l6 6M3 11h11q7 0 7 8',
    'REDO' => 'M15 5l6 6-6 6M21 11H10q-7 0-7 8',
    'FIT' => 'M3 9V3h6m6 0h6v6m0 6v6h-6m-6 0H3v-6M9 9h6v6H9Z',
    'SAVEFILE' => 'M12 3v12m-5-5 5 5 5-5M4 16v5h16v-5',
];
$config = [
    'draft' => ($routeDraft['event'] ?? null) === $eventId ? $routeDraft['changes'] : [],
    'maxSegments' => JemGpx::MAX_SEGMENTS,
    'libraryStyles' => array_column($library, 'style', 'id'),
    'maxPoints' => JemGpx::MAX_POINTS, 'maxWaypoints' => JemGpx::MAX_WAYPOINTS,
    'event' => $eventId, 'existing' => $existing, 'defaults' => $defaults, 'token' => Session::getFormToken(),
    'words' => $words, 'max' => JemEventRoutes::MAX_ROUTES,
    'preview' => Uri::base() . 'index.php?option=com_jem&task=event.gpxPreview',
];
echo HTMLHelper::_('uitab.addTab', $app->isClient('administrator') ? 'myTab' : 'jem-editevent-tabs', 'jem-routes', Text::_('COM_JEM_GPX_ROUTES'));
?>
<div class="jem-routes" data-route-editor="<?= $escape(json_encode($config, JSON_THROW_ON_ERROR)) ?>">
    <p><?= $t('INTRO') ?></p>
    <div class="jr-tools">
        <button type="button" class="btn btn-primary" data-add>+ <?= $t('ADD') ?></button>
        <?php if ($library) : ?>
            <label><?= $t('LIBRARY') ?>
                <select class="form-select" data-library>
                    <?php foreach ($library as $entry) : ?>
                        <option value="<?= (int) $entry['id'] ?>"><?= $escape($entry['title']) ?></option>
                    <?php endforeach; ?>
                </select>
            </label>
            <button type="button" class="btn btn-outline-primary" data-use><?= $t('REUSE') ?></button>
            <button type="button" class="btn btn-outline-danger" data-forget><?= $t('FORGET') ?></button>
        <?php endif; ?>
    </div>
    <p role="status" data-feedback></p>
    <input type="hidden" name="jem_gpx_changes" value="">
    <div data-routes></div>
    <template>
        <details class="jr-card">
            <summary></summary>
            <div class="jr-fields jr-route-meta">
                <label><?= $t('TITLE') ?><input class="form-control" data-field="title" maxlength="120" required pattern=".*\S.*" title="<?= $t('TITLE_REQUIRED') ?>"></label>
                <label class="jr-colour"><?= $t('COLOUR') ?><input type="color" class="form-control form-control-color" data-field="colour"></label>
                <label><?= $t('DIFFICULTY') ?><input class="form-control" data-field="difficulty" maxlength="60"></label>
                <label><?= $t('DURATION') ?><input class="form-control" data-field="duration" maxlength="60"></label>
                <div class="jr-route-actions">
                    <button type="button" class="btn btn-primary" data-act="edit" aria-expanded="false">
                        <span class="icon-map" aria-hidden="true"></span>
                        <span data-open-label><?= $t('EDIT') ?></span>
                        <span data-close-label hidden><?= $t('HIDE_MAP') ?></span>
                    </button>
                    <button type="button" class="btn btn-outline-danger" data-act="remove"><?= $t('REMOVE') ?></button>
                </div>
            </div>
            <details class="jr-import">
                <summary><?= $t('FILE') ?></summary>
                <input type="file" class="form-control" accept=".gpx" aria-label="<?= $t('FILE') ?>">
                <small><?= $t('HELP') ?></small>
                <strong role="status" data-reselect></strong>
            </details>
            <div data-panel hidden>
                <div class="jr-toolbar-header">
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-act="toggle" aria-expanded="true">
                        <?= $t('TOGGLE') ?>
                    </button>
                    <strong data-mode></strong>
                    <span data-hint></span>
                    <output data-distance></output>
                </div>
                <div class="jr-bar" role="group" aria-label="<?= $t('TOOLS') ?>">
                    <?php foreach ([
                        ['STOP', 'MODIFY', 'DRAW', 'SEGMENT', 'WAYPOINT'],
                        ['DELETE', 'DELETE_SEGMENT'],
                        ['KM_AUTO', 'KM_PIN'],
                        ['LOW', 'HIGH', 'PEAKS', 'VALLEYS', 'STYLE'],
                        ['UNDO', 'REDO', 'FIT', 'SAVEFILE'],
                    ] as $group) : ?>
                        <div class="jr-cluster">
                            <?php foreach ($group as $action) : ?>
                                <?php if ($action === 'KM_AUTO') : ?>
                                    <select class="form-select" data-step aria-label="<?= $t('KM_STEP') ?>" title="<?= $t('KM_STEP') ?>">
                                        <?php foreach ([1, 5, 10] as $step) : ?>
                                            <option value="<?= $step ?>"><?= $step ?> km</option>
                                        <?php endforeach; ?>
                                    </select>
                                <?php elseif ($action === 'KM_PIN') : ?>
                                    <label class="jr-number">KM
                                        <input type="text" inputmode="numeric" class="form-control" data-km maxlength="5" value="1" aria-label="<?= $t('KM_NUMBER') ?>">
                                    </label>
                                <?php endif; ?>
                                <?php $label = ['STOP' => 'MOVE', 'KM_AUTO' => 'KM_PREVIEW'][$action] ?? $action; ?>
                                <button type="button" class="btn btn-sm <?= $group[0] === 'DELETE' ? 'btn-outline-danger' : 'btn-outline-primary' ?>"
                                    data-act="<?= strtolower($action) ?>" title="<?= $t($label) ?>" aria-label="<?= $t($label) ?>"
                                    <?php if ($group[0] === 'LOW' && $action !== 'STYLE') : ?>data-terrain="<?= strtolower($action) ?>" aria-pressed="false"<?php endif; ?>
                                    <?php if (in_array($action, ['KM_PIN', 'WAYPOINT'], true)) : ?>draggable="true"<?php endif; ?>>
                                    <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor"
                                        stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                                        <path d="<?= $icons[$action] ?>"/>
                                    </svg>
                                    <?php if (in_array($action, ['STOP', 'MODIFY', 'DRAW', 'STYLE'], true)) : ?>
                                        <span><?= $t($action === 'DRAW' ? 'TRACE' : $label) ?></span>
                                    <?php endif; ?>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    <?php endforeach; ?>
                </div>
                <div class="jr-fields jr-style" data-style hidden>
                    <label><?= $t('SHAPE') ?>
                        <select class="form-select" data-field="marker_shape">
                            <?php foreach (JemEventRoutes::MARKER_SHAPES as $shape) : ?>
                                <option value="<?= $shape ?>"><?= $t(strtoupper($shape) . '_BADGE') ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                    <?php foreach (['peak_icon', 'valley_icon', 'km_icon'] as $icon) : ?>
                        <label><?= $t(strtoupper($icon)) ?>
                            <select class="form-select" data-field="<?= $icon ?>">
                                <?php foreach (JemEventRoutes::MARKER_SYMBOLS as $symbol) : ?>
                                    <option value="<?= $symbol ?>"><?= $t('SYMBOL_' . strtoupper($symbol)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                    <?php endforeach; ?>
                    <label><?= $t('KM_COLOUR') ?><input type="color" class="form-control form-control-color" data-field="km_colour"></label>
                    <label><input type="checkbox" data-field="km_height"> <?= $t('KM_HEIGHT') ?></label>
                    <small class="jr-full"><?= $t('STYLE_HELP') ?></small>
                </div>
                <div class="jr-notice" role="status" data-notice></div>
                <small data-warning hidden><?= $t('CHANGED') ?></small>
                <div class="jr-map" data-map></div>
                <div class="jr-preview">
                    <span><?= $t('MARKERS') ?> <output data-count></output></span>
                    <span><?= $t('PREVIEWS') ?> <output data-preview-count></output></span>
                    <button type="button" class="btn btn-sm btn-outline-secondary" data-act="clear"><?= $t('HIDE_LAYERS') ?></button>
                    <button type="button" class="btn btn-sm btn-outline-success" data-act="save"><?= $t('SAVE_PREVIEWS') ?></button>
                </div>
                <small><?= $t('PREVIEW_NOTE') ?></small>
                <div class="jr-inspector">
                    <section>
                        <strong><?= $t('PROFILE') ?></strong>
                        <output data-stats></output>
                        <svg data-profile role="img" aria-label="<?= $t('PROFILE') ?>" viewBox="0 0 600 130"></svg>
                        <small data-height-note></small>
                        <small data-chart-help><?= $t('CHART_HELP') ?></small>
                    </section>
                    <div class="jr-tools jr-point">
                        <label><?= $t('POINT') ?><select class="form-select" data-point></select></label>
                        <?php foreach (['LAT','LNG','ALT','LABEL'] as $field) : ?>
                            <label><?= $t($field) ?><input class="form-control" data-coordinate="<?= $field ?>" maxlength="<?= $field === 'LABEL' ? 100 : 18 ?>"></label>
                        <?php endforeach; ?>
                        <label hidden><?= $t('SYMBOL') ?>
                            <select class="form-select" data-symbol>
                                <?php foreach (JemEventRoutes::MARKER_SYMBOLS as $symbol) : ?>
                                    <option value="<?= $symbol ?>"><?= $t('SYMBOL_' . strtoupper($symbol)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <?php foreach (['ADDPOINT','APPLY'] as $action) : ?>
                            <button type="button" class="btn btn-sm btn-outline-primary" data-act="<?= strtolower($action) ?>"><?= $t($action) ?></button>
                        <?php endforeach; ?>
                    </div>
                </div>
                <details class="jr-help">
                    <summary><?= $t('TOOL_HELP') ?></summary>
                    <p><?= $t('HELPDRAW') ?></p>
                    <p><?= $t('EDIT_ONLY') ?></p>
                    <p><?= $t('KM_HELP') ?></p>
                </details>
            </div>
            <div class="jr-fields">
                <?php foreach (['access' => 'ACCESS', 'download_access' => 'DACCESS'] as $name => $label) : ?>
                    <label><?= $t($label) ?>
                        <select class="form-select" data-field="<?= $name ?>">
                            <?php if ($name === 'access') : ?><option value="0"><?= $t('INHERIT') ?></option><?php endif; ?>
                            <?php foreach ($levels as $level) : ?>
                                <option value="<?= (int) $level->value ?>"><?= $escape($level->text) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </label>
                <?php endforeach; ?>
            </div>
            <div class="jr-tools">
                <?php foreach (['visible'=>'SHOW', 'ends'=>'ENDS', 'meeting'=>'MEETING', 'stats'=>'STATS', 'download'=>'ALLOW', 'archive'=>'ARCHIVE'] as $name => $label) : ?>
                    <label><input type="checkbox" data-field="<?= $name ?>"> <?= $t($label) ?></label>
                <?php endforeach; ?>
            </div>
        </details>
    </template>
</div>
<?php echo HTMLHelper::_('uitab.endTab'); ?>
