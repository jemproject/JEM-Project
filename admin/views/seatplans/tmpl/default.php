<?php
/** @package JEM @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL */
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Uri\Uri;

$escape = static fn ($value): string => htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
$wa = Factory::getApplication()->getDocument()->getWebAssetManager();
$wa->registerAndUseStyle('com_jem.seatplan.editor', 'com_jem/seatplan-editor.css', ['version' => 'auto']);
$wa->registerAndUseScript('com_jem.seatplan.shapes', 'com_jem/seat-plan-shapes.js', ['version' => 'auto'], ['defer' => true]);
$wa->registerAndUseScript('com_jem.seatplan.editor', 'com_jem/seatplan-editor.js', ['version' => 'auto'], ['defer' => true], ['com_jem.seatplan.shapes']);
$labels = [];
foreach (['TITLE', 'DRAFT', 'PUBLISHED', 'SAVED', 'INVALID', 'STALE', 'INCOMPLETE', 'UNSAVED', 'NO_PLAN',
    'ROW', 'SEAT', 'PHYSICAL', 'USABLE', 'DISABLED', 'AUXILIARY', 'CAPACITY', 'SELECT_SEAT', 'NEW_DRAFT',
    'ERROR_POSITION', 'ERROR_IDENTITY', 'ERROR_LABEL', 'ERROR_OVERLAP', 'ERROR_CAPACITY', 'ERROR_CANVAS', 'CAPACITY_EXCEEDED', 'RESTRICTED_VIEW',
    'ERROR_LIMIT', 'ERROR_TOO_MANY_ERRORS', 'LOADING', 'PUBLISH_CONFIRM', 'POLYGON_HELP', 'ALL_FLOORS', 'LABEL', 'STAGE', 'SCREEN', 'VERTEX_HELP', 'PREVIEW_HELP', 'RESIZE_GROUP', 'BACKGROUND_EMPTY', 'PREVIEW_COUNT', 'NO_SELECTION', 'RECTANGLE', 'ELLIPSE', 'LINE', 'STAIRS'] as $key) {
    $labels[strtolower($key)] = Text::_('COM_JEM_SEATPLAN_' . strtoupper($key));
}
Factory::getApplication()->getDocument()->addScriptOptions('com_jem.seatplan', [
    'overview' => $this->overview, 'token' => Session::getFormToken(),
    'endpoint' => Uri::base() . 'index.php?option=com_jem&format=json&task=seatplans.', 'labels' => $labels,
]);
?>
<div class="jem-seatplan-editor">
    <p class="seatplan-help" hidden><?php echo Text::_('COM_JEM_SEATPLAN_INTRO'); ?></p>
    <form method="get" action="index.php" class="seatplan-layout-form d-flex flex-wrap align-items-center gap-2 mb-3">
        <input type="hidden" name="option" value="com_jem">
        <input type="hidden" name="view" value="seatplans">
        <?php if ($this->venueId > 0) : ?><input type="hidden" name="venue_id" value="<?php echo $this->venueId; ?>"><?php endif; ?>
        <label for="seatplan-search"><?php echo Text::_('JSEARCH_FILTER'); ?></label>
        <input type="search" id="seatplan-search" class="form-control w-auto" name="search" value="<?php echo $escape($this->search); ?>">
        <button class="btn btn-secondary" type="submit"><?php echo Text::_('JSEARCH_FILTER_SUBMIT'); ?></button>
        <label for="seatplan-layout"><?php echo Text::_('COM_JEM_SEATPLAN_LAYOUT'); ?></label>
        <select name="layout_id" id="seatplan-layout" class="form-select w-auto">
            <option value="0"><?php echo Text::_('JSELECT'); ?></option>
            <?php foreach ($this->layouts as $layout) : ?>
                <option value="<?php echo (int) $layout->id; ?>" <?php echo (int) ($this->overview['layout']['id'] ?? 0) === (int) $layout->id ? 'selected' : ''; ?>>
                    <?php echo $escape($layout->venue . ' / ' . $layout->space_name . ' / ' . $layout->name . ' (v' . $layout->revision . ')'); ?>
                </option>
            <?php endforeach; ?>
        </select>
        <button class="btn btn-primary" type="submit"><?php echo Text::_('COM_JEM_SEATPLAN_OPEN'); ?></button>
    </form>
    <?php if ($this->overview) : ?>
    <div id="seatplan-message" role="status" aria-live="polite"></div>
    <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
        <strong id="seatplan-state"></strong>
        <button type="button" id="seatplan-draft" class="btn btn-secondary"><?php echo Text::_('COM_JEM_SEATPLAN_NEW_DRAFT'); ?></button>
        <button type="button" id="seatplan-save" class="btn btn-primary"><?php echo Text::_('COM_JEM_SEATPLAN_SAVE_AREA'); ?></button>
        <button type="button" id="seatplan-publish" class="btn btn-success"><?php echo Text::_('COM_JEM_SEATPLAN_PUBLISH'); ?></button>
        <button type="button" id="seatplan-help" class="btn btn-outline-secondary ms-auto" aria-pressed="false"><?php echo Text::_('JHELP'); ?></button>
    </div>
    <div class="seatplan-workspace">
        <aside class="seatplan-tools">
            <label for="seatplan-area"><?php echo Text::_('COM_JEM_SEATPLAN_AREA'); ?></label>
            <select id="seatplan-area" class="form-select mb-2"></select>
            <div class="seatplan-grid-fields mb-2">
                <label><?php echo Text::_('COM_JEM_SEATPLAN_FLOOR'); ?><input id="seatplan-floor" type="number" class="form-control" min="-99" max="999" value="0"></label>
                <label><?php echo Text::_('COM_JEM_SEATPLAN_FLOOR_LABEL'); ?><input id="seatplan-floor-label" class="form-control" maxlength="60"></label>
            </div>
            <label for="seatplan-floor-view"><?php echo Text::_('COM_JEM_SEATPLAN_VIEW_FLOOR'); ?></label>
            <select id="seatplan-floor-view" class="form-select mb-2"></select>
            <p id="seatplan-counts" aria-live="polite"></p>
            <div class="d-flex flex-wrap gap-2 mb-2">
                <button id="seatplan-overview" class="btn btn-outline-secondary" type="button"><?php echo Text::_('COM_JEM_SEATPLAN_OVERVIEW'); ?></button>
                <button id="seatplan-sector" class="btn btn-outline-secondary" type="button"><?php echo Text::_('COM_JEM_SEATPLAN_SECTOR'); ?></button>
            </div>
            <details open>
                <summary><?php echo Text::_('COM_JEM_SEATPLAN_CANVAS'); ?></summary>
                <div class="seatplan-grid-fields">
                    <label><?php echo Text::_('COM_JEM_SEATPLAN_WIDTH'); ?><input id="seatplan-width" class="form-control" type="number" min="100" max="20000" value="1000"></label>
                    <label><?php echo Text::_('COM_JEM_SEATPLAN_HEIGHT'); ?><input id="seatplan-height" class="form-control" type="number" min="100" max="20000" value="700"></label>
                </div>
                <button id="seatplan-resize" class="btn btn-outline-primary my-2" type="button"><?php echo Text::_('JAPPLY'); ?></button>
                <p class="form-text seatplan-help" hidden><?php echo Text::_('COM_JEM_SEATPLAN_BACKGROUND_HELP'); ?></p>
                <p class="form-text seatplan-help" hidden><?php echo Text::_('COM_JEM_SEATPLAN_VERTEX_HELP'); ?></p>
            </details>
            <details>
                <summary><?php echo Text::_('COM_JEM_SEATPLAN_ASSIGNMENT'); ?></summary>
                <label for="seatplan-assignment-mode"><?php echo Text::_('COM_JEM_SEATPLAN_ASSIGNMENT_MODE'); ?></label>
                <select id="seatplan-assignment-mode" class="form-select">
                    <?php foreach (['front_left', 'front_right', 'front_center', 'center_center'] as $mode) : ?>
                        <option value="<?php echo $mode; ?>"><?php echo Text::_('COM_JEM_SEATPLAN_ASSIGNMENT_' . strtoupper($mode)); ?></option>
                    <?php endforeach; ?>
                </select>
                <label for="seatplan-assignment-rows"><?php echo Text::_('COM_JEM_SEATPLAN_ASSIGNMENT_ROWS'); ?></label>
                <select id="seatplan-assignment-rows" class="form-select">
                    <option value="straight"><?php echo Text::_('COM_JEM_SEATPLAN_ROWS_STRAIGHT'); ?></option>
                    <option value="concentric"><?php echo Text::_('COM_JEM_SEATPLAN_ROWS_CONCENTRIC'); ?></option>
                </select>
                <label for="seatplan-assignment-front"><?php echo Text::_('COM_JEM_SEATPLAN_ASSIGNMENT_FRONT'); ?></label>
                <input id="seatplan-assignment-front" class="form-control" type="number" min="0" max="359.99" step="0.01" value="0">
                <div class="seatplan-grid-fields">
                    <label><?php echo Text::_('COM_JEM_SEATPLAN_ASSIGNMENT_CENTRE_X'); ?><input id="seatplan-assignment-x" class="form-control" type="number" min="0" step="0.01" placeholder="Auto"></label>
                    <label><?php echo Text::_('COM_JEM_SEATPLAN_ASSIGNMENT_CENTRE_Y'); ?><input id="seatplan-assignment-y" class="form-control" type="number" min="0" step="0.01" placeholder="Auto"></label>
                </div>
                <button id="seatplan-assignment-selected" type="button" class="btn btn-outline-secondary my-2"><?php echo Text::_('COM_JEM_SEATPLAN_ASSIGNMENT_SELECTED'); ?></button>
                <p class="form-text"><?php echo Text::_('COM_JEM_SEATPLAN_ASSIGNMENT_HELP'); ?></p>
            </details>
            <details open>
                <summary><?php echo Text::_('COM_JEM_SEATPLAN_GENERATE'); ?></summary>
                <div class="seatplan-grid-fields">
                    <?php foreach (['rows' => 5, 'columns' => 8, 'start' => 1, 'spacing' => 28, 'row-spacing' => 28, 'rotation' => 0, 'curve' => 0] as $name => $value) : ?>
                        <label><?php echo Text::_('COM_JEM_SEATPLAN_' . strtoupper(str_replace('-', '_', $name))); ?><input class="form-control" id="seatplan-<?php echo $name; ?>" type="number" value="<?php echo $value; ?>" step="1"></label>
                    <?php endforeach; ?>
                    <label><?php echo Text::_('COM_JEM_SEATPLAN_FIRST_ROW'); ?><input id="seatplan-first-row" class="form-control" value="A" maxlength="32"></label>
                    <label class="seatplan-numbering-field"><?php echo Text::_('COM_JEM_SEATPLAN_NUMBERING'); ?><select id="seatplan-numbering" class="form-select w-100">
                        <?php foreach (['ascending', 'descending', 'odd', 'even', 'odd_descending', 'even_descending', 'letters', 'letters_descending', 'centre_aisle'] as $mode) : ?>
                            <option value="<?php echo $mode; ?>"><?php echo Text::_('COM_JEM_SEATPLAN_NUMBER_' . strtoupper($mode)); ?></option>
                        <?php endforeach; ?>
                    </select></label>
                </div>
                <figure class="seatplan-block-preview mt-3 mb-2">
                    <figcaption><?php echo Text::_('COM_JEM_SEATPLAN_PREVIEW'); ?></figcaption>
                    <canvas id="seatplan-preview" width="520" height="320" role="img" aria-label="<?php echo $escape(Text::_('COM_JEM_SEATPLAN_PREVIEW')); ?>" aria-describedby="seatplan-preview-info"></canvas>
                    <p id="seatplan-preview-info" class="form-text mb-0" aria-live="polite"></p>
                    <p class="form-text seatplan-help mb-0" hidden><?php echo Text::_('COM_JEM_SEATPLAN_PREVIEW_HELP'); ?></p>
                </figure>
                <button id="seatplan-generate" class="btn btn-outline-primary my-2" type="button"><?php echo Text::_('COM_JEM_SEATPLAN_ADD_BLOCK'); ?></button>
            </details>

            <details>
                <summary><?php echo Text::_('COM_JEM_SEATPLAN_TABLE_GENERATOR'); ?></summary>
                <div class="seatplan-grid-fields">
                    <label><?php echo Text::_('COM_JEM_SEATPLAN_TABLE_SHAPE'); ?><select id="seatplan-table-shape" class="form-select">
                        <?php foreach (['round', 'rectangle', 'square'] as $shape) : ?>
                        <option value="<?php echo $shape; ?>"><?php echo Text::_('COM_JEM_SEATPLAN_TABLE_' . strtoupper($shape)); ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <label><?php echo Text::_('COM_JEM_SEATPLAN_TABLE_PLACES'); ?><input id="seatplan-table-places" type="number" min="1" max="100" value="6" class="form-control"></label>
                    <label><?php echo Text::_('COM_JEM_SEATPLAN_WIDTH'); ?><input id="seatplan-table-width" type="number" min="40" max="1000" value="100" class="form-control"></label>
                    <label><?php echo Text::_('COM_JEM_SEATPLAN_HEIGHT'); ?><input id="seatplan-table-height" type="number" min="40" max="1000" value="100" class="form-control"></label>
                </div>
                <p class="form-text seatplan-help" hidden><?php echo Text::_('COM_JEM_SEATPLAN_TABLE_HELP'); ?></p>
                <button id="seatplan-generate-table" type="button" class="btn btn-outline-primary my-2"><?php echo Text::_('COM_JEM_SEATPLAN_ADD_TABLE'); ?></button>
            </details>

        </aside>
        <div class="seatplan-drawing">
            <p class="text-muted seatplan-help" hidden><?php echo Text::_('COM_JEM_SEATPLAN_DRAW_HELP'); ?></p>
            <div class="seatplan-shape-toolbar mb-2" role="group" aria-label="<?php echo $escape(Text::_('COM_JEM_SEATPLAN_CANVAS')); ?>">
                <?php
                $toolGroups = [
                    'ZOOM' => [
                        'fit' => ['FIT', 'M4 9V4h5m6 0h5v5M4 15v5h5m6 0h5v-5M9 9h6v6H9Z'],
                        'zoom-in' => ['ZOOM_IN', 'M5 12h14m-7-7v14'],
                        'zoom-out' => ['ZOOM_OUT', 'M5 12h14'],
                        'full' => ['FULL', 'M3 5h18v14H3ZM6 10V8h3m6 8h3v-2'],
                    ],
                    'BACKGROUND_TOOLS' => [
                        'background' => ['BACKGROUND', 'M2 12s4-7 10-7 10 7 10 7-4 7-10 7S2 12 2 12ZM9 12a3 3 0 1 0 6 0 3 3 0 0 0-6 0', true],
                        'background-edit' => ['BACKGROUND_EDIT', 'M3 3h18v18H3ZM3 17l5-6 4 4 3-3 6 6M7 7h2'],
                    ],
                    'OUTLINE_TOOLS' => [
                        'outline' => ['OUTLINE', 'M4 4h12l5 10-7 7H4ZM4 4v4m-2-2h4', true],
                        'shape-edit' => ['EDIT_SHAPE', 'M5 5h14v14H5ZM3 3h4v4H3Zm14 0h4v4h-4Zm0 14h4v4h-4ZM3 17h4v4H3Z', true],
                        'shape-curve' => ['EDGE_CURVE', 'M3 19Q3 3 21 3M3 19l18-16', true],
                        'shape-insert' => ['INSERT_VERTEX', 'M3 12h18M12 5v14M1 10h4v4H1Zm18 0h4v4h-4Z'],
                        'shape-delete' => ['DELETE_VERTEX', 'M3 12h5m8 0h5M9 9l6 6m0-6-6 6M1 10h4v4H1Zm18 0h4v4h-4Z'],
                    ],
                ];
                ?>
                <?php foreach ($toolGroups as $group => $tools) : ?>
                <?php if ($group === 'OUTLINE_TOOLS') : ?>
                <span class="seatplan-tool-break" aria-hidden="true"></span>
                <?php endif; ?>
                <div class="seatplan-tool-group" role="group" aria-label="<?php echo $escape(Text::_('COM_JEM_SEATPLAN_' . $group)); ?>">
                    <?php foreach ($tools as $id => $tool) : ?>
                        <?php $label = $escape(Text::_('COM_JEM_SEATPLAN_' . $tool[0])); ?>
                        <span class="seatplan-tool" title="<?php echo $label; ?>">
                        <?php if ($id === 'background-edit') : ?>
                        <a id="seatplan-background-edit" class="btn btn-outline-secondary seatplan-tool-button" title="<?php echo $label; ?>" aria-label="<?php echo $label; ?>" href="index.php?option=com_jem&amp;task=venue.edit&amp;id=<?php echo (int) $this->overview['layout']['venue_id']; ?>&amp;profile_id=<?php echo (int) $this->overview['layout']['profile_id']; ?>&amp;active_tab=capacity">
                        <?php else : ?>
                        <button id="seatplan-<?php echo $id; ?>" class="btn btn-outline-<?php echo $id === 'shape-delete' ? 'danger' : 'secondary'; ?> seatplan-tool-button" type="button" title="<?php echo $label; ?>" aria-label="<?php echo $label; ?>" <?php if (!empty($tool[2])) : ?>aria-pressed="<?php echo $id === 'background' ? 'true' : 'false'; ?>"<?php endif; ?>>
                        <?php endif; ?>
                            <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="<?php echo $escape($tool[1]); ?>"/></svg>
                        <?php echo $id === 'background-edit' ? '</a>' : '</button>'; ?>
                        <span class="seatplan-tool-tooltip" aria-hidden="true"><?php echo $label; ?></span>
                        </span>
                    <?php endforeach; ?>
                    <?php if ($group === 'OUTLINE_TOOLS') : ?>
                    <?php $label = $escape(Text::_('COM_JEM_SEATPLAN_OUTLINE_FINISH')); ?>
                    <button id="seatplan-outline-finish" type="button" class="btn btn-outline-primary seatplan-tool-button" title="<?php echo $label; ?>" aria-label="<?php echo $label; ?>" hidden>
                        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="m4 12 5 5L20 6"/></svg>
                    </button>
                    <?php endif; ?>
                    <?php if ($group === 'BACKGROUND_TOOLS') : ?>
                    <div class="seatplan-background-transparency">
                        <label class="visually-hidden" for="seatplan-transparency"><?php echo Text::_('COM_JEM_SEATPLAN_TRANSPARENCY'); ?></label>
                        <input type="range" id="seatplan-transparency" min="0" max="100" step="1" value="35" title="<?php echo $escape(Text::_('COM_JEM_SEATPLAN_TRANSPARENCY')); ?>" aria-describedby="seatplan-transparency-value">
                        <output id="seatplan-transparency-value" for="seatplan-transparency">35%</output>
                    </div>
                    <?php endif; ?>
                </div>
                <?php endforeach; ?>
                <span class="seatplan-tool-break seatplan-tool-break-narrow" aria-hidden="true"></span>
                <div class="seatplan-tool-group seatplan-selection-toolbar" role="group" aria-label="<?php echo $escape(Text::_('COM_JEM_SEATPLAN_SELECTION')); ?>">
                    <?php
                    $alignmentTools = [
                        'align-horizontal' => 'M2 12h20M5 4h4v16H5ZM15 7h4v10h-4Z',
                        'align-vertical' => 'M12 2v20M4 5h16v4H4ZM7 15h10v4H7Z',
                        'distribute-horizontal' => 'M3 3v18m18-18v18M1 8h4v8H1ZM10 5h4v14h-4ZM19 8h4v8h-4ZM5 12h5m4 0h5',
                        'distribute-vertical' => 'M3 3h18M3 21h18M8 1h8v4H8ZM5 10h14v4H5ZM8 19h8v4H8ZM12 5v5m0 4v5',
                    ];
                    ?>
                    <?php foreach ($alignmentTools as $id => $icon) : ?>
                        <?php $label = $escape(Text::_('COM_JEM_SEATPLAN_' . strtoupper(str_replace('-', '_', $id)))); ?>
                        <span class="seatplan-tool" title="<?php echo $label; ?>">
                            <button id="seatplan-<?php echo $id; ?>" class="btn btn-outline-secondary seatplan-tool-button" type="button" title="<?php echo $label; ?>" aria-label="<?php echo $label; ?>">
                                <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="<?php echo $escape($icon); ?>"/></svg>
                            </button>
                            <span class="seatplan-tool-tooltip" aria-hidden="true"><?php echo $label; ?></span>
                        </span>
                    <?php endforeach; ?>
                </div>
                <div class="seatplan-tool-group" role="group" aria-label="<?php echo $escape(Text::_('COM_JEM_SEATPLAN_HISTORY')); ?>">
                    <?php foreach (['undo' => 'M9 10H3V4M3 10a8 8 0 1 1 1 8', 'redo' => 'M15 10h6V4m0 6a8 8 0 1 0-1 8'] as $id => $icon) : ?>
                        <?php $label = $escape(Text::_('COM_JEM_SEATPLAN_' . strtoupper($id))); ?>
                        <span class="seatplan-tool" title="<?php echo $label; ?>">
                            <button id="seatplan-<?php echo $id; ?>" class="btn btn-outline-secondary seatplan-tool-button" type="button" title="<?php echo $label; ?>" aria-label="<?php echo $label; ?>">
                                <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="<?php echo $escape($icon); ?>"/></svg>
                            </button>
                            <span class="seatplan-tool-tooltip" aria-hidden="true"><?php echo $label; ?></span>
                        </span>
                    <?php endforeach; ?>
                </div>
            </div>
            <p id="seatplan-background-info" class="form-text" hidden></p>
            <div class="d-flex flex-wrap gap-3 mb-2">
                <label><input type="checkbox" id="seatplan-guides" checked> <?php echo Text::_('COM_JEM_SEATPLAN_GUIDES'); ?></label>
                <label><input type="checkbox" id="seatplan-row-guides"> <?php echo Text::_('COM_JEM_SEATPLAN_ROW_GUIDES'); ?></label>
            </div>
            <div id="seatplan-canvas" tabindex="0" role="group" aria-label="<?php echo $escape(Text::_('COM_JEM_SEATPLAN_CANVAS')); ?>"></div>
            <div id="seatplan-errors" role="alert"></div>
        </div>
        <aside class="seatplan-inspector">
            <details open>
                <summary><?php echo Text::_('COM_JEM_SEATPLAN_POSITION'); ?></summary>
                <p id="seatplan-selected"><?php echo Text::_('COM_JEM_SEATPLAN_SELECT_SEAT'); ?></p>
                <label><?php echo Text::_('COM_JEM_SEATING_ZONE'); ?><input id="seatplan-edit-zone" class="form-control" maxlength="60"></label>
                <p class="small seatplan-help" hidden><?php echo Text::_('COM_JEM_SEATING_ZONE_HELP'); ?></p>
                <div class="seatplan-grid-fields">
                    <label><?php echo Text::_('COM_JEM_SEATPLAN_ROW'); ?><input id="seatplan-edit-row" class="form-control" maxlength="32"></label>
                    <label><?php echo Text::_('COM_JEM_SEATPLAN_SEAT'); ?><input id="seatplan-edit-label" class="form-control" maxlength="32"></label>
                    <label><?php echo Text::_('COM_JEM_SEATPLAN_TYPE'); ?><select id="seatplan-edit-type" class="form-select">
                        <?php foreach (['standard', 'wheelchair', 'companion', 'stroller', 'child'] as $type) : ?>
                        <option value="<?php echo $type; ?>"><?php echo Text::_('COM_JEM_SEATPLAN_TYPE_' . strtoupper($type)); ?></option>
                        <?php endforeach; ?>
                    </select></label>
                    <?php foreach (['width', 'height'] as $dimension) : ?>
                    <label><?php echo Text::_('COM_JEM_SEATPLAN_SEAT_' . strtoupper($dimension)); ?><input id="seatplan-edit-<?php echo $dimension; ?>" class="form-control" type="number" min="8" max="64" step="0.01" value="16"></label>
                    <?php endforeach; ?>
                    <?php foreach (['x', 'y', 'angle'] as $field) : ?>
                    <label><?php echo Text::_('COM_JEM_SEATPLAN_' . strtoupper($field)); ?><input id="seatplan-edit-<?php echo $field; ?>" class="form-control" type="number" step="0.1"></label>
                    <?php endforeach; ?>
                    <label><?php echo Text::_('COM_JEM_SEATPLAN_FILL'); ?><input id="seatplan-edit-fill" class="form-control form-control-color" type="color" value="#dcebf6"></label>
                    <label><?php echo Text::_('COM_JEM_SEATPLAN_STROKE'); ?><input id="seatplan-edit-stroke" class="form-control form-control-color" type="color" value="#315e7c"></label>
                </div>
                <fieldset class="seatplan-symbol-options my-2">
                    <legend><?php echo Text::_('COM_JEM_SEATPLAN_SYMBOL'); ?></legend>
                    <?php foreach (['none', 'armchair', 'chair', 'stool', 'wheelchair', 'child'] as $symbol) : ?>
                    <label title="<?php echo $escape(Text::_('COM_JEM_SEATPLAN_SYMBOL_' . strtoupper($symbol))); ?>">
                        <input type="radio" name="seatplan-symbol" value="<?php echo $symbol; ?>" <?php echo $symbol === 'none' ? 'checked' : ''; ?>>
                        <svg viewBox="0 0 32 32" data-symbol-preview="<?php echo $symbol; ?>" aria-hidden="true"></svg>
                        <span><?php echo Text::_('COM_JEM_SEATPLAN_SYMBOL_' . strtoupper($symbol)); ?></span>
                    </label>
                    <?php endforeach; ?>
                </fieldset>
                <label class="d-block"><input type="checkbox" id="seatplan-edit-restricted"> <?php echo Text::_('COM_JEM_SEATPLAN_RESTRICTED_VIEW'); ?></label>
                <label class="d-block"><input type="checkbox" id="seatplan-edit-disabled"> <?php echo Text::_('COM_JEM_SEATPLAN_DISABLED'); ?></label>
                <label class="d-block"><input type="checkbox" id="seatplan-edit-counts" checked> <?php echo Text::_('COM_JEM_SEATPLAN_COUNTS'); ?></label>
                <button id="seatplan-colour" class="btn btn-outline-primary my-2" type="button"><?php echo Text::_('COM_JEM_SEATPLAN_APPLY_COLOURS'); ?></button>
                <button id="seatplan-edit" class="btn btn-outline-primary my-2" type="button"><?php echo Text::_('JAPPLY'); ?></button>
                <button id="seatplan-delete" class="btn btn-outline-danger my-2" type="button"><?php echo Text::_('COM_JEM_SEATPLAN_DELETE_SELECTION'); ?></button>
                <button id="seatplan-copy" class="btn btn-outline-secondary my-2" type="button"><?php echo Text::_('COM_JEM_SEATPLAN_COPY'); ?></button>
            </details>
            <details open>
                <summary><?php echo Text::_('COM_JEM_SEATPLAN_DECORATIONS'); ?></summary>
                <label><?php echo Text::_('COM_JEM_SEATPLAN_LABEL'); ?><input id="seatplan-object-label" class="form-control" maxlength="100"></label>
                <div class="seatplan-grid-fields">
                    <?php foreach (['x' => 150, 'y' => 35, 'width' => 200, 'height' => 35, 'angle' => 0] as $field => $value) : ?>
                    <label><?php echo Text::_('COM_JEM_SEATPLAN_' . strtoupper($field)); ?><input id="seatplan-object-<?php echo $field; ?>" class="form-control" type="number" step="0.1" value="<?php echo $value; ?>"></label>
                    <?php endforeach; ?>
                </div>
                <div class="d-flex flex-wrap gap-2 my-2">
                    <?php foreach (['label', 'stage', 'screen', 'rectangle', 'ellipse', 'line', 'stairs'] as $kind) : ?>
                    <button type="button" id="seatplan-add-<?php echo $kind; ?>" class="btn btn-outline-secondary"><?php echo Text::_('COM_JEM_SEATPLAN_ADD_' . strtoupper($kind)); ?></button>
                    <?php endforeach; ?>
                    <button type="button" id="seatplan-edit-object" class="btn btn-outline-primary"><?php echo Text::_('JAPPLY'); ?></button>
                </div>
                <p class="form-text seatplan-help" hidden><?php echo Text::_('COM_JEM_SEATPLAN_DECORATIONS_HELP'); ?></p>
            </details>
        </aside>
    </div>
    <?php else : ?>
        <p class="alert alert-info"><?php echo Text::_('COM_JEM_SEATPLAN_SELECT_LAYOUT'); ?></p>
    <?php endif; ?>
</div>
