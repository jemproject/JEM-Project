<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Model\AdminModel;
use Joomla\CMS\Table\Table;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\Database\DatabaseDriver;
use Joomla\Registry\Registry;
use Joomla\String\StringHelper;

require_once __DIR__ . '/../helpers/legalpolicy.php';
require_once JPATH_SITE . '/components/com_jem/classes/customfields.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/featurepolicy.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/imagefolderpolicy.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/imageprofilepolicy.class.php';
require_once JPATH_SITE . '/components/com_jem/classes/ticketavailability.class.php';

/**
 * JEM Component Settings Model
 *
 */
class JemModelSettings extends AdminModel
{
    /**
     * Constructor
     */
    public function __construct($config = array(), $factory = null)
    {
        parent::__construct($config, $factory);
        
        // Set the dispatcher for Joomla 6 compatibility
        if (method_exists($this, 'setDispatcher')) {
            $this->setDispatcher(Factory::getApplication()->getDispatcher());
        }
    }

    /**
     * Method to get the record form.
     *
     * @param  array   $data     Data for the form.
     * @param  boolean $loadData True if the form is to load its own data (default case), false if not.
     * @return mixed   A JForm object on success, false on failure
     */
    public function getForm($data = array(), $loadData = true)
    {
        // Get the form.
        $form = $this->loadForm('com_jem.settings', 'settings', array('control' => 'jform', 'load_data' => $loadData));

        if (empty($form)) {
            return false;
        }

        // Keep the choices and any legacy selection in sync with the PDF renderer.
        require_once JPATH_SITE . '/components/com_jem/classes/pdf.class.php';
        $fonts = JemPdf::getBundledFonts();
        foreach (['pdf_title_font_family', 'pdf_header_font_family', 'pdf_body_font_family'] as $key) {
            foreach ($form->getXml()->xpath("//field[@name='$key']/option") as $option) {
                if (!isset($fonts[(string) $option['value']])) {
                    unset($option[0]);
                }
            }
            $value = (string) $form->getValue($key, null, 'helvetica');
            $form->setValue($key, null, JemPdf::resolveFontFamily($value));
        }

        return $form;
    }

    /**
     * Loading the table data
     */
    public function getData()
    {
        $config = JemConfig::getInstance();
        $data = $config->toObject();

        $data->defaultCurrency = $this->normaliseDefaultCurrency($data->defaultCurrency ?? '');

        if (isset($data->pdf_enabled_views) && !is_array($data->pdf_enabled_views)) {
            $data->pdf_enabled_views = array_filter(array_map('trim', explode(',', (string) $data->pdf_enabled_views)));
        }

        return $data;
    }

    /**
     * Return countries grouped by continent for the settings screen.
     *
     * @return array
     */
    public function getCountryGroups()
    {
        $continents = array(
            'AF' => Text::_('COM_JEM_CONTINENT_AFRICA'),
            'AN' => Text::_('COM_JEM_CONTINENT_ANTARCTICA'),
            'AS' => Text::_('COM_JEM_CONTINENT_ASIA'),
            'EU' => Text::_('COM_JEM_CONTINENT_EUROPE'),
            'NA' => Text::_('COM_JEM_CONTINENT_NORTH_AMERICA'),
            'OC' => Text::_('COM_JEM_CONTINENT_OCEANIA'),
            'SA' => Text::_('COM_JEM_CONTINENT_SOUTH_AMERICA'),
        );

        $groups = array();

        foreach ($continents as $code => $label) {
            $groups[$code] = array(
                'label'     => $label,
                'countries' => array(),
                'total'     => 0,
                'active'    => 0,
            );
        }

        try {
            $db = Factory::getContainer()->get(DatabaseDriver::class);
            $this->ensureCountriesPublishedColumn($db);

            $query = $db->getQuery(true)
                ->select($db->quoteName(array('continent', 'iso2', 'iso3', 'name', 'published')))
                ->from($db->quoteName('#__jem_countries'))
                ->order($db->quoteName('continent') . ' ASC, ' . $db->quoteName('name') . ' ASC');

            $db->setQuery($query);

            foreach ((array) $db->loadObjectList() as $country) {
                $continent = (string) $country->continent;

                if (!isset($groups[$continent])) {
                    $groups[$continent] = array(
                        'label'     => $continent,
                        'countries' => array(),
                        'total'     => 0,
                        'active'    => 0,
                    );
                }

                $country->published = (int) $country->published;
                $groups[$continent]['countries'][] = $country;
                $groups[$continent]['total']++;

                if ($country->published) {
                    $groups[$continent]['active']++;
                }
            }
        } catch (Exception $e) {
            $this->setError($e->getMessage());
        }

        return $groups;
    }

    /**
     * Return configurable JEM age classifications.
     *
     * @return array
     */
    public function getAgeLevels()
    {
        try {
            $db = Factory::getContainer()->get(DatabaseDriver::class);
            $query = $db->getQuery(true)
                ->select($db->quoteName(array(
                    'id', 'title', 'min_age', 'max_age', 'badge_label', 'badge_background', 'badge_text',
                    'published', 'ordering',
                )))
                ->from($db->quoteName('#__jem_age_levels'))
                ->order($db->quoteName('ordering') . ' ASC, ' . $db->quoteName('min_age') . ' ASC');
            $db->setQuery($query);

            return $db->loadObjectList() ?: array();
        } catch (Throwable $error) {
            return array();
        }
    }

    /**
     * Method to get the data that should be injected in the form.
     */
    protected function loadFormData()
    {
        // Check the session for previously entered form data.
        $data = Factory::getApplication()->getUserState('com_jem.edit.settings.data', array());

        if (empty($data)) {
            $data = $this->getData();
        }

        return $data;
    }

    /**
     * Saves the settings
     */
    public function store($data)
    {
        // If the source value is an object, get its accessible properties.
        if (is_object($data)) {
            $data = get_object_vars($data);
        }

        try {
            $data['operating_profile'] = JemFeaturePolicy::normaliseSelectableProfile(
                $data['operating_profile'] ?? JemFeaturePolicy::PROFILE_ESSENTIAL
            );
            $policy = new JemFeaturePolicy($data['operating_profile']);
            JemLegalPolicy::normalise($data, $policy->isTicketing() && JemFeaturePolicy::current()->isTicketing());
        } catch (InvalidArgumentException $error) {
            $this->setError(Text::_($error->getMessage()));

            return false;
        }
        // Older forms and saved settings may still submit the retired automatic delete mode.
        if (isset($data['oldevent']) && (int) $data['oldevent'] === 1) {
            $data['oldevent'] = 2;
        }
        $data['operating_profile_configured'] = 1;

        // additional data:
        $jinput = Factory::getApplication()->input;
        $varmetakey = $jinput->get('meta_keywords', array(), 'array');
        $data['meta_keywords'] = implode(', ', array_filter($varmetakey, 'is_string'));
        // Runtime bookkeeping is not administrator form input.
        unset(
            $data['lastupdate'], $data['runningupdate'],
            $data['notification_last_purge'], $data['acl_migration_state']
        );
        if ($jinput->exists('jem_custom_fields')) {
            $data['custom_fields_config'] = json_encode(JemCustomFields::normaliseConfig($jinput->get('jem_custom_fields', array(), 'array')));
        }

        // Canonical locator settings; generation also validates persisted legacy values.
        if (array_key_exists('registration_reference_prefix', $data)) {
            $prefix = strtoupper(trim((string) $data['registration_reference_prefix']));
            if (!preg_match('/^[A-Z]$/D', $prefix)) {
                $this->setError(Text::_('COM_JEM_REFERENCE_PREFIX_DESC'));
                return false;
            }
            $data['registration_reference_prefix'] = $prefix;
        }

        // sanitize
        $moduleStatusBooleanFields = array(
            'module_status_ribbons',
            'module_status_active_cancelled',
            'module_status_active_postponed',
            'module_status_active_rescheduled',
            'module_status_active_moved_online',
            'module_status_active_preorder',
            'module_status_active_soldout',
            'module_status_active_waitinglist',
            'module_status_active_last_places',
            'module_status_active_new',
            'module_status_active_open',
        );
        foreach ($moduleStatusBooleanFields as $fieldName) {
            $data[$fieldName] = (int) !empty($data[$fieldName]);
        }

        $moduleStatusPositions = array(
            'horizontal_top',
            'horizontal_center',
            'horizontal_bottom',
            'diagonal_ascending',
            'diagonal_descending',
        );
        $moduleStatusPosition = (string) ($data['module_status_ribbon_position'] ?? 'diagonal_ascending');
        $data['module_status_ribbon_position'] = in_array($moduleStatusPosition, $moduleStatusPositions, true)
            ? $moduleStatusPosition
            : 'diagonal_ascending';
        $data['module_status_ribbon_side_margin'] = min(
            200,
            max(0, (int) ($data['module_status_ribbon_side_margin'] ?? 0))
        );
        $data['module_status_ribbon_scale'] = min(
            200,
            max(50, (int) ($data['module_status_ribbon_scale'] ?? 100))
        );
        $lastPlacesRule = JemTicketAvailability::rule((object) $data);
        $data['module_status_last_places_mode'] = $lastPlacesRule['mode'];
        $data['module_status_last_places_threshold'] = $lastPlacesRule['threshold'];
        $data['module_status_new_days'] = min(365, max(1, (int) ($data['module_status_new_days'] ?? 7)));

        $moduleStatusColorFields = array(
            'cancelled'    => 'COM_JEM_EVENT_STATUS_CANCELLED',
            'postponed'    => 'COM_JEM_EVENT_STATUS_POSTPONED',
            'rescheduled'  => 'COM_JEM_EVENT_STATUS_RESCHEDULED',
            'moved_online' => 'COM_JEM_EVENT_STATUS_MOVED_ONLINE',
            'preorder'     => 'COM_JEM_EVENT_AVAILABILITY_PREORDER',
            'soldout'      => 'COM_JEM_EVENT_AVAILABILITY_SOLDOUT',
            'waitinglist'  => 'COM_JEM_EVENT_AVAILABILITY_WAITINGLIST',
            'last_places'  => 'COM_JEM_EVENT_AVAILABILITY_LAST_PLACES',
            'new'          => 'COM_JEM_EVENT_STATUS_NEW',
            'open'         => 'COM_JEM_EVENT_AVAILABILITY_OPEN',
        );
        foreach ($moduleStatusColorFields as $status => $label) {
            $backgroundKey = 'module_status_color_' . $status . '_bg';
            $textKey = 'module_status_color_' . $status . '_text';
            $background = trim((string) ($data[$backgroundKey] ?? ''));
            $textColor = trim((string) ($data[$textKey] ?? ''));

            if (!preg_match('/^#[0-9a-f]{8}$/i', $background)
                || !preg_match('/^#[0-9a-f]{6}$/i', $textColor)) {
                $this->setError(Text::sprintf('COM_JEM_SETTINGS_MODULE_STATUS_COLOR_INVALID', Text::_($label)));

                return false;
            }

            $data[$backgroundKey] = strtolower($background);
            $data[$textKey] = strtolower($textColor);
        }

        $requestedMaxDimension = (int) (
            $data['image_max_dimension'] ?? JemImageProfilePolicy::DEFAULT_CONFIGURED_MAX_DIMENSION
        );
        if ($requestedMaxDimension < JemImageResourcePolicy::MIN_CONFIGURED_DIMENSION
            || $requestedMaxDimension > JemImageResourcePolicy::MAX_CONFIGURED_DIMENSION) {
            $this->setError(Text::sprintf(
                'COM_JEM_SETTINGS_IMAGE_MAX_DIMENSION_INVALID',
                JemImageResourcePolicy::MIN_CONFIGURED_DIMENSION,
                JemImageResourcePolicy::MAX_CONFIGURED_DIMENSION
            ));

            return false;
        }
        $data['image_max_dimension'] = $requestedMaxDimension;
        $requestedMinDimension = (int) ($data['image_min_dimension'] ?? JemImageProfilePolicy::DEFAULT_MIN_DIMENSION);
        if ($requestedMinDimension < JemImageProfilePolicy::MIN_CONFIGURED_MIN_DIMENSION
            || $requestedMinDimension > $data['image_max_dimension']) {
            $this->setError(Text::sprintf(
                'COM_JEM_SETTINGS_IMAGE_MIN_DIMENSION_INVALID',
                JemImageProfilePolicy::MIN_CONFIGURED_MIN_DIMENSION,
                $data['image_max_dimension']
            ));

            return false;
        }
        $data['image_min_dimension'] = $requestedMinDimension;
        $profileDefaults = array(
            JemImageProfilePolicy::EVENT_INTRO => '16_9',
            JemImageProfilePolicy::EVENT_FULL => '16_9',
            JemImageProfilePolicy::VENUE => '4_3',
            JemImageProfilePolicy::CATEGORY => '1_1',
        );
        $profileDefaultDimensions = array(
            JemImageProfilePolicy::EVENT_INTRO => 1200,
            JemImageProfilePolicy::EVENT_FULL => 1920,
            JemImageProfilePolicy::VENUE => 1280,
            JemImageProfilePolicy::CATEGORY => 800,
        );

        foreach ($profileDefaults as $profile => $defaultRatio) {
            $prefix = JemImageProfilePolicy::prefix($profile);
            $data[$prefix . '_required'] = (int) !empty($data[$prefix . '_required']);
            $data[$prefix . '_dimension_mandatory'] = (int) !empty($data[$prefix . '_dimension_mandatory']);
            $data[$prefix . '_ratio_mandatory'] = (int) !empty($data[$prefix . '_ratio_mandatory']);
            $data[$prefix . '_mode'] = JemImageProfilePolicy::normaliseMode(
                (string) ($data[$prefix . '_mode'] ?? JemImageProfilePolicy::MODE_NONE)
            );
            $data[$prefix . '_ratio'] = JemImageProfilePolicy::normalisePreset(
                (string) ($data[$prefix . '_ratio'] ?? $defaultRatio),
                $defaultRatio
            );
            $customRatio = JemImageProfilePolicy::normaliseCustomRatio(
                (string) ($data[$prefix . '_custom_ratio'] ?? '')
            );

            if ($data[$prefix . '_ratio'] === 'custom' && $customRatio === '') {
                $this->setError(Text::_('COM_JEM_SETTINGS_IMAGE_CUSTOM_RATIO_INVALID'));

                return false;
            }

            $data[$prefix . '_custom_ratio'] = $customRatio;
            $resolvedProfile = JemImageProfilePolicy::resolve($data, $profile);
            if ($resolvedProfile['mode'] !== JemImageProfilePolicy::MODE_NONE
                && !JemImageProfilePolicy::ratioFitsBounds(
                    $data['image_min_dimension'],
                    $data['image_max_dimension'],
                    $resolvedProfile['ratio_width'],
                    $resolvedProfile['ratio_height']
                )) {
                $this->setError(Text::sprintf(
                    'COM_JEM_SETTINGS_IMAGE_RATIO_OUTSIDE_DIMENSIONS',
                    $resolvedProfile['ratio_width'],
                    $resolvedProfile['ratio_height'],
                    $data['image_min_dimension'],
                    $data['image_max_dimension']
                ));

                return false;
            }

            $defaultDimension = (int) ($data[$prefix . '_default_dimension']
                ?? $profileDefaultDimensions[$profile]);
            $minimumDefaultDimension = JemImageProfilePolicy::minimumOutputMaxDimension($data, $profile);
            if ($defaultDimension < $minimumDefaultDimension
                || $defaultDimension > $data['image_max_dimension']) {
                $this->setError(Text::sprintf(
                    'COM_JEM_SETTINGS_IMAGE_DEFAULT_DIMENSION_INVALID',
                    $minimumDefaultDimension,
                    $data['image_max_dimension']
                ));

                return false;
            }
            $data[$prefix . '_default_dimension'] = $defaultDimension;
        }

        if (!$this->validateImageFolderPatterns($data)) {
            return false;
        }

        if (empty($data['imagewidth'])) {
            $data['imagewidth'] = 100;
        }
        if (empty($data['imagehight'])) {
            $data['imagehight'] = 100;
        }
        if (empty($data['pdf_imagewidth'])) {
            $data['pdf_imagewidth'] = 40;
        }
        if (empty($data['pdf_imageheight'])) {
            $data['pdf_imageheight'] = 40;
        }
        $pdfEnabledViews = $data['pdf_enabled_views'] ?? array();

        if (!is_array($pdfEnabledViews)) {
            $pdfEnabledViews = explode(',', (string) $pdfEnabledViews);
        }

        $data['pdf_enabled_views'] = implode(
            ',',
            array_unique(array_filter(array_map('trim', $pdfEnabledViews)))
        );
        $data['defaultCurrency'] = $this->normaliseDefaultCurrency($data['defaultCurrency'] ?? '');
        $storedCurrency = $this->normaliseDefaultCurrency(
            JemConfig::getInstance()->toRegistry()->get('defaultCurrency', '')
        );
        if ($data['defaultCurrency'] !== $storedCurrency && $this->hasStoredEconomicCurrencyData()) {
            $this->setError(Text::_('COM_JEM_SETTINGS_DEFAULT_CURRENCY_CHANGE_BLOCKED'));

            return false;
        }
        $pdfDefaults = array(
            'pdf_paper_size' => 'A4',
            'pdf_orientation' => 'L',
            'pdf_calendar_layout' => 'calendar',
            'pdf_margin_profile' => 'medium',
            'pdf_margin_top' => 14,
            'pdf_margin_right' => 14,
            'pdf_margin_bottom' => 14,
            'pdf_margin_left' => 14,
            'pdf_background_color' => '#ffffff',
            'pdf_include_view_text' => 1,
            'pdf_title_font_family' => 'helvetica',
            'pdf_header_font_family' => 'helvetica',
            'pdf_body_font_family' => 'helvetica',
            'pdf_accent_color' => '#1d4ed8',
            'pdf_title_font_size' => 18,
            'pdf_base_font_size' => 8,
            'pdf_heading_font_size' => 12,
            'pdf_event_layout' => 'details',
            'pdf_events_warning_threshold' => 100,
            'pdf_list_paper_size' => 'A4',
            'pdf_list_orientation' => 'P',
            'pdf_map_paper_size' => 'A4',
            'pdf_map_orientation' => 'L',
            'pdf_event_description_mode' => 'complete',
            'pdf_venue_description_mode' => 'complete',
            'pdf_event_imagewidth' => 40,
            'pdf_event_imageheight' => 40,
            'pdf_event_image_position' => 'right',
            'pdf_venue_imagewidth' => 40,
            'pdf_venue_imageheight' => 40,
            'pdf_venue_image_position' => 'right',
            'pdf_event_show_images' => 1,
            'pdf_event_include_links' => 1,
            'pdf_event_include_attachments' => 1,
            'pdf_event_include_registration' => 1,
            'pdf_event_include_contacts' => 1,
            'pdf_event_include_online_meeting' => 1,
            'pdf_event_venue_mode' => 'full',
            'pdf_event_include_venue_map' => 'none',
            'pdf_annual_paper_size' => 'A4',
            'pdf_annual_orientation' => 'L',
            'pdf_annual_month_matrix' => 'auto',
            'pdf_annual_vertical_align' => 'top',
            'pdf_annual_show_day_types_legend' => 1,
            'pdf_annual_show_categories_legend' => 1,
            'pdf_annual_event_titles' => 'auto',
            'pdf_annual_event_limit' => 6,
            'pdf_annual_column_gap' => 1,
            'pdf_annual_row_gap' => 1,
        );

        foreach ($pdfDefaults as $key => $value) {
            if (!isset($data[$key]) || $data[$key] === '') {
                $data[$key] = $value;
            }
        }

        $notificationDefaults = array(
            'reminders_enabled' => 0,
            'reminder_all_day_time' => '09:00',
            'notification_retention_days' => 0,
            'notification_user_resend_limit' => 2,
            'notification_user_resend_window_hours' => 24,
            'notification_user_resend_cooldown_minutes' => 10,
            'notification_max_attempts' => 4,
        );
        $storedConfiguration = JemConfig::getInstance()->toRegistry();
        foreach ($notificationDefaults as $key => $value) {
            if (!$policy->allows(JemFeaturePolicy::FEATURE_NOTIFICATION_AUTOMATION)) {
                $data[$key] = $storedConfiguration->get($key, $value);
            } elseif (!isset($data[$key]) || $data[$key] === '') {
                $data[$key] = $value;
            }
        }

        //
        // Store into new table
        //
        $config = JemConfig::getInstance();

        // Bind the form fields to the table
        if (!$config->bind($data)) {
            $this->setError(Text::_('?'));
            return false;
        }
        if (!$config->store()) {
            $this->setError(Text::_('?'));
            return false;
        }

        try {
            require_once JPATH_SITE . '/components/com_jem/factory.php';
            $remindersEnabled = $policy->allows(JemFeaturePolicy::FEATURE_NOTIFICATION_AUTOMATION)
                && (int) $data['reminders_enabled'] === 1;
            (new JemReminderSchedulerService())->ensureTask($remindersEnabled);

            $reminderService = new JemReminderService();
            if ($remindersEnabled) {
                $reminderService->syncAllFuture();
            } elseif ($policy->allows(JemFeaturePolicy::FEATURE_NOTIFICATION_AUTOMATION)) {
                (new JemNotificationService())->cancelPendingReminders();
            }
        } catch (Throwable $error) {
            Factory::getApplication()->enqueueMessage(
                Text::sprintf('COM_JEM_REMINDER_SCHEDULER_SYNC_FAILED', $error->getMessage()),
                'warning'
            );
        }

        if (!$this->storeCountryStates()) {
            return false;
        }

        if (!$this->storeAgeLevels()) {
            return false;
        }

        //
        // Old table - deprecated, maybe already removed
        //
        try {
            $settings = Table::getInstance('Settings', 'JemTable');

            $fields = $settings->getFields();
            if (!empty($fields) && $settings->load(1)) {
                // Bind the form fields to the table
                if (!$settings->bind($data,'')) {
                    $this->setError($settings->getError());
                    return false;
                }

                $settings->meta_keywords = $data['meta_keywords'];
                $settings->id = 1;

                if (!$settings->store()) {
                    $this->setError($settings->getError());
                    return false;
                }
            }
            // else: ok, old table removed - simply ignore
        }
        catch(Exception $e) {
            // ok, old table removed - simply ignore
        }

        $this->logSettingsAction($data);

        return true;
    }

    /**
     * Reject custom image folder patterns that exceed the internal safety limit.
     *
     * @param   array  $data  Validated settings data.
     *
     * @return  bool
     */
    private function validateImageFolderPatterns(array $data): bool
    {
        $global = $data['globalattribs'] ?? array();

        if (is_object($global)) {
            $global = get_object_vars($global);
        }

        foreach (array('event', 'venue', 'category') as $object) {
            $prefix = $object . '_image_subfolder';

            if ((int) ($global[$prefix . '_enabled'] ?? 0) !== 1
                || (string) ($global[$prefix . '_preset'] ?? 'root') !== 'custom') {
                continue;
            }

            $pattern = (string) ($global[$prefix . '_pattern'] ?? '');

            if (!JemImageFolderPolicy::isWithinMaximumDepth($pattern)) {
                $this->setError(Text::sprintf(
                    'COM_JEM_SETTINGS_IMAGE_FOLDER_PATTERN_TOO_DEEP',
                    JemImageFolderPolicy::MAX_DEPTH
                ));

                return false;
            }
        }

        return true;
    }

    private function normaliseDefaultCurrency($currency): string
    {
        $currency = strtoupper(trim((string) $currency));

        return preg_match('/^[A-Z]{3}$/D', $currency) === 1 ? $currency : 'EUR';
    }

    private function hasStoredEconomicCurrencyData(): bool
    {
        try {
            $db = Factory::getContainer()->get(DatabaseDriver::class);

            $query = $db->getQuery(true)
                ->select('COUNT(*)')
                ->from($db->quoteName('#__jem_events'))
                ->where($db->quoteName('currency') . " <> ''")
                ->where($db->quoteName('pricing_mode') . " <> 'classic'");
            $db->setQuery($query);
            if ((int) $db->loadResult() > 0) {
                return true;
            }

            $query = $db->getQuery(true)
                ->select('COUNT(*)')
                ->from($db->quoteName('#__jem_register'))
                ->where($db->quoteName('currency') . " <> ''");
            $db->setQuery($query);
            if ((int) $db->loadResult() > 0) {
                return true;
            }
        } catch (Throwable $error) {
            // During an incomplete update the currency columns may not exist yet.
        }

        return false;
    }

    /**
     * Record settings saves in Joomla User Actions Log when enabled.
     *
     * @param   array  $data  Saved settings data.
     *
     * @return void
     */
    private function logSettingsAction(array $data): void
    {
        $global = $data['globalattribs'] ?? array();

        if (is_object($global)) {
            $global = get_object_vars($global);
        }

        if (
            (int) ($global['actionlog_enabled'] ?? 0) !== 1
            || !PluginHelper::isEnabled('actionlog', 'jem')
        ) {
            return;
        }

        try {
            $plugin = PluginHelper::getPlugin('actionlog', 'jem');
            $params = new Registry($plugin->params ?? '{}');

            if ((int) $params->get('log_settings', 1) !== 1) {
                return;
            }

            JemHelper::loadExtensionLanguage(
                'plg_actionlog_jem',
                JPATH_ADMINISTRATOR,
                JPATH_PLUGINS . '/actionlog/jem'
            );

            $app = Factory::getApplication();
            $user = $app->getIdentity();
            $message = array(
                'action' => 'update',
                'type' => 'PLG_ACTIONLOG_JEM_TYPE_SETTINGS',
                'id' => 0,
                'title' => Text::_('COM_JEM_SETTINGS_TITLE'),
                'extension' => 'COM_JEM',
                'userid' => $user->id,
                'username' => $user->username,
                'accountlink' => 'index.php?option=com_users&task=user.edit&id=' . (int) $user->id,
            );

            $model = $app
                ->bootComponent('com_actionlogs')
                ->getMVCFactory()
                ->createModel('Actionlog', 'Administrator', array('ignore_request' => true));

            $model->addLog(array($message), 'PLG_ACTIONLOG_JEM_SETTINGS_UPDATED', 'com_jem.settings', (int) $user->id);
        } catch (Exception $e) {
            // Never let action logging block saving settings.
        }
    }

    /**
     * Store the built-in example custom field configuration.
     *
     * @return bool
     */
    public function loadExampleCustomFields()
    {
        $config = JemConfig::getInstance();

        return $config->set('custom_fields_config', json_encode(JemCustomFields::getExampleConfig())) !== null;
    }

    /**
     * Persist enabled countries posted from the Countries settings tab.
     *
     * @return bool
     */
    protected function storeCountryStates()
    {
        $input = Factory::getApplication()->input;

        if (!$input->exists('jem_country_selection') && !$input->exists('jem_country_published')) {
            return true;
        }

        try {
            $db = Factory::getContainer()->get(DatabaseDriver::class);
            $this->ensureCountriesPublishedColumn($db);

            if ($input->exists('jem_country_selection')) {
                return $this->storeCountrySelection($db, (string) $input->get('jem_country_selection', '', 'raw'));
            }

            $states = $input->get('jem_country_published', array(), 'array');

            foreach ($states as $iso2 => $published) {
                $iso2 = strtoupper(substr(preg_replace('/[^A-Z]/i', '', (string) $iso2), 0, 2));

                if ($iso2 === '') {
                    continue;
                }

                $query = $db->getQuery(true)
                    ->update($db->quoteName('#__jem_countries'))
                    ->set($db->quoteName('published') . ' = ' . ((int) $published ? 1 : 0))
                    ->where($db->quoteName('iso2') . ' = ' . $db->quote($iso2));

                $db->setQuery($query)->execute();
            }
        } catch (Exception $e) {
            $this->setError($e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Persist the classifications posted by the Age access settings tab.
     */
    protected function storeAgeLevels(): bool
    {
        $input = Factory::getApplication()->input;

        if (!$input->exists('jem_age_levels')) {
            return true;
        }

        $rows = json_decode((string) $input->get('jem_age_levels', '', 'raw'), true);
        if (!is_array($rows) || count($rows) > 100) {
            $this->setError(Text::_('COM_JEM_AGE_LEVELS_INVALID'));

            return false;
        }

        $normalised = array();
        $ranges = array();
        $titles = array();
        $levelIds = array();

        foreach ($rows as $index => $row) {
            if (!is_array($row)) {
                $this->setError(Text::_('COM_JEM_AGE_LEVELS_INVALID'));

                return false;
            }

            $title = trim(strip_tags((string) ($row['title'] ?? '')));
            $minimum = filter_var($row['min_age'] ?? null, FILTER_VALIDATE_INT, array(
                'options' => array('min_range' => 0, 'max_range' => 99),
            ));
            $maximum = filter_var($row['max_age'] ?? null, FILTER_VALIDATE_INT, array(
                'options' => array('min_range' => 0, 'max_range' => 99),
            ));
            $badgeLabel = trim(strip_tags((string) ($row['badge_label'] ?? '')));
            $background = strtoupper(trim((string) ($row['badge_background'] ?? '')));
            $text = strtoupper(trim((string) ($row['badge_text'] ?? '')));
            $id = max(0, (int) ($row['id'] ?? 0));
            $titleKey = StringHelper::strtolower($title);

            $rangeKey = (int) $minimum . ':' . (int) $maximum;

            if ($title === '' || StringHelper::strlen($title) > 100 || $minimum === false
                || $maximum === false || (int) $maximum < (int) $minimum
                || StringHelper::strlen($badgeLabel) > 32
                || isset($ranges[$rangeKey])
                || isset($titles[$titleKey])
                || ($id > 0 && isset($levelIds[$id]))
                || !preg_match('/^#[0-9A-F]{6}$/D', $background)
                || !preg_match('/^#[0-9A-F]{6}$/D', $text)) {
                $this->setError(Text::_('COM_JEM_AGE_LEVELS_INVALID'));

                return false;
            }

            if ($badgeLabel === '') {
                $badgeLabel = (int) $maximum < 99
                    ? (int) $minimum . '–' . (int) $maximum
                    : (int) $minimum . '+';
            }

            $ranges[$rangeKey] = true;
            $titles[$titleKey] = true;
            if ($id > 0) {
                $levelIds[$id] = true;
            }
            $normalised[] = array(
                'id' => $id,
                'title' => $title,
                'min_age' => (int) $minimum,
                'max_age' => (int) $maximum,
                'badge_label' => $badgeLabel,
                'badge_background' => $background,
                'badge_text' => $text,
                'published' => empty($row['published']) ? 0 : 1,
                'ordering' => $index + 1,
            );
        }

        $db = Factory::getContainer()->get(DatabaseDriver::class);

        try {
            $db->transactionStart();
            $db->setQuery(
                $db->getQuery(true)
                    ->select($db->quoteName(array('id', 'min_age', 'max_age')))
                    ->from($db->quoteName('#__jem_age_levels'))
            );
            $existingLevels = $db->loadAssocList('id') ?: array();
            $existingIds = array_map('intval', array_keys($existingLevels));
            $savedIds = array();

            // Move submitted rows to an unused range before applying their
            // final values. This permits administrators to swap two ranges
            // without a transient collision on the composite unique index.
            $temporaryAge = 121;
            foreach ($normalised as $row) {
                if ($row['id'] < 1 || !in_array($row['id'], $existingIds, true)) {
                    continue;
                }

                $query = $db->getQuery(true)
                    ->update($db->quoteName('#__jem_age_levels'))
                    ->set(array(
                        $db->quoteName('min_age') . ' = ' . $temporaryAge,
                        $db->quoteName('max_age') . ' = ' . $temporaryAge,
                    ))
                    ->where($db->quoteName('id') . ' = ' . $row['id']);
                $db->setQuery($query)->execute();
                $temporaryAge++;
            }

            foreach ($normalised as $row) {
                $columns = array(
                    'title', 'min_age', 'max_age', 'badge_label', 'badge_background', 'badge_text',
                    'published', 'ordering',
                );

                if ($row['id'] > 0 && in_array($row['id'], $existingIds, true)) {
                    $sets = array();
                    foreach ($columns as $column) {
                        $sets[] = $db->quoteName($column) . ' = ' . (
                            in_array($column, array('title', 'badge_label', 'badge_background', 'badge_text'), true)
                                ? $db->quote($row[$column])
                                : (int) $row[$column]
                        );
                    }
                    $query = $db->getQuery(true)
                        ->update($db->quoteName('#__jem_age_levels'))
                        ->set($sets)
                        ->where($db->quoteName('id') . ' = ' . $row['id']);
                    $db->setQuery($query)->execute();
                    $savedIds[] = $row['id'];
                    continue;
                }

                $query = $db->getQuery(true)
                    ->insert($db->quoteName('#__jem_age_levels'))
                    ->columns(array_map(array($db, 'quoteName'), $columns))
                    ->values(implode(',', array(
                        $db->quote($row['title']),
                        $row['min_age'],
                        $row['max_age'],
                        $db->quote($row['badge_label']),
                        $db->quote($row['badge_background']),
                        $db->quote($row['badge_text']),
                        $row['published'],
                        $row['ordering'],
                    )));
                $db->setQuery($query)->execute();
                $savedIds[] = (int) $db->insertid();
            }

            foreach (array_diff($existingIds, $savedIds) as $id) {
                $query = $db->getQuery(true)
                    ->select('COUNT(*)')
                    ->from($db->quoteName('#__jem_events'))
                    ->where($db->quoteName('age_level_id') . ' = ' . (int) $id);
                $venueQuery = $db->getQuery(true)
                    ->select('COUNT(*)')
                    ->from($db->quoteName('#__jem_venues'))
                    ->where($db->quoteName('age_level_id') . ' = ' . (int) $id);
                $db->setQuery($query);
                $used = (int) $db->loadResult();
                $db->setQuery($venueQuery);
                $used += (int) $db->loadResult();

                $query = $db->getQuery(true);
                if ($used > 0) {
                    $query->update($db->quoteName('#__jem_age_levels'))
                        ->set($db->quoteName('published') . ' = 0')
                        ->where($db->quoteName('id') . ' = ' . (int) $id);
                } else {
                    $query->delete($db->quoteName('#__jem_age_levels'))
                        ->where($db->quoteName('id') . ' = ' . (int) $id);
                }
                $db->setQuery($query)->execute();
            }

            $db->transactionCommit();
        } catch (Throwable $error) {
            $db->transactionRollback();
            $this->setError($error->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Persist the compact Countries settings payload.
     *
     * @param   DatabaseDriver  $db       Database driver.
     * @param   string          $payload  JSON payload posted by the settings form.
     *
     * @return bool
     */
    protected function storeCountrySelection(DatabaseDriver $db, string $payload): bool
    {
        $selection = json_decode($payload, true);

        if (!is_array($selection)) {
            $this->setError(Text::_('COM_JEM_COUNTRIES_INVALID_SELECTION'));

            return false;
        }

        $all = !empty($selection['all']);
        $continents = $this->normaliseCountryCodes((array) ($selection['continents'] ?? array()), 2);
        $include = $this->normaliseCountryCodes((array) ($selection['include'] ?? array()), 2);

        if ($all) {
            $query = $db->getQuery(true)
                ->update($db->quoteName('#__jem_countries'))
                ->set($db->quoteName('published') . ' = 1');

            $db->setQuery($query)->execute();

            return true;
        }

        $query = $db->getQuery(true)
            ->update($db->quoteName('#__jem_countries'))
            ->set($db->quoteName('published') . ' = 0');

        $db->setQuery($query)->execute();

        $where = array();

        if ($continents) {
            $where[] = $db->quoteName('continent') . ' IN (' . implode(',', array_map(array($db, 'quote'), $continents)) . ')';
        }

        if ($include) {
            $where[] = $db->quoteName('iso2') . ' IN (' . implode(',', array_map(array($db, 'quote'), $include)) . ')';
        }

        if (!$where) {
            return true;
        }

        $query = $db->getQuery(true)
            ->update($db->quoteName('#__jem_countries'))
            ->set($db->quoteName('published') . ' = 1')
            ->where('(' . implode(' OR ', $where) . ')');

        $db->setQuery($query)->execute();

        return true;
    }

    /**
     * Normalise country or continent codes.
     *
     * @param   array  $codes   Raw codes.
     * @param   int    $length  Maximum code length.
     *
     * @return array
     */
    protected function normaliseCountryCodes(array $codes, int $length): array
    {
        $normalised = array();

        foreach ($codes as $code) {
            $code = strtoupper(substr(preg_replace('/[^A-Z]/i', '', (string) $code), 0, $length));

            if ($code !== '') {
                $normalised[] = $code;
            }
        }

        return array_values(array_unique($normalised));
    }

    /**
     * Add the published column on beta upgrade paths that have not run the SQL update yet.
     *
     * @param DatabaseDriver $db
     *
     * @return void
     */
    protected function ensureCountriesPublishedColumn(DatabaseDriver $db)
    {
        $columns = $db->getTableColumns('#__jem_countries');

        if (isset($columns['published'])) {
            return;
        }

        $db->setQuery('ALTER TABLE ' . $db->quoteName('#__jem_countries') . ' ADD COLUMN ' . $db->quoteName('published') . " tinyint(1) NOT NULL DEFAULT '1' AFTER " . $db->quoteName('name'))->execute();
        $db->setQuery('ALTER TABLE ' . $db->quoteName('#__jem_countries') . ' ADD KEY ' . $db->quoteName('idx_continent') . ' (' . $db->quoteName('continent') . ')')->execute();
        $db->setQuery('ALTER TABLE ' . $db->quoteName('#__jem_countries') . ' ADD KEY ' . $db->quoteName('idx_published') . ' (' . $db->quoteName('published') . ')')->execute();
    }

    /**
     * Method to auto-populate the model state.
     *
     * @Note Calling getState in this method will result in recursion.
     *
     * @since 1.6
     */
    protected function populateState()
    {
        $app = Factory::getApplication();

        // Load the parameters.
        $params = ComponentHelper::getParams('com_jem');
        $this->setState('params', $params);
    }

    /**
     * Return config information
     */
    public function getConfigInfo()
    {
        $config = new stdClass();

        // Get PHP version
        $phpversion = phpversion();
        $config->vs_php = $phpversion;

        // Magic quotes have been discontinued since PHP 5.4, so simply leave it blank
        $config->vs_php_magicquotes = '';

        // Get GD version
        $gd_version = '?';
        if (function_exists('gd_info')) {
            $gd_info = gd_info();
            if (array_key_exists('GD Version', $gd_info)) {
                $gd_version = $gd_info['GD Version'];
            }
        }
        $config->vs_gd = $gd_version;

        // Get info about all JEM parts
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select(['name', 'element', 'type', 'enabled', 'manifest_cache'])
            ->from('#__extensions')
            ->where('(name LIKE "%jem%" OR element = ' . $db->quote('files_acym_jem') . ')');
        $db->setQuery($query);
        $extensions = $db->loadObjectList();

        $known_extensions = array('pkg_jem', 'com_jem', 'mod_jem', 'mod_jem_cal',
                                  'mod_jem_banner', 'mod_jem_jubilee', 'mod_jem_teaser', 'mod_jem_wide', 'mod_jem_map', 'mod_jem_types',
                                  'plg_content_jemlistevents', 'plg_content_jemembed',
                                  'plg_finder_jem',
                                  'plg_quickicon_jem', 'Quick Icon - JEM',
                                  'plg_jem_comments', 'plg_jem_mailer', 'plg_jem_demo',
                                  'AcyMailing Tag : insert events from JEM 2.1+',
                                  'files_acym_jem');

        foreach ($extensions as $extension) {
            $name = $extension->element === 'files_acym_jem'
                ? 'files_acym_jem'
                : $extension->name;

            if (in_array($name, $known_extensions, true)) {
                $manifest = json_decode($extension->manifest_cache, true);
                $extension->version      = (!empty($manifest) && array_key_exists('version',      $manifest)) ? $manifest['version']      : '?';
                $extension->creationDate = (!empty($manifest) && array_key_exists('creationDate', $manifest)) ? $manifest['creationDate'] : '?';
                $extension->author       = (!empty($manifest) && array_key_exists('author',       $manifest)) ? $manifest['author']       : '?';
                $config->$name = clone $extension;
            }
        }

        $config->libraries = $this->getLibraryInfo();

        return $config;
    }

    /**
     * Return third-party library and font information included or used by JEM.
     *
     * @return array
     */
    protected function getLibraryInfo()
    {
        return array(
            array(
                'name'    => 'Joomla CMS API',
                'version' => defined('JVERSION') ? JVERSION : '?',
                'license' => 'GPL-2.0-or-later',
                'scope'   => 'runtime',
                'path'    => 'Joomla CMS',
            ),
            array(
                'name'    => 'TCPDF',
                'version' => $this->readFirstLine(JPATH_SITE . '/components/com_jem/classes/tcpdf/VERSION', '6.10.0'),
                'license' => 'LGPL-3.0-or-later',
                'scope'   => 'bundled',
                'path'    => 'site/classes/tcpdf',
            ),
            array(
                'name'    => 'TCPDF core font definitions',
                'version' => $this->readFirstLine(JPATH_SITE . '/components/com_jem/classes/tcpdf/VERSION', '6.10.0'),
                'license' => 'LGPL-3.0-or-later',
                'scope'   => 'bundled',
                'path'    => 'site/classes/tcpdf/fonts',
                'notes'   => 'Courier, Helvetica, Times, Symbol, ZapfDingbats',
            ),
            array(
                'name'    => 'DejaVu Sans TCPDF fonts',
                'version' => 'bundled TCPDF font files',
                'license' => 'Bitstream Vera / DejaVu Fonts license; public domain additions',
                'scope'   => 'bundled',
                'path'    => 'site/classes/tcpdf/fonts/dejavusans*',
                'notes'   => 'Regular and bold Unicode font files for PDF output',
            ),
            array(
                'name'    => 'iCalcreator',
                'version' => $this->detectIcalcreatorVersion(),
                'license' => 'LGPL-3.0-or-later',
                'scope'   => 'bundled',
                'path'    => 'site/classes/icalcreator',
            ),
            array(
                'name'    => 'Zebra_Image',
                'version' => '3.0.0',
                'license' => 'LGPL-3.0',
                'scope'   => 'bundled',
                'path'    => 'site/classes/Zebra_Image.php',
            ),
            array(
                'name'    => 'Leaflet',
                'version' => '1.9.4+v1.d15112c',
                'license' => 'BSD-2-Clause',
                'scope'   => 'bundled',
                'path'    => 'media/js/leaflet.js; media/css/leaflet.css',
            ),
            array(
                'name'    => 'Leaflet.fullscreen',
                'version' => '?',
                'license' => 'MIT',
                'scope'   => 'bundled',
                'path'    => 'media/js/leaflet-fullscreen.js; media/css/leaflet-fullscreen.css',
            ),
            array(
                'name'    => 'Leaflet.heat / simpleheat',
                'version' => '?',
                'license' => 'BSD-2-Clause',
                'scope'   => 'bundled',
                'path'    => 'media/js/leaflet-heat.js',
            ),
            array(
                'name'    => 'Lightbox2',
                'version' => '2.11.4',
                'license' => 'MIT',
                'scope'   => 'bundled',
                'path'    => 'media/js/lightbox.min.js; media/css/lightbox.min.css',
            ),
            array(
                'name'    => 'jQuery Geocomplete',
                'version' => '1.7.0',
                'license' => 'MIT',
                'scope'   => 'bundled',
                'path'    => 'media/js/jquery.geocomplete.js',
            ),
            array(
                'name'    => 'Google Maps InfoBox',
                'version' => '1.1.13',
                'license' => 'Apache-2.0',
                'scope'   => 'bundled',
                'path'    => 'media/js/infobox.js',
            ),
            array(
                'name'    => 'Font Awesome Free',
                'version' => '6.7.2',
                'license' => 'Icons: CC BY 4.0; Fonts: SIL OFL 1.1; Code: MIT',
                'scope'   => 'bundled',
                'path'    => 'media/vendor/fontawesome-free',
            ),
        );
    }

    /**
     * Read the first line of a small text file.
     *
     * @param string $path
     * @param string $fallback
     *
     * @return string
     */
    protected function readFirstLine($path, $fallback = '?')
    {
        if (!is_file($path) || !is_readable($path)) {
            return $fallback;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        return !empty($lines[0]) ? trim($lines[0]) : $fallback;
    }

    /**
     * Detect the bundled iCalcreator version from its autoload/constants file.
     *
     * @return string
     */
    protected function detectIcalcreatorVersion()
    {
        $paths = array(
            JPATH_SITE . '/components/com_jem/classes/icalcreator/autoload.php',
            JPATH_SITE . '/components/com_jem/classes/icalcreator/IcalBase.php',
        );

        foreach ($paths as $path) {
            if (!is_file($path) || !is_readable($path)) {
                continue;
            }

            $contents = file_get_contents($path);

            if (preg_match("/ICALCREATOR_VERSION'\\s*,\\s*'iCalcreator\\s+([^']+)'/", $contents, $matches)) {
                return $matches[1];
            }
        }

        return '2.41.92';
    }
}
