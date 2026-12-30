<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Router\Route;
use Joomla\CMS\Form\FormHelper;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Factory;

require_once JPATH_SITE . '/components/com_jem/classes/imagecamera.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/categorycustomfields.class.php';

$app = Factory::getApplication();
$document = $app->getDocument();
$wa = $document->getWebAssetManager();
$wa->registerAndUseScript('jem.event-registration-capacity', 'com_jem/event-registration-capacity.js', [], [], ['core']);
Text::script('COM_JEM_EVENT_REGISTRATION_CAPACITY_REQUIRED');
$wa->useScript('keepalive')
    ->useScript('form.validate')
    ->useScript('showon');

// Create shortcut to parameters.
$params        = $this->params;
// $settings    = json_decode($this->item->attribs);
$hideEmptyManagedFields = !empty($this->jemsettings->frontend_hide_empty_managed_fields);
$typeField = $this->form->getField('type_id');
$showTypeField = !$hideEmptyManagedFields || !$typeField || !method_exists($typeField, 'hasAvailableTypes') || $typeField->hasAvailableTypes();
$contactField = $this->form->getField('contactid');
$showContactField = $contactField && (!method_exists($contactField, 'hasAvailableContacts') || $contactField->hasAvailableContacts());
JemHelper::loadCss('frontend-form-mode');
$wa->registerAndUseScript(
    'com_jem.frontend-form-mode',
    'media/com_jem/js/frontend-form-mode.js',
    array(),
    array('defer' => true)
);
$wa->registerAndUseScript(
    'com_jem.category-custom-fields',
    'media/com_jem/js/categorycustomfields.js',
    array(),
    array('defer' => true)
);
$showWhenCustomTimezoneAttribute = " data-showon='" . htmlspecialchars(
    json_encode(FormHelper::parseShowOnConditions('timezone_mode:custom', 'jform')),
    ENT_QUOTES,
    'UTF-8'
) . "'";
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

$document->addStyleDeclaration('
    .jem-associated-article-options {
        border: 0;
        margin: -0.75rem 0 0 !important;
        padding: 0 !important;
    }
    #jem.jem_editevent .jem-editevent-details-fieldset {
        margin-bottom: 0;
    }
    #jem.jem_editevent .nav-tabs,
    #jem.jem_editevent joomla-tab > div[role="tablist"] {
        border-bottom: 1px solid #c8d0da;
        margin-bottom: 1rem;
    }
    #jem.jem_editevent .nav-tabs .nav-link,
    #jem.jem_editevent joomla-tab button[role="tab"],
    #jem.jem_editevent joomla-tab a[role="tab"] {
        background: #f4f6f8;
        border: 1px solid #d6dce5;
        border-bottom: 0;
        color: #1f2d3d;
        margin-right: .15rem;
        padding: .65rem 1rem;
    }
    #jem.jem_editevent .nav-tabs .nav-link.active,
    #jem.jem_editevent joomla-tab button[role="tab"][aria-selected="true"],
    #jem.jem_editevent joomla-tab a[role="tab"][aria-selected="true"] {
        background: #fff;
        border-color: #c8d0da;
        color: #0f172a;
        font-weight: 600;
    }
    .jem-associated-article-options .jem-dl {
        display: grid;
        grid-template-columns: minmax(160px, 276px) minmax(14rem, 1fr);
        align-items: center;
        column-gap: 0;
        margin-bottom: 0;
    }
    .jem-associated-article-options .jem-dl dt,
    .jem-associated-article-options .jem-dl dd {
        margin: 0 0 .35rem !important;
        padding: 0;
    }
    .jem-associated-article-options .jem-dl dt {
        grid-column: 1;
    }
    .jem-associated-article-options .jem-dl dd {
        grid-column: 2;
    }
    .jem-associated-article-options .alert {
        margin-top: .35rem !important;
        width: 100%;
    }
    .jem-associated-article-options .js-jem-article-usage select,
    .jem-associated-article-options .js-jem-article-usage .choices,
    .jem-associated-article-options .js-jem-article-usage joomla-field-fancy-select {
        grid-column: 2;
        grid-row: 1;
        justify-self: start;
        min-width: 14rem;
        width: auto !important;
        max-width: 36rem;
    }
    .jem-associated-article-options .js-jem-article-usage .choices__list--dropdown,
    .jem-associated-article-options .js-jem-article-usage .choices__list[aria-expanded] {
        left: 0;
        min-width: 100%;
        text-align: left;
    }
    .jem-associated-article-options .jem-dl .alert {
        grid-column: 2;
    }
    .jem-associated-article-picker {
        display: flex;
        flex-wrap: nowrap;
        align-items: stretch;
        grid-column: 2;
        max-width: 100%;
        width: 100%;
    }
    .jem-associated-article-picker > * {
        flex: 1 1 auto;
        min-width: 0;
    }
    .jem-associated-article-picker .input-group {
        flex-wrap: nowrap;
    }
    .jem-associated-article-picker .btn {
        white-space: nowrap;
    }
    .jem_editevent .button-select {
        background-color: #4c7f3f !important;
        border-color: #4c7f3f !important;
        color: #fff !important;
    }
    .jem_editevent .button-select:hover,
    .jem_editevent .button-select:focus {
        background-color: #3f6d34 !important;
        border-color: #3f6d34 !important;
        color: #fff !important;
    }
    .jem-editevent-field-date .field-calendar,
    .jem-editevent-field-date .input-group,
    .jem-editevent-field-date .input-append {
        display: inline-flex;
        width: min(100%, 28rem);
        max-width: 28rem;
    }
    .jem-editevent-field-date input[type="text"],
    .jem-editevent-field-date input[type="date"] {
        width: 14rem !important;
        max-width: 14rem;
        flex: 0 0 14rem;
    }
    .jem-editevent-field-cats {
        align-items: center;
        column-gap: .625rem;
        display: flex;
    }
    .jem-editevent-field-cats joomla-field-fancy-select,
    .jem-editevent-field-cats joomla-field-fancy-select .choices,
    .jem-editevent-field-cats > .choices,
    .jem-editevent-field-cats > select {
        display: inline-block;
        flex: 0 1 auto;
        min-width: 0;
        width: fit-content !important;
        max-width: 100% !important;
    }
    .jem-editevent-field-cats joomla-field-fancy-select .choices__inner,
    .jem-editevent-field-cats > .choices .choices__inner {
        box-sizing: border-box;
        width: 100% !important;
        max-width: 100% !important;
        padding-inline-end: calc(7.5px + 10px);
    }
    .jem-editevent-field-cats .choices__list--dropdown,
    .jem-editevent-field-cats .choices__list[aria-expanded] {
        width: 100%;
        min-width: 100%;
        max-width: 100%;
        overflow-x: hidden;
    }
    .jem-editevent-field-cats .choices__item {
        overflow: hidden;
        text-overflow: ellipsis;
    }
    #jem.jem_editevent .choices__list--dropdown .choices__item--selectable.is-highlighted[data-select-text],
    #jem.jem_editevent .choices__list[aria-expanded] .choices__item--selectable.is-highlighted[data-select-text] {
        padding-inline: var(--choices-dropdown-item-padding, 10px);
    }
    #jem.jem_editevent .choices__item--selectable[data-select-text]::after {
        content: none !important;
    }
    .jem-editevent-image-fields {
        display: grid;
        gap: .9rem;
        max-width: 100%;
    }
    .jem_fldst_image {
        margin-top: 1.5rem;
    }
    .jem_fldst_image > legend {
        padding-top: .25rem;
    }
    .jem-editevent-image-field {
        display: grid;
        grid-template-columns: minmax(220px, 260px) minmax(0, 1fr);
        grid-template-areas:
            "copy copy"
            "resolution resolution"
            "control control"
            "metadata metadata"
            "actions actions";
        gap: .75rem 1rem;
        align-items: center;
        min-width: 0;
        border: 1px solid #b8bec8;
        border-radius: .55rem;
        padding: .75rem 1rem;
        background: #fff;
        box-sizing: border-box;
    }
    .jem-editevent-image-copy {
        grid-area: copy;
        border-bottom: 1px solid #d9dee7;
        padding-bottom: .65rem;
    }
    .jem-editevent-image-control {
        grid-area: control;
    }
    .jem-editevent-image-field > .jem-image-upload-layout {
        grid-area: control;
    }
    .jem-editevent-image-field > .jem-image-metadata--details {
        grid-area: metadata;
    }
    .jem-editevent-image-field > .jem-image-actions--last {
        grid-area: actions;
    }
    .jem-editevent-image-field > .jem-image-resolution,
    .jem-editevent-image-field > .jem-image-resolution-slot {
        grid-area: resolution;
        width: 100%;
        min-width: 0;
    }
    .jem-editevent-image-copy strong,
    .jem-editevent-image-copy span {
        display: block;
    }
    .jem-editevent-image-copy span {
        color: #6c757d;
        font-size: .9rem;
        line-height: 1.3;
        margin-top: .15rem;
    }
    .jem-editevent-image-maxsize {
        color: #495057;
        display: block;
        font-size: .82rem;
        line-height: 1.25;
        margin-top: .75rem;
        white-space: nowrap;
    }
    .jem-editevent-image-maxsize strong {
        display: inline;
        font-weight: 400;
        white-space: nowrap;
    }
    .jem-editevent-image-control {
        display: grid;
        grid-template-columns: minmax(0, 1fr) auto auto;
        gap: .65rem .75rem;
        align-items: center;
        min-width: 0;
    }
    .jem-editevent-image-choice {
        display: grid;
        grid-column: 1;
        grid-template-columns: minmax(9rem, 10rem) minmax(18rem, 1fr);
        gap: .4rem .75rem;
        align-items: center;
        min-width: 0;
    }
    .jem-editevent-image-choice span {
        align-self: center;
        color: #6c757d;
        font-size: .82rem;
        font-weight: 600;
        line-height: 1.2;
        grid-column: 1;
    }
    .jem-editevent-image-choice select,
    .jem-editevent-image-choice input[type="file"],
    .jem-editevent-image-choice joomla-field-fancy-select,
    .jem-editevent-image-choice .choices {
        grid-column: 2;
        width: 100%;
        max-width: 100%;
        min-width: 0;
        box-sizing: border-box;
    }
    .jem-editevent-image-choice joomla-field-fancy-select,
    .jem-editevent-image-choice joomla-field-fancy-select .choices,
    .jem-editevent-image-choice joomla-field-fancy-select .choices__inner {
        width: min(100%, 24rem) !important;
        max-width: 100% !important;
        min-width: 0 !important;
        box-sizing: border-box;
    }
    .jem-editevent-image-upload {
        align-items: start;
    }
    .jem-editevent-image-upload,
    .jem-editevent-image-upload > :not(span) {
        white-space: nowrap;
    }
    .jem-editevent-image-upload br {
        display: none;
    }
    .jem-editevent-image-upload .form-text,
    .jem-editevent-image-upload small {
        display: none;
    }
    .jem-editevent-image-control input[type="file"] {
        width: 100%;
        max-width: 100%;
        min-width: 0;
    }
    .jem-editevent-image-preview {
        grid-column: 2;
        grid-row: 1 / span 2;
        max-width: 140px;
    }
    .jem-editevent-image-preview img {
        max-width: 140px;
        max-height: 110px;
        object-fit: contain;
    }
    .jem-editevent-image-field--layout select {
        width: min(420px, 100%);
    }
    .jem-editevent-image-clear {
        grid-column: 1 / 4;
        grid-row: auto;
        align-self: center;
        justify-self: end;
        white-space: nowrap;
    }
    .jem-editevent-image-remove {
        grid-column: 1 / 4;
        justify-self: start;
    }
    .jem-editevent-image-layout-choice {
        border-top: 1px solid #d9dee7;
        margin-top: .25rem;
        padding-top: .75rem;
    }
    .jem-editevent-image-layout-choice span {
        align-self: start;
    }
    .jem-editevent-image-layout-copy {
        display: block;
    }
    .jem-editevent-image-layout-copy small {
        display: block;
        color: #6c757d;
        font-weight: 400;
        line-height: 1.3;
        margin-top: .15rem;
    }
    .jem-editevent-image-layout-choice {
        grid-template-columns: minmax(9rem, 10rem) max-content;
    }
    .jem-editevent-image-layout-choice select {
        width: auto;
        min-width: 12rem;
        max-width: 100%;
    }
    @media (max-width: 767.98px) {
        .jem-associated-article-options .jem-dl {
            grid-template-columns: 1fr;
            row-gap: .25rem;
        }
        .jem-associated-article-options .js-jem-article-usage select,
        .jem-associated-article-options .js-jem-article-usage .choices,
        .jem-associated-article-options .js-jem-article-usage joomla-field-fancy-select {
            grid-column: 1;
            grid-row: auto;
            min-width: 0;
            width: 100% !important;
        }
        .jem-associated-article-options .jem-dl .alert {
            grid-column: 1;
        }
        .jem-editevent-field-date .field-calendar,
        .jem-editevent-field-date .input-group,
        .jem-editevent-field-date .input-append,
        .jem-editevent-field-date input[type="text"],
        .jem-editevent-field-date input[type="date"],
        .jem-editevent-field-cats joomla-field-fancy-select,
        .jem-editevent-field-cats joomla-field-fancy-select .choices,
        .jem-editevent-field-cats > .choices,
        .jem-editevent-field-cats > select {
            width: 100% !important;
            max-width: 100% !important;
        }
        .jem-editevent-image-field {
            grid-template-columns: 1fr;
            grid-template-areas:
                "copy"
                "resolution"
                "control"
                "metadata"
                "actions";
        }
        .jem-editevent-image-control {
            display: grid;
            grid-template-columns: 1fr;
            align-items: stretch;
        }
        .jem-editevent-image-choice,
        .jem-editevent-image-choice span,
        .jem-editevent-image-choice select,
        .jem-editevent-image-choice input[type="file"],
        .jem-editevent-image-choice joomla-field-fancy-select,
        .jem-editevent-image-choice .choices,
        .jem-editevent-image-layout-choice,
        .jem-editevent-image-clear,
        .jem-editevent-image-remove,
        .jem-editevent-image-preview {
            grid-column: 1;
            grid-row: auto;
        }
        .jem-editevent-image-choice,
        .jem-editevent-image-layout-choice,
        .jem-editevent-image-control .btn,
        .jem-editevent-image-control .button3 {
            width: 100%;
        }
        .jem-editevent-image-choice {
            grid-template-columns: 1fr;
        }
        .jem-editevent-image-layout-choice {
            grid-template-columns: 1fr;
        }
        .jem-editevent-image-choice joomla-field-fancy-select,
        .jem-editevent-image-choice joomla-field-fancy-select .choices,
        .jem-editevent-image-choice joomla-field-fancy-select .choices__inner {
            width: 100% !important;
        }
        .jem-editevent-image-upload,
        .jem-editevent-image-upload > :not(span) {
            white-space: normal;
        }
    }
');
?>

<script>
    jQuery(document).ready(function($) {
        $('.jem-editevent-image-upload').each(function() {
            $(this).contents().filter(function() {
                return this.nodeType === 3 && /maximum upload size|upload size|max\.?\s*(image\s*)?filesize|file\s*size|tama[ñn]o m[aá]ximo|subida/i.test(this.nodeValue);
            }).remove();

            $(this).find('strong').filter(function() {
                return /^\s*\d+([.,]\d+)?\s*(KB|MB|GB)\s*$/i.test($(this).text());
            }).remove();
        });

    });
</script>

<script>
    jQuery(document).ready(function($){

        function checkmaxplaces(){
            var maxplaces = $('jform_maxplaces');

            if (maxplaces != null){
                $('#jform_maxplaces').on('change', function(){
                    if ($('#event-available')) {
                        var val = parseInt($('#jform_maxplaces').val());
                        var booked = parseInt($('#event-booked').val());
                        $('event-available').val() = (val-booked);
                    }
                });

                $('#jform_maxplaces').on('keyup', function(){
                    if ($('event-available')) {
                        var val = parseInt($('jform_maxplaces').val());
                        var booked = parseInt($('event-booked').val());
                        $('event-available').val() = (val-booked);
                    }
                });
            }
        }
        checkmaxplaces();
    });
</script>

<script>
    $(document).ready(function () {
        var $registraCheckbox = $('input[name="jform[registra]"]');
        var $restOfContent = $(".jem-dl-rest").children("dd, dt");

        $registraCheckbox.on("change", function () {
            if ($(this).is(":checked")) {
                $restOfContent.show();
            } else {
                $restOfContent.hide();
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
        $registraCheckbox.change();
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

<script>
    Joomla.submitbutton = function(task) {
        const form = document.getElementById('adminForm');
        if (task !== 'event.cancel' && !Joomla.Jem.validateRegistrationCapacity(form)) {
            return false;
        }
        if (task !== 'event.cancel' && form.querySelector('[data-route-editor]')?.validateRoutes?.() === false) {
            return false;
        }
        if (task == 'event.cancel' || document.formvalidator.isValid(document.getElementById('adminForm'))) {
            <?php //echo $this->form->getField('articletext')->save(); ?>
            Joomla.submitform(task);
        } else {
            alert('<?php echo $this->escape(Text::_('JGLOBAL_VALIDATION_FORM_FAILED'));?>');
        }
    }
</script>
<script>
    jQuery(document).ready(function($){

        var showEventHierarchyOptions = function(){
            var hasParent = parseInt($('#jform_parent_event_id').val() || '0', 10) > 0;
            $('.jem-event-parent-dependent').prop('hidden', !hasParent);
        };
        $('#jform_parent_event_id').on('change', showEventHierarchyOptions);
        showEventHierarchyOptions();

    });

    jQuery(document).ready(function($){

        var showUnregistraUntil = function(){
            var unregistra = $("#jform_unregistra");

            var unregistramode = unregistra.val();

            if (unregistramode == 2) {
                document.getElementById('unregistra_until').style.display = '';
                document.getElementById('unregistra_until2').style.display = '';
                document.getElementById('jform_unregistra_until').style.display = '';
                document.getElementById('jform_unregistra_until2').style.display = '';
            } else {
                document.getElementById('unregistra_until').style.display = 'none';
                document.getElementById('unregistra_until2').style.display = 'none';
                document.getElementById('jform_unregistra_until').style.display = 'none';
                document.getElementById('jform_unregistra_until2').style.display = 'none';
            }
        }
        $("#jform_unregistra").on('change', showUnregistraUntil);
        showUnregistraUntil();
    });

    jQuery(document).ready(function($){

        var showRegistraFrom = function(){
            var registra = $("#jform_registra");

            var registramode = registra.val();

            if (registramode == 2) {
                document.getElementById('registra_from').style.display = '';
                document.getElementById('registra_from2').style.display = '';
                document.getElementById('registra_until').style.display = '';
                document.getElementById('registra_until2').style.display = '';
                document.getElementById('jform_registra_from').style.display = '';
                document.getElementById('jform_registra_from2').style.display = '';
                document.getElementById('jform_registra_until').style.display = '';
                document.getElementById('jform_registra_until2').style.display = '';
            } else {
                document.getElementById('registra_from').style.display = 'none';
                document.getElementById('registra_from2').style.display = 'none';
                document.getElementById('registra_until').style.display = 'none';
                document.getElementById('registra_until2').style.display = 'none';
                document.getElementById('jform_registra_from').style.display = 'none';
                document.getElementById('jform_registra_from2').style.display = 'none';
                document.getElementById('jform_registra_until').style.display = 'none';
                document.getElementById('jform_registra_until2').style.display = 'none';

            }
        }
        $("#jform_registra").on('change', showRegistraFrom);
        showRegistraFrom();
    });
</script>

<div id="jem" class="jem_editevent<?php echo $this->pageclass_sfx; ?>">
    <div class="edit item-page">
        <?php if ($params->get('show_page_heading')) : ?>
            <h1>
                <?php echo $this->escape($params->get('page_heading')); ?>
            </h1>
        <?php endif; ?>

        <form enctype="multipart/form-data" action="<?php echo Route::_('index.php?option=com_jem&a_id=' . (int) $this->item->id); ?>" method="post" name="adminForm" id="adminForm" data-jem-registration-mode="<?php echo (int) $this->jemsettings->showfroregistra; ?>" class="form-validate" data-jem-form-mode data-jem-category-custom-fields-form>

            <div class="jem-editevent-toolbar">
                <button type="submit" class="btn btn-primary" onclick="return Joomla.submitbutton('event.save')"><?php echo Text::_('JSAVE') ?></button>
                <button type="cancel" class="btn btn-secondary" onclick="Joomla.submitbutton('event.cancel')"><?php echo Text::_('JCANCEL') ?></button>
                <button type="button" class="btn btn-outline-secondary jem-form-mode-toggle" data-jem-form-mode-toggle aria-pressed="false">
                    <?php echo Text::_('COM_JEM_ADVANCED'); ?>
                    <span class="jem-form-mode-state-indicator" aria-hidden="true"></span>
                </button>
            </div>
            <?php if ($this->item->recurrence_type > 0 && (int) $this->item->recurrence_type !== 7) : ?>
                <div class="description warningrecurrence" style="clear: both;">
                    <div style="float:left;">
                        <?php echo JemOutput::recurrenceicon($this->item, false, false); ?>
                    </div>
                    <div class="floattext" style="margin-left:36px;">
                        <strong><?php echo Text::_('COM_JEM_EDITEVENT_WARN_RECURRENCE_TITLE'); ?></strong>
                        <br>
                        <?php
                        if (!empty($this->item->recurrence_type) && empty($this->item->recurrence_first_id)) {
                            echo nl2br(Text::_('COM_JEM_EDITEVENT_WARN_RECURRENCE_FIRST_TEXT'));
                        } else {
                            echo nl2br(Text::_('COM_JEM_EDITEVENT_WARN_RECURRENCE_TEXT'));
                        }
                        ?>
                    </div>
                </div>
            <?php endif; ?>

            <?php if ($this->params->get('showintrotext')) : ?>
                <div class="description no_space floattext">
                    <?php echo $this->params->get('introtext'); ?>
                </div>
            <?php endif; ?>

            <?php //echo HTMLHelper::_('tabs.start', 'det-pane'); ?>

            <!-- DETAILS TAB -->
            <?php //echo HTMLHelper::_('tabs.panel', Text::_('COM_JEM_EDITEVENT_INFO_TAB'), 'editevent-infotab'); ?>
            <?php echo HTMLHelper::_('uitab.startTabSet', 'jem-editevent-tabs', ['active' => 'editevent-infotab', 'recall' => !empty($this->item->id), 'breakpoint' => 768]); ?>
            <?php echo HTMLHelper::_('uitab.addTab', 'jem-editevent-tabs', 'editevent-infotab', Text::_('COM_JEM_DETAILS')); ?>

            <fieldset class="adminform">
                <legend><?php echo Text::_('COM_JEM_EDITEVENT_DETAILS_LEGEND'); ?></legend>
                <dl class="jem-dl">
                    <dt><?php echo $this->form->getLabel('title'); ?></dt>
                    <dd><?php echo $this->form->getInput('title'); ?></dd>
                    <?php if (is_null($this->item->id)) : ?>
                        <dt><?php echo $this->form->getLabel('alias'); ?></dt>
                        <dd><?php echo $this->form->getInput('alias'); ?></dd>
                    <?php endif; ?>
                    <?php if ($this->featurePolicy->allows(JemFeaturePolicy::FEATURE_PROGRAMMES)) : ?>
                        <dt><?php echo $this->form->getLabel('parent_event_id'); ?></dt>
                        <dd><?php echo $this->form->getInput('parent_event_id'); ?></dd>
                        <dt class="visually-hidden jem-event-parent-dependent"><?php echo Text::_('COM_JEM_EVENT_HIERARCHY_RULES'); ?></dt>
                        <dd class="jem-event-parent-dependent">
                            <div class="alert alert-info">
                                <h4><?php echo Text::_('COM_JEM_EVENT_HIERARCHY_RULES'); ?></h4>
                                <?php echo Text::_('COM_JEM_EVENT_HIERARCHY_RULES_DESC'); ?>
                            </div>
                        </dd>
                        <dt class="jem-event-parent-dependent"><?php echo $this->form->getLabel('event_tree_order'); ?></dt>
                        <dd class="jem-event-parent-dependent"><?php echo $this->form->getInput('event_tree_order'); ?></dd>
                        <dt class="jem-event-parent-dependent"><?php echo $this->form->getLabel('show_in_calendar'); ?></dt>
                        <dd class="jem-event-parent-dependent"><?php echo $this->form->getInput('show_in_calendar'); ?></dd>
                    <?php endif; ?>
                    <dt class="jem-editevent-field-date-label"><?php echo $this->form->getLabel('dates'); ?></dt>
                    <dd class="jem-editevent-field-date"><?php echo $this->form->getInput('dates'); ?></dd>
                    <dt class="jem-editevent-field-date-label"><?php echo $this->form->getLabel('enddates'); ?></dt>
                    <dd class="jem-editevent-field-date"><?php echo $this->form->getInput('enddates'); ?></dd>
                    <dt><?php echo $this->form->getLabel('times'); ?></dt>
                    <dd class="time-input"><?php echo $this->form->getInput('times'); ?></dd>
                    <dt><?php echo $this->form->getLabel('endtimes'); ?></dt>
                    <dd class="time-input"><?php echo $this->form->getInput('endtimes'); ?></dd>
                    <dt><?php echo $this->form->getLabel('event_schedule'); ?></dt>
                    <dd><?php echo $this->form->getInput('event_schedule'); ?></dd>
                    <dt data-jem-advanced-field><?php echo $this->form->getLabel('timezone_mode'); ?></dt>
                    <dd data-jem-advanced-field><?php echo $this->form->getInput('timezone_mode'); ?></dd>
                    <dt data-jem-advanced-field<?php echo $showWhenCustomTimezoneAttribute; ?>><?php echo $this->form->getLabel('timezone'); ?></dt>
                    <dd data-jem-advanced-field<?php echo $showWhenCustomTimezoneAttribute; ?>><?php echo $this->form->getInput('timezone'); ?></dd>
                    <dt data-jem-advanced-field><?php echo $this->form->getLabel('event_show_timezone', 'attribs'); ?></dt>
                    <dd data-jem-advanced-field><?php echo $this->form->getInput('event_show_timezone', 'attribs'); ?></dd>
                    <?php if($this->jemsettings->defaultCategory && empty($this->item->id)) {
                        $this->form->setFieldAttribute('cats', 'default', $this->jemsettings->defaultCategory);
                    } ?>
                    <dt class="jem-editevent-field-cats-label"><?php echo $this->form->getLabel('cats'); ?></dt>
                    <dd class="jem-editevent-field-cats"><?php echo $this->form->getInput('cats'); ?></dd>
                    <?php if($this->jemsettings->defaultVenue && empty($this->item->id)) {
                        $this->form->setFieldAttribute('locid', 'default', $this->jemsettings->defaultVenue);
                    } ?>
                    <dt><?php echo $this->form->getLabel('locid'); ?></dt>
                    <dd><?php echo $this->form->getInput('locid'); ?></dd>
                    <?php if ($showTypeField) : ?>
                        <dt data-jem-advanced-field><?php echo $this->form->getLabel('type_id'); ?></dt>
                        <dd data-jem-advanced-field><?php echo $this->form->getInput('type_id'); ?></dd>
                    <?php else : ?>
                        <?php echo $this->form->getInput('type_id'); ?>
                    <?php endif; ?>
                    <dt><?php echo $this->form->getLabel('age_level_id'); ?></dt>
                    <dd><?php echo $this->form->getInput('age_level_id'); ?></dd>
                    <?php if ($showContactField) : ?>
                        <dt><?php echo $this->form->getLabel('contactid'); ?></dt>
                        <dd><?php echo $this->form->getInput('contactid'); ?></dd>
                    <?php else : ?>
                        <?php echo $this->form->getInput('contactid'); ?>
                    <?php endif; ?>
                    <dt><?php echo $this->form->getLabel('featured'); ?></dt>
                    <dd class="jem-editevent-field-featured"><?php echo $this->form->getInput('featured'); ?></dd>
                    <dt><?php echo $this->form->getLabel('access'); ?></dt>
                    <dd><?php
                        echo HTMLHelper::_(
                            'select.genericlist',
                            $this->access,
                            'jform[access]',
                            array('list.attr' => ' class="form-select inputbox" size="1"', 'list.select' => $this->item->access, 'option.attr' => 'disabled', 'id' => 'access')
                        );
                        ?></dd>
                    <dt><?php echo $this->form->getLabel('published'); ?></dt>
                    <dd><?php echo $this->form->getInput('published'); ?></dd>
                </dl>
            </fieldset>
            <?php if ($this->form->getField('article_id')) : ?>
                <fieldset class="adminform jem-associated-article-options" data-has-article="<?php echo !empty($this->item->article_id) ? 1 : 0; ?>" data-jem-advanced-field>
                    <dl class="jem-dl">
                        <dt class="js-jem-article-usage"><?php echo $this->form->getLabel('article_usage', 'attribs'); ?></dt>
                        <dd class="js-jem-article-usage"><?php echo $this->form->getInput('article_usage', 'attribs'); ?></dd>
                        <dt class="js-jem-article-sync"><?php echo $this->form->getLabel('article_sync_mode', 'attribs'); ?></dt>
                        <dd class="js-jem-article-sync">
                            <?php echo $this->form->getInput('article_sync_mode', 'attribs'); ?>
                            <p class="alert alert-info small mt-2"><?php echo Text::_('COM_JEM_EVENT_ARTICLE_CONTENT_SOURCE_NOTE'); ?></p>
                        </dd>
                        <dt class="js-jem-article-selector"><?php echo $this->form->getLabel('article_id'); ?></dt>
                        <dd class="js-jem-article-selector">
                            <div class="jem-associated-article-picker">
                                <?php echo $this->form->getInput('article_id'); ?>
                            </div>
                            <input type="hidden" name="jform[create_article]" id="jform_create_article" value="<?php echo (int) $this->form->getValue('create_article'); ?>">
                            <div id="jem-article-auto-info" class="alert alert-info small mt-2 mb-0" hidden>
                                <?php echo $articleAutoInfo; ?>
                            </div>
                        </dd>
                        <dt class="js-jem-article-target"><?php echo $this->form->getLabel('article_target_category_id'); ?></dt>
                        <dd class="js-jem-article-target"><?php echo $this->form->getInput('article_target_category_id'); ?></dd>
                    </dl>
                </fieldset>
            <?php endif; ?>
            <!-- EVENTDESCRIPTION -->
            <fieldset class="adminform jem-editevent-details-fieldset">
                <legend><?php echo Text::_('COM_JEM_EDITEVENT_DESCRIPTION_LEGEND'); ?></legend>
                <div>
                    <?php echo $this->form->getInput('articletext'); ?>
                </div>
            </fieldset>

            <?php echo HTMLHelper::_('uitab.endTab'); ?>
            <?php echo HTMLHelper::_('uitab.addTab', 'jem-editevent-tabs', 'editevent-imagetab', Text::_('COM_JEM_IMAGE')); ?>

            <!-- IMAGE -->
            <?php if ($this->item->datimage || !empty($this->item->fullimage) || $this->jemsettings->imageenabled != 0 || $this->imageIntroRequired || $this->imageFullRequired) : ?>
                <fieldset class="jem_fldst_image">
                    <legend><?php echo Text::_('COM_JEM_IMAGE'); ?></legend>
                    <?php if ($this->jemsettings->imageenabled != 0) : ?>
                        <div class="jem-editevent-image-fields">
                            <div class="jem-editevent-image-field jem-image-upload-panel">
                                <div class="jem-editevent-image-copy">
                                    <strong><?php echo Text::_('COM_JEM_EVENT_INTRO_IMAGE'); ?></strong>
                                    <span><?php echo Text::_('COM_JEM_EVENT_INTRO_IMAGE_DESC'); ?></span>
                                </div>
                                <div class="jem-image-resolution-slot" data-jem-advanced-field>
                                    <?php echo JemImageCamera::resolutionControl(
                                        'image_max_dimension',
                                        'jem-image-resolution-event-intro',
                                        'event_intro',
                                        $this->jemsettings
                                    ); ?>
                                </div>
                                <div class="jem-image-upload-layout">
                                    <div class="jem-image-upload-list">
                                        <div class="jem-image-upload-row">
                                            <div class="jem-image-upload-label"><?php echo Text::_('COM_JEM_SERVER_IMAGE'); ?></div>
                                            <div class="jem-image-upload-control"><?php echo $this->form->getInput('datimage'); ?></div>
                                        </div>
                                        <div class="jem-image-upload-row">
                                            <div class="jem-image-upload-label"><?php echo Text::_('COM_JEM_UPLOAD_NEW_IMAGE'); ?></div>
                                            <div class="jem-image-upload-control jem-editevent-image-upload">
                                                <div class="jem-image-file-control"><?php echo $this->form->getInput('userfile'); ?></div>
                                            </div>
                                        </div>
                                        <?php echo $this->form->getField('image_metadata')->renderSlot('datimage', 'alt'); ?>
                                        <input type="hidden" name="removeimage" id="removeimage" value="0" />
                                    </div>
                                    <div class="jem-image-preview-stage<?php echo $this->item->datimage ? ' jem-image-preview-stage--has-image' : ''; ?>">
                                        <?php if ($this->item->datimage) : ?>
                                            <div class="jem-image-current">
                                                <div class="visually-hidden"><?php echo Text::_('COM_JEM_CURRENT_IMAGE'); ?></div>
                                                <?php echo JEMOutput::flyer($this->item, $this->dimage, 'event', 'datimage'); ?>
                                            </div>
                                        <?php endif; ?>
                                        <div class="jem-image-selected-preview" hidden>
                                            <div class="visually-hidden"><?php echo Text::_('COM_JEM_SELECTED_IMAGE_PREVIEW'); ?></div>
                                            <img src="" alt="<?php echo Text::_('COM_JEM_SELECTED_IMAGE_PREVIEW'); ?>" />
                                        </div>
                                        <span class="jem-image-preview-empty"<?php echo $this->item->datimage ? ' hidden' : ''; ?>><?php echo Text::_('COM_JEM_NO_IMAGE_SELECTED'); ?></span>
                                    </div>
                                </div>
                                <?php echo $this->form->getField('image_metadata')->renderSlot('datimage', 'details'); ?>
                                <div class="jem-image-actions jem-image-actions--last">
                                    <button type="button" class="button3 btn btn-secondary btn-sm jem-image-action-button jem-image-clear jem-editevent-image-clear" data-jem-image-select="jform_datimage" data-jem-image-file="jform_userfile"><?php echo Text::_('JSEARCH_FILTER_CLEAR'); ?></button>
                                </div>
                            </div>
                            <div class="jem-editevent-image-field jem-image-upload-panel">
                                <div class="jem-editevent-image-copy">
                                    <strong><?php echo Text::_('COM_JEM_EVENT_FULLIMAGE'); ?></strong>
                                    <span><?php echo Text::_('COM_JEM_EVENT_FULLIMAGE_FE_DESC'); ?></span>
                                </div>
                                <div class="jem-image-resolution-slot" data-jem-advanced-field>
                                    <?php echo JemImageCamera::resolutionControl(
                                        'fullimage_max_dimension',
                                        'jem-image-resolution-event-full',
                                        'event_full',
                                        $this->jemsettings
                                    ); ?>
                                </div>
                                <div class="jem-image-upload-layout">
                                    <div class="jem-image-upload-list">
                                        <div class="jem-image-upload-row">
                                            <div class="jem-image-upload-label"><?php echo Text::_('COM_JEM_SERVER_IMAGE'); ?></div>
                                            <div class="jem-image-upload-control"><?php echo $this->form->getInput('fullimage'); ?></div>
                                        </div>
                                        <div class="jem-image-upload-row">
                                            <div class="jem-image-upload-label"><?php echo Text::_('COM_JEM_UPLOAD_NEW_IMAGE'); ?></div>
                                            <div class="jem-image-upload-control jem-editevent-image-upload">
                                                <div class="jem-image-file-control"><?php echo $this->form->getInput('fulluserfile'); ?></div>
                                            </div>
                                        </div>
                                        <?php echo $this->form->getField('image_metadata')->renderSlot('fullimage', 'alt'); ?>
                                        <div class="jem-image-upload-row jem-editevent-image-layout-choice">
                                            <div class="jem-image-upload-label"><?php echo Text::_('COM_JEM_EVENT_FULLIMAGE_LAYOUT'); ?></div>
                                            <div class="jem-image-upload-control"><?php echo $this->form->getInput('fullimage_layout'); ?></div>
                                        </div>
                                        <input type="hidden" name="removefullimage" id="removefullimage" value="0" />
                                    </div>
                                    <div class="jem-image-preview-stage<?php echo !empty($this->item->fullimage) ? ' jem-image-preview-stage--has-image' : ''; ?>">
                                        <?php if (!empty($this->item->fullimage)) : ?>
                                            <div class="jem-image-current">
                                                <div class="visually-hidden"><?php echo Text::_('COM_JEM_CURRENT_IMAGE'); ?></div>
                                                <?php echo JEMOutput::flyer($this->item, $this->dfullimage, 'event', 'fullimage'); ?>
                                            </div>
                                        <?php endif; ?>
                                        <div class="jem-image-selected-preview" hidden>
                                            <div class="visually-hidden"><?php echo Text::_('COM_JEM_SELECTED_IMAGE_PREVIEW'); ?></div>
                                            <img src="" alt="<?php echo Text::_('COM_JEM_SELECTED_IMAGE_PREVIEW'); ?>" />
                                        </div>
                                        <span class="jem-image-preview-empty"<?php echo !empty($this->item->fullimage) ? ' hidden' : ''; ?>><?php echo Text::_('COM_JEM_NO_IMAGE_SELECTED'); ?></span>
                                    </div>
                                </div>
                                <?php echo $this->form->getField('image_metadata')->renderSlot('fullimage', 'details'); ?>
                                <div class="jem-image-actions jem-image-actions--last">
                                    <button type="button" class="button3 btn btn-secondary btn-sm jem-image-action-button jem-image-clear jem-editevent-image-clear" data-jem-image-select="jform_fullimage" data-jem-image-file="jform_fulluserfile"><?php echo Text::_('JSEARCH_FILTER_CLEAR'); ?></button>
                                </div>
                            </div>
                        </div>
                    <?php else : ?>
                        <div class="alert alert-warning mb-0"><?php echo Text::_('COM_JEM_IMAGE_REQUIRED_FRONTEND_DISABLED'); ?></div>
                    <?php endif; ?>
                </fieldset>
            <?php endif; ?>

            <!-- EXTENDED TAB -->
            <?php echo HTMLHelper::_('uitab.endTab'); ?>
            <?php echo HTMLHelper::_('uitab.addTab', 'jem-editevent-tabs', 'editevent-extendedtab', Text::_('COM_JEM_EDITEVENT_EXTENDED_TAB')); ?>
            <?php //echo HTMLHelper::_('tabs.panel', Text::_('COM_JEM_EDITEVENT_EXTENDED_TAB'), 'editevent-extendedtab'); ?>
            <?php echo $this->loadTemplate('extended'); ?>

            <!-- ATTACHMENTS TAB -->
            <?php echo HTMLHelper::_('uitab.endTab'); ?>
            <?php echo JemCategoryCustomFields::renderJoomlaFormTabs($this->form, 'jem-editevent-tabs', 'event-fields', 'event'); ?>
            <?php if (!empty($this->item->attachments) || ($this->jemsettings->attachmentenabled != 0)) : ?>
                <?php echo HTMLHelper::_('uitab.addTab', 'jem-editevent-tabs', 'event-attachments', Text::_('COM_JEM_EVENT_ATTACHMENTS_TAB')); ?>
                <?php //echo HTMLHelper::_('tabs.panel', Text::_('COM_JEM_EVENT_ATTACHMENTS_TAB'), 'event-attachments'); ?>
                <?php echo $this->loadTemplate('attachments'); ?>
                <?php echo HTMLHelper::_('uitab.endTab'); ?>
            <?php endif; ?>

            <!-- CUSTOM FIELDS TAB -->
            <?php echo HTMLHelper::_('uitab.addTab', 'jem-editevent-tabs', 'event-other', Text::_('COM_JEM_EVENT_OTHER_TAB')); ?>
            <?php echo $this->loadTemplate('other'); ?>
            <?php echo HTMLHelper::_('uitab.endTab'); ?>

            <!-- ADVANCED TAB -->
            <?php echo str_replace('<joomla-tab-element ', '<joomla-tab-element data-jem-advanced-field ', HTMLHelper::_('uitab.addTab', 'jem-editevent-tabs', 'editevent-advancedtab', Text::_('COM_JEM_ADVANCED'))); ?>
            <?php echo $this->loadTemplate('publish'); ?>
            <?php echo HTMLHelper::_('uitab.endTab'); ?>

            <!-- LINKS TAB -->
            <?php require JPATH_SITE . '/components/com_jem/layouts/routeeditor.php'; ?>
            <?php echo str_replace('<joomla-tab-element ', '<joomla-tab-element data-jem-advanced-field ', HTMLHelper::_('uitab.addTab', 'jem-editevent-tabs', 'event-links', Text::_('COM_JEM_EVENT_LINKS_TAB'))); ?>
            <?php echo $this->loadTemplate('links'); ?>
            <?php echo HTMLHelper::_('uitab.endTab'); ?>
            <?php echo HTMLHelper::_('uitab.endTabSet'); ?>
            <?php //echo HTMLHelper::_('tabs.end'); ?>

            <?php if (empty($this->item->id) && (int) $this->state->get('event.from_id') > 0) : ?>
                <input type="hidden" name="from_id" value="<?php echo (int) $this->state->get('event.from_id'); ?>" />
            <?php endif; ?>
            <input type="hidden" name="task" value="" />
            <input type="hidden" name="return" value="<?php echo $this->return_page; ?>" />
            <input type="hidden" name="author_ip" value="<?php echo $this->item->author_ip; ?>" />
            <?php echo $this->form->getInput('frontend_form_mode', 'attribs'); ?>
            <?php if ($this->params->get('enable_category', 0) == 1) : ?>
                <input type="hidden" name="jform[catid]" value="<?php echo $this->params->get('catid', 1); ?>" />
            <?php endif; ?>
            <?php echo HTMLHelper::_('form.token'); ?>
        <?php require JPATH_SITE . '/components/com_jem/common/views/tmpl/recurrence_change.php'; ?>
</form>
    </div>

        <?php if ($this->params->get('showfootertext')) : ?>
        <div class="description no_space floattext">
            <?php echo $this->params->get('footertext'); ?>
        </div>
    <?php endif; ?>
    <div class="copyright">
        <?php echo JemOutput::footer(); ?>
    </div>
</div>
