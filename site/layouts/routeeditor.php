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
$library = JemEventRoutes::library();
$defaults = JemEventRoutes::defaults();
$wa = $app->getDocument()->getWebAssetManager();
$wa->registerAndUseStyle('jem.routes', 'media/com_jem/css/routes.css');
$wa->registerAndUseScript('jem.routeeditor', 'media/com_jem/js/routeeditor.js', [], ['defer' => true]);
$escape = static fn ($value) => htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
$t = static fn ($key) => htmlspecialchars(Text::_('COM_JEM_GPX_' . $key), ENT_QUOTES, 'UTF-8');
$words = [];
foreach (['INVALID','POINT','QUESTION','REPLACE','LIMIT','LOADING','UNSAVED','SEGMENT','WAYPOINT'] as $key) {
    $words[$key] = Text::_('COM_JEM_GPX_' . $key);
}
$levels = HTMLHelper::_('access.assetgroups');
$config = [
    'event' => $eventId, 'existing' => $existing, 'defaults' => $defaults, 'token' => Session::getFormToken(),
    'words' => $words, 'max' => JemEventRoutes::MAX_ROUTES, 'assets' => Uri::root(true) . '/media/com_jem/',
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
                <label><?= $t('TITLE') ?><input class="form-control" data-field="title" maxlength="120"></label>
                <label class="jr-colour"><?= $t('COLOUR') ?><input type="color" class="form-control form-control-color" data-field="colour"></label>
                <label><?= $t('DIFFICULTY') ?><input class="form-control" data-field="difficulty" maxlength="60"></label>
                <label><?= $t('DURATION') ?><input class="form-control" data-field="duration" maxlength="60"></label>
            </div>
            <div class="jr-tools">
                <label><?= $t('FILE') ?><input type="file" class="form-control" accept=".gpx"></label>
                <button type="button" class="btn btn-primary" data-act="edit"><?= $t('EDIT') ?></button>
                <button type="button" class="btn btn-outline-danger" data-act="remove"><?= $t('REMOVE') ?></button>
            </div>
            <small><?= $t('HELP') ?></small>
            <div data-panel hidden>
                <p><?= $t('HELPDRAW') ?></p>
                <div class="jr-tools">
                    <?php foreach (['DRAW','STOP','SEGMENT','WAYPOINT','UNDO','REDO','FIT','SAVEFILE'] as $action) : ?>
                        <button type="button" class="btn btn-sm btn-outline-primary" data-act="<?= strtolower($action) ?>"><?= $t($action) ?></button>
                    <?php endforeach; ?>
                </div>
                <div class="jr-map" data-map></div>
                <output data-distance></output>
                <div class="jr-tools jr-point">
                    <label><?= $t('POINT') ?><select class="form-select" data-point></select></label>
                    <?php foreach (['LAT','LNG','ALT','LABEL'] as $field) : ?>
                        <label><?= $t($field) ?><input class="form-control" data-coordinate="<?= $field ?>" maxlength="<?= $field === 'LABEL' ? 100 : 18 ?>"></label>
                    <?php endforeach; ?>
                    <?php foreach (['ADDPOINT','APPLY','DELETE'] as $action) : ?>
                        <button type="button" class="btn btn-sm btn-outline-primary" data-act="<?= strtolower($action) ?>"><?= $t($action) ?></button>
                    <?php endforeach; ?>
                </div>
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
