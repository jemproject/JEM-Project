<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

// no direct access
defined('_JEXEC') or die;

use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Log\Log;
use Joomla\Utilities\ArrayHelper;

/**
 * HTMLHelper Class
 */
// abstract class HTMLHelperJemHtml
class JemHtml
{
    /**
     * Return a translated notification state without changing its stored code.
     *
     * @param string $state Stored notification state.
     * @return string Plain label, or the original unknown state; callers escape output.
     */
    public static function getNotificationStateText(string $state): string
    {
        $keys = array(
            'scheduled' => 'COM_JEM_NOTIFICATION_STATE_SCHEDULED',
            'queued' => 'COM_JEM_NOTIFICATION_STATE_QUEUED',
            'processing' => 'COM_JEM_NOTIFICATION_STATE_PROCESSING',
            'sent' => 'COM_JEM_NOTIFICATION_STATE_SENT',
            'failed' => 'COM_JEM_NOTIFICATION_STATE_FAILED',
            'cancelled' => 'COM_JEM_NOTIFICATION_STATE_CANCELLED',
        );

        return isset($keys[$state]) ? Text::_($keys[$state]) : $state;
    }

    /**
     *
     * @param int $i
     * @param int $value state value
     */
    static public function featured($i, $value = 0, $canChange = true)
    {
        // Array of image, iconfont, task, title, action
        $states = array(
                0 => array(
                        'disabled.webp',
                        // 'fa-star-o', //'fa-circle-o',
                        'fas fa-star', //'fa-circle-o',
                        'events.featured',
                        'COM_JEM_EVENTS_UNFEATURED',
                        'COM_JEM_EVENTS_TOGGLE_TO_FEATURE'
                ),
                1 => array(
                        'featured.webp',
                        'fa-star', //'fa-circle',
                        'events.unfeatured',
                        'COM_JEM_EVENTS_FEATURED',
                        'COM_JEM_EVENTS_TOGGLE_TO_UNFEATURE'
                )
        );
        $state = ArrayHelper::getValue($states, (int)$value, $states[1]);
        $no_iconfont = (bool)Factory::getApplication()->isClient('administrator'); // requires font and css loaded which isn't yet on backend
        $html = HTMLHelper::_('jemhtml.icon', 'com_jem/'.$state[0], 'fa fa-fw fa-lg '.$state[1].' jem-featured-'.$state[1], $state[3], null, $no_iconfont);
        if ($canChange) {
            $html = '<a href="#" onclick="return Joomla.listItemTask(\'cb' . $i . '\',\'' . $state[2] . '\')" title="' . Text::_($state[4]) . '">' . $html . '</a>';
        }

        return $html;
    }

    /**
     *
     * @param int $i
     * @param int $value state value
     * @deprecated since version 2.1.7
     */
    static public function toggleStatus($i, $value = 0, $canChange = true)

    {
        if (class_exists('JemHelper')) {
            JemHelper::addLogEntry('Use of this function is deprecated. Use JemHekper::toggleAttendanceStatus() instead.', __METHOD__, Log::WARNING);
        }

        // Array of image, iconfont, task, title, action
        $states = array(
                0 => array(
                        'tick.webp',
                        'fa-check-circle',
                        'attendees.OnWaitinglist',
                        'COM_JEM_ATTENDING',
                        'COM_JEM_ATTENDING'
                ),
                1 => array(
                        'publish_y.webp',
                        'fa-hourglass-half', //'fa-exclamation-circle',
                        'attendees.OffWaitinglist',
                        'COM_JEM_ON_WAITINGLIST',
                        'COM_JEM_ON_WAITINGLIST'
                )
        );
        $state = ArrayHelper::getValue($states, (int)$value, $states[1]);
        $no_iconfont = (bool)Factory::getApplication()->isClient('administrator'); // requires font and css loaded which isn't yet on backend
        $html = HTMLHelper::_('jemhtml.icon', 'com_jem/'.$state[0], 'fa fa-fw fa-lg '.$state[1].' jem-attendance-status-'.$state[1], $state[3], null, $no_iconfont);
        if ($canChange) {
            $html = '<a href="#" onclick="return Joomla.listItemTask(\'cb' . $i . '\',\'' . $state[2] . '\')" title="' . Text::_($state[4]) . '">' . $html . '</a>';
        }

        return $html;
    }

    /**
     * Returns text of attendance status, maybe incl. hint to toggle this status.
     *
     * @param int  $i registration record id
     * @param int  $value status value
     * @param bool $canChange current user is allowed to modify the status
     * @param bool $print if true show icon AND text for printing
     * @return string The html snippet.
     */
    static public function getAttendanceStatusText($i, $value = 0, $canChange = true, $print = false)

    {
        // Array of image, iconfont, task, alt-text, alt-text edit, tooltip
        $states = array(
                -99 => array( // fallback on wrong status value
                        'disabled.webp',
                        'fa-circle-o',
                        '',
                        'COM_JEM_STATUS_UNKNOWN',
                        'COM_JEM_STATUS_UNKNOWN',
                        'COM_JEM_ATTENDEES_STATUS_UNKNOWN'
                ),
                -1 => array( // not attending, no toggle
                        'publish_r.webp',
                        'fa-times-circle',
                        '',
                        'COM_JEM_NOT_ATTENDING',
                        'COM_JEM_NOT_ATTENDING',
                        'COM_JEM_ATTENDEES_NOT_ATTENDING'
                ),
                0 => array( // invited, no toggle
                        'invited.webp',
                        'fa-question-circle',
                        '',
                        'COM_JEM_INVITED',
                        'COM_JEM_INVITED',
                        'COM_JEM_ATTENDEES_INVITED'
                ),
                1 => array( // attending, toggle: waiting list
                        'tick.webp',
                        'fa-check-circle',
                        'attendees.OnWaitinglist',
                        'COM_JEM_ATTENDING',
                        'COM_JEM_ATTENDING_MOVE_TO_WAITINGLIST',
                        'COM_JEM_ATTENDEES_ATTENDING'
                ),
                2 => array( // on waiting list, toggle: list of attendees
                        'publish_y.webp',
                        'fa-hourglass-half', //'fa-exclamation-circle',
                        'attendees.OffWaitinglist',
                        'COM_JEM_ON_WAITINGLIST',
                        'COM_JEM_ON_WAITINGLIST_MOVE_TO_ATTENDING',
                        'COM_JEM_ATTENDEES_ON_WAITINGLIST'
                )
        );

        $state = ArrayHelper::getValue($states, (int)$value, $states[-99]);

        if ($print) {
            $result = Text::_($state[5]);
        } else {
            $result = Text::_($state[$canChange ? 4 : 3]);
        }

        return $result;
    }

    /**
     * Creates html code to show attendance status, maybe incl. link to toggle this status.
     *
     * @param int  $i registration record id
     * @param int  $value status value
     * @param bool $canChange current user is allowed to modify the status
     * @param bool $print if true show icon AND text for printing
     * @return string The html snippet.
     */
    static public function toggleAttendanceStatus($i, $value = 0, $canChange = true, $print = false)

    {
        // Array of image, iconfont, task, alt-text, alt-text edit, tooltip
        $states = array(
                -99 => array( // fallback on wrong status value
                        'disabled.webp',
                        'fa-circle',
                        '',
                        'COM_JEM_STATUS_UNKNOWN',
                        'COM_JEM_STATUS_UNKNOWN',
                        'COM_JEM_ATTENDEES_STATUS_UNKNOWN'
                ),
                -1 => array( // not attending, no toggle
                        'publish_r.webp',
                        'fa-times-circle',
                        '',
                        'COM_JEM_NOT_ATTENDING',
                        'COM_JEM_NOT_ATTENDING',
                        'COM_JEM_ATTENDEES_NOT_ATTENDING'
                ),
                0 => array( // invited, no toggle
                        'invited.webp',
                        'fa-question-circle',
                        '',
                        'COM_JEM_INVITED',
                        'COM_JEM_INVITED',
                        'COM_JEM_ATTENDEES_INVITED'
                ),
                1 => array( // attending, toggle: waiting list
                        'tick.webp',
                        'fa-check-circle',
                        'attendees.OnWaitinglist',
                        'COM_JEM_ATTENDING',
                        'COM_JEM_ATTENDING_MOVE_TO_WAITINGLIST',
                        'COM_JEM_ATTENDEES_ATTENDING'
                ),
                2 => array( // on waiting list, toggle: list of attendees
                        'publish_y.webp',
                        'fa-hourglass-half', //fa-exclamation-circle',
                        'attendees.OffWaitinglist',
                        'COM_JEM_ON_WAITINGLIST',
                        'COM_JEM_ON_WAITINGLIST_MOVE_TO_ATTENDING',
                        'COM_JEM_ATTENDEES_ON_WAITINGLIST'
                )
        );

        $backend = (bool)Factory::getApplication()->isClient('administrator');
        $state = ArrayHelper::getValue($states, (int)$value, $states[-99]);
        HTMLHelper::_('bootstrap.tooltip');
        $statusText = preg_replace('~\s*<br\s*/?>\s*~i', ' ', Text::_($state[$canChange ? 4 : 3]));
        $attr = 'class="hasTooltip" data-bs-toggle="tooltip" title="'
            . htmlspecialchars(Text::_('COM_JEM_STATUS') . ': ' . strip_tags($statusText), ENT_QUOTES, 'UTF-8') . '"';

        if ($print) {
            $html = jemhtml::icon('com_jem/'.$state[0], 'fa fa-fw fa-lg '.$state[1].' jem-attendance-status-'.$state[1], $state[3], 'class="icon-inline-left"', $backend);
            $html .= Text::_($state[5]);
        } elseif ($canChange && !empty($state[2])) {
            $html = jemhtml::icon('com_jem/'.$state[0], 'fa fa-fw fa-lg '.$state[1].' jem-attendance-status-'.$state[1], $state[3], null, $backend);
            $confirm = addslashes(Text::_('COM_JEM_WAITINGLIST_PROMOTION_CONFIRM_SINGLE'));
            $forceConfirm = addslashes(Text::_('COM_JEM_WAITINGLIST_FORCE_PROMOTION_CONFIRM'));
            if ($backend) {
                $confirmation = (int) $value === 2
                    ? 'if (!window.confirm(\'' . $confirm . '\')) return false; '
                        . 'var force = document.querySelector(\'#adminForm input[name="waitinglist_force"]:checked\'); '
                        . 'if (force && !window.confirm(\'' . $forceConfirm . '\')) return false; '
                    : '';
                $attr .= ' onclick="' . $confirmation . 'return Joomla.listItemTask(\'cb' . $i . '\',\'' . $state[2] . '\')"';
                $url = '#';
                $html = HTMLHelper::_('link', $url, $html, $attr);
            } else {
                $confirmation = '';

                if ((int) $value === 2) {
                    $confirmation = 'if (!window.confirm(\'' . htmlspecialchars($confirm, ENT_QUOTES, 'UTF-8') . '\')) return false; ';
                }

                $attr = str_replace('class="', 'class="btn btn-link p-0 ', $attr);
                $attr .= ' type="submit" onclick="' . $confirmation
                    . 'var form = document.getElementById(\'adminForm\'); '
                    . 'form.querySelector(\'input[name=task]\').value = \'attendees.attendeetoggle\'; '
                    . 'form.querySelector(\'input[name=attendee_id]\').value = \'' . (int) $i . '\'; return true;"';
                $html = '<button ' . $attr . '>' . $html . '</button>';
            }
        } else {
            $html = jemhtml::icon('com_jem/'.$state[0], 'fa fa-fw fa-lg '.$state[1].' jem-attendance-status-'.$state[1], $state[3], $attr, $backend);
        }
        // Tooltip initialisation for the .hasTooltip element above is already
        // handled by HTMLHelper::_('bootstrap.tooltip') (called earlier in this
        // method); no extra script needed, and jQuery is not guaranteed to be
        // loaded on Joomla 6 (#2299).
        return $html;
    }

    /**
     * Creates html code to show an icon, using image or icon font depending on configuration.
     * Call HTMLHelper::_('jemhtml.icon', $image, $icon, $alt, $attribs, $no_iconfont, $relative)
     *
     * @param string  $value status value
     * @param  string        $image        The relative or absolute URL to use for the `<img>` src attribute.
     * @param  string        $icon         The CSS class(es) to specify the icon in case icon font will be used.
     * @param  string        $alt          The alt text.
     * @param  array|string  $attribs      Attributes to be added to the `<img>` or `<span>` element
     * @param  boolean       $no_iconfont  Flag if configuration should be ignored and images should be used always (e.g. on backend).
     * @param  boolean       $relative     Flag if the path to the file is relative to the /media folder (and searches in template).
     * @return string                      The html snippet.
     */
    static public function icon($image, $icon, $alt, $attribs = null, $no_iconfont = false, $relative = true)
    {
        $useiconfont = !$no_iconfont && (JemHelper::config()->useiconfont == 1);

        if (!$useiconfont) {
            $html = HTMLHelper::_('image', $image, Text::_($alt), $attribs, $relative);
        } elseif (!empty($attribs)) {
            $html = '<span ' . trim((is_array($attribs) ? ArrayHelper::toString($attribs) : $attribs)) . '><i class="' . $icon . '"></i></span>';
        } else {
            $html = '<i class="'.$icon.'" aria-hidden="true"></i>';
        }

        return $html;
    }
}
