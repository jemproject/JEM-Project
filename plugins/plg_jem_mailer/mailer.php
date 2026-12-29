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
use Joomla\CMS\Language\LanguageFactoryInterface;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\Plugin\CMSPlugin;
use Joomla\CMS\Log\Log;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Language\Language;
use Joomla\CMS\Language\Multilanguage;
use Joomla\CMS\User\UserFactoryInterface;

require_once(JPATH_SITE.'/components/com_jem/helpers/route.php');
require_once(JPATH_SITE.'/components/com_jem/helpers/helper.php');
require_once(JPATH_SITE.'/components/com_jem/factory.php');
require_once(JPATH_SITE.'/components/com_jem/classes/output.class.php');
require_once JPATH_SITE . '/components/com_jem/classes/mailtext.class.php';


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
    public function onEventUserRegistered($register_id, $registration = false, $userOnly = false, array $notificationOptions = array())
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
        if (!array_filter($send_to) && empty($notificationOptions['recipient_email'])) {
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

        $query->select(array('a.id', 'a.title', 'a.alias', 'a.article_id', 'a.attribs', 'a.introtext', 'a.fulltext', 'a.datimage', 'a.image_path', 'a.dates', 'a.times', 'a.locid', 'a.published', 'a.publish_up', 'a.publish_down', 'a.event_status', 'a.created', 'a.modified', 'a.created_by',
            'a.online_meeting_url', 'a.online_meeting_label', 'a.venue_snapshot',
            'r.waiting', $case_when, 'r.uid', 'r.status', 'r.comment', 'r.places',
            'r.guest_name', 'r.guest_email', 'r.invitation_key',
            'r.id AS registration_id', 'r.reference AS registration_reference', 'r.revision AS registration_revision'));
        $query->select($query->concatenate(array('a.introtext', 'a.fulltext')).' AS text');
        $query->select(array('v.venue', 'v.city', 'v.locimage', 'v.image_path AS venue_image_path'));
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
        $this->_appendParentEventContext($event);

        // check if currrent user handles on behalf of
        $attendeeid = $event->uid;
        if (empty($attendeeid) && !empty($event->guest_email)) {
            $attendeename = $event->guest_name;
        } elseif ($attendeeid != $userid) {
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
        if (empty($attendeeid) && !empty($event->guest_email)) {
            $email = filter_var($event->guest_email, FILTER_VALIDATE_EMAIL);
            $recipients['user'] = !empty($send_to['user']) && $email ? [$email] : false;
        }

        if (!empty($notificationOptions['recipient_email'])) {
            $target = filter_var(trim((string) $notificationOptions['recipient_email']), FILTER_VALIDATE_EMAIL);
            $recipientType = (string) ($notificationOptions['recipient_type'] ?? 'user');
            $recipients['user'] = $recipientType === 'user' && $target ? array($target) : false;
            $recipients['all'] = $recipientType !== 'user' && $target ? array($target => array($recipientType)) : array();
        }

        $waiting = $event->waiting ? '_WAITING' : '';
        $deliveryResult = true;

        // A selected-user resend cannot succeed without a valid recipient.
        if ($userOnly && !$this->_normaliseEmailList((array) ($recipients['user'] ?? array()))) {
            return false;
        }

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
            $notificationValues = array(
                'user_name'        => $attendeename,
                'actor_name'       => $username,
                'comment'          => $comment,
                'event_title'      => $event->title,
                'event_date'       => $event->dates,
                'event_time'       => $event->times,
                'venue'            => $event->venue,
                'city'             => $event->city,
                'places'           => $event->status < 0 && is_scalar($registration) ? $registration : $event->places,
                'event_description'=> $text_description,
                'event_url'        => $link,
                'reservation_url'  => $this->_reservationUrl((int) $event->registration_id),
                'site_name'        => $this->_SiteName,
            );
            $message = $this->_renderNotification($txt_subject, $txt_body, $notificationValues, $event);
            $data->subject  = $message->subject;
            $data->body     = $message->body;
            $data->htmlbody = $message->htmlbody;
            $data->receivers = $recipients['user'];
            $this->_attachNotificationContext($data, $txt_subject, $txt_body, $notificationValues, $event, 'user', $attendeeid, $notificationOptions);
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
            $notificationValues = array(
                'user_name'         => $attendeename,
                'actor_name'        => $username,
                'comment'           => $comment,
                'event_title'       => $event->title,
                'event_date'        => $event->dates,
                'event_time'        => $event->times,
                'venue'             => $event->venue,
                'city'              => $event->city,
                'places'            => $event->status < 0 && is_scalar($registration) ? $registration : $event->places,
                'event_description' => $text_description,
                'event_url'         => $link,
                'reservation_url'   => $this->_reservationUrl((int) $event->registration_id),
                'site_name'         => $this->_SiteName,
            );
            $message = $this->_renderNotification($txt_subject, $txt_body, $notificationValues, $event);
            $data->subject  = $message->subject;
            $data->body     = $message->body;
            $data->htmlbody = $message->htmlbody;
            $data->recipients = $recipients['all'];
            $this->_attachNotificationContext($data, $txt_subject, $txt_body, $notificationValues, $event, 'admin', 0, $notificationOptions);
            $deliveryResult = $this->_mailer($data) && $deliveryResult;
        }

        return $deliveryResult;
    }

    /**
     * Controlled Point 2B retry/resend entry point.
     *
     * Retry delivers the immutable stored snapshot. Resend resolves the current
     * account email, language, reservation revision and template content, then
     * creates a new row linked through resend_of.
     */
    public function onJemNotificationAction($notificationId, $mode, $actorId = 0, $source = 'admin')
    {
        $service = new JemNotificationService();
        $notification = $service->getById((int) $notificationId);
        if (!$notification) {
            return false;
        }

        if ($mode === 'retry') {
            return $service->retryStored(
                (int) $notification->id,
                function ($snapshot, &$error) {
                    return $this->_send(
                        $snapshot->recipient_email,
                        $snapshot->subject,
                        $snapshot->body,
                        $snapshot->htmlbody,
                        $error
                    );
                },
                (int) $actorId,
                $source === 'user' ? 'user_retry' : ($source === 'scheduler' ? 'scheduler_retry' : 'admin_retry')
            );
        }

        if ($mode !== 'resend' || (int) $notification->registration_id < 1) {
            return false;
        }

        $recipientEmail = (string) $notification->recipient_email;
        if ((int) $notification->recipient_user_id > 0) {
            $db = Factory::getContainer()->get('DatabaseDriver');
            $query = $db->getQuery(true)
                ->select($db->quoteName('email'))
                ->from($db->quoteName('#__users'))
                ->where($db->quoteName('id') . ' = ' . (int) $notification->recipient_user_id)
                ->where($db->quoteName('block') . ' = 0');
            $db->setQuery($query);
            $currentEmail = filter_var(trim((string) $db->loadResult()), FILTER_VALIDATE_EMAIL);
            if (!$currentEmail) {
                return false;
            }
            $recipientEmail = $currentEmail;
        }

        return $this->onEventUserRegistered(
            (int) $notification->registration_id,
            false,
            (string) $notification->recipient_type === 'user',
            array(
                'recipient_email' => $recipientEmail,
                'recipient_type' => (string) $notification->recipient_type,
                'source' => $source === 'user' ? 'user_resend' : 'admin_resend',
                'created_by' => (int) $actorId,
                'resend_of' => (int) $notification->id,
                'force_unique' => true,
            )
        );
    }

    /**
     * This method handles any mailings triggered by an attendees being bumped on/off waiting list
     *
     * @access public
     * @param  int  $register_id  Integer Registration record identifier
     * @param  bool $userOnly Notify only the selected reservation owner.
     * @param  array $notificationOptions Explicit resend identity and audit context.
     * @return boolean
     *
     */
    public function onUserOnOffWaitinglist($register_id, $userOnly = false, array $notificationOptions = array())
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

        $query->select(array('a.id', 'a.title', 'a.alias', 'a.article_id', 'a.attribs', 'a.introtext', 'a.fulltext', 'a.datimage', 'a.image_path', 'a.dates', 'a.times', 'a.locid', 'a.published', 'a.created', 'a.modified', 'a.created_by',
            'a.online_meeting_url', 'a.online_meeting_label', 'a.venue_snapshot',
            'r.waiting', $case_when, 'r.uid', 'r.status', 'r.comment', 'r.places',
            'r.guest_name', 'r.guest_email', 'r.invitation_key',
            'r.id AS registration_id', 'r.reference AS registration_reference', 'r.revision AS registration_revision'));
        $query->select($query->concatenate(array('a.introtext', 'a.fulltext')).' AS text');
        $query->select(array('v.venue', 'v.city', 'v.locimage', 'v.image_path AS venue_image_path'));
        $query->from($db->quoteName('#__jem_register').' AS r');
        $query->join('INNER', '#__jem_events AS a ON r.event = a.id');
        $query->join('LEFT', '#__jem_venues AS v ON v.id = a.locid');
        $query->where(array('r.id = '.(int) $register_id));

        $db->setQuery($query);
        if (is_null($event = $db->loadObject())) {
            return false;
        }
        $this->_applyAssociatedArticleContent($event);
        $this->_appendParentEventContext($event);

        $attendee     = JemFactory::getUser($event->uid);
        $attendeename = empty($event->uid) && !empty($event->guest_email)
            ? $event->guest_name
            : (empty($this->_UseLoginName) ? $attendee->name : $attendee->username);

        // create link to event
        $link = $this->_appendOnlineMeetingInfo(JEMHelperRoute::getAbsoluteSiteRoute(JEMHelperRoute::getEventRoute($event->slug)), $event);

        // Strip tags/scripts, etc. from description
        $text_description = JemMailText::fromHtml($event->text);

        $recipients = $this->_getRecipients($send_to, array('user'), $event->id, $event->created_by, $attendee->get('id'));
        if (empty($event->uid) && !empty($event->guest_email)) {
            $email = filter_var($event->guest_email, FILTER_VALIDATE_EMAIL);
            $recipients['user'] = !empty($send_to['user']) && $email ? array($email) : array();
        }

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
            $txt_body        = $event->waiting ? 'PLG_JEM_MAILER_USER_REG_ON_WAITING_BODY_9' : 'PLG_JEM_MAILER_USER_REG_ON_ATTENDING_BODY_9';
            $notificationValues = array(
                'user_name'         => $attendeename,
                'actor_name'        => $attendeename,
                'comment'           => '',
                'event_title'       => $event->title,
                'event_date'        => $event->dates,
                'event_time'        => $event->times,
                'venue'             => $event->venue,
                'city'              => $event->city,
                'places'            => $event->places,
                'event_description' => $text_description,
                'event_url'         => $link,
                'reservation_url'   => $this->_reservationUrl((int) $event->registration_id),
                'site_name'         => $this->_SiteName,
            );
            $message = $this->_renderNotification($txt_subject, $txt_body, $notificationValues, $event);
            $data->subject   = $message->subject;
            $data->body      = $message->body;
            $data->htmlbody  = $message->htmlbody;
            $data->receivers = $recipients['user'];
            $this->_attachNotificationContext($data, $txt_subject, $txt_body, $notificationValues, $event, 'user', (int) $event->uid, $notificationOptions);
            $deliveryResult = $this->_mailer($data) && $deliveryResult;
        }

        #############################
        ## SENDMAIL - ALL THE REST ##
        #############################

        if (!empty($recipients['all'])) {
            $data             = new stdClass();
            $txt_subject      = $event->waiting ? 'PLG_JEM_MAILER_ADMIN_REG_ON_WAITING_SUBJECT' : 'PLG_JEM_MAILER_ADMIN_REG_ON_ATTENDING_SUBJECT';
            $txt_body         = $event->waiting ? 'PLG_JEM_MAILER_ADMIN_REG_ON_WAITING_BODY_8' : 'PLG_JEM_MAILER_ADMIN_REG_ON_ATTENDING_BODY_8';
            $notificationValues = array(
                'user_name'         => $attendeename,
                'actor_name'        => $attendeename,
                'comment'           => '',
                'event_title'       => $event->title,
                'event_date'        => $event->dates,
                'event_time'        => $event->times,
                'venue'             => $event->venue,
                'city'              => $event->city,
                'places'            => $event->places,
                'event_description' => $text_description,
                'event_url'         => $link,
                'reservation_url'   => $this->_reservationUrl((int) $event->registration_id),
                'site_name'         => $this->_SiteName,
            );
            $message = $this->_renderNotification($txt_subject, $txt_body, $notificationValues, $event);
            $data->subject    = $message->subject;
            $data->body       = $message->body;
            $data->htmlbody   = $message->htmlbody;
            $data->recipients = $recipients['all'];
            $this->_attachNotificationContext($data, $txt_subject, $txt_body, $notificationValues, $event, 'admin', 0, $notificationOptions);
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

        $query->select(array('a.id', 'a.title', 'a.alias', 'a.article_id', 'a.attribs', 'a.introtext', 'a.fulltext', 'a.datimage', 'a.image_path', 'a.dates', 'a.times', 'a.locid', 'a.published', 'a.created', 'a.modified', 'a.created_by', 'a.online_meeting_url', 'a.online_meeting_label', 'a.venue_snapshot', $case_when));
        $query->select($query->concatenate(array('a.introtext', 'a.fulltext')).' AS text');
        $query->select(array('v.venue', 'v.city', 'v.locimage', 'v.image_path AS venue_image_path'));
        if (empty($registration) && ((int)$register_id > 0)) {
            $query->select(array('r.uid', 'r.status', 'r.waiting', 'r.comment', 'r.places',
                'r.id AS registration_id', 'r.reference AS registration_reference', 'r.revision AS registration_revision'));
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
        $this->_appendParentEventContext($event);

        if (empty($registration)) {
            $registration = $event;
        }

        $event->registration_id = (int) ($registration->id ?? $event->registration_id ?? $register_id);
        $event->registration_reference = (string) ($registration->reference ?? $event->registration_reference ?? '');
        $event->registration_revision = (int) ($registration->revision ?? $event->registration_revision ?? 1);

        if (!empty($registration->waiting)) {
            return true;
        }

        // check if currrent user handles on behalf of
        $attendeeid = !empty($registration->guest_email) ? 0 : (!empty($registration->uid) ? $registration->uid : $userid);
        if (!empty($registration->guest_email)) {
            $attendeename = $registration->guest_name;
        } elseif ($attendeeid != $userid) {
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
        if (empty($attendeeid) && !empty($registration->guest_email)) {
            $email = filter_var($registration->guest_email, FILTER_VALIDATE_EMAIL);
            $recipients['user'] = !empty($send_to['user']) && $email ? [$email] : false;
        }

        #####################
        ## SENDMAIL - USER ##
        #####################

        if (!empty($recipients['user'])) {
            $data            = new stdClass();
            if ($attendeeid != $userid) {
                if ($hasComment) {
                    $txt_body = 'PLG_JEM_MAILER_USER_UNREG_ONBEHALF_BODY_B';
                } else {
                    $txt_body = 'PLG_JEM_MAILER_USER_UNREG_ONBEHALF_BODY_A';
                }
            } else {
                if ($hasComment) {
                    $txt_body = 'PLG_JEM_MAILER_USER_UNREG_BODY_A';
                } else {
                    $txt_body = 'PLG_JEM_MAILER_USER_UNREG_BODY_9';
                }
            }
            $txt_subject = 'PLG_JEM_MAILER_USER_UNREG_SUBJECT';
            $notificationValues = array(
                'user_name'         => $attendeename,
                'actor_name'        => $username,
                'comment'           => $comment,
                'event_title'       => $event->title,
                'event_date'        => $event->dates,
                'event_time'        => $event->times,
                'venue'             => $event->venue,
                'city'              => $event->city,
                'places'            => $registration->places,
                'event_description' => $text_description,
                'event_url'         => $link,
                'reservation_url'   => $this->_reservationUrl((int) $event->registration_id),
                'site_name'         => $this->_SiteName,
            );
            $message = $this->_renderNotification($txt_subject, $txt_body, $notificationValues, $event);
            $data->subject  = $message->subject;
            $data->body     = $message->body;
            $data->htmlbody = $message->htmlbody;
            $data->receivers = $recipients['user'];
            $this->_attachNotificationContext($data, $txt_subject, $txt_body, $notificationValues, $event, 'user', $attendeeid);
            $this->_mailer($data);
        }

        #############################
        ## SENDMAIL - ALL THE REST ##
        #############################

        if (!empty($recipients['all'])) {
            $data             = new stdClass();
            if ($attendeeid != $userid) {
                if ($hasComment) {
                    $txt_body = 'PLG_JEM_MAILER_ADMIN_UNREG_ONBEHALF_BODY_A';
                } else {
                    $txt_body = 'PLG_JEM_MAILER_ADMIN_UNREG_ONBEHALF_BODY_9';
                }
            } else {
                if ($hasComment) {
                    $txt_body = 'PLG_JEM_MAILER_ADMIN_UNREG_BODY_9';
                } else {
                    $txt_body = 'PLG_JEM_MAILER_ADMIN_UNREG_BODY_8';
                }
            }
            $txt_subject = 'PLG_JEM_MAILER_ADMIN_UNREG_SUBJECT';
            $notificationValues = array(
                'user_name'         => $attendeename,
                'actor_name'        => $username,
                'comment'           => $comment,
                'event_title'       => $event->title,
                'event_date'        => $event->dates,
                'event_time'        => $event->times,
                'venue'             => $event->venue,
                'city'              => $event->city,
                'places'            => $registration->places,
                'event_description' => $text_description,
                'event_url'         => $link,
                'reservation_url'   => $this->_reservationUrl((int) $event->registration_id),
                'site_name'         => $this->_SiteName,
            );
            $message = $this->_renderNotification($txt_subject, $txt_body, $notificationValues, $event);
            $data->subject    = $message->subject;
            $data->body       = $message->body;
            $data->htmlbody   = $message->htmlbody;
            $data->recipients = $recipients['all'];
            $this->_attachNotificationContext($data, $txt_subject, $txt_body, $notificationValues, $event, 'admin', 0);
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

        $query->select(array('a.id', 'a.event_status', 'a.title', 'a.alias', 'a.article_id', 'a.attribs', 'a.introtext', 'a.fulltext', 'a.dates', 'a.times', 'a.locid', 'a.published', 'a.created', 'a.modified', 'a.created_by', 'a.online_meeting_url', 'a.online_meeting_label', 'a.venue_snapshot', 'a.datimage', 'a.image_path'));
        $query->select($query->concatenate(array('a.introtext', 'a.fulltext')).' AS text');
        $query->select(array('v.venue', 'v.city', 'v.locimage', 'v.image_path AS venue_image_path'));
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
            $this->_appendParentEventContext($event);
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
        $query->select('CASE WHEN reg.uid IS NULL THEN reg.guest_email ELSE u.email END');
        $query->from($db->quoteName('#__jem_register') . ' AS reg');
        $query->join('LEFT', '#__users AS u ON reg.uid = u.id');
        $query->join('INNER', '#__jem_events AS a ON reg.event = a.id');
        $query->where("(u.block = 0 OR (reg.uid IS NULL AND reg.guest_verified_at IS NOT NULL AND reg.guest_email <> ''))");
        $query->where(JemHelper::getEventPublicationWhere('a'));
        if ($eventIds) {
            $query->whereIn('reg.event', $eventIds);
        } elseif (!empty($venueid)) {
            $query->where('a.locid = ' . $venueid);
            $query->join('LEFT', '#__jem_venues AS l ON a.locid = l.id');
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
        $submission = (object) array(
            'kind' => 'event',
            'is_new' => (bool) $is_new,
            'item' => $event,
            'additionalDates' => $additionalDates,
            'actor_name' => $username,
        );
        foreach (array('user', 'all') as $recipientGroup) {
            if (empty($recipients[$recipientGroup])) {
                continue;
            }
            $data = new stdClass();
            $data->submission = clone $submission;
            $data->submission->recipient = $recipientGroup === 'user' ? 'user' : 'admin';
            $recipientField = $recipientGroup === 'user' ? 'receivers' : 'recipients';
            $data->{$recipientField} = $recipients[$recipientGroup];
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

        $query->select(array('id', 'published', 'venue', 'city', 'street', 'postalCode', 'url', 'country', 'locdescription', 'created', 'created_by', 'modified', 'locimage', 'image_path', $case_when));
        $query->from('#__jem_venues');
        $query->where(array('id = '.(int) $venue_id));

        $db->setQuery($query);
        if (is_null($venue = $db->loadObject())) {
            return false;
        }

        # at this point we do have a result

        $recipients = $this->_getRecipients($send_to, array('user'), 0, ($venue->created_by != $userid) ? $venue->created_by : 0, $userid, $venue_id);
        $submission = (object) array(
            'kind' => 'venue',
            'is_new' => (bool) $is_new,
            'item' => $venue,
            'actor_name' => $username,
        );
        foreach (array('user', 'all') as $recipientGroup) {
            if (empty($recipients[$recipientGroup])) {
                continue;
            }
            $data = new stdClass();
            $data->submission = clone $submission;
            $data->submission->recipient = $recipientGroup === 'user' ? 'user' : 'admin';
            $recipientField = $recipientGroup === 'user' ? 'receivers' : 'recipients';
            $data->{$recipientField} = $recipients[$recipientGroup];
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

        // A message may be queued or forwarded: restricted provider URLs never enter its snapshot.
        $onlineMeetingUrl = JemOnlineMeeting::restricted($event) && !empty($event->online_meeting_url)
            ? JemHelperRoute::getAbsoluteSiteRoute(JemOnlineMeeting::route((int) $event->id))
            : $this->_getOnlineMeetingUrl($event);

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
     * Add programme context to mail subjects and bodies for subevents.
     *
     * @param   object  $event  Event data.
     *
     * @return  void
     */
    private function _appendParentEventContext($event)
    {
        if (empty($event) || empty($event->id)) {
            return;
        }

        $db = Factory::getContainer()->get('DatabaseDriver');
        $query = $db->getQuery(true)
            ->select('parent.title')
            ->from($db->quoteName('#__jem_events', 'child'))
            ->join('INNER', $db->quoteName('#__jem_events', 'parent') . ' ON parent.id = child.parent_event_id')
            ->where('child.id = ' . (int) $event->id);
        $db->setQuery($query);
        $parentTitle = trim((string) $db->loadResult());

        if ($parentTitle !== '') {
            $event->title = Text::sprintf('PLG_JEM_MAILER_SUBEVENT_TITLE', (string) $event->title, $parentTitle);
        }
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
     * Build the frontend link for an existing reservation.
     *
     * @param int $registrationId Reservation identifier.
     *
     * @return string Absolute URL, or an empty string when there is no reservation.
     */
    private function _reservationUrl($registrationId)
    {
        if ((int) $registrationId < 1) {
            return '';
        }

        return JEMHelperRoute::getAbsoluteSiteRoute(
            'index.php?option=com_jem&view=registration&id=' . (int) $registrationId
        );
    }

    /**
     * Add the immutable business context consumed by the persistent delivery
     * path. Existing public JEM Mailer events and their arguments stay intact.
     */
    private function _attachNotificationContext(
        $data,
        $subjectKey,
        $bodyKey,
        array $values,
        $event,
        $recipientType,
        $recipientUserId = 0,
        array $options = array()
    ) {
        if ($event !== null) {
            $values['event_image_url'] = $this->_notificationImageUrl($event->datimage ?? '', 'event', $event->image_path ?? '');
            $values['venue_image_url'] = $this->_notificationImageUrl($event->locimage ?? '', 'venue', $event->venue_image_path ?? '');
            $values['venue_configuration'] = JemVenueSnapshot::summary($event);
        } else {
            $values += array('event_image_url' => '', 'venue_image_url' => '', 'venue_configuration' => '');
        }
        $definition = JemNotificationTemplateCatalog::findByLanguageKeys($subjectKey, $bodyKey);
        $data->notification = (object) array(
            'subject_key' => (string) $subjectKey,
            'body_key' => (string) $bodyKey,
            'values' => $values,
            'event_datetime' => $event === null ? null : array(
                'date' => $event->dates ?? '',
                'time' => $event->times ?? '',
            ),
            'registration_id' => (int) ($event->registration_id ?? 0),
            'registration_reference' => (string) ($event->registration_reference ?? ''),
            'revision' => max(1, (int) ($event->registration_revision ?? 1)),
            'event_id' => (int) ($event->id ?? 0),
            'notification_type' => (string) ($definition['workflow'] ?? 'registration'),
            'recipient_type' => (string) $recipientType,
            'recipient_user_id' => (int) $recipientUserId,
            'source' => (string) ($options['source'] ?? 'automatic'),
            'created_by' => (int) ($options['created_by'] ?? Factory::getApplication()->getIdentity()->id),
            'resend_of' => (int) ($options['resend_of'] ?? 0),
            'force_unique' => !empty($options['force_unique']),
        );
    }

    /**
     * Queue a relocation notice from immutable audit data through the normal Mailer pipeline.
     * @param int $id Current reservation ID.
     * @return bool Whether the notification was queued, including an idempotent retry.
     */
    public function onJemRegistrationRelocated(int $id): bool
    {
        require_once JPATH_SITE . '/components/com_jem/classes/money.class.php';
        $db = Factory::getContainer()->get('DatabaseDriver');
        $row = $db->setQuery('SELECT * FROM #__jem_register WHERE id=' . $id)->loadObject();
        if (!$row) {
            return false;
        }
        $history = $db->setQuery('SELECT * FROM #__jem_register_history WHERE registration_id=' . $id
            . ' AND revision=' . (int) $row->revision . " AND action='relocated' ORDER BY id DESC")->loadObject();
        if (!$history || !$history->change_snapshot) {
            return false;
        }
        $change = json_decode($history->change_snapshot, true, 512, JSON_THROW_ON_ERROR);
        $service = new JemNotificationService($db);
        $owner = !empty($row->uid) ? Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById((int) $row->uid) : null;
        $email = $owner ? $owner->email : $row->guest_email;
        $name = $owner ? $owner->name : $row->guest_name;
        $language = $service->resolveRecipientLanguage((int) $row->uid, $email);
        $lang = Language::getInstance($language->resolved);
        $lang->load('com_jem', JPATH_SITE, 'en-GB', true);
        $lang->load('com_jem', JPATH_SITE, $language->resolved, true);
        require_once JPATH_SITE . '/components/com_jem/classes/relocationnotice.class.php';
        $values = ['user_name' => $name, 'event_title' => $change['event_title'], 'places' => $row->places,
            'comment' => JemRelocationNotice::details($change, static fn ($key) => $lang->_($key)), 'site_name' => $this->_SiteName];
        $values = JemNotificationTemplateService::localiseEventValues(
            $values, (int) $row->event, (string) $language->resolved, $language->user
        );
        $message = $this->_renderNotification('PLG_JEM_MAILER_RELOCATION_SUBJECT', 'PLG_JEM_MAILER_RELOCATION_BODY', $values, null, $language->resolved);
        $spec = (object) ['recipient_user_id' => (int) $row->uid, 'registration_id' => $id, 'revision' => (int) $row->revision];
        $attachments = $this->_ticketAttachments($spec, 'user', $email, $language->resolved);
        if (!$owner && !empty($row->invitation_key)) {
            require_once JPATH_SITE . '/components/com_jem/classes/ticketservice.class.php';
            require_once JPATH_SITE . '/components/com_jem/classes/ticketpdf.class.php';
            $attachments = JemTicketPdf::attachments((new JemTicketService($db))->invitationDocument($row, $language->resolved), $language->resolved);
        }
        $service->create(['registration_id' => $id, 'registration_reference' => $row->reference,
            'revision' => (int) $row->revision, 'event_id' => (int) $row->event,
            'notification_type' => 'relocation', 'recipient_type' => 'user', 'recipient_user_id' => (int) $row->uid,
            'recipient_name' => $name, 'recipient_email' => $email, 'resolved_language' => $language->resolved,
            'template_id' => $message->template_id, 'subject' => $message->subject,
            'body' => $message->body, 'htmlbody' => $message->htmlbody, 'attachments' => $attachments,
            'idempotency_key' => hash('sha256', 'relocation|' . $row->reference . '|' . $row->revision),
            'payload' => ['relocation' => $change], 'source' => 'administrator.attendee.relocation',
            'created_by' => (int) $history->actor_user_id]);
        return true;
    }

    /**
     * Queue one personalised invitation or response, without invoking transport in the request.
     * @param array $rows Same-recipient invitation rows, possibly covering a series.
     * @param string $token Email capability; never a ticket locator. @param string $action Lifecycle action.
     * @return bool Whether the notification snapshot was queued successfully.
     */
    public function onJemInvitationNotification(array $rows, string $token, string $action): bool
    {
        if (!$rows) {
            return false;
        }
        if ($action === 'invitation') {
            require_once JPATH_SITE . '/components/com_jem/classes/registrationaccesspolicy.class.php';
            $db = Factory::getContainer()->get('DatabaseDriver');
            require_once JPATH_SITE . '/components/com_jem/classes/invitationaccess.class.php';
            $recipientAccess = new JemInvitationAccess($db);
            foreach ($rows as $registration) {
                $event = $db->setQuery('SELECT * FROM #__jem_events WHERE id=' . (int) $registration->event)->loadObject();
                if (JemRegistrationAccessPolicy::invitationEventMessage($event) !== ''
                    || ((int) $registration->uid > 0 && $recipientAccess->message((int) $registration->event, (int) $registration->uid) !== '')) {
                    return false;
                }
            }
        }
        $row = reset($rows);
        $db = Factory::getContainer()->get('DatabaseDriver');
        $owner = !empty($row->uid) ? Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById((int) $row->uid) : null;
        $email = $owner ? $owner->email : $row->guest_email;
        $name = $owner ? $owner->name : $row->guest_name;
        $service = new JemNotificationService();
        $language = $service->resolveRecipientLanguage((int) $row->uid, $email);
        $eventValues = null;
        $sessions = [];
        $attachments = [];
        foreach ($rows as $registration) {
            $date = $db->setQuery('SELECT e.*, v.venue, v.city FROM #__jem_events AS e'
                . ' LEFT JOIN #__jem_venues AS v ON v.id = e.locid WHERE e.id = ' . (int) $registration->event)->loadObject();
            if (!$date) {
                return false;
            }
            $when = JemNotificationTemplateService::formatEventDateTime($date->dates, $date->times, $language->resolved);
            // The first session supplies the template fields. Each session keeps its own date and time.
            $eventValues ??= $when + [
                'event_title' => $date->title,
                'venue' => (string) $date->venue,
                'city' => (string) $date->city,
            ];
            $sessionValues = JemNotificationTemplateService::localiseEventValues(
                array('event_title' => $date->title), (int) $date->id, (string) $language->resolved, $language->user
            );
            $sessions[] = rtrim($sessionValues['event_title'] . ' — ' . $when['event_date'] . ' ' . $when['event_time']);
            if ($action === 'accepted' && (int) $registration->status === 1 && !$registration->waiting) {
                if (JemOnlineMeeting::restricted($date) && !empty($date->online_meeting_url)
                    && (int) JemHelper::globalattribs()->get('event_show_online_meeting', 1) === 1) {
                    $join = (int) $registration->uid === 0 ? JemOnlineMeeting::guestUrl($date, $registration)
                        : JemHelperRoute::getAbsoluteSiteRoute(JemOnlineMeeting::route((int) $registration->event));
                    if ($join !== '') {
                        $sessions[] = Text::_('COM_JEM_ONLINE_MEETING') . ': ' . $join;
                    }
                }
                require_once JPATH_SITE . '/components/com_jem/classes/ticketservice.class.php';
                require_once JPATH_SITE . '/components/com_jem/classes/ticketpdf.class.php';
                $ticket = (new JemTicketService($db))->invitationDocument($registration, $language->resolved);
                array_push($attachments, ...JemTicketPdf::attachments($ticket, $language->resolved));
            }
        }
        $url = $token === '' ? JEMHelperRoute::getAbsoluteSiteRoute('index.php?option=com_jem&view=event&id=' . (int) $row->event) : JEMHelperRoute::getAbsoluteSiteRoute('index.php?option=com_jem&view=invitation&invitation_token=' . rawurlencode($token));
        $notice = Text::_($row->invitation_kind === 'reserved' ? 'COM_JEM_INV_GUARANTEED_NOTICE' : 'COM_JEM_INV_OPEN_NOTICE')
            . "\n" . Text::_($row->invitation_free ? 'COM_JEM_INV_FREE_NOTICE' : 'COM_JEM_INV_PRICE_NOTICE');
        $comment = (string) $row->invitation_message;
        $values = $eventValues + ['user_name' => $name, 'actor_name' => $this->_SiteName, 'comment' => $comment,
            'invitation_message' => $comment, 'places' => (int) $row->invitation_quantity,
            'event_description' => '', 'event_url' => $url, 'reservation_url' => $url, 'site_name' => $this->_SiteName];
        $subject = 'PLG_JEM_MAILER_USER_REG_INVITATION_SUBJECT';
        $body = 'PLG_JEM_MAILER_USER_REG_INVITATION_BODY_B';
        if ($action === 'accepted') {
            $subject = 'PLG_JEM_MAILER_USER_REG' . ($row->waiting ? '_WAITING' : '') . '_SUBJECT';
            $body = 'PLG_JEM_MAILER_USER_REG_ONBEHALF' . ($row->waiting ? '_WAITING' : '') . '_BODY_B';
        } elseif ($action === 'declined') {
            $subject = 'PLG_JEM_MAILER_USER_REG_NOT_ATTEND_SUBJECT';
            $body = 'PLG_JEM_MAILER_USER_REG_ONBEHALF_NOT_ATTEND_BODY_B';
        }
        $values = JemNotificationTemplateService::localiseEventValues(
            $values, (int) $row->event, (string) $language->resolved, $language->user
        );
        $message = $this->_renderNotification($subject, $body, $values, null, $language->resolved);
        $details = Text::_('COM_JEM_INV_EMAIL_SCOPE') . ":\n" . implode("\n", $sessions) . "\n\n" . $notice;
        if ($row->invitation_expires) {
            $details .= "\n" . Text::_('COM_JEM_INV_EXPIRES') . ': '
                . HTMLHelper::_('date', $row->invitation_expires, 'Y-m-d H:i T', false);
        }
        if ($token !== '') {
            $details .= "\n\n" . Text::_('COM_JEM_INV_EMAIL_ACTION') . ":\n" . $url;
        }
        $message->body .= "\n\n" . $details;
        if ($message->htmlbody !== '') {
            $message->htmlbody .= '<p>' . nl2br(htmlspecialchars($details, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . '</p>';
        }
        $service->create(['registration_id' => (int) $row->id, 'registration_reference' => $row->reference,
            'revision' => (int) $row->revision, 'event_id' => (int) $row->event,
            'notification_type' => 'invitation_' . $action, 'recipient_type' => 'user', 'recipient_user_id' => (int) $row->uid,
            'recipient_name' => $name, 'recipient_email' => $email, 'resolved_language' => $language->resolved,
            'template_id' => $message->template_id, 'subject' => $message->subject,
            'body' => $message->body, 'htmlbody' => $message->htmlbody, 'attachments' => $attachments,
            'idempotency_key' => hash('sha256', 'invitation|' . $action . '|' . $row->invitation_key . '|' . $row->revision . '|' . implode(',', array_column($rows, 'id'))),
            'payload' => ['invitation_rows' => array_map(static fn ($item) => [
                'id' => (int) $item->id, 'revision' => (int) $item->revision,
            ], $rows)],
            'source' => 'invitation', 'created_by' => (int) $row->invitation_actor]);
        return true;
    }

    /**
     * Build an immutable, private PDF attachment for a confirmed owner notification.
     * @param object $spec Notification identity and registration revision.
     * @param string $recipientType Recipient role.
     * @param string $receiver Actual recipient address.
     * @param string $languageTag Resolved recipient language.
     * @return array Attachment snapshots, including private base64 PDF bytes.
     */
    private function _ticketAttachments($spec, string $recipientType, string $receiver, string $languageTag = ''): array
    {
        if ($recipientType !== 'user') {
            return [];
        }
        $db = Factory::getContainer()->get('DatabaseDriver');
        $row = $db->setQuery('SELECT * FROM #__jem_register WHERE id=' . (int) $spec->registration_id)->loadObject();
        if (!$row || (int) $row->revision !== (int) $spec->revision || (int) $row->uid !== (int) $spec->recipient_user_id
            || (int) $row->status !== 1 || (int) $row->waiting) {
            return [];
        }
        if ($row->uid) {
            $owner = Factory::getContainer()->get(UserFactoryInterface::class)->loadUserById((int) $row->uid);
            if ((int) $owner->id !== (int) $row->uid || $owner->block || strcasecmp(trim($receiver), trim((string) $owner->email)) !== 0) {
                return [];
            }
        } elseif (empty($row->guest_verified_at) || empty($row->guest_email)
            || strcasecmp(trim($receiver), trim($row->guest_email)) !== 0) {
            return [];
        }

        require_once JPATH_SITE . '/components/com_jem/classes/ticketservice.class.php';
        require_once JPATH_SITE . '/components/com_jem/classes/ticketpdf.class.php';
        $service = new JemTicketService($db);
        $ticket = $row->uid
            ? $service->document($row->reference, (int) $row->event, $owner, $languageTag)
            : $service->guestBookingDocument($row, $languageTag);
        return JemTicketPdf::attachments($ticket, $languageTag);
    }

    /**
     * Render one recipient language, persist the immutable snapshot and record
     * the transport attempt around the actual Joomla mail handoff.
     */
    private function _deliverPersistedNotification($data, $receiver, $recipientType, array $causes = array())
    {
        $spec = $data->notification;
        $service = new JemNotificationService();
        $language = $service->resolveRecipientLanguage(
            $recipientType === 'user' ? (int) $spec->recipient_user_id : 0,
            $receiver
        );
        $recipientUser = $language->user;
        $recipientUserId = $recipientType === 'user'
            ? (int) $spec->recipient_user_id
            : (int) ($recipientUser->id ?? 0);
        $values = JemNotificationTemplateService::localiseEventValues(
            (array) $spec->values, (int) $spec->event_id, (string) $language->resolved, $recipientUser
        );
        // Build recipient-language links when rendering each persisted notification.
        // Preserve a possible second line containing online-meeting details.
        if (Multilanguage::isEnabled() && (int) $spec->event_id > 0) {
            if (!empty($values['event_url'])) {
                $split = strpos((string) $values['event_url'], "\n");
                $extra = $split === false ? '' : substr((string) $values['event_url'], $split);
                $values['event_url'] = JEMHelperRoute::getAbsoluteSiteRoute(
                    JEMHelperRoute::getEventRoute((int) $spec->event_id, null, $language->resolved)
                ) . $extra;
            }
            if (!empty($values['reservation_url']) && (int) $spec->registration_id > 0) {
                $values['reservation_url'] = JEMHelperRoute::getAbsoluteSiteRoute(
                    'index.php?option=com_jem&view=registration&id=' . (int) $spec->registration_id
                    . '&lang=' . rawurlencode((string) $language->resolved)
                );
            }
        }
        if ($recipientType === 'user' && (int) $spec->recipient_user_id === 0) {
            $db = Factory::getContainer()->get('DatabaseDriver');
            $booking = $db->setQuery('SELECT * FROM #__jem_register WHERE id=' . (int) $spec->registration_id)->loadObject();
            if ($booking && (int) $booking->uid === 0
                && strcasecmp((string) $booking->guest_email, (string) $receiver) === 0) {
                $event = $db->setQuery('SELECT * FROM #__jem_events WHERE id=' . (int) $booking->event)->loadObject();
                if ($event && JemOnlineMeeting::restricted($event) && !empty($event->online_meeting_url)
                    && (int) JemHelper::globalattribs()->get('event_show_online_meeting', 1) === 1) {
                    $join = JemOnlineMeeting::guestUrl($event, $booking);
                    if ($join !== '') {
                        $values['event_url'] = ($values['event_url'] ?? '') . "\n" . $join;
                    }
                }
            }
        }
        if (isset($spec->event_datetime)) {
            $values = array_replace($values, JemNotificationTemplateService::formatEventDateTime(
                $spec->event_datetime['date'],
                $spec->event_datetime['time'],
                $language->resolved
            ));
        }
        $message = $this->_renderNotification(
            $spec->subject_key,
            $spec->body_key,
            $values,
            null,
            $language->resolved
        );
        $bodySuffix = $this->_recipientBecause($causes, $language->resolved);
        if ($bodySuffix !== '') {
            $message->body .= $bodySuffix;
            if ($message->htmlbody !== '') {
                $message->htmlbody .= '<p>' . nl2br(htmlspecialchars($bodySuffix, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . '</p>';
            }
        }

        $idempotencyMaterial = implode('|', array(
            'jem-notification-v1',
            (int) $spec->registration_id,
            (int) $spec->revision,
            (string) $message->template_id,
            strtolower((string) $receiver),
            (string) $recipientType,
        ));
        if (!empty($spec->force_unique)) {
            $idempotencyMaterial .= '|' . microtime(true) . '|' . bin2hex(random_bytes(8));
        }

        try {
            $notification = $service->create(array(
                'registration_id' => (int) $spec->registration_id,
                'registration_reference' => (string) $spec->registration_reference,
                'revision' => (int) $spec->revision,
                'event_id' => (int) $spec->event_id,
                'notification_type' => (string) $spec->notification_type,
                'recipient_type' => (string) $recipientType,
                'recipient_user_id' => $recipientUserId,
                'recipient_name' => (string) ($recipientUser->name ?? ''),
                'recipient_email' => (string) $receiver,
                'requested_language' => (string) $language->requested,
                'resolved_language' => (string) $language->resolved,
                'language_source' => (string) $language->source,
                'fallback_reason' => trim((string) $language->fallback_reason . ' ' . (string) $message->fallback_reason),
                'template_id' => (string) $message->template_id,
                'subject' => (string) $message->subject,
                'body' => (string) $message->body,
                'htmlbody' => (string) $message->htmlbody,
                'payload' => array(
                    'subject_key' => (string) $spec->subject_key,
                    'body_key' => (string) $spec->body_key,
                    'values' => $values,
                    'recipient_causes' => array_values($causes),
                    'revision' => (int) $spec->revision,
                ),
                'attachments' => $this->_ticketAttachments($spec, $recipientType, $receiver, $language->resolved),
                'idempotency_key' => hash('sha256', $idempotencyMaterial),
                'resend_of' => (int) $spec->resend_of,
                'source' => (string) $spec->source,
                'created_by' => (int) $spec->created_by,
            ));

            if (empty($notification->_created) && $notification->state !== JemNotificationService::STATE_QUEUED) {
                return $notification->state === JemNotificationService::STATE_SENT;
            }

            $attempt = $service->beginAttempt(
                (int) $notification->id,
                (string) $spec->source,
                (int) $spec->created_by
            );
            if (!$attempt) {
                $current = $service->getById((int) $notification->id);
                return $current && $current->state === JemNotificationService::STATE_SENT;
            }

            $error = '';
            $sent = $this->_send(
                $notification->recipient_email,
                $notification->subject,
                $notification->body,
                $notification->htmlbody,
                $error,
                json_decode((string) $notification->attachments_json, true) ?: []
            );
            $service->finishAttempt($notification->id, $attempt->id, $sent, $error);

            return $sent;
        } catch (Throwable $e) {
            JemHelper::addLogEntry(
                'Persistent notification delivery failed before transport: ' . $e->getMessage(),
                __METHOD__,
                Log::ERROR
            );
            return false;
        }
    }

    /**
     * Render a submission in the recipient's language and use the existing direct delivery.
     *
     * @param object $submission Saved item, action, recipient class and submitting user.
     * @param string $receiver Validated recipient email address.
     * @param array $causes Configured reasons for notifying this recipient.
     * @return bool Whether rendering and transport succeeded.
     */
    private function _sendSubmissionNotification($submission, string $receiver, array $causes = array()): bool
    {
        $app = Factory::getApplication();
        $originalLanguage = $app->getLanguage();
        $originalFactoryLanguage = Factory::$language;

        try {
            $resolved = (new JemNotificationService())->resolveRecipientLanguage(0, $receiver);
            $language = Factory::getContainer()->get(LanguageFactoryInterface::class)->createLanguage($resolved->resolved);
            foreach (array_unique(array('en-GB', $resolved->resolved)) as $tag) {
                $language->load('com_jem', JPATH_ADMINISTRATOR, $tag, true, false);
                $language->load('plg_jem_mailer', JPATH_ADMINISTRATOR, $tag, true, false)
                    || $language->load('plg_jem_mailer', JPATH_PLUGINS . '/jem/mailer', $tag, true, false)
                    || $language->load('plg_jem_mailer', JPATH_SITE, $tag, true, false);
            }
            $app->loadLanguage($language);
            Factory::$language = $language;
            $item = clone $submission->item;
            $kind = $submission->kind;
            $recipient = $submission->recipient;
            $action = $submission->is_new ? 'new' : 'edit';
            $subjectKey = 'PLG_JEM_MAILER_' . strtoupper($action) . '_'
                . ($recipient === 'user' ? 'USER_' : '') . strtoupper($kind) . '_MAIL';
            $bodyKey = 'PLG_JEM_MAILER_' . ($recipient === 'user' ? 'USER_MAIL_' : '')
                . strtoupper($action . '_' . $kind) . ($kind === 'event' ? '_9' : '_A');
            $timestamp = $submission->is_new ? $item->created : ($item->modified == 0 ? 'now' : $item->modified);
            $link = JEMHelperRoute::getAbsoluteSiteRoute($kind === 'event'
                ? JEMHelperRoute::getEventRoute($item->slug)
                : JEMHelperRoute::getVenueRoute($item->slug));
            $stateKey = 'PLG_JEM_MAILER_' . ($recipient === 'user' ? 'USER_MAIL_' : '') . strtoupper($kind) . '_';
            $states = array(1 => 'PUBLISHED', -2 => 'TRASHED', 0 => 'UNPUBLISHED', 2 => 'ARCHIVED');
            // Preserve the venue publication wording and event state rules.
            $state = $kind === 'venue'
                ? ($item->published ? 'PUBLISHED' : 'UNPUBLISHED')
                : ($states[(int) $item->published] ?? 'UNKNOWN');
            $publication = $state === 'PUBLISHED' ? Text::sprintf($stateKey . $state, $link) : Text::_($stateKey . $state);
            $values = array(
                'site_name' => $this->_SiteName,
                'user_name' => $submission->actor_name,
                'actor_name' => $submission->actor_name,
                'action_date' => HTMLHelper::_('date', $timestamp, Text::_('DATE_FORMAT_LC2')),
                'venue' => (string) ($item->venue ?? ''),
                'city' => (string) ($item->city ?? ''),
            );
            if ($kind === 'event') {
                $publication = $this->_appendEventStatusInfo($publication, $item);
                $publication = $this->_appendOnlineMeetingInfo($publication, $item);
                $values += array(
                    'event_title' => $item->title,
                    'event_date' => $item->dates,
                    'event_time' => $item->times,
                    'event_description' => JemMailText::fromHtml($item->text),
                    'event_url' => $link,
                );
            } else {
                $values += array(
                    'venue_website' => $item->url,
                    'street' => $item->street,
                    'postal_code' => $item->postalCode,
                    'country' => $item->country,
                    'venue_description' => JemMailText::fromHtml($item->locdescription),
                    'venue_url' => $link,
                    'venue_image_url' => $this->_notificationImageUrl($item->locimage ?? '', 'venue', $item->image_path ?? ''),
                );
            }
            if ($kind === 'event') {
                $values = JemNotificationTemplateService::localiseEventValues(
                    $values, (int) $item->id, (string) $resolved->resolved, $resolved->user
                );
            }
            $values['publication_status'] = $publication;
            $message = $this->_renderNotification($subjectKey, $bodyKey, $values, $kind === 'event' ? $item : null, $resolved->resolved);
            foreach ($submission->additionalDates ?? [] as $date) {
                $extra = JemNotificationTemplateService::localiseEventValues([
                    'event_title' => $date->title,
                    'event_description' => JemMailText::fromHtml($date->text),
                ], (int) $date->id, $resolved->resolved, $resolved->user);
                $when = JemNotificationTemplateService::formatEventDateTime($date->dates, $date->times, $resolved->resolved);
                $url = JEMHelperRoute::getAbsoluteSiteRoute(JEMHelperRoute::getEventRoute($date->slug));
                $details = $this->_appendEventStatusInfo(Text::sprintf('PLG_JEM_MAILER_EVENT_PUBLISHED', $url), $date);
                $details = $this->_appendOnlineMeetingInfo($details, $date);
                $block = $extra['event_title'] . "\n" . trim($when['event_date'] . ' ' . $when['event_time'])
                    . "\n" . trim($date->venue . ' ' . $date->city) . "\n" . $extra['event_description'] . "\n" . $details;
                $message->body .= "\n\n---\n" . $block;
                if ($message->htmlbody !== '') {
                    $message->htmlbody .= '<hr>' . nl2br(htmlspecialchars($block, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
                }
            }
            $because = $this->_recipientBecause($causes, $resolved->resolved);
            $message->body .= $because;
            if ($message->htmlbody !== '' && $because !== '') {
                $message->htmlbody .= '<p>' . nl2br(htmlspecialchars($because, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . '</p>';
            }

            return $this->_send($receiver, $message->subject, $message->body, $message->htmlbody);
        } catch (Throwable $e) {
            JemHelper::addLogEntry('Submission notification failed: ' . $e->getMessage(), __METHOD__, Log::WARNING);

            return false;
        } finally {
            $app->loadLanguage($originalLanguage);
            Factory::$language = $originalFactoryLanguage;
        }
    }

    private function _recipientBecause(array $causes, $languageTag)
    {
        $keys = array(
            'admin' => 'PLG_JEM_MAILER_RECIPIENT_BECAUSE_ADMIN',
            'creator' => 'PLG_JEM_MAILER_RECIPIENT_BECAUSE_ITEM_CREATOR',
            'ev-creator' => 'PLG_JEM_MAILER_RECIPIENT_BECAUSE_EVENT_CREATOR',
            'group' => 'PLG_JEM_MAILER_RECIPIENT_BECAUSE_GROUP_MEMBER',
            'category' => 'PLG_JEM_MAILER_RECIPIENT_BECAUSE_CATEGORY_LISTED',
            'registered' => 'PLG_JEM_MAILER_RECIPIENT_BECAUSE_ATTENDEE',
            'category_acl' => 'PLG_JEM_MAILER_RECIPIENT_BECAUSE_CATEGORY_ACL',
        );
        $labels = array();
        foreach ($causes as $cause) {
            if (isset($keys[$cause])) {
                $labels[] = JemNotificationTemplateService::translateWithEnglishFallback($keys[$cause], $languageTag);
            }
        }
        if (!$labels) {
            return '';
        }
        $template = JemNotificationTemplateService::translateWithEnglishFallback('PLG_JEM_MAILER_RECIPIENT_BECAUSE_1', $languageTag);
        return (string) sprintf($template, implode(', ', $labels));
    }

    private function _renderNotification($subjectKey, $bodyKey, array $values, $event = null, $languageTag = null)
    {
        if ($event !== null) {
            $values = array_replace($values, JemNotificationTemplateService::formatEventDateTime(
                $event->dates ?? '',
                $event->times ?? '',
                $languageTag
            ));
            $values['event_image_url'] = $this->_notificationImageUrl($event->datimage ?? '', 'event', $event->image_path ?? '');
            $values['venue_image_url'] = $this->_notificationImageUrl($event->locimage ?? '', 'venue', $event->venue_image_path ?? '');
            $values['venue_configuration'] = JemVenueSnapshot::summary($event);
        } else {
            $values += array('event_image_url' => '', 'venue_image_url' => '', 'venue_configuration' => '');
        }

        try {
            $message = JemNotificationTemplateService::renderByLanguageKeys(
                $subjectKey,
                $bodyKey,
                $values,
                $languageTag ?: Factory::getApplication()->getLanguage()->getTag()
            );

            if ($message->fallback_reason !== '') {
                JemHelper::addLogEntry(
                    'Invalid custom notification template ' . $message->template_id
                    . '; translated default used: ' . $message->fallback_reason,
                    __METHOD__,
                    Log::WARNING
                );
            }

            return $this->_appendVenueConfiguration($message, $values);
        } catch (Throwable $e) {
            $definition = JemNotificationTemplateCatalog::findByLanguageKeys($subjectKey, $bodyKey);
            if (!$definition) {
                throw $e;
            }

            JemHelper::addLogEntry(
                'Notification template service failed for ' . $definition['id']
                . '; legacy language rendering used: ' . $e->getMessage(),
                __METHOD__,
                Log::WARNING
            );

            $fallbackValues = $values + array_fill_keys($definition['allowed_tokens'], '');
            $message = (object) array(
                'template_id' => $definition['id'],
                'language'    => $languageTag ?: Factory::getApplication()->getLanguage()->getTag(),
                'custom'      => false,
                'subject'     => JemNotificationTemplateRenderer::render(Text::_($subjectKey), $fallbackValues, $definition['subject_legacy_tokens']),
                'body'        => JemNotificationTemplateRenderer::render(Text::_($bodyKey), $fallbackValues, $definition['body_legacy_tokens']),
                'htmlbody'    => '',
                'fallback_reason' => $e->getMessage(),
            );

            return $this->_appendVenueConfiguration($message, $values);
        }
    }

    /**
     * Append venue details without creating an incomplete HTML alternative.
     *
     * @param object $message Notification with plain-text and optional HTML bodies.
     * @param array  $values  Template values containing the venue configuration.
     * @return object Notification with venue details added where needed.
     */
    private function _appendVenueConfiguration($message, array $values)
    {
        $configuration = trim((string) ($values['venue_configuration'] ?? ''));
        if ($configuration === '') {
            return $message;
        }
        $label = Text::_('COM_JEM_EVENT_VENUE_CONFIGURATION');
        if (strpos((string) $message->body, $configuration) === false) {
            $message->body = rtrim((string) $message->body) . "\n\n" . $label . ': ' . $configuration;
        }
        // Without an HTML template, _send converts the complete plain-text body.
        if (
            (string) $message->htmlbody !== ''
            && strpos((string) $message->htmlbody, htmlspecialchars($configuration, ENT_QUOTES, 'UTF-8')) === false
        ) {
            $message->htmlbody = rtrim((string) $message->htmlbody)
                . '<p><strong>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . ':</strong> '
                . htmlspecialchars($configuration, ENT_QUOTES, 'UTF-8') . '</p>';
        }

        return $message;
    }

    /**
     * Build an absolute public URL for an existing local JEM image.
     */
    private function _notificationImageUrl($image, $type, $folderPath = '')
    {
        $folders = array('event' => 'events', 'venue' => 'venues');
        $image = trim(str_replace('\\', '/', (string) $image));
        if ($image === '' || !isset($folders[$type])) {
            return '';
        }

        $folderPath = trim(str_replace('\\', '/', (string) $folderPath), '/');
        if ($folderPath !== '' && preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $folderPath)) {
            return '';
        }

        $relative = strpos($image, '/') === false
            ? 'images/jem/' . $folders[$type] . '/' . ($folderPath !== '' ? $folderPath . '/' : '') . $image
            : ltrim($image, '/');

        if ($relative === '' || preg_match('#(?:^|/)\.{1,2}(?:/|$)#', $relative)) {
            return '';
        }
        if (!is_file(JPATH_SITE . '/' . $relative)) {
            return '';
        }

        $urlPath = implode('/', array_map('rawurlencode', explode('/', $relative)));

        return rtrim(Uri::root(), '/') . '/' . $urlPath;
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
                    if (isset($data->submission)) {
                        $ret = $this->_sendSubmissionNotification($data->submission, $receiver);
                        ++$sent[$ret ? 'ok' : 'failed'];
                        continue;
                    }
                    $ret = isset($data->notification)
                        ? $this->_deliverPersistedNotification(
                            $data,
                            $receiver,
                            (string) $data->notification->recipient_type
                        )
                        : $this->_send(
                            $receiver,
                            $data->subject,
                            $data->body,
                            $data->htmlbody ?? ''
                        );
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
                if (isset($data->submission)) {
                    $ret = $this->_sendSubmissionNotification($data->submission, $receiver, (array) $causes);
                    ++$sent[$ret ? 'ok' : 'failed'];
                    continue;
                }

                $why = array();
                foreach ($causes as $cause) {
                    if (array_key_exists($cause, $txt_because)) {
                        $why[] = $txt_because[$cause];
                    }
                }

                $body = $data->body;
                $htmlbody = $data->htmlbody ?? '';
                if (!empty($why)) {
                    $because = Text::sprintf('PLG_JEM_MAILER_RECIPIENT_BECAUSE_1', implode(', ', $why));
                    $body .= $because;
                    if ($htmlbody !== '') {
                        $htmlbody .= '<p>' . nl2br(htmlspecialchars($because, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')) . '</p>';
                    }
                }

                $ret = isset($data->notification)
                    ? $this->_deliverPersistedNotification(
                        $data,
                        $receiver,
                        (string) $data->notification->recipient_type,
                        (array) $causes
                    )
                    : $this->_send($receiver, $data->subject, $body, $htmlbody);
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
     * @param   string  $htmlbody   optional customised HTML body
     * @return  boolean true on success, false on error
     */
    private function _send($recipient, $subject, $body, $htmlbody = '', &$errorMessage = '', array $attachments = [])
    {
        $result = false;
        $errorMessage = '';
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
                $body_html = $htmlbody !== ''
                    ? $htmlbody
                    : nl2br(htmlspecialchars($body, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
                $mail->setBody($body_html);
                $mail->AltBody = $body;
            } else {
                $mail->setBody($body);
            }
            foreach ($attachments as $attachment) {
                $bytes = base64_decode((string) ($attachment['content_base64'] ?? ''), true);
                if ($bytes === false || !hash_equals((string) ($attachment['sha256'] ?? ''), hash('sha256', $bytes))) {
                    throw new RuntimeException('Invalid private reservation PDF attachment.');
                }
                $mail->addStringAttachment($bytes, (string) $attachment['name'], 'base64', 'application/pdf');
            }
            $mail->addRecipient($recipient);
            $ret = $mail->send();
            // Check for an error
            if ($ret instanceof Exception) {
                $errorMessage = $ret->getMessage();
                JemHelper::addLogEntry(Text::sprintf('PLG_JEM_MAILER_LOG_SEND_ERROR', $recipient) . ' : ' . $ret->getMessage(), __METHOD__ . '#' . __LINE__, Log::WARNING);
            }
            elseif (empty($ret)) {
                $errorMessage = Text::sprintf('PLG_JEM_MAILER_LOG_SEND_ERROR', $recipient);
                JemHelper::addLogEntry(Text::sprintf('PLG_JEM_MAILER_LOG_SEND_ERROR', $recipient), __METHOD__ . '#' . __LINE__, Log::WARNING);
            }
            else {
                $result = true;
            }
        }
        catch (Throwable $e) {
            $errorMessage = $e->getMessage();
            JemHelper::addLogEntry(Text::sprintf('PLG_JEM_MAILER_LOG_SEND_ERROR', $recipient) . ' : ' . $e->getMessage(), __METHOD__ . '#' . __LINE__, Log::WARNING);
        }

        return $result;
    }

    /** @param string $email Guest mailbox. @param string $title Public event. @param string $code Short-lived code. @return bool Mail accepted. */
    public function onJemGuestBookingCode(string $email, string $title, string $code): bool
    {
        $body = strtr(str_replace('\n', "\n", Text::_('PLG_JEM_MAILER_GUEST_CODE_BODY')),
            ['{event}' => $title, '{code}' => $code]);
        return $this->_send($email, Text::_('PLG_JEM_MAILER_GUEST_CODE_SUBJECT'), $body);
    }

    /** @param string $email Verified recipient. @param array $ticket Committed reservation. @return bool Documents accepted by mail transport. */
    public function onJemGuestBookingTickets(string $email, array $ticket): bool
    {
        require_once JPATH_SITE . '/components/com_jem/classes/ticketpdf.class.php';
        $body = strtr(Text::_('PLG_JEM_MAILER_GUEST_TICKET_BODY'),
            ['{event}' => $ticket['event'], '{reference}' => $ticket['reference']]);
        $error = '';
        return $this->_send($email, Text::_('PLG_JEM_MAILER_GUEST_TICKET_SUBJECT'), $body, '', $error,
            JemTicketPdf::attachments($ticket));
    }

    /**
     * Send a short-lived desk OTP without storing its plaintext in notification history.
     * @param object $holder Existing account. @param object $event Desk event. @param string $code One-use code.
     * @return bool Whether Joomla accepted mail delivery.
     */
    public function onJemDeskVerification(object $holder, object $event, string $code): bool
    {
        $body = strtr(str_replace('\n', "\n", Text::_('PLG_JEM_MAILER_DESK_OTP_BODY')), ['{name}' => $holder->name,
            '{event}' => $event->title, '{code}' => $code]);
        return $this->_send($holder->email, Text::_('PLG_JEM_MAILER_DESK_OTP_SUBJECT'), $body);
    }

    /**
     * Deliver documents for a completed desk sale using the same private PDF generator.
     * @param string $email Validated recipient. @param array $ticket Authorised current ticket snapshot.
     * @return bool Whether Joomla accepted mail delivery.
     */
    public function onJemDeskTickets(string $email, array $ticket): bool
    {
        require_once JPATH_SITE . '/components/com_jem/classes/ticketpdf.class.php';
        $body = strtr(Text::_('PLG_JEM_MAILER_DESK_TICKETS_BODY'), ['{event}' => $ticket['event'],
            '{reference}' => $ticket['reference']]);
        $error = '';
        return $this->_send($email, Text::_('PLG_JEM_MAILER_DESK_TICKETS_SUBJECT'), $body, '', $error,
            JemTicketPdf::attachments($ticket));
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
