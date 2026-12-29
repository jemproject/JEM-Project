<?php
/**
 * @package    JEM
 * @subpackage JEM Mailer Plugin
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Log\Log;
use Joomla\CMS\HTML\HTMLHelper;

require_once(JPATH_SITE.'/components/com_jem/helpers/route.php');
require_once(JPATH_SITE.'/components/com_jem/helpers/helper.php');
require_once(JPATH_SITE.'/components/com_jem/factory.php');
require_once(JPATH_SITE.'/components/com_jem/classes/output.class.php');
require_once JPATH_SITE . '/components/com_jem/classes/mailtext.class.php';
require_once(JPATH_SITE.'/components/com_jem/classes/maillocation.class.php');


class plgJemMailer extends CMSPlugin
{
    private $_SiteName = '';
    private $_MailFrom = '';
    private $_FromName = '';
    private $_AdminDBList = '';
    private $_UseLoginName = false; // false: name true: username

    /**
     * Constructor
     *
     * @param   object &$subject  The object to observe
     * @param   array   $config    An array that holds the plugin configuration
     *
     */
    public function __construct(& $subject, $config)
    {
        parent::__construct($subject, $config);
        $this->loadLanguage();

        $app = Factory::getApplication();
        $jemsettings = JemHelper::globalattribs();

        $this->_SiteName     = $app->get('sitename');
        $this->_MailFrom     = $app->get('mailfrom');
        $this->_FromName     = $app->get('fromname');
        $this->_AdminDBList  = $this->Adminlist();
        $this->_UseLoginName = !$jemsettings->get('global_regname', 1); // regname == 1: name, 0: username (login name)
    }

    /**
     * This method handles any mailings triggered by an event registration action
     *
     * @access  public
     * @param   int  $register_id  Integer Registration record identifier
     * @return  boolean
     *
     */
    public function onEventUserRegistered($register_id, $registration = false, $userOnly = false)
    {
        ####################
        ## DEFINING ARRAY ##
        ####################

        $send_to = $userOnly
            ? array(
                'user'     => 1,
                'admin'    => 0,
                'creator'  => 0,
                'category' => 0,
                'group'    => 0,
            )
            : array(
                'user'     => $this->params->get('reg_mail_user', '1'),
                'admin'    => $this->params->get('reg_mail_admin', '1'),
                'creator'  => $this->params->get('reg_mail_creator', '0'),
                'category' => $this->params->get('reg_mail_category', '0'),
                'group'    => $this->params->get('reg_mail_group', '0'),
            );

        // skip if processing not needed
        if (!array_filter($send_to)) {
            return true;
        }

        $user     = JemFactory::getUser();
        $userid   = $user->get('id');
        $username = empty($this->_UseLoginName) ? $user->name : $user->username;

        // get data
        $db       = Factory::getContainer()->get('DatabaseDriver');
        $query    = $db->getQuery(true);

        $case_when  = ' CASE WHEN ';
        $case_when .= $query->charLength('a.alias');
        $case_when .= ' THEN ';
        $id = $query->castAs('CHAR', 'a.id');
        $case_when .= $query->concatenate(array($id, 'a.alias'), ':');
        $case_when .= ' ELSE ';
        $case_when .= $id.' END as slug';

        $query->select(array('a.id', 'a.title', 'a.alias', 'a.article_id', 'a.attribs', 'a.introtext', 'a.fulltext', 'a.dates', 'a.times', 'a.locid', 'a.published', 'a.publish_up', 'a.publish_down', 'a.event_status', 'a.created', 'a.modified', 'a.created_by',
            'a.online_meeting_url', 'a.online_meeting_label',
            'r.waiting', $case_when, 'r.uid', 'r.status', 'r.comment', 'r.places'));
        $query->select($query->concatenate(array('a.introtext', 'a.fulltext')).' AS text');
        $query->select(array('v.venue', 'v.city'));
        $query->from($db->quoteName('#__jem_register').' AS r');
        $query->join('INNER', '#__jem_events AS a ON r.event = a.id');
        $query->join('LEFT', '#__jem_venues AS v ON v.id = a.locid');
        $query->where(array('r.id = '.(int) $register_id));

        $db->setQuery($query);
        if (is_null($event = $db->loadObject())) {
            return false;
        }
        if ((int) $event->status === 0) {
            require_once JPATH_SITE . '/components/com_jem/classes/registrationaccesspolicy.class.php';
            if (JemRegistrationAccessPolicy::invitationEventMessage($event) !== '') {
                return false;
            }
            require_once JPATH_SITE . '/components/com_jem/classes/invitationaccess.class.php';
            if ((int) $event->uid > 0
                && (new JemInvitationAccess($db))->message((int) $event->id, (int) $event->uid) !== '') {
                return false;
            }
        }
        $this->_applyAssociatedArticleContent($event);
        $this->_formatEventMailDateTime($event);

        // check if currrent user handles on behalf of
        $attendeeid = $event->uid;
        if ($attendeeid != $userid) {
            $attendee = JemFactory::getUser($attendeeid);
            $attendeename = empty($this->_UseLoginName) ? $attendee->name : $attendee->username;
        } else {
            $attendee = $user;
            $attendeename = $username;
        }

        //create link to event
        $link = $this->_appendOnlineMeetingInfo(JEMHelperRoute::getAbsoluteSiteRoute(JEMHelperRoute::getEventRoute($event->slug)), $event);

        // Strip tags/scripts, etc. from description
        $text_description = JemMailText::fromHtml($event->text);
        $comment = (string) ($event->comment ?? '');
        $hasComment = $comment !== '';

        $recipients = $this->_getRecipients($send_to, array('user'), $event->id, $event->created_by, $attendeeid);

        $waiting = $event->waiting ? '_WAITING' : '';

        // A selected-user resend cannot succeed without a valid recipient.
        if ($userOnly && !$this->_normaliseEmailList((array) ($recipients['user'] ?? array()))) {
            return false;
        }

        $deliveryResult = true;

        #####################
        ## SENDMAIL - USER ##
        #####################

        if (!empty($recipients['user'])) {
            $data = new stdClass();
            $bodyUsesActor = $attendeeid != $userid;
            switch ((int) $event->status) {
                case -1: // not attanding
                    $txt_subject = 'PLG_JEM_MAILER_USER_REG_NOT_ATTEND_SUBJECT';
                    if ($attendeeid != $userid) {
                        $txt_body = 'PLG_JEM_MAILER_USER_REG_ONBEHALF_NOT_ATTEND_BODY_' . ($hasComment ? 'B' : 'A');
                    } else {
                        $txt_body = 'PLG_JEM_MAILER_USER_REG_NOT_ATTEND_BODY_' . ($hasComment ? 'A' : '9');
                    }
                    break;
                case  1: // attending
                    $txt_subject = 'PLG_JEM_MAILER_USER_REG'.$waiting.'_SUBJECT';
                    if ($attendeeid != $userid) {
                        $txt_body = 'PLG_JEM_MAILER_USER_REG_ONBEHALF'.$waiting.'_BODY_' . ($hasComment ? 'B' : 'A');
                    } else {
                        $txt_body = 'PLG_JEM_MAILER_USER_REG'.$waiting.'_BODY_' . ($hasComment ? 'A' : '9');
                    }
                    break;
                case  0: // invited, not answered yet
                    if ($attendeeid != $userid) {
                        $txt_subject = 'PLG_JEM_MAILER_USER_REG_INVITATION_SUBJECT';
                        $txt_body = 'PLG_JEM_MAILER_USER_REG_INVITATION_BODY_' . ($hasComment ? 'B' : 'A');
                    } else {
                        $txt_subject = 'PLG_JEM_MAILER_USER_REG_INVITATION_SUBJECT';
                        $txt_body = 'PLG_JEM_MAILER_USER_REG_SELF_INVITATION_BODY_' . ($hasComment ? 'A' : '9');
                    }
                    break;
                default: // defensive fallback for an unexpected stored status
                    $txt_subject = 'PLG_JEM_MAILER_USER_REG_UNKNOWN_SUBJECT';
                    $txt_body = 'PLG_JEM_MAILER_USER_REG_UNKNOWN_BODY_' . ($hasComment ? 'A' : '9');
                    $bodyUsesActor = false;
                    break;
            }
            $data->subject = Text::sprintf($txt_subject, $this->_SiteName);
            if ($bodyUsesActor) {
                if ($hasComment) {
                    $data->body = $this->_formatEventMailBody($txt_body, 6, $attendeename, $username, $comment, $event->title, $event->dates, $event->times, $event->venue, $event->city, ($event->status<0?$registration:$event->places), $text_description, $link, $this->_SiteName);
                } else {
                    $data->body = $this->_formatEventMailBody($txt_body, 5, $attendeename, $username, $event->title, $event->dates, $event->times, $event->venue, $event->city, ($event->status<0?$registration:$event->places), $text_description, $link, $this->_SiteName);
                }
            } else {
                if ($hasComment) {
                    $data->body = $this->_formatEventMailBody($txt_body, 5, $attendeename, $comment, $event->title, $event->dates, $event->times, $event->venue, $event->city, ($event->status<0?$registration:$event->places), $text_description, $link, $this->_SiteName);
                } else {
                    $data->body = $this->_formatEventMailBody($txt_body, 4, $attendeename, $event->title, $event->dates, $event->times, $event->venue, $event->city, ($event->status<0?$registration:$event->places), $text_description, $link, $this->_SiteName);
                }
            }
            $data->receivers = $recipients['user'];
            $deliveryResult = $this->_mailer($data) && $deliveryResult;
        }

        #############################
        ## SENDMAIL - ALL THE REST ##
        #############################

        if (!empty($recipients['all'])) {
            $data = new stdClass();
            $bodyUsesActor = $attendeeid != $userid;
            switch ((int) $event->status) {
                case -1: // not attanding
                    $txt_subject = 'PLG_JEM_MAILER_ADMIN_REG_NOT_ATTEND_SUBJECT';
                    if ($attendeeid != $userid) {
                        $txt_body = 'PLG_JEM_MAILER_ADMIN_REG_ONBEHALF_NOT_ATTEND_BODY_' . ($hasComment ? 'A' : '9');
                    } else {
                        $txt_body = 'PLG_JEM_MAILER_ADMIN_REG_NOT_ATTEND_BODY_' . ($hasComment ? '9' : '8');
                    }
                    break;
                case  1: // attending
                    $txt_subject = 'PLG_JEM_MAILER_ADMIN_REG'.$waiting.'_SUBJECT';
                    if ($attendeeid != $userid) {
                        $txt_body = 'PLG_JEM_MAILER_ADMIN_REG_ONBEHALF'.$waiting.'_BODY_' . ($hasComment ? 'A' : '9');
                    } else {
                        $txt_body = 'PLG_JEM_MAILER_ADMIN_REG'.$waiting.'_BODY_' . ($hasComment ? '9' : '8');
                    }
                    break;
                case  0: // invited, not answered yet
                    if ($attendeeid != $userid) {
                        $txt_subject = 'PLG_JEM_MAILER_ADMIN_REG_INVITATION_SUBJECT';
                        $txt_body = 'PLG_JEM_MAILER_ADMIN_REG_INVITATION_BODY_' . ($hasComment ? 'A' : '9');
                    } else {
                        $txt_subject = 'PLG_JEM_MAILER_ADMIN_REG_INVITATION_SUBJECT';
                        $txt_body = 'PLG_JEM_MAILER_ADMIN_REG_SELF_INVITATION_BODY_' . ($hasComment ? '9' : '8');
                    }
                    break;
                default: // defensive fallback for an unexpected stored status
                    $txt_subject = 'PLG_JEM_MAILER_ADMIN_REG_UNKNOWN_SUBJECT';
                    $txt_body = 'PLG_JEM_MAILER_ADMIN_REG_UNKNOWN_BODY_' . ($hasComment ? '9' : '8');
                    $bodyUsesActor = false;
                    break;
            }
            $data->subject = Text::sprintf($txt_subject, $this->_SiteName);
            if ($bodyUsesActor) {
                if ($hasComment) {
                    $data->body = $this->_formatEventMailBody($txt_body, 6, $attendeename, $username, $comment, $event->title, $event->dates, $event->times, $event->venue, $event->city, ($event->status<0?$registration:$event->places), $link, $this->_SiteName);
                } else {
                    $data->body = $this->_formatEventMailBody($txt_body, 5, $attendeename, $username, $event->title, $event->dates, $event->times, $event->venue, $event->city, ($event->status<0?$registration:$event->places), $link, $this->_SiteName);
                }
            } else {
                if ($hasComment) {
                    $data->body = $this->_formatEventMailBody($txt_body, 5, $attendeename, $comment, $event->title, $event->dates, $event->times, $event->venue, $event->city, ($event->status<0?$registration:$event->places), $link, $this->_SiteName);
                } else {
                    $data->body = $this->_formatEventMailBody($txt_body, 4, $attendeename, $event->title, $event->dates, $event->times, $event->venue, $event->city, ($event->status<0?$registration:$event->places), $link, $this->_SiteName);
                }
            }
            $data->recipients = $recipients['all'];
            $deliveryResult = $this->_mailer($data) && $deliveryResult;
        }

        return $deliveryResult;
    }

    /**
     * This method handles any mailings triggered by an attendees being bumped on/off waiting list
     *
     * @access public
     * @param  int  $register_id  Integer Registration record identifier
     * @param  bool $userOnly Notify only the selected reservation owner.
     * @return boolean
     *
     */
    public function onUserOnOffWaitinglist($register_id, $userOnly = false)
    {
        ####################
        ## DEFINING ARRAY ##
        ####################

        $send_to = $userOnly
            ? array('user' => 1, 'admin' => 0, 'creator' => 0, 'category' => 0, 'group' => 0)
            : array(
                'user'     => $this->params->get('reg_mail_user_onoff', '1'),
                'admin'    => $this->params->get('reg_mail_admin_onoff', '1'),
                'creator'  => $this->params->get('reg_mail_creator_onoff', '0'),
                'category' => $this->params->get('reg_mail_category_onoff', '0'),
                'group'    => $this->params->get('reg_mail_group_onoff', '0'),
            );

        // skip if processing not needed
        if (!array_filter($send_to)) {
            return true;
        }


        // get data
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true);

        $case_when  = ' CASE WHEN ';
        $case_when .= $query->charLength('a.alias');
        $case_when .= ' THEN ';
        $id = $query->castAs('CHAR', 'a.id');
        $case_when .= $query->concatenate(array($id, 'a.alias'), ':');
        $case_when .= ' ELSE ';
        $case_when .= $id.' END as slug';

        $query->select(array('a.id', 'a.title', 'a.alias', 'a.article_id', 'a.attribs', 'a.introtext', 'a.fulltext', 'a.dates', 'a.times', 'a.locid', 'a.published', 'a.created', 'a.modified', 'a.created_by',
            'a.online_meeting_url', 'a.online_meeting_label',
            'r.waiting', $case_when, 'r.uid', 'r.status', 'r.comment', 'r.places'));
        $query->select($query->concatenate(array('a.introtext', 'a.fulltext')).' AS text');
        $query->select(array('v.venue', 'v.city'));
        $query->from($db->quoteName('#__jem_register').' AS r');
        $query->join('INNER', '#__jem_events AS a ON r.event = a.id');
        $query->join('LEFT', '#__jem_venues AS v ON v.id = a.locid');
        $query->where(array('r.id = '.(int) $register_id));

        $db->setQuery($query);
        if (is_null($event = $db->loadObject())) {
            return false;
        }
        $this->_applyAssociatedArticleContent($event);
        $this->_formatEventMailDateTime($event);

        $attendee     = JemFactory::getUser($event->uid);
        $attendeename = empty($this->_UseLoginName) ? $attendee->name : $attendee->username;

        // create link to event
        $link = $this->_appendOnlineMeetingInfo(JEMHelperRoute::getAbsoluteSiteRoute(JEMHelperRoute::getEventRoute($event->slug)), $event);

        // Strip tags/scripts, etc. from description
        $text_description = JemMailText::fromHtml($event->text);

        $recipients = $this->_getRecipients($send_to, array('user'), $event->id, $event->created_by, $attendee->get('id'));

        // A selected-user resend cannot succeed without a valid recipient.
        if ($userOnly && !$this->_normaliseEmailList((array) ($recipients['user'] ?? array()))) {
            return false;
        }

        $deliveryResult = true;

        #####################
        ## SENDMAIL - USER ##
        #####################

        if (!empty($recipients['user'])) {
            $data            = new stdClass();
            $txt_subject     = $event->waiting ? 'PLG_JEM_MAILER_USER_REG_ON_WAITING_SUBJECT' : 'PLG_JEM_MAILER_USER_REG_ON_ATTENDING_SUBJECT';
            $data->subject   = Text::sprintf($txt_subject, $this->_SiteName);
            $txt_body        = $event->waiting ? 'PLG_JEM_MAILER_USER_REG_ON_WAITING_BODY_9' : 'PLG_JEM_MAILER_USER_REG_ON_ATTENDING_BODY_9';
            $data->body      = $this->_formatEventMailBody($txt_body, 4, $attendeename, $event->title, $event->dates, $event->times, $event->venue, $event->city, $event->places, $text_description, $link, $this->_SiteName);
            $data->receivers = $recipients['user'];
            $deliveryResult = $this->_mailer($data) && $deliveryResult;
        }

        #############################
        ## SENDMAIL - ALL THE REST ##
        #############################

        if (!empty($recipients['all'])) {
            $data             = new stdClass();
            $txt_subject      = $event->waiting ? 'PLG_JEM_MAILER_ADMIN_REG_ON_WAITING_SUBJECT' : 'PLG_JEM_MAILER_ADMIN_REG_ON_ATTENDING_SUBJECT';
            $data->subject    = Text::sprintf($txt_subject, $this->_SiteName);
            $txt_body         = $event->waiting ? 'PLG_JEM_MAILER_ADMIN_REG_ON_WAITING_BODY_8' : 'PLG_JEM_MAILER_ADMIN_REG_ON_ATTENDING_BODY_8';
            $data->body       = $this->_formatEventMailBody($txt_body, 4, $attendeename, $event->title, $event->dates, $event->times, $event->venue, $event->city, $event->places, $link, $this->_SiteName);
            $data->recipients = $recipients['all'];
            $deliveryResult = $this->_mailer($data) && $deliveryResult;
        }

        return $deliveryResult;
    }

    /**
     * This method handles any mailings triggered by an event unregister action
     *
     * @access public
     * @param  int     $event_id      Integer Event identifier
     * @param  object  $registration  Entry from register table deleted now (optional)
     * @param  int     $register_id   Integer Registration record identifier (optional)
     * @return boolean
     *
     */
    public function onEventUserUnregistered($event_id, $registration = false, $register_id = 0)
    {
        ####################
        ## DEFINING ARRAY ##
        ####################

        $send_to = array(
            'user'     => $this->params->get('unreg_mail_user', '1'),
            'admin'    => $this->params->get('unreg_mail_admin', '1'),
            'creator'  => $this->params->get('unreg_mail_creator', '0'),
            'category' => $this->params->get('unreg_mail_category', '0'),
            'group'    => $this->params->get('unreg_mail_group', '0'),
        );

        // skip if processing not needed
        if (!array_filter($send_to)) {
            return true;
        }


        $user     = JemFactory::getUser();
        $userid   = $user->get('id');
        $username = empty($this->_UseLoginName) ? $user->name : $user->username;

        // get data
        $db       = Factory::getContainer()->get('DatabaseDriver');
        $query      = $db->getQuery(true);

        $case_when  = ' CASE WHEN ';
        $case_when .= $query->charLength('a.alias');
        $case_when .= ' THEN ';
        $id = $query->castAs('CHAR', 'a.id');
        $case_when .= $query->concatenate(array($id, 'a.alias'), ':');
        $case_when .= ' ELSE ';
        $case_when .= $id.' END as slug';

        $query->select(array('a.id', 'a.title', 'a.alias', 'a.article_id', 'a.attribs', 'a.introtext', 'a.fulltext', 'a.dates', 'a.times', 'a.locid', 'a.published', 'a.created', 'a.modified', 'a.created_by', 'a.online_meeting_url', 'a.online_meeting_label', $case_when));
        $query->select($query->concatenate(array('a.introtext', 'a.fulltext')).' AS text');
        $query->select(array('v.venue', 'v.city'));
        if (empty($registration) && ((int)$register_id > 0)) {
            $query->select(array('r.uid', 'r.status', 'r.waiting', 'r.comment', 'r.places'));
            $query->from($db->quoteName('#__jem_register').' AS r');
            $query->join('INNER', '#__jem_events AS a ON r.event = a.id');
            $query->join('LEFT', '#__jem_venues AS v ON v.id = a.locid');
            $query->where(array('r.id = '.(int) $register_id));
        } else {
            $query->from($db->quoteName('#__jem_events').' AS a');
            $query->join('LEFT', '#__jem_venues AS v ON v.id = a.locid');
            $query->where(array('a.id = '.(int) $event_id));
        }

        $db->setQuery($query);
        if (is_null($event = $db->loadObject())) {
            return false;
        }
        $this->_applyAssociatedArticleContent($event);
        $this->_formatEventMailDateTime($event);

        if (empty($registration)) {
            $registration = $event;
        }

        if (!empty($registration->waiting)) {
            return true;
        }

        // check if currrent user handles on behalf of
        $attendeeid = (!empty($registration->uid) ? $registration->uid : $userid);
        if ($attendeeid != $userid) {
            $attendee = JemFactory::getUser($attendeeid);
            $attendeename = empty($this->_UseLoginName) ? $attendee->name : $attendee->username;
        } else {
            $attendee = $user;
            $attendeename = $username;
        }

        // create link to event
        $link = $this->_appendOnlineMeetingInfo(JEMHelperRoute::getAbsoluteSiteRoute(JEMHelperRoute::getEventRoute($event->slug)), $event);

        // Strip tags/scripts, etc. from description
        $text_description = JemMailText::fromHtml($event->text);
        $comment = (string) ($event->comment ?? '');
        $hasComment = $comment !== '';

        $recipients = $this->_getRecipients($send_to, array('user'), $event->id, $event->created_by, $attendeeid);

        #####################
        ## SENDMAIL - USER ##
        #####################

        if (!empty($recipients['user'])) {
            $data            = new stdClass();
            $data->subject   = Text::sprintf('PLG_JEM_MAILER_USER_UNREG_SUBJECT', $this->_SiteName);
            if ($attendeeid != $userid) {
                if ($hasComment) {
                    $data->body  = $this->_formatEventMailBody('PLG_JEM_MAILER_USER_UNREG_ONBEHALF_BODY_B', 6, $attendeename, $username, $comment, $event->title, $event->dates, $event->times, $event->venue, $event->city, $registration->places, $text_description, $link, $this->_SiteName);
                } else {
                    $data->body  = $this->_formatEventMailBody('PLG_JEM_MAILER_USER_UNREG_ONBEHALF_BODY_A', 5, $attendeename, $username, $event->title, $event->dates, $event->times, $event->venue, $event->city, $registration->places, $text_description, $link, $this->_SiteName);
                }
            } else {
                if ($hasComment) {
                    $data->body  = $this->_formatEventMailBody('PLG_JEM_MAILER_USER_UNREG_BODY_A', 5, $username, $comment, $event->title, $event->dates, $event->times, $event->venue, $event->city, $registration->places, $text_description, $link, $this->_SiteName);
                } else {
                    $data->body  = $this->_formatEventMailBody('PLG_JEM_MAILER_USER_UNREG_BODY_9', 4, $username, $event->title, $event->dates, $event->times, $event->venue, $event->city, $registration->places, $text_description, $link, $this->_SiteName);
                }
            }
            $data->receivers = $recipients['user'];
            $this->_mailer($data);
        }

        #############################
        ## SENDMAIL - ALL THE REST ##
        #############################

        if (!empty($recipients['all'])) {
            $data             = new stdClass();
            $data->subject    = Text::sprintf('PLG_JEM_MAILER_ADMIN_UNREG_SUBJECT', $this->_SiteName);
            if ($attendeeid != $userid) {
                if ($hasComment) {
                    $data->body   = $this->_formatEventMailBody('PLG_JEM_MAILER_ADMIN_UNREG_ONBEHALF_BODY_A', 6, $attendeename, $username, $comment, $event->title, $event->dates, $event->times, $event->venue, $event->city, $registration->places, $link, $this->_SiteName);
                } else {
                    $data->body   = $this->_formatEventMailBody('PLG_JEM_MAILER_ADMIN_UNREG_ONBEHALF_BODY_9', 5, $attendeename, $username, $event->title, $event->dates, $event->times, $event->venue, $event->city, $registration->places, $link, $this->_SiteName);
                }
            } else {
                if ($hasComment) {
                    $data->body   = $this->_formatEventMailBody('PLG_JEM_MAILER_ADMIN_UNREG_BODY_9', 5, $username, $comment, $event->title, $event->dates, $event->times, $event->venue, $event->city, $registration->places, $link, $this->_SiteName);
                } else {
                    $data->body   = $this->_formatEventMailBody('PLG_JEM_MAILER_ADMIN_UNREG_BODY_8', 4, $username, $event->title, $event->dates, $event->times, $event->venue, $event->city, $registration->places, $link, $this->_SiteName);
                }
            }
            $data->recipients = $recipients['all'];
            $this->_mailer($data);
        }

        return true;
    }

    /**
     * This method handles any mailings triggered by change of publishing state of events or venues.
     *
     * @access  public
     * @param   string $context  The context, i.e. 'com_jem.event'
     * @param   array  $ids      Array of Event or Venue identifiers
     * @param   int    $value    Publishing state ('publish' => 1, 'unpublish' => 0, 'archive' => 2, 'trash' => -2)
     * @return  boolean
     */
    public function onContentChangeState($context, $ids, $value)
    {
        JemHelper::addLogEntry('context: ' . $context . ', ids: (' . implode(',', $ids) . '), value: ' . $value, __METHOD__, Log::DEBUG);

        $ids = (array) $ids;
        list($component, $item) = explode('.', $context);
        if (($component === 'com_jem') && ($item === 'event')) {
            foreach ($ids as $id) {
                $this->onEventEdited($id, false);
            }
        } elseif (($component === 'com_jem') && ($item === 'venue')) {
            foreach ($ids as $id) {
                $this->onVenueEdited($id, false);
            }
        }

        return true;
    }

    /**
     * This method handles any mailings triggered by an event store action
     *
     * @access  public
     * @param   int  $event_id  Event identifier
     * @param   int  $is_new    Event new or edited
     * @param   int[]|null  $changedDates  Changed series dates with registrations, or null for a single edit.
     * @return  boolean
     *
     */
    public function onEventEdited($event_id, $is_new, ?array $changedDates = null)
    {
        ####################
        ## DEFINING ARRAY ##
        ####################

        $send_to = array(
            'user'       => $is_new ? $this->params->get('newevent_mail_user', '1') : $this->params->get('editevent_mail_user', '1'),
            'admin'      => $is_new ? $this->params->get('newevent_mail_admin', '1') : $this->params->get('editevent_mail_admin', '1'),
            'creator'    => !$is_new && $this->params->get('editevent_mail_creator', '0'),
            'registered' => !$is_new && $this->params->get('editevent_mail_registered', '0'),
            'category'   => $is_new ? $this->params->get('newevent_mail_category', '0') : $this->params->get('editevent_mail_category', '0'),
            'category_acl'   => $is_new ? $this->params->get('newevent_mail_category_acl', '0') : $this->params->get('editevent_mail_category_acl', '0'),
            'group'      => $is_new ? $this->params->get('newevent_mail_group', '0') : $this->params->get('editevent_mail_group', '0'),
        );

        // skip if processing not needed
        if (!array_filter($send_to)) {
            return true;
        }


        $user     = JemFactory::getUser();
        $userid   = $user->get('id');
        $username = empty($this->_UseLoginName) ? $user->name : $user->username;

        // get data
        $db       = Factory::getContainer()->get('DatabaseDriver');
        $query    = $db->getQuery(true);

        $case_when  = ' CASE WHEN ';
        $case_when .= $query->charLength('a.alias');
        $case_when .= ' THEN ';
        $id = $query->castAs('CHAR', 'a.id');
        $case_when .= $query->concatenate(array($id, 'a.alias'), ':');
        $case_when .= ' ELSE ';
        $case_when .= $id.' END as slug';

        $query->select(array('a.id', 'a.event_status', 'a.title', 'a.alias', 'a.article_id', 'a.attribs', 'a.introtext', 'a.fulltext', 'a.dates', 'a.times', 'a.locid', 'a.published', 'a.created', 'a.modified', 'a.created_by', 'a.online_meeting_url', 'a.online_meeting_label'));
        $query->select($query->concatenate(array('a.introtext', 'a.fulltext')).' AS text');
        $query->select(array('v.venue', 'v.city'));
        $query->select($case_when);
        $query->from($db->quoteName('#__jem_events').' AS a');
        $query->join('LEFT', '#__jem_venues AS v ON v.id = a.locid');
        $event_id = (int) $event_id;
        $series = $changedDates !== null && $send_to['registered'];
        $attendees = [];
        if ($series) {
            // Ordinary recipients belong to the edited event only. Fetch all confirmed
            // attendees after promotion, retaining the exact dates for each address.
            $send_to['registered'] = false;
            if ($changedDates) {
                $registered = $this->registeredQuery(array_map('intval', $changedDates));
                $registered->select('reg.event')->order('a.dates, a.times, a.id');
                $attendees = $db->setQuery($registered)->loadRowList();
            }
        }
        $ids = array_values(array_unique(array_merge([$event_id], array_column($attendees, 1))));
        $query->whereIn('a.id', $ids);
        $events = $db->setQuery($query)->loadObjectList('id');
        if (!isset($events[$event_id])) {
            return false;
        }
        foreach ($events as $event) {
            $this->_applyAssociatedArticleContent($event);
            $this->_formatEventMailDateTime($event);
        }
        $root = $events[$event_id];
        $recipients = $this->_getRecipients($send_to, ['user'], $event_id, $root->created_by != $userid ? $root->created_by : 0, $userid);
        if (!$series) {
            $this->deliverEventChange($root, $is_new, $username, $recipients, []);
            return true;
        }

        foreach ($this->seriesRecipients($event_id, $recipients, $attendees) as $delivery) {
            $dates = [];
            foreach ($delivery['dates'] as $dateId => $unused) {
                if (isset($events[$dateId])) {
                    $dates[$dateId] = $events[$dateId];
                }
            }
            if ($dates) {
                $this->deliverEventChange(array_shift($dates), false, $username, $delivery, $dates);
            }
        }

        return true;
    }

    /** Merge overlapping roles, without ever sharing one attendee's dates with another. */
    private function seriesRecipients(int $rootId, array $recipients, array $attendees): array
    {
        $messages = [];
        foreach (($recipients['user'] ?: []) as $email) {
            $key = strtolower(trim((string) $email));
            $messages[$key] = ['user' => [$email], 'all' => [], 'dates' => [$rootId => true]];
        }
        foreach ($recipients['all'] as $email => $causes) {
            $key = strtolower(trim($email));
            $messages[$key] ??= ['user' => [], 'all' => [$email => $causes], 'dates' => [$rootId => true]];
        }
        foreach ($attendees as [$email, $id]) {
            $key = strtolower(trim((string) $email));
            $messages[$key] ??= ['user' => [], 'all' => [$email => ['registered']], 'dates' => []];
            $messages[$key]['dates'][(int) $id] = true;
        }

        return $messages;
    }

    /** Share the publication, date, account and attendance filters with single-date notifications. */
    private function registeredQuery(array $eventIds, int $venueid = 0)
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true);
        $query->select(array('u.email'));
        $query->from($db->quoteName('#__users').' AS u');
        $query->where('u.block = 0');
        $query->join('INNER', '#__jem_register AS reg ON reg.uid = u.id');
        if ($eventIds) {
            $query->join('INNER', '#__jem_events AS a ON reg.event = a.id');
            $query->whereIn('reg.event', $eventIds);
            $query->where(JemHelper::getEventPublicationWhere('a'));
        } elseif (!empty($venueid)) {
            $query->join('INNER', '#__jem_events AS a ON a.locid = ' . $venueid . ' AND reg.event = a.id');
            $query->join('LEFT', '#__jem_venues AS l ON a.locid = l.id');
            $query->where(JemHelper::getEventPublicationWhere('a'));
            $query->where('l.published = 1');
        } else {
            $query->where('0');
        }

        # inform confirmed attendees only
        $query->where('reg.waiting = 0');
        $query->where('reg.status = 1');

        # inform attendees only if event had not finished since one or more hours
        $query->where(JemHelper::getEventDateTimeWhere('end', '>', -60, 'a', true));

        return $query;
    }

    private function deliverEventChange($event, $is_new, $username, array $recipients, array $additionalDates): void
    {
        // Link for event
        $link = JEMHelperRoute::getAbsoluteSiteRoute(JEMHelperRoute::getEventRoute($event->slug));

        // Strip tags/scripts, etc. from description
        $text_description = JemMailText::fromHtml($event->text);

        // Define published-state message
        switch ($event->published) {
            case 1:
                $adminstate = Text::sprintf('PLG_JEM_MAILER_EVENT_PUBLISHED', $link);
                $userstate = Text::sprintf('PLG_JEM_MAILER_USER_MAIL_EVENT_PUBLISHED', $link);
                break;
            case -2:
                $adminstate = Text::_('PLG_JEM_MAILER_EVENT_TRASHED');
                $userstate = Text::_('PLG_JEM_MAILER_USER_MAIL_EVENT_TRASHED');
                break;
            case 0:
                $adminstate = Text::_('PLG_JEM_MAILER_EVENT_UNPUBLISHED');
                $userstate = Text::_('PLG_JEM_MAILER_USER_MAIL_EVENT_UNPUBLISHED');
                break;
            case 2:
                $adminstate = Text::_('PLG_JEM_MAILER_EVENT_ARCHIVED');
                $userstate = Text::_('PLG_JEM_MAILER_USER_MAIL_EVENT_ARCHIVED');
                break;
            default:
                $adminstate = Text::_('PLG_JEM_MAILER_EVENT_UNKNOWN');
                $userstate = Text::_('PLG_JEM_MAILER_USER_MAIL_EVENT_UNKNOWN');
                break;
        }

        $adminstate = $this->_appendEventStatusInfo($adminstate, $event);
        $userstate  = $this->_appendEventStatusInfo($userstate, $event);
        $adminstate = $this->_appendOnlineMeetingInfo($adminstate, $event);
        $userstate  = $this->_appendOnlineMeetingInfo($userstate, $event);

        foreach ($additionalDates as $date) {
            $url = JEMHelperRoute::getAbsoluteSiteRoute(JEMHelperRoute::getEventRoute($date->slug));
            $details = $this->_appendEventStatusInfo(Text::sprintf('PLG_JEM_MAILER_EVENT_PUBLISHED', $url), $date);
            $details = $this->_appendOnlineMeetingInfo($details, $date);
            $block = "\n\n---\n" . $date->title . "\n" . trim($date->dates . ' ' . $date->times)
                . "\n" . trim($date->venue . ' ' . $date->city) . "\n" . JemMailText::fromHtml($date->text) . "\n" . $details;
            $adminstate .= $block;
            $userstate .= $block;
        }

        if ($event->modified == 0) {  //when state switches modified date is not updated
            $event->modified = 'now'; //set to now to avoid confusing email message
        }
        #####################
        ## SENDMAIL - USER ##
        #####################

        if (!empty($recipients['user'])) {
            $data = new stdClass();

            if ($is_new) {
                $created = HTMLHelper::_('date', $event->created, Text::_('DATE_FORMAT_LC2'));
                $data->subject = Text::sprintf('PLG_JEM_MAILER_NEW_USER_EVENT_MAIL', $this->_SiteName, $event->title);
                $data->body = $this->_formatEventMailBody('PLG_JEM_MAILER_USER_MAIL_NEW_EVENT_9', 5, $username, $created, $event->title, $event->dates, $event->times, $event->venue, $event->city, $text_description, $userstate);
            } else {
                $modified = HTMLHelper::_('date', $event->modified, Text::_('DATE_FORMAT_LC2'));
                $data->subject = Text::sprintf('PLG_JEM_MAILER_EDIT_USER_EVENT_MAIL', $this->_SiteName, $event->title);
                $data->body = $this->_formatEventMailBody('PLG_JEM_MAILER_USER_MAIL_EDIT_EVENT_9', 5, $username, $modified, $event->title, $event->dates, $event->times, $event->venue, $event->city, $text_description, $userstate);
            }

            $data->receivers = $recipients['user'];
            $this->_mailer($data);
        }

        #############################
        ## SENDMAIL - ALL THE REST ##
        #############################

        if (!empty($recipients['all'])) {
            $data = new stdClass();

            if ($is_new) {
                $created = HTMLHelper::_('date', $event->created, Text::_('DATE_FORMAT_LC2'));
                $data->subject = Text::sprintf('PLG_JEM_MAILER_NEW_EVENT_MAIL', $this->_SiteName, $event->title);
                $data->body = $this->_formatEventMailBody('PLG_JEM_MAILER_NEW_EVENT_9', 5, $username, $created, $event->title, $event->dates, $event->times, $event->venue, $event->city, $text_description, $adminstate);
            } else {
                $modified = HTMLHelper::_('date', $event->modified, Text::_('DATE_FORMAT_LC2'));
                $data->subject = Text::sprintf('PLG_JEM_MAILER_EDIT_EVENT_MAIL', $this->_SiteName, $event->title);
                $data->body = $this->_formatEventMailBody('PLG_JEM_MAILER_EDIT_EVENT_9', 5, $username, $modified, $event->title, $event->dates, $event->times, $event->venue, $event->city, $text_description, $adminstate);
            }

            $data->recipients = $recipients['all'];
            $this->_mailer($data);
        }
    }

    /**
     * This method handles any mailings triggered by an venue store action
     *
     * @access  public
     * @param   int  $venue_id  Integer Venue identifier
     * @param   int  $is_new    Integer Venue new or edited
     * @return  boolean
     *
     */
    public function onVenueEdited($venue_id, $is_new)
    {
        // Sendto
        $send_to = array(
            'user'       => $is_new ? $this->params->get('newvenue_mail_user', '1') : $this->params->get('editvenue_mail_user', '1'),
            'admin'      => $is_new ? $this->params->get('newvenue_mail_admin', '1') : $this->params->get('editvenue_mail_admin', '1'),
            'creator'    => !$is_new && $this->params->get('editvenue_mail_creator', '0'),
            'ev-creator' => !$is_new && $this->params->get('editvenue_mail_ev-creator', '0'),
            'registered' => !$is_new && $this->params->get('editvenue_mail_registered', '0'),
            'category'   => !$is_new && $this->params->get('editvenue_mail_category', '0'),
            'group'      => !$is_new && $this->params->get('editvenue_mail_group', '0'),
        );

        // Skip if processing not needed
        if (!array_filter($send_to)) {
            return true;
        }


        $user     = JemFactory::getUser();
        $userid   = $user->get('id');
        $username = empty($this->_UseLoginName) ? $user->name : $user->username;

        // get data
        $db     = Factory::getContainer()->get('DatabaseDriver');
        $query    = $db->getQuery(true);

        $case_when = ' CASE WHEN ';
        $case_when .= $query->charLength('alias');
        $case_when .= ' THEN ';
        $id = $query->castAs('CHAR', 'id');
        $case_when .= $query->concatenate(array($id, 'alias'), ':');
        $case_when .= ' ELSE ';
        $case_when .= $id.' END as slug';

        $query->select(array('id', 'published', 'venue', 'city', 'street', 'postalCode', 'url', 'country', 'locdescription', 'created', 'created_by', 'modified' ,$case_when));
        $query->from('#__jem_venues');
        $query->where(array('id = '.(int) $venue_id));

        $db->setQuery($query);
        if (is_null($venue = $db->loadObject())) {
            return false;
        }

        # at this point we do have a result

        // Define link for venue
        $link = JEMHelperRoute::getAbsoluteSiteRoute(JEMHelperRoute::getVenueRoute($venue->slug));

        // Define published-state message
        $adminstate = $venue->published ? Text::sprintf('PLG_JEM_MAILER_VENUE_PUBLISHED', $link) : Text::_('PLG_JEM_MAILER_VENUE_UNPUBLISHED');
        $userstate = $venue->published ? Text::sprintf('PLG_JEM_MAILER_USER_MAIL_VENUE_PUBLISHED', $link) : Text::_('PLG_JEM_MAILER_USER_MAIL_VENUE_UNPUBLISHED');

        // Strip tags/scripts,etc from description
        $text_description = JemMailText::fromHtml($venue->locdescription);

        $recipients = $this->_getRecipients($send_to, array('user'), 0, ($venue->created_by != $userid) ? $venue->created_by : 0, $userid, $venue_id);
        if ($venue->modified == 0) {  //when state switches modified date is not updated
            $venue->modified = 'now'; //set to now to avoid confusing email message
        }
        #####################
        ## SENDMAIL - USER ##
        #####################

        # here we selected the option to send to a logged in user
        # we make a selection between added/edited venue

        if (!empty($recipients['user'])) {
            $data = new stdClass();

            if ($is_new) {
                $created = HTMLHelper::_('date', $venue->created, Text::_('DATE_FORMAT_LC2'));
                $data->subject = Text::sprintf('PLG_JEM_MAILER_NEW_USER_VENUE_MAIL', $this->_SiteName, $venue->venue);
                $data->body = Text::sprintf('PLG_JEM_MAILER_USER_MAIL_NEW_VENUE_A', $username, $created, $venue->venue, $venue->url, $venue->street, $venue->postalCode, $venue->city, $venue->country, $text_description, $userstate);
            } else {
                $modified = HTMLHelper::_('date', $venue->modified, Text::_('DATE_FORMAT_LC2'));
                $data->subject = Text::sprintf('PLG_JEM_MAILER_EDIT_USER_VENUE_MAIL', $this->_SiteName, $venue->venue);
                $data->body = Text::sprintf('PLG_JEM_MAILER_USER_MAIL_EDIT_VENUE_A', $username, $modified, $venue->venue, $venue->url, $venue->street, $venue->postalCode, $venue->city, $venue->country, $text_description, $userstate);
            }

            $data->receivers = $recipients['user'];
            $this->_mailer($data);
        }

        #############################
        ## SENDMAIL - ALL THE REST ##
        #############################

        if (!empty($recipients['all'])) {
            $data = new stdClass();

            # is the venue new or edited?
            if ($is_new) {
                # the venue is new and we send a mail to adminDBList
                $created = HTMLHelper::_('date', $venue->created, Text::_('DATE_FORMAT_LC2'));
                $data->subject = Text::sprintf('PLG_JEM_MAILER_NEW_VENUE_MAIL', $this->_SiteName, $venue->venue);
                $data->body = Text::sprintf('PLG_JEM_MAILER_NEW_VENUE_A', $username, $created, $venue->venue, $venue->url, $venue->street, $venue->postalCode, $venue->city, $venue->country, $text_description, $adminstate);
            } else {
                # the venue is edited and we send a mail to adminDBList
                $modified = HTMLHelper::_('date', $venue->modified, Text::_('DATE_FORMAT_LC2'));
                $data->subject = Text::sprintf('PLG_JEM_MAILER_EDIT_VENUE_MAIL', $this->_SiteName, $venue->venue);
                $data->body = Text::sprintf('PLG_JEM_MAILER_EDIT_VENUE_A', $username, $modified, $venue->venue, $venue->url, $venue->street, $venue->postalCode, $venue->city, $venue->country, $text_description, $adminstate);
            }

            $data->recipients = $recipients['all'];
            $this->_mailer($data);
        }

        return true;
    }

    /**
     * Include the current lifecycle status in configured event edit notifications.
     *
     * @param string $text Existing publication message.
     * @param object $event Saved event data.
     * @return string Plain notification text with a translated event status.
     */
    private function _appendEventStatusInfo($text, $event)
    {
        $status = strtolower(trim((string) ($event->event_status ?? 'scheduled')));
        if (!in_array($status, array('scheduled', 'cancelled', 'postponed', 'rescheduled', 'moved_online'), true)) {
            $status = 'scheduled';
        }

        return $text . "\n" . Text::sprintf(
            'PLG_JEM_MAILER_EVENT_STATUS_LINE',
            Text::_('PLG_JEM_MAILER_EVENT_STATUS_' . strtoupper($status))
        );
    }

    /**
     * Append online meeting details to an event mail link block.
     *
     * @param   string  $text   Existing mail text.
     * @param   object  $event  Event data.
     *
     * @return  string
     */
    private function _appendOnlineMeetingInfo($text, $event)
    {
        $settings = JemHelper::globalattribs();

        if ((int) $settings->get('event_show_online_meeting', '1') !== 1) {
            return $text;
        }

        $onlineMeetingUrl = $this->_getOnlineMeetingUrl($event);

        if ($onlineMeetingUrl === '') {
            return $text;
        }

        return $text . "\n" . Text::sprintf(
            'PLG_JEM_MAILER_ONLINE_MEETING_LINK',
            $this->_getOnlineMeetingLabel($event),
            $onlineMeetingUrl
        );
    }

    /**
     * Apply associated Joomla article content to event data used by mail templates.
     *
     * @param   object  $event  Event data.
     *
     * @return  void
     */
    private function _applyAssociatedArticleContent($event)
    {
        if (empty($event) || empty($event->id)) {
            return;
        }

        $levels = JemFactory::getUser()->getAuthorisedViewLevels();

        JemHelper::applyAssociatedArticleEventContent($event, $levels);

        $event->slug = !empty($event->alias) ? ((int) $event->id . ':' . $event->alias) : (int) $event->id;
        $event->text = (string) ($event->introtext ?? '') . (string) ($event->fulltext ?? '');
    }

    /**
     * Return a sanitized online meeting URL without depending on the loaded JEM helper variant.
     *
     * @param   object  $event  Event data.
     *
     * @return  string
     */
    private function _getOnlineMeetingUrl($event)
    {
        if (method_exists('JemHelper', 'getOnlineMeetingUrl')) {
            return JemHelper::getOnlineMeetingUrl($event);
        }

        $url = isset($event->online_meeting_url) ? trim((string) $event->online_meeting_url) : '';

        if ($url === '') {
            return '';
        }

        $scheme = parse_url($url, PHP_URL_SCHEME);
        if (!$scheme || !in_array(strtolower($scheme), array('http', 'https'), true)) {
            return '';
        }

        return filter_var($url, FILTER_VALIDATE_URL) ? $url : '';
    }

    /**
     * Return the online meeting label without depending on the loaded JEM helper variant.
     *
     * @param   object  $event  Event data.
     *
     * @return  string
     */
    private function _getOnlineMeetingLabel($event)
    {
        if (method_exists('JemHelper', 'getOnlineMeetingLabel')) {
            return JemHelper::getOnlineMeetingLabel($event);
        }

        $label = isset($event->online_meeting_label) ? trim((string) $event->online_meeting_label) : '';

        if ($label === '' && method_exists('JemHelper', 'globalattribs')) {
            $settings = JemHelper::globalattribs();
            $label = trim((string) $settings->get('event_online_meeting_default_label', ''));
        }

        if ($label === '') {
            $label = Text::_('COM_JEM_JOIN_ONLINE');
        } elseif (strtoupper($label) === $label) {
            $label = Text::_($label);
        }

        return $label;
    }

    /**
     * Format an event notification while omitting absent physical-location details.
     *
     * @param string $key Translated notification body key.
     * @param int $venueIndex Zero-based venue argument index; city follows it.
     * @param mixed ...$arguments Existing positional notification values.
     * @return string Body with other translation arguments preserved.
     */
    private function _formatEventMailBody(string $key, int $venueIndex, ...$arguments): string
    {
        return JemMailLocation::renderLegacy(Text::_($key), $arguments, $venueIndex);
    }

    /**
     * Format event date/time fields for mail output using JEM display settings.
     *
     * @param   object  $event  Event data object.
     *
     * @return  void
     */
    private function _formatEventMailDateTime($event)
    {
        $date = JemOutput::formatdate($event->dates ?? '');
        $time = JemOutput::formattime($event->times ?? '');

        $event->dates = $date ?: '';
        $event->times = $time ?: '';
    }

    /**
     * Returns array of all the different email recipients.
     */
    private function _getRecipients(array $send_to, array $skip, $eventid, $creatorid, $userid, $venueid = 0)
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $recipients = array('all' => array());
        $eventid = (int) $eventid;
        $creatorid = (int) $creatorid;
        $userid = (int) $userid;
        $venueid = (int) $venueid;

        ######################
        ## RECEIVERS - USER ##
        ######################

        # in here we selected the option to send an email to the logged-in user

        if (!empty($send_to['user'])) {
            $user = JemFactory::getUser($userid);
            $recipients['user'] = array($user->email);
        } else {
            $recipients['user'] = false;
        }

        #########################
        ## RECEIVERS - CREATOR ##
        #########################

        # in here we selected the option to send an email to the event's creator if different from editor.

        if (!empty($send_to['creator'])) {
            // get data
            $query = $db->getQuery(true);
            $query->select(array('u.email'));
            $query->from($db->quoteName('#__users').' AS u');
            $query->where('u.block = 0');
            $query->where(array('u.id = '.$creatorid));

            $recipients['creator'] = array_unique($this->_loadColumn($query));
            if (!$recipients['creator']) {
                $recipients['creator'] = false;
            }
        } else {
            $recipients['creator'] = false;
        }

        ###############################
        ## RECEIVERS - EVENT CREATOR ##
        ###############################

        # in here we selected the option to send an email to the creator of all events attached to changed venue.

        if (!empty($send_to['ev-creator'])) {
            // get data
            $query = $db->getQuery(true);
            $query->select(array('u.email'));
            $query->from($db->quoteName('#__users').' AS u');
            $query->where('u.block = 0');
            if (!empty($venueid)) {
                $query->join('INNER', '#__jem_events AS a ON a.locid = ' . $venueid . ' AND a.created_by = u.id');
            } else {
                $query->where('0');
            }

            $recipients['ev-creator'] = array_unique($this->_loadColumn($query));
            if (!$recipients['ev-creator']) {
                $recipients['ev-creator'] = false;
            }
        } else {
            $recipients['ev-creator'] = false;
        }

        #######################
        ## RECEIVERS - ADMIN ##
        #######################

        # in here we selected the option to send to admin.
        # we selected admin so we can use the adminDBList.

        if (!empty($send_to['admin'])) {
            $recipients['admin'] = array_unique($this->_AdminDBList);
        } else {
            $recipients['admin'] = false;
        }

        ############################
        ## RECEIVERS - REGISTERED ##
        ############################

        # in here we selected the option to send an email to confirmed attendees of the event.

        if (!empty($send_to['registered'])) {
            $query = $this->registeredQuery($eventid ? [$eventid] : [], $venueid);
            $recipients['registered'] = array_unique($this->_loadColumn($query));
            if (!$recipients['registered']) {
                $recipients['registered'] = false;
            }
        } else {
            $recipients['registered'] = false;
        }

        ##########################
        ## RECEIVERS - CATEGORY ##
        ##########################

        # in here we selected the option to send an email to the email-address
        # that's filled in the category-view.

        # the data within categoryDBList needs to be validated.
        # if the categoryDBList is empty we shoudln't send an email

        if (!empty($send_to['category'])) {
            // get data
            $query = $db->getQuery(true);
            $query->select(array('c.email'));
            $query->from($db->quoteName('#__jem_categories').' AS c');
            $query->join('INNER', '#__jem_cats_event_relations AS rel ON rel.catid = c.id');
            if (!empty($eventid)) {
                $query->where('rel.itemid = '.$eventid);
            } elseif (!empty($venueid)) {
                $query->join('INNER', '#__jem_events AS a ON a.locid = ' . $venueid . ' AND rel.itemid = a.id');
            } else {
                $query->where('0');
            }

            $category_receivers = $this->_loadColumn($query);
            if (!$category_receivers) {
                $recipients['category'] = false;
            } else {
                $recipients['category'] = array_unique($this->categoryDBList($category_receivers));
            }
        } else {
            $recipients['category'] = false;
        }

        ##############################
        ## RECEIVERS - CATEGORY ACL ##
        ##############################

        $recipients['category_acl'] = !empty($send_to['category_acl']) && $eventid > 0
            ? ($this->categoryAccessRecipients($eventid) ?: false)
            : false;

        #######################
        ## RECEIVERS - GROUP ##
        #######################

        # in here we selected the option to send an email to the email-address
        # of the users within the maintainer-group of the category where
        # the event is assigned too.

        if (!empty($send_to['group'])) {
            // get data
            $query = $db->getQuery(true);
            $query->select(array('u.email'));
            $query->from($db->quoteName('#__users').' AS u');
            $query->where('u.block = 0');
            $query->join('INNER', '#__jem_groupmembers AS gm ON gm.member = u.id');
            $query->join('INNER', '#__jem_groups AS gr ON gr.id = gm.group_id AND gr.published = 1');
            $query->join('INNER', '#__jem_categories AS c ON c.groupid = gm.group_id');
            $query->join('INNER', '#__jem_cats_event_relations AS rel ON rel.catid = c.id');
            if (!empty($eventid)) {
                $query->where('rel.itemid = '.$eventid);
            } elseif (!empty($venueid)) {
                $query->join('INNER', '#__jem_events AS a ON a.locid = ' . $venueid . ' AND rel.itemid = a.id');
            } else {
                $query->where('0');
            }

            $recipients['group'] = array_unique($this->_loadColumn($query));
            if (!$recipients['group']) {
                $recipients['group'] = false;
            }
        } else {
            $recipients['group'] = false;
        }

        foreach ($recipients as $k => $v) {
            if (empty($v) || array_search($k, $skip) !== false) continue;
            foreach ($v as $email) {
                $recipients['all'][$email][] = $k;
            }
        }
        return $recipients;
    }

    /**
     * This method executes and send the mail
     * info: https://docs.joomla.org/Sending_email_from_extensions
     *
     * @access  private
     * @param   object  $data  mail data object
     * @return  boolean
     */
    private function _mailer($data)
    {
        $app  = Factory::getApplication();
        $user = JemFactory::getUser();
        $sent = array('ok' => 0, 'failed' => 0);

        # $data->receivers contains single or array of email addresses
        if (isset($data->receivers)) {
            $receivers = is_array($data->receivers) ? $data->receivers : array($data->receivers);

            # remove empty/invalid fields and duplicates
            $receivers = $this->_normaliseEmailList($receivers);

            if ($receivers) {
                foreach ($receivers as $receiver)
                {
                    $ret = $this->_send($receiver, $data->subject, $data->body);
                    ++$sent[$ret ? 'ok' : 'failed'];
                }

                # show a message if something failed and user is at least event editor
                if (!empty($sent['failed']) && $user->can('edit', 'event')) {
                    $app->enqueueMessage(Text::sprintf('PLG_JEM_MAILER_MAILS_NOT_SENT_1', $sent['failed']), 'notice');
                }
            }

            return empty($sent['failed']);
        }
        # $data->recipients contains email addresses as array keys with cause(s) as value
        elseif (isset($data->recipients) && is_array($data->recipients)) {
            $txt_because = array(
                'admin'      => Text::_('PLG_JEM_MAILER_RECIPIENT_BECAUSE_ADMIN'),
                'creator'    => Text::_('PLG_JEM_MAILER_RECIPIENT_BECAUSE_ITEM_CREATOR'),
                'ev-creator' => Text::_('PLG_JEM_MAILER_RECIPIENT_BECAUSE_EVENT_CREATOR'),
                'group'      => Text::_('PLG_JEM_MAILER_RECIPIENT_BECAUSE_GROUP_MEMBER'),
                'category'     => Text::_('PLG_JEM_MAILER_RECIPIENT_BECAUSE_CATEGORY_LISTED'),
                'registered'   => Text::_('PLG_JEM_MAILER_RECIPIENT_BECAUSE_ATTENDEE'),
                'category_acl' => Text::_('PLG_JEM_MAILER_RECIPIENT_BECAUSE_CATEGORY_ACL')
            );

            # for all recipients...
            #  key is the email address
            #  value is an array of roles which cause this user to get this email
            foreach ($data->recipients as $receiver => $causes)
            {
                $receiver = filter_var(trim((string) $receiver), FILTER_VALIDATE_EMAIL);
                if (!$receiver) {
                    continue;
                }

                # collect why tis user gets this email
                $why = array();
                foreach ($causes as $cause) {
                    if (array_key_exists($cause, $txt_because)) {
                        $why[] = $txt_because[$cause];
                    }
                }

                $body = $data->body;
                if (!empty($why)) {
                    $body .= Text::sprintf('PLG_JEM_MAILER_RECIPIENT_BECAUSE_1', implode(', ', $why));
                }

                $ret = $this->_send($receiver, $data->subject, $body);
                ++$sent[$ret ? 'ok' : 'failed'];
            }

            # show a message if something failed and user is at least event editor
            if (!empty($sent['failed']) && $user->can('edit', 'event')) {
                $app->enqueueMessage(Text::sprintf('PLG_JEM_MAILER_MAILS_NOT_SENT_1', $sent['failed']), 'notice');
            }

            return empty($sent['failed']);
        }
        else {
            return false;
        }
    }

    /**
     * This method sends the mail
     * info: https://docs.joomla.org/Sending_email_from_extensions
     *
     * @access  private
     * @param   string  $recipient  mail recipient
     * @param   string  $subject    mail subject
     * @param   string  $body       plain-text mail body
     * @return  boolean true on success, false on error
     */
    private function _send($recipient, $subject, $body)
    {
        $result = false;
        $recipient = filter_var(trim((string) $recipient), FILTER_VALIDATE_EMAIL);

        if (!$recipient) {
            return false;
        }

        try {
            $mail = Factory::getMailer();
            //    $mail->set('exceptions', false);
            $mail->setSender(array($this->_MailFrom, $this->_FromName));
            $mail->setSubject($subject);

            # check if we did select the option to output html mail
            if ($this->params->get('send_html','0')== 1) {
                $mail->isHTML(true);
                $mail->Encoding = 'base64';
                $body_html = nl2br(htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
                $mail->setBody($body_html);
            } else {
                $mail->setBody($body);
            }
            $mail->addRecipient($recipient);
            $ret = $mail->send();
            // Check for an error
            if ($ret instanceof Exception) {
                JemHelper::addLogEntry(Text::sprintf('PLG_JEM_MAILER_LOG_SEND_ERROR', $recipient) . ' : ' . $ret->getMessage(), __METHOD__ . '#' . __LINE__, Log::WARNING);
            }
            elseif (empty($ret)) {
                JemHelper::addLogEntry(Text::sprintf('PLG_JEM_MAILER_LOG_SEND_ERROR', $recipient), __METHOD__ . '#' . __LINE__, Log::WARNING);
            }
            else {
                $result = true;
            }
        }
        catch (Exception $e) {
            JemHelper::addLogEntry(Text::sprintf('PLG_JEM_MAILER_LOG_SEND_ERROR', $recipient) . ' : ' . $e->getMessage(), __METHOD__ . '#' . __LINE__, Log::WARNING);
        }

        return $result;
    }

    /**
     * This method assembles the adminDBList
     */
    private function Adminlist()
    {
        $admin_receiver = $this->params->get('admin_receivers');
        $additional_mails = $this->_normaliseEmailList(!empty($admin_receiver) ? explode(',', trim($admin_receiver)) : array());

        if ($this->params->get('fetch_admin_mails', '0')) {

            // get data
            $db     = Factory::getContainer()->get('DatabaseDriver');
            $query    = $db->getQuery(true);

            $query->select(array('u.id','u.email','u.name'));
            $query->from($db->quoteName('#__users').' AS u');
            $query->where(array('u.sendEmail = 1'));
            $query->where(array('u.block = 0'));

            try {
                $db->setQuery($query);
                $admin_mails = $db->loadColumn(1);
            } catch (RuntimeException $e) {
                JemHelper::addLogEntry($e->getMessage(), __METHOD__ . '#' . __LINE__, Log::WARNING);
                $admin_mails = array();
            }

            $AdminList   = $this->_normaliseEmailList(array_merge($admin_mails, $additional_mails));
        } else {
            $AdminList   = $additional_mails;
        }

        return $AdminList;
    }

    /**
     * This method checks the categoryDBList
     */
    private function categoryDBlist($list)
    {
        if ($list) {
            // maybe event has multiple categories - merge them
            if (is_array($list)) {
                $list = implode(',', $list);
            }
            $CategoryDBList = $this->_normaliseEmailList(explode(',', trim($list)));
        } else {
            $CategoryDBList = array();
        }

        return $CategoryDBList;
    }

    /**
     * Load a database column while keeping recipient lookup failures local.
     *
     * @param   object   $query   Query object to execute.
     * @param   integer  $column  Column offset to load.
     *
     * @return  array
     */
    private function _loadColumn($query, $column = 0)
    {
        $db = Factory::getContainer()->get('DatabaseDriver');

        try {
            $db->setQuery($query);
            $values = $db->loadColumn($column);
        } catch (RuntimeException $e) {
            JemHelper::addLogEntry($e->getMessage(), __METHOD__ . '#' . __LINE__, Log::WARNING);
            $values = array();
        }

        return is_array($values) ? $values : array();
    }

    /**
     * Normalise a mixed list of email values.
     *
     * @param   array  $emails  Raw email values.
     *
     * @return  array
     */
    private function _normaliseEmailList(array $emails)
    {
        $normalised = array();

        foreach ($emails as $email) {
            $email = filter_var(trim((string) $email), FILTER_VALIDATE_EMAIL);
            if ($email) {
                $normalised[] = $email;
            }
        }

        return array_values(array_unique($normalised));
    }

    /** Combine enabled categories, then require the event level for the same account. */
    private function categoryAccessRecipients(int $eventId): array
    {
        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select('e.access AS event_level, ev.rules AS event_rules, cv.rules AS category_rules')
            ->from('#__jem_cats_event_relations AS rel')
            ->join('INNER', '#__jem_events AS e ON e.id = rel.itemid')
            ->join('INNER', '#__jem_categories AS c ON c.id = rel.catid')
            ->join('INNER', '#__viewlevels AS cv ON cv.id = c.access')
            ->join('INNER', '#__viewlevels AS ev ON ev.id = e.access')
            ->where('rel.itemid = ' . $eventId)
            ->where(JemHelper::getEventPublicationWhere('e', true, gmdate('Y-m-d H:i:s')))
            ->where('c.published = 1 AND c.emailacljl = 1 AND c.access > 1');

        $levels = $db->setQuery($query)->loadObjectList();
        if (!$levels) {
            return [];
        }

        // Public is a viewing level, never a site-wide mailing list.
        $category = $this->viewLevelCondition(array_column($levels, 'category_rules'), true);
        $query = $db->getQuery(true)
            ->select('DISTINCT u.email')
            ->from('#__users AS u')
            ->where('u.block = 0')
            ->where($category);

        if ((int) $levels[0]->event_level !== 1) {
            $query->where($this->viewLevelCondition([$levels[0]->event_rules], false));
        }

        return $this->_normaliseEmailList($this->_loadColumn($query));
    }

    /** Match inherited Joomla groups and explicit user grants without loading every account. */
    private function viewLevelCondition(array $rules, bool $category): string
    {
        $groups = $users = [];
        foreach ($rules as $rule) {
            $ids = json_decode((string) $rule);
            if (!is_array($ids)) {
                continue;
            }
            foreach ($ids as $id) {
                if (!is_int($id) && !is_string($id)) {
                    continue;
                }
                $id = filter_var($id, FILTER_VALIDATE_INT);
                if ($id > 0 && (!$category || $id !== 1)) {
                    $groups[$id] = $id;
                } elseif ($id < 0) {
                    // Joomla represents individual user IDs as negative integers.
                    $users[-$id] = -$id;
                }
            }
        }

        $conditions = [];
        if ($groups) {
            $conditions[] = 'u.id IN (SELECT m.user_id FROM #__user_usergroup_map AS m'
                . ' INNER JOIN #__usergroups AS child ON child.id = m.group_id'
                . ' INNER JOIN #__usergroups AS g ON child.lft >= g.lft AND child.rgt <= g.rgt'
                . ' WHERE g.id IN (' . implode(',', $groups) . '))';
        }
        if ($users) {
            $conditions[] = 'u.id IN (' . implode(',', $users) . ')';
        }

        return $conditions ? '(' . implode(' OR ', $conditions) . ')' : '1 = 0';
    }
}
?>
