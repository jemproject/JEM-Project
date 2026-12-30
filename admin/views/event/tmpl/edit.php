<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 *
 * @todo: move js to a file
 */

defined('_JEXEC') or die;

use Joomla\CMS\Router\Route;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Factory;
use Joomla\CMS\Layout\LayoutHelper;
use Joomla\CMS\Uri\Uri;

require_once JPATH_SITE . '/components/com_jem/classes/customfields.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/categorycustomfields.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/eventimagepath.class.php';

JemHelper::loadCss('event-editor-advanced');

$this->document->addScript(Uri::root(true) . '/media/com_jem/js/recurrence.js');

$wa = $this->document->getWebAssetManager();
$wa->registerAndUseScript('jem.event-registration-capacity', 'com_jem/event-registration-capacity.js', [], [], ['core']);
Text::script('COM_JEM_EVENT_REGISTRATION_CAPACITY_REQUIRED');
$wa->useScript('keepalive')
    ->useScript('form.validate')
    ->useScript('inlinehelp')
    ->useScript('multiselect');
$wa->registerAndUseScript(
    'com_jem.category-custom-fields',
    'media/com_jem/js/categorycustomfields.js',
    array(),
    array('defer' => true)
);

// Create shortcut to parameters.
$params = $this->state->get('params');
$params = $params->toArray();

$typeField = $this->form->getField('type_id');
$contactField = $this->form->getField('contactid');
$articleAutoInfo = htmlspecialchars(Text::_('COM_JEM_EVENT_ARTICLE_AUTO_INFO'), ENT_QUOTES, 'UTF-8');
$articleAutoInfoCategory = htmlspecialchars(Text::_('COM_JEM_EVENT_ARTICLE_AUTO_INFO_CATEGORY'), ENT_QUOTES, 'UTF-8');
$articleCategoryRules = array();

try {
    $db = Factory::getContainer()->get('DatabaseDriver');
    $query = $db->getQuery(true)
        ->select(array(
            $db->quoteName('jc.id'),
            $db->quoteName('jc.article_category_id'),
            $db->quoteName('jc.article_create_mode'),
            $db->quoteName('cc.title', 'article_category_title'),
        ))
        ->from($db->quoteName('#__jem_categories', 'jc'))
        ->join('LEFT', $db->quoteName('#__categories', 'cc') . ' ON ' . $db->quoteName('cc.id') . ' = ' . $db->quoteName('jc.article_category_id') . ' AND ' . $db->quoteName('cc.extension') . ' = ' . $db->quote('com_content'));
    $db->setQuery($query);

    foreach ($db->loadObjectList() ?: array() as $categoryRule) {
        $articleCategoryRules[(int) $categoryRule->id] = array(
            'categoryId'    => (int) $categoryRule->article_category_id,
            'categoryTitle' => (string) $categoryRule->article_category_title,
            'mode'          => (int) $categoryRule->article_create_mode,
        );
    }
} catch (Throwable $e) {
    $articleCategoryRules = array();
}

$this->document->addStyleDeclaration('
    .jem-associated-article-options {
        border: 0;
        margin: 0 !important;
        padding: 0 .5rem !important;
    }
    .jem-associated-article-options .adminformlist {
        margin-bottom: 0;
    }
    .jem-associated-article-options .adminformlist li {
        margin-bottom: .35rem;
    }
    .jem-associated-article-options .alert {
        margin-top: .35rem !important;
    }
    .jem-associated-article-options .jem-associated-article-row {
        display: grid;
        grid-template-columns: minmax(14rem, 240px) minmax(0, 1fr);
        align-items: center;
        column-gap: 0;
    }
    .jem-associated-article-options .jem-associated-article-row label {
        margin-bottom: 0;
    }
    .jem-associated-article-options .jem-associated-article-row .alert {
        grid-column: 2;
    }
    .jem-associated-article-picker {
        display: flex;
        flex-wrap: nowrap;
        align-items: stretch;
        max-width: 100%;
    }
    .jem-associated-article-picker > * {
        flex: 1 1 auto;
        min-width: 0;
    }
');

?>

<script>
    function checkmaxplaces()
    {
        $('#jform_maxplaces').on('change', function(){
            if ($('#event-available')) {
                var val = parseInt($('#jform_maxplaces').val());
                var booked = parseInt($('#event-booked').val());
                $('#event-available').val((val-booked));
            }
        });

        $('#jform_maxplaces').on('keyup', function(){
            if ($('#event-available')) {
                var val = parseInt($('#jform_maxplaces').val());
                var booked = parseInt($('#event-booked').val());
                $('#event-available').val((val-booked));
            }
        });
    }

    function testcomm()
    {
        var commhandler = $("#jform_attribs_event_comunsolution");
        var nrcommhandler = commhandler.options[commhandler.selectedIndex].value;

        if (nrcommhandler == 1) {
            common();
        } else {
            commoff();
        }
    }

    function testmap()
    {
        var mapserv = $("#jform_attribs_event_show_mapserv");
        var nrmapserv = mapserv.options[mapserv.selectedIndex].value;

        if (nrmapserv == 1 || nrmapserv == 2) {
            eventmapon();
        } else {
            eventmapoff();
        }
    }

    function eventmapon()
    {
        document.getElementById('eventmap1').style.display = '';
        document.getElementById('eventmap2').style.display = '';
    }

    function eventmapoff()
    {
        document.getElementById('eventmap1').style.display = 'none';
        document.getElementById('eventmap2').style.display = 'none';
    }

    function common()
    {
        document.getElementById('comm1').style.display = '';
    }

    function commoff()
    {
        document.getElementById('comm1').style.display = 'none';
    }
</script>
<script>
    function jemEventInvalidFieldLabel(field)
    {
        var label = field.id ? document.querySelector('label[for="' + CSS.escape(field.id) + '"]') : null;
        if (!label) {
            label = field.closest('.control-group, .subform-repeatable-group')?.querySelector('label');
        }
        if (label) {
            var cleanLabel = label.cloneNode(true);
            cleanLabel.querySelectorAll('.form-control-feedback, .star, .required').forEach(function(node) {
                node.remove();
            });
            var labelText = cleanLabel.textContent.replace(/\s*\*\s*$/, '').trim();
            if (labelText) {
                return labelText;
            }
        }
        return field.getAttribute('aria-label') || field.name || field.id || <?php echo json_encode(Text::_('COM_JEM_REQUIRED')); ?>;
    }

    function jemRevealInvalidEventFields(form)
    {
        var invalidFields = Array.from(form.querySelectorAll('[aria-invalid="true"], .form-control-danger.invalid'))
            .filter(function(field, index, fields) {
                return fields.indexOf(field) === index;
            });
        if (!invalidFields.length) {
            return;
        }

        var first = invalidFields[0];
        var tabPane = first.closest('.tab-pane');
        if (tabPane && window.bootstrap && bootstrap.Tab) {
            var tabSelector = '[data-bs-target="#' + CSS.escape(tabPane.id) + '"], [href="#' + CSS.escape(tabPane.id) + '"], [aria-controls="' + CSS.escape(tabPane.id) + '"]';
            var tabTrigger = document.querySelector(tabSelector);
            if (tabTrigger) {
                bootstrap.Tab.getOrCreateInstance(tabTrigger).show();
            }
        }

        var collapse = first.closest('.accordion-collapse');
        if (collapse && window.bootstrap && bootstrap.Collapse) {
            bootstrap.Collapse.getOrCreateInstance(collapse, {toggle: false}).show();
        }

        var labels = invalidFields.map(jemEventInvalidFieldLabel).filter(function(label, index, values) {
            return values.indexOf(label) === index;
        });
        if (labels.length) {
            Joomla.renderMessages({
                error: [<?php echo json_encode(Text::_('COM_JEM_EVENT_REQUIRED_FIELDS')); ?>.replace('%s', labels.join(', '))]
            });
        }

        window.setTimeout(function() {
            first.scrollIntoView({behavior: 'smooth', block: 'center'});
            first.focus({preventScroll: true});
        }, 180);
    }

    Joomla.submitbutton = function(task)
    {
        var form = document.getElementById('event-form');
        if (task != 'event.cancel' && !Joomla.Jem.validateRegistrationCapacity(form)) {
            return false;
        }
        if (task !== 'event.cancel' && form.querySelector('[data-route-editor]')?.validateRoutes?.() === false) {
            return false;
        }
        if (task != 'event.cancel' && !document.formvalidator.isValid(form)) {
            jemRevealInvalidEventFields(form);
            return false;
        }

        Joomla.submitform(task, form);

        <?php //echo $this->form->getField('articletext')->save(); ?>

        document.getElementById("meta_keywords").value = $keywords;
        document.getElementById("meta_description").value = $description;
    }
</script>
<script>
    $(document).ready(function () {
        var requestedTab = new URLSearchParams(window.location.search).get('active_tab') || window.location.hash.replace('#', '');
        if (requestedTab === 'attachments' && window.bootstrap && bootstrap.Tab) {
            var tabTrigger = document.querySelector('[data-bs-target="#attachments"], [href="#attachments"], [aria-controls="attachments"]');
            if (tabTrigger) {
                bootstrap.Tab.getOrCreateInstance(tabTrigger).show();
            }
        }

        var $registraSelect = $("#jform_registra");
        var $restOfList = $registraSelect.closest(".adminformlist").find("li:not(:first-child)");
        $registraSelect.on("change", function () {
            var selectedValue = parseInt($(this).val());
            if (selectedValue === 0 && this.form.dataset.jemRegistrationMode !== "1") {
                $restOfList.hide();
            } else {
                $restOfList.show();
            }
        });
        var $minBookedUserInput = $("#jform_minbookeduser");
        var $maxBookedUserInput = $("#jform_maxbookeduser");
        var $maxPlacesInput = $("#jform_maxplaces");
        var $reservedPlacesInput = $("#jform_reservedplaces");

        $minBookedUserInput
            .add($maxBookedUserInput)
            .add($maxPlacesInput)
            .add($reservedPlacesInput)
            .on("change", function () {
                var minBookedUserValue = parseInt($minBookedUserInput.val());
                var maxBookedUserValue = parseInt($maxBookedUserInput.val());
                var maxPlacesValue = parseInt($maxPlacesInput.val());
                var reservedPlacesValue = parseInt($reservedPlacesInput.val());
                if (minBookedUserValue > maxPlacesValue && maxPlacesValue != 0) {
                    $minBookedUserInput.val(maxPlacesValue);
                }
                if (maxBookedUserValue > maxPlacesValue && maxPlacesValue != 0) {
                    $maxBookedUserInput.val(maxPlacesValue);
                }
                if (minBookedUserValue > maxBookedUserValue) {
                    $minBookedUserInput.val(maxBookedUserValue);
                }
                if (reservedPlacesValue > maxPlacesValue && maxPlacesValue != 0) {
                    $reservedPlacesInput.val(maxPlacesValue);
                }
            });
        // Trigger the change event on page load to initialize the state
        $registraSelect.change();
        $minBookedUserInput.change();

        var articleCategoryRules = <?php echo json_encode($articleCategoryRules); ?>;
        var articleAutoInfoText = <?php echo json_encode($articleAutoInfo); ?>;
        var articleAutoInfoCategoryText = <?php echo json_encode($articleAutoInfoCategory); ?>;
        var $articleBlock = $('.jem-associated-article-options');
        var $articleAction = $('#jform_create_article');
        var $articleUsage = $('#jform_attribs_article_usage');
        var $articleAutoInfo = $('#jem-article-auto-info');
        var $articleTargetCategory = $('#jform_article_target_category_id');

        function getSelectedCategoryIds() {
            var values = $('#jform_cats').val() || $('select[name="jform[cats][]"]').val() || $('input[name="jform[cats][]"]:checked').map(function () {
                return this.value;
            }).get() || [];

            if (!Array.isArray(values)) {
                values = [values];
            }

            return values.map(function (value) {
                return parseInt(value, 10) || 0;
            }).filter(Boolean);
        }

        function hasAssociatedArticle() {
            return $articleBlock.data('hasArticle') === 1 || parseInt($('#jform_article_id_id, #jform_article_id').first().val(), 10) > 0;
        }

        function setArticleRowVisibility(selector, visible) {
            $articleBlock.find(selector).toggle(!!visible);
        }

        function updateArticleTargetCategoryOptions(categories) {
            if (!$articleTargetCategory.length) {
                return;
            }

            if (!$articleTargetCategory.data('originalOptions')) {
                $articleTargetCategory.data('originalOptions', $articleTargetCategory.find('option').map(function () {
                    return {
                        value: this.value,
                        text: $(this).text()
                    };
                }).get());
            }

            var currentValue = parseInt($articleTargetCategory.val(), 10) || 0;
            $articleTargetCategory.empty();

            if (!categories.length) {
                ($articleTargetCategory.data('originalOptions') || []).forEach(function (option) {
                    $('<option>')
                        .val(option.value)
                        .text(option.text)
                        .appendTo($articleTargetCategory);
                });
                $articleTargetCategory.val(currentValue);
                $articleTargetCategory.trigger('change');
                return;
            }

            categories.forEach(function (category) {
                $('<option>')
                    .val(category.id)
                    .text(category.title || ('#' + category.id))
                    .appendTo($articleTargetCategory);
            });

            if (categories.length && categories.some(function (category) { return category.id === currentValue; })) {
                $articleTargetCategory.val(currentValue);
            } else if (categories.length) {
                $articleTargetCategory.val(categories[0].id);
            }

            $articleTargetCategory.trigger('change');
        }

        function updateAssociatedArticleOptions() {
            if (!$articleBlock.length || !$articleAction.length) {
                return;
            }

            var selected = getSelectedCategoryIds();
            var rules = selected.map(function (categoryId) {
                return articleCategoryRules[categoryId] || {categoryId: 0, mode: 0};
            });
            var hasAuto = rules.some(function (rule) {
                return parseInt(rule.mode, 10) === 1;
            });
            var hasConfigured = rules.some(function (rule) {
                return parseInt(rule.mode, 10) !== 0;
            });
            var autoArticleCategoryIds = [];
            var autoArticleCategoryTitles = [];
            var autoArticleCategories = [];
            rules.forEach(function (rule) {
                var categoryId = parseInt(rule.categoryId, 10) || 0;
                var mode = parseInt(rule.mode, 10);

                if (!categoryId) {
                    return;
                }

                if (mode === 1 && autoArticleCategoryIds.indexOf(categoryId) === -1) {
                    autoArticleCategoryIds.push(categoryId);
                    autoArticleCategoryTitles.push(rule.categoryTitle || ('#' + categoryId));
                    autoArticleCategories.push({
                        id: categoryId,
                        title: rule.categoryTitle || ('#' + categoryId)
                    });
                }
            });
            var articleSelected = hasAssociatedArticle();
            var actionValue = $articleAction.val();

            if (!$articleBlock.data('articleUsageInitialized') && !articleSelected && actionValue === '0' && $articleUsage.val() === 'information' && !hasConfigured) {
                $articleUsage.val('none');
            }
            $articleBlock.data('articleUsageInitialized', 1);

            var usageValue = $articleUsage.val() || 'none';
            var usesArticle = usageValue !== 'none';

            $articleAction.find('option[value="2"]').prop('disabled', !hasAuto).toggle(hasAuto);

            if (!usesArticle) {
                $articleAction.val('0');
                actionValue = '0';
            } else if (hasAuto) {
                $articleAction.val('2');
                actionValue = '2';
            } else {
                $articleAction.val('0');
                actionValue = '0';
            }

            setArticleRowVisibility('.js-jem-article-selector', usesArticle);
            setArticleRowVisibility('.js-jem-article-sync', usageValue === 'content');
            setArticleRowVisibility('.js-jem-article-target', usesArticle && hasAuto && autoArticleCategoryIds.length > 1);
            setArticleRowVisibility('.js-jem-article-usage', true);
            updateArticleTargetCategoryOptions((usesArticle && hasAuto) ? autoArticleCategories : []);
            if (hasAuto && autoArticleCategoryTitles.length) {
                $articleAutoInfo.html(articleAutoInfoCategoryText.replace('%s', $('<div>').text(autoArticleCategoryTitles.join(', ')).html()));
            } else {
                $articleAutoInfo.html(articleAutoInfoText);
            }
            $articleAutoInfo.prop('hidden', actionValue !== '2');
        }

        $articleUsage.on('change', updateAssociatedArticleOptions);
        $articleAction.on('change', updateAssociatedArticleOptions);
        $('#jform_cats, select[name="jform[cats][]"], input[name="jform[cats][]"]').on('change', updateAssociatedArticleOptions);
        $('#jform_article_id_id, #jform_article_id').on('change', function () {
            $('#jform_attribs_article_sync_mode').val('none').trigger('change');
            updateAssociatedArticleOptions();
        });
        $articleBlock.on('click', '.button-clear, .btn', function () {
            window.setTimeout(updateAssociatedArticleOptions, 100);
        });
        updateAssociatedArticleOptions();
    });
</script>
<form
        action="<?php echo Route::_('index.php?option=com_jem&layout=edit&id='.(int) $this->item->id); ?>"
        data-jem-registration-mode="<?php echo (int) $this->jemsettings->showfroregistra; ?>" class="form-validate" method="post" name="adminForm" id="event-form" enctype="multipart/form-data"
        data-jem-category-custom-fields-form>

    <config>
        <inlinehelp button="show"/>
    </config>

    <?php $recurr = !empty($this->item->series_id) ? $this->item : (empty($this->item->recurr_bak) ? $this->item : $this->item->recurr_bak); ?>
    <?php if (!empty($recurr->recurrence_number) || !empty($recurr->recurrence_type) || !empty($recurr->series_id)) : ?>
        <div class="description">
            <div style="float:left;">
                <?php echo JemOutput::recurrenceicon($recurr, false, false); ?>
            </div>
            <div class="floattext" style="margin-left:36px;">
                <strong><?php echo Text::_('COM_JEM_EDITEVENT_WARN_RECURRENCE_TITLE'); ?></strong>
                <br>
                <?php
                if (!empty($recurr->recurrence_type) && empty($recurr->recurrence_first_id)) {
                    echo nl2br(Text::_('COM_JEM_EDITEVENT_WARN_RECURRENCE_FIRST_TEXT'));
                } else {
                    echo nl2br(Text::_('COM_JEM_EDITEVENT_WARN_RECURRENCE_TEXT'));
                }
                ?>
            </div>
        </div>
        <div class="clear"></div>
    <?php endif; ?>

    <!-- START OF LEFT DIV -->
    <div class="row">
        <div class="col-md-7">

            <?php echo HTMLHelper::_('uitab.startTabSet', 'myTab', ['active' => 'info', 'recall' => !empty($this->item->id), 'breakpoint' => 768]); ?>
            <?php echo HTMLHelper::_('uitab.addTab', 'myTab', 'info', Text::_('COM_JEM_DETAILS')); ?>

            <!-- START OF LEFT FIELDSET -->
            <fieldset class="adminform">
                <ul class="adminformlist">
                    <li><div class="label-form"><?php echo $this->form->renderfield('title'); ?></div></li>
                    <li><div class="label-form"><?php echo $this->form->renderfield('alias'); ?></div></li>
                    <li><div class="label-form"><?php echo $this->form->renderfield('dates'); ?></div></li>
                    <li><div class="label-form"><?php echo $this->form->renderfield('enddates'); ?></div></li>
                    <li><div class="label-form"><?php echo $this->form->renderfield('times'); ?></div></li>
                    <li><div class="label-form"><?php echo $this->form->renderfield('endtimes'); ?></div></li>
                    <li><div class="label-form"><?php echo $this->form->renderfield('event_schedule'); ?></div></li>
                    <li><div class="label-form"><?php echo $this->form->renderfield('timezone_mode'); ?></div></li>
                    <li><div class="label-form"><?php echo $this->form->renderfield('timezone'); ?></div></li>
                    <?php if ($this->featurePolicy->allows(JemFeaturePolicy::FEATURE_PROGRAMMES)) : ?>
                        <li><div class="label-form"><?php echo $this->form->renderfield('parent_event_id'); ?></div></li>
                        <li><div class="label-form"><?php echo $this->form->renderfield('event_hierarchy_note'); ?></div></li>
                        <li><div class="label-form"><?php echo $this->form->renderfield('event_tree_order'); ?></div></li>
                        <li><div class="label-form"><?php echo $this->form->renderfield('show_in_calendar'); ?></div></li>
                    <?php endif; ?>
                    <?php if($this->jemsettings->defaultCategory && empty($item->id)) {
                        $this->form->setFieldAttribute('cats', 'default', $this->jemsettings->defaultCategory);
                    } ?>
                    <li class="jem-event-categories-field"><div class="label-form"><?php echo $this->form->renderfield('cats'); ?></div></li>
                </ul>
            </fieldset>

            <fieldset class="adminform">
                <ul class="adminformlist">
                    <?php if($this->jemsettings->defaultVenue && empty($item->id)) {
                        $this->form->setFieldAttribute('locid', 'default', $this->jemsettings->defaultVenue);
                    } ?>
                    <li><div class="label-form"><?php echo $this->form->renderfield('locid'); ?></div></li>
                    <?php if ($typeField) : ?>
                        <li><div class="label-form"><?php echo $this->form->renderfield('type_id'); ?></div></li>
                    <?php else : ?>
                        <?php echo $this->form->getInput('type_id'); ?>
                    <?php endif; ?>
                    <li><div class="label-form"><?php echo $this->form->renderField('age_level_id'); ?></div></li>
                    <?php if ($contactField) : ?>
                        <li><div class="label-form"><?php echo $this->form->renderfield('contactid'); ?></div></li>
                    <?php else : ?>
                        <?php echo $this->form->getInput('contactid'); ?>
                    <?php endif; ?>
                    <li><div class="label-form"><?php echo $this->form->renderfield('published'); ?></div></li>
                    <li><div class="label-form"><?php echo $this->form->renderfield('featured'); ?></div></li>
                </ul>
            </fieldset>

            <fieldset class="adminform jem-associated-article-options" data-has-article="<?php echo !empty($this->item->article_id) ? 1 : 0; ?>">
                <ul class="adminformlist">
                    <li class="js-jem-article-usage">
                        <div class="label-form jem-associated-article-row">
                            <?php echo $this->form->getLabel('article_usage', 'attribs'); ?>
                            <?php echo $this->form->getInput('article_usage', 'attribs'); ?>
                        </div>
                    </li>
                    <li class="js-jem-article-sync">
                        <div class="label-form jem-associated-article-row">
                            <?php echo $this->form->getLabel('article_sync_mode', 'attribs'); ?>
                            <?php echo $this->form->getInput('article_sync_mode', 'attribs'); ?>
                        </div>
                        <p class="alert alert-info small"><?php echo Text::_('COM_JEM_EVENT_ARTICLE_CONTENT_SOURCE_NOTE'); ?></p>
                    </li>
                    <li class="js-jem-article-selector">
                        <div class="label-form jem-associated-article-row">
                            <?php echo $this->form->getLabel('article_id'); ?>
                            <div class="jem-associated-article-picker">
                                <?php echo $this->form->getInput('article_id'); ?>
                            </div>
                            <input type="hidden" name="jform[create_article]" id="jform_create_article" value="<?php echo (int) $this->form->getValue('create_article'); ?>">
                            <div id="jem-article-auto-info" class="alert alert-info small mt-2 mb-0" hidden>
                                <?php echo $articleAutoInfo; ?>
                            </div>
                        </div>
                    </li>
                    <li class="js-jem-article-target">
                        <div class="label-form jem-associated-article-row">
                            <?php echo $this->form->getLabel('article_target_category_id'); ?>
                            <?php echo $this->form->getInput('article_target_category_id'); ?>
                        </div>
                    </li>
                </ul>
            </fieldset>

            <fieldset class="adminform">
                <div class="clr"></div>
                <?php echo $this->form->getLabel('articletext'); ?>
                <div class="clr"></div>
                <?php echo $this->form->getInput('articletext'); ?>
                <!-- END OF FIELDSET -->
            </fieldset>
            <?php echo HTMLHelper::_('uitab.endTab'); ?>
            <?php echo HTMLHelper::_('uitab.addTab', 'myTab', 'image', Text::_('COM_JEM_IMAGE')); ?>
            <div class="jem-admin-image-tab">
                <?php
                $eventImageFolder = JemEventImagePath::normaliseRelativeFolder($this->item->image_path ?? '');
                echo LayoutHelper::render(
                    'image.editor',
                    array(
                        'form' => $this->form,
                        'settings' => $this->jemsettings,
                        'profile' => JemImageProfilePolicy::EVENT_INTRO,
                        'selectField' => 'datimage',
                        'fileField' => 'userfile',
                        'removeField' => 'removeimage',
                        'resolutionName' => 'image_max_dimension',
                        'resolutionId' => 'jem-image-resolution-event-intro',
                        'title' => Text::_('COM_JEM_EVENT_INTRO_IMAGE'),
                        'description' => Text::_('COM_JEM_EVENT_INTRO_IMAGE_DESC'),
                        'currentImagePath' => JemEventImagePath::imagePath(
                            $eventImageFolder,
                            $this->item->datimage ?? ''
                        ),
                        'currentImageAlt' => $this->item->title ?? Text::_('COM_JEM_EVENT_INTRO_IMAGE'),
                        'repairEventId' => (int) ($this->item->id ?? 0),
                        'repairField' => 'datimage',
                    ),
                    JPATH_ADMINISTRATOR . '/components/com_jem/layouts'
                );
                echo LayoutHelper::render(
                    'image.editor',
                    array(
                        'form' => $this->form,
                        'settings' => $this->jemsettings,
                        'profile' => JemImageProfilePolicy::EVENT_FULL,
                        'selectField' => 'fullimage',
                        'fileField' => 'fulluserfile',
                        'removeField' => 'removefullimage',
                        'resolutionName' => 'fullimage_max_dimension',
                        'resolutionId' => 'jem-image-resolution-event-full',
                        'title' => Text::_('COM_JEM_EVENT_FULLIMAGE'),
                        'description' => Text::_('COM_JEM_EVENT_FULLIMAGE_FE_DESC'),
                        'currentImagePath' => JemEventImagePath::imagePath(
                            $eventImageFolder,
                            $this->item->fullimage ?? ''
                        ),
                        'currentImageAlt' => $this->item->title ?? Text::_('COM_JEM_EVENT_FULLIMAGE'),
                        'repairEventId' => (int) ($this->item->id ?? 0),
                        'repairField' => 'fullimage',
                        'extraRows' => array(
                            array(
                                'label' => $this->form->getLabel('fullimage_layout'),
                                'input' => $this->form->getInput('fullimage_layout'),
                            ),
                        ),
                    ),
                    JPATH_ADMINISTRATOR . '/components/com_jem/layouts'
                );
                echo $this->form->getInput('image_path');
                ?>
            </div>
            <?php echo HTMLHelper::_('uitab.endTab'); ?>
            <?php echo HTMLHelper::_('uitab.addTab', 'myTab', 'advanced', Text::_('COM_JEM_ADVANCED')); ?>
            <div class="jem-event-advanced">
            <fieldset class="jem-event-advanced-section">
                <legend><?php echo Text::_('COM_JEM_EVENT_PUBLICATION_HEADING'); ?></legend>
                <p class="jem-event-advanced-description"><?php echo Text::_('COM_JEM_EVENT_PUBLICATION_DESCRIPTION'); ?></p>
                <div class="jem-event-advanced-fields">
                    <div class="jem-event-advanced-field jem-event-advanced-field--wide"><?php echo $this->form->renderField('access'); ?></div>
                    <div class="jem-event-advanced-field"><?php echo $this->form->renderField('event_status'); ?></div>
                    <div class="jem-event-advanced-field"><?php echo $this->form->renderField('ticket_availability'); ?></div>
                    <div class="jem-event-advanced-field"><?php echo $this->form->renderField('publish_up'); ?></div>
                    <div class="jem-event-advanced-field"><?php echo $this->form->renderField('publish_down'); ?></div>
                </div>
            </fieldset>
            <hr class="jem-event-advanced-separator">
            <fieldset class="jem-event-advanced-section jem-event-advanced-online">
                <legend><?php echo Text::_('COM_JEM_ONLINE_MEETING'); ?></legend>
                <p class="jem-event-advanced-description"><?php echo Text::_('COM_JEM_EVENT_ONLINE_ACCESS_DESCRIPTION'); ?></p>
                <div class="jem-event-advanced-fields">
                    <div class="jem-event-advanced-field jem-event-advanced-field--wide"><?php echo $this->form->renderField('online_meeting_url'); ?></div>
                    <div class="jem-event-advanced-field"><?php echo $this->form->renderField('online_meeting_label'); ?></div>
                    <div class="jem-event-advanced-field"><?php echo $this->form->renderField('online_meeting_access', 'attribs'); ?></div>
                    <div class="jem-event-advanced-field jem-event-advanced-field--wide jem-event-advanced-confirmation"><input type="hidden" name="jform[attribs][online_meeting_registered]" value="0"><?php echo $this->form->renderField('online_meeting_registered', 'attribs'); ?></div>
                </div>
            </fieldset>
            </div>

            <?php echo HTMLHelper::_('uitab.endTab'); ?>
            <?php if ($this->featurePolicy->allows(JemFeaturePolicy::FEATURE_VENUE_CAPACITY)) : ?>
                <?php echo HTMLHelper::_('uitab.addTab', 'myTab', 'venue-capacity', Text::_('COM_JEM_EVENT_VENUE_CAPACITY_TAB')); ?>
                <?php echo $this->loadTemplate('capacity'); ?>
                <?php echo HTMLHelper::_('uitab.endTab'); ?>
            <?php endif; ?>
            <?php if ($this->featurePolicy->allows(JemFeaturePolicy::FEATURE_PRICING)) : ?>
                <?php echo HTMLHelper::_('uitab.addTab', 'myTab', 'pricing', Text::_('COM_JEM_EVENT_PRICING_CAPACITY_TAB')); ?>
                <?php echo $this->loadTemplate('pricing'); ?>
                <?php echo HTMLHelper::_('uitab.endTab'); ?>
            <?php endif; ?>
            <?php echo JemCategoryCustomFields::renderJoomlaFormTabs($this->form, 'myTab', 'event-fields', 'event'); ?>
            <?php echo HTMLHelper::_('uitab.addTab', 'myTab', 'attachments', Text::_('COM_JEM_EVENT_ATTACHMENTS_TAB')); ?>
            <?php //echo HTMLHelper::_('tabs.panel',Text::_('COM_JEM_EVENT_ATTACHMENTS_TAB'), 'attachments' ); ?>
            <?php echo $this->loadTemplate('attachments'); ?>

            <?php echo HTMLHelper::_('uitab.endTab'); ?>
            <?php require JPATH_SITE . '/components/com_jem/layouts/routeeditor.php'; ?>
            <?php echo HTMLHelper::_('uitab.addTab', 'myTab', 'links', Text::_('COM_JEM_EVENT_LINKS_TAB')); ?>
            <?php echo $this->loadTemplate('links'); ?>

            <?php echo HTMLHelper::_('uitab.endTab'); ?>
            <?php echo HTMLHelper::_('uitab.addTab', 'myTab', 'event-settings', Text::_('COM_JEM_EVENT_SETTINGS_TAB')); ?>
            <?php echo $this->loadTemplate('settings'); ?>

            <?php //echo HTMLHelper::_('tabs.end'); ?>
            <?php echo HTMLHelper::_('uitab.endTab'); ?>
            <?php echo HTMLHelper::_('uitab.endTabSet'); ?>
            <!-- END OF LEFT DIV -->
        </div>

        <!--  START RIGHT DIV -->
        <div class="col-md-5">

            <!-- START OF SLIDERS -->
            <?php //echo HTMLHelper::_('sliders.start', 'event-sliders-'.$this->item->id, $options); ?>

            <!-- START OF PANEL PUBLISHING -->
            <?php //echo HTMLHelper::_('sliders.panel', Text::_('COM_JEM_FIELDSET_PUBLISHING'), 'publishing-details'); ?>

            <!-- RETRIEVING OF FIELDSET PUBLISHING -->
            <div class="accordion" id="accordionEventForm">
                <div class="accordion-item">
                    <h2 class="accordion-header" id="publishing-details-header">
                        <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#publishing-details" aria-expanded="false" aria-controls="publishing-details">
                            <?php echo Text::_('COM_JEM_FIELDSET_PUBLISHING'); ?>
                        </button>
                    </h2>
                    <div id="publishing-details" class="accordion-collapse collapse" aria-labelledby="publishing-details-header" data-bs-parent="#accordionEventForm">
                        <div class="accordion-body">
                            <ul class="adminformlist">
                                <li><div class="label-form"><?php echo $this->form->renderfield('id'); ?></div></li>
                                <li><div class="label-form"><?php echo $this->form->renderfield('created_by'); ?></div></li>
                                <li><div class="label-form"><?php echo $this->form->renderfield('hits'); ?></div></li>
                                <li><div class="label-form"><?php echo $this->form->renderfield('created'); ?></div></li>
                                <li><div class="label-form"><?php echo $this->form->renderfield('modified'); ?></div></li>
                                <li><div class="label-form"><?php echo $this->form->renderfield('version'); ?></div></li>
                            </ul>
                        </div>
                    </div>
                </div>
                <div class="accordion-item" data-jem-event-custom-fields>
                    <h2 class="accordion-header" id="custom-header">
                        <button class="accordion-button collapsed" type="button" data-bs-toggle="collapse" data-bs-target="#custom" aria-expanded="false" aria-controls="custom">
                            <?php echo Text::_('COM_JEM_CUSTOMFIELDS'); ?>
                        </button>
                    </h2>
                    <div id="custom" class="accordion-collapse collapse" aria-labelledby="custom-header" data-bs-parent="#accordionEventForm">
                        <div class="accordion-body">
                            <ul class="adminformlist">
                                <?php
                                $customFields = array();
                                foreach ($this->form->getFieldset('custom') as $field) {
                                    $customFields[$field->fieldname] = $field;
                                }
                                ?>
                                <?php foreach(JemCustomFields::getOrderedFields('event', 'backend') as $fieldName): ?>
                                    <?php if (empty($customFields[$fieldName])) continue; ?>
                                    <?php $field = $customFields[$fieldName]; ?>
                                    <li data-jem-event-legacy-field-id="<?php echo (int) substr($fieldName, 6); ?>"><?php echo $field->label; ?> <?php echo $field->input; ?>
                                    </li>
                                <?php endforeach; ?>
                            </ul>
                        </div>
                    </div>
                </div>
                <div class="accordion-item">
                    <h2 class="accordion-header" id="registra-header">
                        <button class="accordion-button" type="button" data-bs-toggle="collapse" data-bs-target="#registra" aria-expanded="true" aria-controls="registra">
                            <?php echo Text::_('COM_JEM_REGISTRATION'); ?>
                        </button>
                    </h2>
                    <div id="registra" class="accordion-collapse collapse" aria-labelledby="registra-header" data-bs-parent="#accordionEventForm">
                        <div class="accordion-body">
                            <ul class="adminformlist" style="margin-bottom: 60px;">
                                <li><div class="label-form"><?php echo $this->form->renderfield('registra'); ?></div></li>
                                <li><div class="label-form"><?php echo $this->form->renderField('guest_booking', 'attribs'); ?></div></li>
                                <li><div class="label-form"><?php echo $this->form->renderField('guest_booking_ip_limit', 'attribs'); ?></div></li>
                                <li><div class="label-form"><?php echo $this->form->renderfield('registra_from'); ?></div></li>
                                <li><div class="label-form"><?php echo $this->form->renderfield('registra_until'); ?></div></li>
                                <li><div class="label-form"><?php echo $this->form->renderfield('unregistra'); ?></div></li>
                                <li><div class="label-form"><?php echo $this->form->renderfield('unregistra_until'); ?></div></li>
                                <?php if($this->jemsettings->regallowinvitation) { ?>
                                    <li><div class="label-form"><?php echo $this->form->renderfield('reginvitedonly'); ?></div></li>
                                <?php } ?>
                                <li><div class="label-form"><?php echo $this->form->renderfield('maxplaces'); ?></div></li>
                                <li><div class="label-form"><?php echo $this->form->renderfield('minbookeduser'); ?></div></li>
                                <li><div class="label-form"><?php echo $this->form->renderfield('maxbookeduser'); ?></div></li>
                                <li><div class="label-form"><?php echo $this->form->renderfield('reservedplaces'); ?></div></li>
                                <li><div class="label-form"><?php echo $this->form->renderfield('waitinglist'); ?></div></li>
                                <li><div class="label-form"><?php echo $this->form->renderfield('waitinglist_promotion'); ?></div></li>
                                <li><div class="label-form"><?php echo $this->form->renderfield('requestanswer'); ?></div></li>
                                <li><div class="label-form"><?php echo $this->form->renderfield('seriesbooking'); ?></div></li>
                                <li><div class="label-form"><?php echo $this->form->renderfield('singlebooking'); ?></div></li>
                                <li>
                                    <div class="label-form"><div class="control-group">
                                            <div class="control-label">
                                                <label id="availableplaces-lbl"><?php echo Text::_ ('COM_JEM_AVAILABLE_PLACES') . ':';?></label>
                                            </div>
                                            <div class="controls">
                                                <input type="number" name="availableplaces" id="availableplaces" value=<?php echo  ($this->item->maxplaces? ($this->item->maxplaces-$this->item->booked-$this->item->reservedplaces):'0'); ?> class="form-control inputbox" size="4" aria-describedby="jform_reservedplaces-desc" readonly>
                                                <div id="availableplaces-desc" class="hide-aware-inline-help d-none">
                                                    <small class="form-text">
                                                        <?php echo Text::_ ('COM_JEM_AVAILABLE_PLACES_DESC') ;?></small>
                                                </div>
                                            </div>
                                        </div>
                                    </div>
                                </li>
                            </ul>
                        </div>
                    </div>
                </div>
                <?php if ($this->featurePolicy->allows(JemFeaturePolicy::FEATURE_NOTIFICATION_AUTOMATION)) : ?>
                <div class="accordion-item">
                    <h2 class="accordion-header" id="notifications-header">
                        <button class="accordion-button" type="button" data-bs-toggle="collapse" data-bs-target="#event-notifications" aria-expanded="true" aria-controls="event-notifications">
                            <?php echo Text::_('COM_JEM_EVENT_NOTIFICATIONS'); ?>
                        </button>
                    </h2>
                    <div id="event-notifications" class="accordion-collapse collapse" aria-labelledby="notifications-header" data-bs-parent="#accordionEventForm">
                        <div class="accordion-body">
                            <ul class="adminformlist">
                                <li><div class="label-form"><?php echo $this->form->renderfield('event_reminders_enabled'); ?></div></li>
                                <li><div class="label-form"><?php echo $this->form->renderfield('reminder_ids'); ?></div></li>
                                <li><div class="label-form"><?php echo $this->form->renderfield('apply_reminders_to_series'); ?></div></li>
                            </ul>
                        </div>
                    </div>
                </div>
                <?php endif; ?>
                <div class="accordion-item">
                    <h2 class="accordion-header" id="recurrence-header">
                        <button class="accordion-button" type="button" data-bs-toggle="collapse" data-bs-target="#recurrence" aria-expanded="true" aria-controls="recurrence">
                            <?php echo Text::_('COM_JEM_RECURRING_EVENTS'); ?>
                        </button>
                    </h2>

                    <div id="recurrence" class="accordion-collapse collapse" aria-labelledby="recurrence-header" data-bs-parent="#accordionEventForm">
                        <div class="accordion-body">
                            <ul class="adminformlist">
                                <li><?php require JPATH_SITE . '/components/com_jem/common/views/tmpl/series_inheritance.php'; ?></li>
                                <li><div class="label-form"><?php echo $this->form->renderfield('recurrence_type', null, $recurr->recurrence_type); ?></div></li>
                                <?php if (empty($this->item->recurrence_first_id) && empty($this->item->recurr_bak->recurrence_first_id)
                                    && (empty($this->item->series_id) || !empty($this->item->custom_series_is_root))) : ?>
                                    <li id="jem-series-period" hidden>
                                        <?php echo $this->form->getLabel('series_period'); ?>
                                        <?php echo $this->form->getInput('series_period'); ?>
                                        <small class="form-text d-block"><?php echo Text::_('COM_JEM_SERIES_PERIOD_DESC'); ?></small>
                                    </li>
                                <?php endif; ?>
                                <li id="recurrence_output" class="m-3">
                                    <?php if ($recurr->recurrence_number){ ?>
                                        <input type="hidden" name="recurrence_number" id="recurrence_number" value="<?php echo $recurr->recurrence_number;?>">
                                    <?php } ?>
                                    <label></label>
                                </li>
                                <?php
                                switch ($recurr->recurrence_type) {
                                    case 1:
                                        $anticipation    = $this->jemsettings->recurrence_anticipation_day;
                                        break;
                                    case 2:
                                        $anticipation    = $this->jemsettings->recurrence_anticipation_week;
                                        break;
                                    case 3:
                                        $anticipation    = $this->jemsettings->recurrence_anticipation_month;
                                        break;
                                    case 4:
                                        $anticipation    = $this->jemsettings->recurrence_anticipation_week;
                                        break;
                                    case 5:
                                        $anticipation    = $this->jemsettings->recurrence_anticipation_year;
                                        break;
                                    case 6:
                                        $anticipation    = $this->jemsettings->recurrence_anticipation_lastday;
                                        break;
                                    default:
                                        $anticipation    = $this->jemsettings->recurrence_anticipation_day;
                                        break;

                                }

                                $limitdate = new DateTime('now');
                                $limitdate->modify('+' . $anticipation . ' month');
                                $limitdate = $limitdate->format('d-m-Y');
                                ?>
                                <li id="counter_row" style="display: none;">
                                    <?php require JPATH_SITE . '/components/com_jem/common/views/tmpl/recurrence_end.php'; ?>
                                    <br><div><small>
                                            <?php
                                            echo Text::sprintf(Text::_('COM_JEM_EVENT_NOTICE_GENSHIELD'),$limitdate);
                                            ?></small></div>
                                </li>
                            </ul>

                            <?php echo $this->form->renderField('recurrence_exclusions'); ?>
                            <input type="hidden" name="recurrence_number" id="recurrence_number" value="<?php echo $this->item->recurrence_number;?>" />
                            <input type="hidden" name="recurrence_number_saved" id="recurrence_number_saved" value="<?php echo $this->item->recurrence_number;?>" />
                            <input type="hidden" name="recurrence_byday" id="recurrence_byday" value="<?php echo $this->item->recurrence_byday;?>" />
                            <input type="hidden" name="recurrence_bylastday" id="recurrence_bylastday" value="<?php echo $this->item->recurrence_bylastday;?>" />

                            <div id="custom_schedule_editor" class="mt-3" hidden>
                                <h4><?php echo Text::_('COM_JEM_CUSTOM_DATES'); ?></h4>
                                <p><?php echo Text::_(!empty($this->item->series_id) ? 'COM_JEM_CUSTOM_DATES_EXISTING_DESC' : 'COM_JEM_CUSTOM_DATES_DESC'); ?></p>
                                <?php if (!empty($this->item->series_id)) : ?>
                                    <div class="alert alert-info">
                                        <?php echo Text::sprintf(
                                            !empty($this->item->custom_series_is_root) ? 'COM_JEM_CUSTOM_SERIES_ROOT_NOTICE' : 'COM_JEM_CUSTOM_SERIES_CHILD_NOTICE',
                                            (int) $this->item->series_id
                                        ); ?>
                                    </div>
                                    <input type="hidden" name="custom_series_scope" id="custom_series_scope"
                                           value="<?php echo !empty($this->item->custom_series_is_root) ? 'all' : 'occurrence'; ?>">
                                <?php endif; ?>
                                <div class="table-responsive">
                                    <table class="table table-sm align-middle">
                                        <thead><tr>
                                            <th><?php echo Text::_('COM_JEM_STARTDATE'); ?></th>
                                            <th><?php echo Text::_('COM_JEM_STARTTIME'); ?></th>
                                            <th><?php echo Text::_('COM_JEM_ENDDATE'); ?></th>
                                            <th><?php echo Text::_('COM_JEM_ENDTIME'); ?></th>
                                            <th><?php echo Text::_('COM_JEM_ACTIONS'); ?></th>
                                        </tr></thead>
                                        <tbody id="custom_schedule_rows"></tbody>
                                    </table>
                                </div>
                                <button type="button" id="custom_schedule_add" class="btn btn-outline-primary">
                                    <?php echo Text::_('COM_JEM_CUSTOM_DATES_ADD'); ?>
                                </button>
                                <input type="hidden" name="custom_schedule_json" id="custom_schedule_json"
                                       value="<?php echo htmlspecialchars((string) ($this->item->custom_schedule_json ?? ''), ENT_QUOTES, 'UTF-8'); ?>">
                            </div>

                            <script
                                    type="text/javascript">
                                <!--
                                var $select_output = new Array();
                                $select_output[1] = "<?php echo Text::_ ('COM_JEM_OUTPUT_DAY'); ?>";
                                $select_output[2] = "<?php echo Text::_ ('COM_JEM_OUTPUT_WEEK'); ?>";
                                $select_output[3] = "<?php echo Text::_ ('COM_JEM_OUTPUT_MONTH'); ?>";
                                $select_output[4] = "<?php echo Text::_ ('COM_JEM_OUTPUT_WEEKDAY'); ?>";
                                $select_output[5] = "<?php echo Text::_ ('COM_JEM_OUTPUT_YEAR'); ?>";
                                $select_output[6] = "<?php echo Text::_ ('COM_JEM_OUTPUT_LASTDAY'); ?>";

                                var $weekday = new Array();
                                $weekday[0]  = new Array("MO", "<?php echo Text::_ ('COM_JEM_MONDAY'); ?>");
                                $weekday[1]  = new Array("TU", "<?php echo Text::_ ('COM_JEM_TUESDAY'); ?>");
                                $weekday[2]  = new Array("WE", "<?php echo Text::_ ('COM_JEM_WEDNESDAY'); ?>");
                                $weekday[3]  = new Array("TH", "<?php echo Text::_ ('COM_JEM_THURSDAY'); ?>");
                                $weekday[4]  = new Array("FR", "<?php echo Text::_ ('COM_JEM_FRIDAY'); ?>");
                                $weekday[5]  = new Array("SA", "<?php echo Text::_ ('COM_JEM_SATURDAY'); ?>");
                                $weekday[6]  = new Array("SU", "<?php echo Text::_ ('COM_JEM_SUNDAY'); ?>");

                                var $before_last = "<?php echo Text::_ ('COM_JEM_BEFORE_LAST'); ?>";
                                var $last = "<?php echo Text::_ ('COM_JEM_LAST'); ?>";
                                window.jemCustomScheduleLabels = <?php echo json_encode(array(
                                    'duplicate'      => Text::_('COM_JEM_CUSTOM_DATES_DUPLICATE'),
                                    'remove'         => Text::_('COM_JEM_CUSTOM_DATES_REMOVE'),
                                    'cancelExisting' => Text::_('COM_JEM_CUSTOM_DATES_CANCEL_EXISTING'),
                                ), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); ?>;

                                var $lastday = new Array();
                                $lastday[0]  = new Array("L1", "<?php echo Text::_ ('COM_JEM_LAST_DAY'); ?>");
                                $lastday[1]  = new Array("L2", "<?php echo Text::_ ('COM_JEM_LAST_DAY_SECOND'); ?>");
                                $lastday[2]  = new Array("L3", "<?php echo Text::_ ('COM_JEM_LAST_DAY_THIRD'); ?>");
                                $lastday[3]  = new Array("L4", "<?php echo Text::_ ('COM_JEM_LAST_DAY_FOURTH'); ?>");
                                $lastday[4]  = new Array("L5", "<?php echo Text::_ ('COM_JEM_LAST_DAY_FIFTH'); ?>");
                                $lastday[5]  = new Array("L6", "<?php echo Text::_ ('COM_JEM_LAST_DAY_SIXTH'); ?>");
                                $lastday[6]  = new Array("L7", "<?php echo Text::_ ('COM_JEM_LAST_DAY_SEVEN'); ?>");

                                start_recurrencescript("jform_recurrence_type");
                                -->
                            </script>
                            <?php /* show "old" recurrence settings for information */
                            if (!empty($this->item->recurr_bak->recurrence_type)) {
                                $recurr_type = '';
                                $recurr_info = '';
                                $recurrence_first_id = $this->item->recurr_bak->recurrence_first_id;
                                $rlDate = $this->item->recurr_bak->recurrence_limit_date;
                                if (!empty($this->item->recurrence_occurrences)) {
                                    $recurr_limit_date = htmlspecialchars(Text::sprintf('COM_JEM_RECURRENCE_COUNT_TOTAL',
                                        (int) $this->item->recurrence_occurrences), ENT_QUOTES, 'UTF-8');
                                } elseif (!empty($rlDate)) {
                                    $recurr_limit_date = JemOutput::formatdate($rlDate);
                                } else {
                                    $recurr_limit_date = Text::_('COM_JEM_UNLIMITED');
                                }

                                switch ($this->item->recurr_bak->recurrence_type) {
                                    case 1:
                                        $recurr_type = Text::_('COM_JEM_DAILY');
                                        $recurr_info = str_ireplace('[placeholder]',
                                            $this->item->recurr_bak->recurrence_number,
                                            Text::_('COM_JEM_OUTPUT_DAY'));
                                        break;
                                    case 2:
                                        $recurr_type = Text::_('COM_JEM_WEEKLY');
                                        $recurr_info = str_ireplace('[placeholder]',
                                            $this->item->recurr_bak->recurrence_number,
                                            Text::_('COM_JEM_OUTPUT_WEEK'));
                                        $weeklyDays = JemHelper::weeklyRecurrenceDayNames($this->item->recurr_bak->recurrence_byday ?? null);
                                        if ($weeklyDays) {
                                            $recurr_info .= ' (' . $this->escape($weeklyDays) . ')';
                                        }
                                        break;
                                    case 3:
                                        $recurr_type = Text::_('COM_JEM_MONTHLY');
                                        $recurr_info = str_ireplace('[placeholder]',
                                            $this->item->recurr_bak->recurrence_number,
                                            Text::_('COM_JEM_OUTPUT_MONTH'));
                                        break;
                                    case 4:
                                        $recurr_type = Text::_('COM_JEM_WEEKDAY');
                                        $recurr_byday = preg_replace('/(,)([^ ,]+)/', '$1 $2', $this->item->recurr_bak->recurrence_byday);
                                        $recurr_days = str_ireplace(array('MO', 'TU', 'WE', 'TH', 'FR', 'SA', 'SO'),
                                            array(Text::_('COM_JEM_MONDAY'), Text::_('COM_JEM_TUESDAY'),
                                                Text::_('COM_JEM_WEDNESDAY'), Text::_('COM_JEM_THURSDAY'),
                                                Text::_('COM_JEM_FRIDAY'), Text::_('COM_JEM_SATURDAY'),
                                                Text::_('COM_JEM_SUNDAY')),
                                            $recurr_byday);
                                        $recurr_num  = str_ireplace(array('5', '6'),
                                            array(Text::_('COM_JEM_LAST'), Text::_('COM_JEM_BEFORE_LAST')),
                                            $this->item->recurr_bak->recurrence_number);
                                        $recurr_info = str_ireplace(array('[placeholder]', '[placeholder_weekday]'),
                                            array($recurr_num, $recurr_days),
                                            Text::_('COM_JEM_OUTPUT_WEEKDAY'));
                                        break;
                                    case 5:
                                        $recurr_type = Text::_('COM_JEM_YEARLY');
                                        $recurr_info = str_ireplace('[placeholder]',
                                            $this->item->recurr_bak->recurrence_number,
                                            Text::_('COM_JEM_OUTPUT_YEAR'));
                                        break;
                                    case 6:
                                        $recurr_type = Text::_('COM_JEM_LASTDAY');
                                        $recurr_bylastday = $this->item->recurr_bak->recurrence_bylastday;
                                        $recurr_num  = $this->item->recurr_bak->recurrence_number;
                                        $recurr_info = str_ireplace('[placeholder]',
                                            $this->item->recurr_bak->recurrence_number,
                                            Text::_('COM_JEM_OUTPUT_LASTDAY'));
                                        $recurr_lastdays = str_ireplace(array('L1', 'L2', 'L3', 'L4', 'L5', 'L6', 'L7'),
                                            array(Text::_('COM_JEM_LAST_DAY'), Text::_('COM_JEM_LAST_DAY_SECOND'),
                                                Text::_('COM_JEM_LAST_DAY_THIRD'), Text::_('COM_JEM_LAST_DAY_FOURTH'),
                                                Text::_('COM_JEM_LAST_DAY_FIFTH'), Text::_('COM_JEM_LAST_DAY_SIXTH'),
                                                Text::_('COM_JEM_LAST_DAY_SEVEN')),
                                            $recurr_bylastday);
                                        $recurr_info = str_ireplace(array('[placeholder]', '[placeholder_lastday]'),
                                            array($recurr_num, $recurr_lastdays),
                                            Text::_('COM_JEM_OUTPUT_LASTDAY'));
                                        break;
                                    default:
                                        break;
                                }

                                if (!empty($recurr_type)) {
                                    ?>
                                    <hr />
                                    <fieldset class="panelform">
                                        <p><strong><?php echo Text::_('COM_JEM_RECURRING_INFO_TITLE'); ?></strong></p>
                                        <ul class="adminformlist">
                                            <li class="has-success"><label><?php echo Text::_('COM_JEM_RECURRING_FIRST_EVENT_ID'); ?></label>
                                                <input type="text" value="<?php echo $recurrence_first_id; ?>" class="form-control readonly inputbox valid form-control-success" readonly="">
                                            </li>
                                            <li class="has-success"><label><?php echo Text::_('COM_JEM_RECURRENCE'); ?></label>
                                                <input type="text" value="<?php echo $recurr_type; ?>, <?php echo $recurr_info; ?>" class="form-control readonly inputbox valid form-control-success" readonly="">
                                            </li>
                                            <li><label><?php echo Text::_('COM_JEM_RECURRENCE_END_MODE'); ?></label>
                                                <input type="text" value="<?php echo $recurr_limit_date; ?>" class="form-control readonly inputbox valid form-control-success" readonly="">
                                            </li>
                                        </ul>
                                    </fieldset>
                                    <?php
                                }
                            }
                            ?>
                        </div>
                    </div>
                </div>
                <!-- START OF PANEL META -->
                <div class="accordion-item">
                    <h2 class="accordion-header" id="meta-event-header">
                        <button class="accordion-button" type="button" data-bs-toggle="collapse" data-bs-target="#meta-event" aria-expanded="true" aria-controls="meta-event">
                            <?php echo Text::_('COM_JEM_METADATA_INFORMATION'); ?>
                        </button>
                    </h2>

                    <div id="meta-event" class="accordion-collapse collapse" aria-labelledby="meta-event-header" data-bs-parent="#accordionEventForm">
                        <div class="accordion-body">
                            <fieldset class="panelform">
                                <input class="inputbox" type="button" onclick="insert_keyword('[title]')" value="<?php echo Text::_ ( 'COM_JEM_EVENT_TITLE' );    ?>" />
                                <input class="inputbox" type="button" onclick="insert_keyword('[a_name]')" value="<?php    echo Text::_ ( 'COM_JEM_VENUE' );?>" />
                                <input class="inputbox" type="button" onclick="insert_keyword('[categories]')" value="<?php    echo Text::_ ( 'COM_JEM_CATEGORIES' );?>" />
                                <input class="inputbox" type="button" onclick="insert_keyword('[dates]')" value="<?php echo Text::_ ( 'COM_JEM_STARTDATE' );?>" />

                                <p>
                                    <input class="inputbox" type="button" onclick="insert_keyword('[times]')" value="<?php echo Text::_ ( 'COM_JEM_STARTTIME' );?>" />
                                    <input class="inputbox" type="button" onclick="insert_keyword('[enddates]')" value="<?php echo Text::_ ( 'COM_JEM_ENDDATE' );?>" />
                                    <input class="inputbox" type="button" onclick="insert_keyword('[endtimes]')" value="<?php echo Text::_ ( 'COM_JEM_ENDTIME' );?>" />
                                </p>
                                <br>

                                <br>
                                <label for="meta_keywords"><?php echo Text::_ ('COM_JEM_META_KEYWORDS') . ':';?></label>
                                <br>

                                <?php
                                $meta_keywords = JemHelper::eventEditorMeta('meta_keywords', $this->item, $this->jemsettings);
                                ?>
                                <textarea class="inputbox form-control" name="meta_keywords" id="meta_keywords" rows="6" cols="40" maxlength="150" onfocus="get_inputbox('meta_keywords')" onblur="change_metatags()"><?php echo $meta_keywords; ?></textarea>

                                <label for="meta_description"><?php echo Text::_ ('COM_JEM_META_DESCRIPTION') . ':';?></label>
                                <br>

                                <?php
                                $meta_description = JemHelper::eventEditorMeta('meta_description', $this->item, $this->jemsettings);
                                ?>
                                <textarea class="inputbox form-control" name="meta_description" id="meta_description" rows="6" cols="40" maxlength="200"    onfocus="get_inputbox('meta_description')" onblur="change_metatags()"><?php echo $meta_description;?></textarea>
                            </fieldset>

                            <fieldset class="panelform">
                                <ul class="adminformlist">
                                    <?php foreach($this->form->getGroup('metadata') as $field): ?>
                                        <li>
                                            <?php if (!$field->hidden): ?>
                                                <?php echo $field->label; ?>
                                            <?php endif; ?>
                                            <?php echo $field->input; ?>
                                        </li>
                                    <?php endforeach; ?>
                                </ul>
                            </fieldset>

                            <script>
                                <!--
                                starter("<?php
                                    echo Text::_ ( 'COM_JEM_META_ERROR' );
                                    ?>");    // window.onload is already in use, call the function manualy instead
                                -->
                            </script>
                        </div>
                    </div>
                </div>
            </div>

            <input type="hidden" name="task" value="" />
            <input type="hidden" name="author_ip" value="<?php echo $this->item->author_ip; ?>" />
            <?php echo $this->form->getInput('frontend_form_mode', 'attribs'); ?>
            <?php echo HTMLHelper::_('form.token'); ?>
            <!--  END RIGHT DIV -->
        </div>
        <div class="clr"></div>
<?php require JPATH_SITE . '/components/com_jem/common/views/tmpl/recurrence_change.php'; ?>
</form>
<script>
    output_recurrencescript();
</script>
