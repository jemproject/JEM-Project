<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;

$app = Factory::getApplication();
$wa = $app->getDocument()->getWebAssetManager();
$wa->registerAndUseStyle('com_jem.events-display', 'media/com_jem/css/events-display.css', ['version' => 'auto']);
$presentation = $this->eventPresentation;
$switch = count($presentation['modes']) > 1 && !$app->input->getBool('print');
$storage = '';
if ($switch) {
    $wa->registerAndUseScript('com_jem.events-display', 'media/com_jem/js/events-display.js', ['version' => 'auto'], ['defer' => true]);
    if ($presentation['remember']) {
        $storage = 'jem:events:' . Uri::root(true) . ':' . ($app->getMenu()->getActive()->id ?? $app->input->getInt('Itemid', 0));
    }
}
$icons = [
    'table' => 'M1 2h14v3H1zm0 5h4v3H1zm6 0h8v3H7zm-6 5h4v3H1zm6 0h8v3H7z',
    'rows' => 'M1 2h4v4H1zm6 0h8v1H7zm0 3h6v1H7zM1 10h4v4H1zm6 0h8v1H7zm0 3h6v1H7z',
    'cards' => 'M1 1h6v6H1zm8 0h6v6H9zM1 9h6v6H1zm8 0h6v6H9z',
    'agenda' => 'M2 1h2v2h8V1h2v2h2v12H0V3h2zm0 5v7h12V6zm1 1h6v2H3zm0 3h10v2H3z',
];
?>
<div data-jem-display="<?= $this->escape($presentation['default']) ?>"
     data-ratio="<?= $this->escape($presentation['ratio']) ?>"
     <?php if ($presentation['columns']) : ?>data-columns="<?= (int) $presentation['columns'] ?>"<?php endif; ?>>
    <?php if ($switch) : ?>
        <div data-jem-switch="<?= $this->escape($storage) ?>" role="group"
             aria-label="<?= $this->escape(Text::_('COM_JEM_EVENTSLIST_DISPLAY')) ?>" hidden>
            <?php foreach ($presentation['modes'] as $mode) : ?>
                <button type="button" data-mode="<?= $this->escape($mode) ?>"
                        aria-pressed="<?= $mode === $presentation['default'] ? 'true' : 'false' ?>">
                    <?php if (isset($icons[$mode])) : ?>
                    <svg aria-hidden="true" focusable="false" viewBox="0 0 16 16"><path d="<?= $icons[$mode] ?>"/></svg>
                    <?php endif; ?>
                    <?= $this->escape(JemEventslistMenuPolicy::layoutLabel($mode)) ?>
                </button>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php
    // Share the filters, ordering handler and incremental navigation in both site styles.
    require JPATH_SITE . '/components/com_jem/common/views/tmpl/responsive/default_jem_eventslist.php';
    echo JemOutput::lightbox();
    ?>
</div>
