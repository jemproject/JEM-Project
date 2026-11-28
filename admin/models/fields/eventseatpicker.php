<?php
/** @package JEM @license https://www.gnu.org/licenses/gpl-3.0 GNU/GPL */
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Form\FormField;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\Database\DatabaseInterface;

/** Select organiser-held positions from a saved event configuration, not from submitted plan IDs. */
class JFormFieldEventSeatPicker extends FormField
{
    protected $type = 'EventSeatPicker';

    /** @return string Escaped editor control or instructions when no saved layout is available. */
    protected function getInput()
    {
        $app = Factory::getApplication();
        $db = Factory::getContainer()->get(DatabaseInterface::class);
        $id = (int) $this->form->getValue('id', null, 0);
        $event = $id > 0 ? $db->setQuery('SELECT id, created_by, venue_snapshot FROM #__jem_events WHERE id=' . $id)->loadObject() : null;
        $escape = static fn (string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        $hidden = '<input type="hidden" id="' . $escape($this->id) . '" name="' . $escape($this->name) . '" value="'
            . $escape(is_string($this->value) ? $this->value : '[]') . '">';
        if (!$app->isClient('administrator') || !$event || !JemHelperBackend::can('event', 'edit', $event)) {
            return $hidden . '<p class="form-text">' . Text::_('COM_JEM_SEATING_SAVE_CONFIGURATION') . '</p>';
        }
        require_once JPATH_SITE . '/components/com_jem/classes/eventseating.class.php';
        $service = new JemEventSeating($db);
        try {
            $snapshot = json_decode((string) $event->venue_snapshot, true, 64, JSON_THROW_ON_ERROR);
            if (!is_array($snapshot) || empty($snapshot['spaces'])) {
                throw new DomainException('COM_JEM_SEATING_SAVE_CONFIGURATION');
            }
            if (empty($snapshot['seating'])) {
                $snapshot = $service->pin($snapshot);
            }
        } catch (Throwable $error) {
            return $hidden . '<p class="form-text">' . Text::_('COM_JEM_SEATING_PUBLISHED_PLAN_REQUIRED') . '</p>';
        }
        $locked = (int) $db->setQuery('SELECT COUNT(*) FROM #__jem_register WHERE event=' . $id)->loadResult() > 0;
        $areas = [];
        foreach ($snapshot['spaces'] as $space) {
            foreach ($space['capacity_areas'] as $area) {
                $areas['area:' . (int) $area['id']] = trim(($space['name'] ?? '') . ' / ' . $area['name'], ' /');
            }
        }
        $submitted = json_decode((string) $this->value, true);
        $app->getDocument()->addScriptOptions('com_jem.eventseats', [
            'input' => $this->id, 'areas' => $areas, 'locked' => $locked,
            'url' => Uri::root(true) . '/administrator/index.php?option=com_jem&task=seating.reservedarea&format=raw&id=' . $id,
            'selected' => is_array($submitted) ? $submitted : ($snapshot['seating']['reserved'] ?? []),
            'selectedLabel' => Text::_('COM_JEM_SEATING_RESERVED_SELECTED'),
            'loading' => Text::_('COM_JEM_SEATING_LOADING'), 'failed' => Text::_('COM_JEM_SEATING_LOAD_FAILED'),
        ]);
        $assets = $app->getDocument()->getWebAssetManager();
        $assets->registerAndUseScript('com_jem.eventseats', 'com_jem/event-seat-picker.js', ['version' => 'auto'], ['defer' => true], ['core']);
        $assets->registerAndUseStyle('com_jem.eventseats', 'com_jem/event-seat-picker.css', ['version' => 'auto']);

        return $hidden . '<div id="jem-event-seat-picker"><p class="form-text">'
            . Text::_($locked ? 'COM_JEM_SEATING_CONFIGURATION_LOCKED' : 'COM_JEM_SEATING_RESERVED_HELP')
            . '</p><select class="form-select mb-2" aria-label="' . $escape(Text::_('COM_JEM_SEATPLAN_AREA'))
            . '"></select><div class="jem-seat-picker-canvas"></div><output class="form-text"></output></div>';
    }
}
