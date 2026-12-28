<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Filter\OutputFilter;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Table\Table;

require_once JPATH_SITE . '/components/com_jem/classes/specialdaydate.class.php';

class jem_special_days extends Table
{
    public $id = null;
    public $title = '';
    public $alias = '';
    public $day_type_id = 0;
    public $day_type = '';
    public $start_date = null;
    public $end_date = null;
    public $weekdays = '';
    public $country = '';
    public $region = '';
    public $city = '';
    public $description = null;
    public $article_id = 0;
    public $url = '';
    public $show_dates = 1;
    public $published = 1;
    public $access = 1;
    public $ordering = 0;
    public $created = null;
    public $created_by = 0;
    public $modified = null;
    public $modified_by = 0;
    public $checked_out = null;
    public $checked_out_time = null;

    public function __construct(&$db)
    {
        parent::__construct('#__jem_special_days', 'id', $db);
    }

    public function bind($array, $ignore = '')
    {
        if (isset($array['link'])) {
            $link = $this->normaliseLink((string) $array['link']);
            if ($link === null) {
                $this->setError(Text::_('COM_JEM_SPECIAL_DAY_ERROR_INVALID_LINK'));
                return false;
            }

            $array['article_id'] = $link['article_id'];
            $array['url'] = $link['url'];
            unset($array['link']);
        }

        if (isset($array['weekdays'])) {
            $array['weekdays'] = $this->normaliseWeekdays($array['weekdays']);
        }

        if (isset($array['country']) && is_array($array['country'])) {
            $array['country'] = implode(',', array_values(array_unique(array_filter(array_map(static function ($country) {
                return strtoupper(substr(preg_replace('/[^A-Z]/i', '', (string) $country), 0, 2));
            }, $array['country'])))));
        }

        return parent::bind($array, $ignore);
    }

    public function check()
    {
        $this->title = trim((string) $this->title);

        if ($this->title === '') {
            $this->setError(Text::_('COM_JEM_SPECIAL_DAY_ERROR_TITLE_REQUIRED'));
            return false;
        }

        $this->alias = trim((string) $this->alias);

        if ($this->alias === '') {
            $this->alias = OutputFilter::stringURLSafe($this->title);
        }

        $this->day_type_id = (int) $this->day_type_id;
        $this->day_type = trim((string) $this->day_type);

        if ($this->day_type_id > 0 && $this->day_type === '') {
            $this->day_type = $this->getDayTypeName($this->day_type_id);
        }

        if ($this->day_type_id <= 0 && $this->day_type !== '') {
            $this->day_type_id = $this->getDayTypeId($this->day_type);
        }

        if ($this->day_type === '') {
            $this->setError(Text::_('COM_JEM_SPECIAL_DAY_ERROR_TYPE_REQUIRED'));
            return false;
        }

        $this->weekdays = $this->normaliseWeekdays($this->weekdays);

        $dates = array();
        $dateFields = array(
            'start_date' => 'COM_JEM_SPECIAL_DAY_FIELD_START_DATE',
            'end_date' => 'COM_JEM_SPECIAL_DAY_FIELD_END_DATE',
        );
        foreach ($dateFields as $field => $label) {
            $dates[$field] = $this->normaliseDate($this->$field);
            if ($dates[$field] === null) {
                $this->setError(Text::sprintf('COM_JEM_EVENT_ERROR_INVALID_DATE', Text::_($label)));
                return false;
            }
        }

        $this->start_date = $dates['start_date'];
        $this->end_date = $dates['end_date'];

        if ($this->start_date !== null && $this->end_date !== null && $this->end_date < $this->start_date) {
            $tmp = $this->start_date;
            $this->start_date = $this->end_date;
            $this->end_date = $tmp;
        }

        $this->published = (int) $this->published;
        if (!in_array($this->published, array(-2, 0, 1, 2), true)) {
            $this->published = 0;
        }
        $this->article_id = max(0, (int) $this->article_id);
        $this->url = trim((string) $this->url);
        if ($this->url !== '' && !$this->isAllowedLink($this->url)) {
            $this->setError(Text::_('COM_JEM_SPECIAL_DAY_ERROR_INVALID_LINK'));
            return false;
        }
        $this->show_dates = (int) $this->show_dates === 0 ? 0 : 1;
        $this->access = max(1, (int) $this->access);
        $this->ordering = (int) $this->ordering;
        $this->created_by = (int) $this->created_by;
        $this->modified_by = (int) $this->modified_by;
        $this->country = implode(',', array_values(array_unique(array_filter(array_map(static function ($country) {
            return strtoupper(substr(preg_replace('/[^A-Z]/i', '', trim($country)), 0, 2));
        }, explode(',', (string) $this->country))))));

        if (empty($this->created)) {
            $this->created = Factory::getDate()->toSql();
        }

        if (empty($this->created_by)) {
            $user = Factory::getApplication()->getIdentity();
            $this->created_by = (int) ($user->id ?? 0);
        }

        return true;
    }

    private function getDayTypeName($typeId)
    {
        $db = $this->getDbo();
        $query = $db->getQuery(true)
            ->select($db->quoteName('name'))
            ->from($db->quoteName('#__jem_types'))
            ->where($db->quoteName('id') . ' = ' . (int) $typeId)
            ->where($db->quoteName('entity') . ' = 4');

        try {
            $db->setQuery($query);
            return trim((string) $db->loadResult());
        } catch (RuntimeException $e) {
            return '';
        }
    }

    private function getDayTypeId($name)
    {
        $name = trim((string) $name);

        if ($name === '') {
            return 0;
        }

        $db = $this->getDbo();
        $query = $db->getQuery(true)
            ->select($db->quoteName('id'))
            ->from($db->quoteName('#__jem_types'))
            ->where($db->quoteName('entity') . ' = 4')
            ->where($db->quoteName('name') . ' = ' . $db->quote($name));

        try {
            $db->setQuery($query);
            return (int) $db->loadResult();
        } catch (RuntimeException $e) {
            return 0;
        }
    }

    private function normaliseDate($date)
    {
        return JemSpecialDayDate::normalise($date);
    }

    private function normaliseWeekdays($weekdays)
    {
        $values = is_array($weekdays) ? $weekdays : explode(',', (string) $weekdays);
        $normalised = array();

        foreach ($values as $weekday) {
            $weekday = trim((string) $weekday);

            if ($weekday === '' || !ctype_digit($weekday)) {
                continue;
            }

            $weekday = (int) $weekday;

            if ($weekday > 6 || in_array($weekday, $normalised, true)) {
                continue;
            }

            $normalised[] = $weekday;
        }

        return implode(',', $normalised);
    }

    private function normaliseLink($link)
    {
        $link = trim(html_entity_decode((string) $link, ENT_QUOTES, 'UTF-8'));

        if ($link === '') {
            return array('article_id' => 0, 'url' => '');
        }

        if (ctype_digit($link)) {
            return array('article_id' => (int) $link, 'url' => '');
        }

        $parts = parse_url($link);
        $query = array();

        if (!empty($parts['query'])) {
            parse_str($parts['query'], $query);
        } elseif (strpos($link, 'index.php?') === 0) {
            parse_str(substr($link, strlen('index.php?')), $query);
        }

        if (($query['option'] ?? '') === 'com_content' && ($query['view'] ?? '') === 'article' && !empty($query['id'])) {
            return array('article_id' => max(0, (int) $query['id']), 'url' => '');
        }

        if ($this->isAllowedLink($link)) {
            return array('article_id' => 0, 'url' => $link);
        }

        return null;
    }

    private function isAllowedLink($link)
    {
        $link = trim((string) $link);

        if ($link === '') {
            return false;
        }

        if (filter_var(JemHelper::encodeWebUrl($link), FILTER_VALIDATE_URL)) {
            return true;
        }

        if (strpos($link, 'index.php?') === 0) {
            return true;
        }

        return strpos($link, '/') === 0 && strpos($link, '//') !== 0;
    }
}
