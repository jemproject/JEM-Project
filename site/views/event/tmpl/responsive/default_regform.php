<?php
/**
 * @package    JEM
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Language\Text;
use Joomla\CMS\HTML\HTMLHelper;
use Joomla\CMS\Router\Route;

// A reviewed invitation has its own fixed terms and explicit session/series response.
if (empty($this->print) && !empty($this->registration->invitation_key) && (int) $this->registration->status === 0) {
    echo '<p><a class="btn btn-primary" href="' . htmlspecialchars(Route::_('index.php?option=com_jem&view=invitation&invitation_id='
        . (int) $this->registration->id), ENT_QUOTES, 'UTF-8') . '">' . Text::_('COM_JEM_INV_YOUR_INVITATION') . '</a></p>';
    return;
}

// The user is not already attending -> display registration form.

if ($this->showRegForm && empty($this->print)) :

    if (!empty($this->rebookingBlocked)) {
        echo '<p class="alert alert-warning">' . Text::_('COM_JEM_REBOOKING_LIMIT') . '</p>';
        return;
    }


    if (in_array((string) ($this->item->pricing_mode ?? 'classic'), array('single', 'multiple', 'priced'), true)
        || in_array((string) ($this->registration->pricing_mode ?? 'classic'), array('single', 'multiple', 'priced'), true)) {
        echo $this->loadTemplate('pricedregform');
        return;
    }

    if (($this->item->maxplaces > 0) && (($this->item->booked + $this->item->reservedplaces) >= $this->item->maxplaces) && !$this->item->waitinglist && empty($this->registration->status)) :
        ?>
        <?php echo Text::_( 'COM_JEM_EVENT_FULL_NOTICE' ); ?>

    <?php else :

        //USER
        $waitingPlacesUser = 0;
        $placesBookedUser = 0;
        $placesRegisteredUser = 0;
        $statusRegistrationUser = -1;
        $model = $this->getModel('event');

        if ($this->item->maxbookeduser != 0) {
            $placesavailableuser = $this->item->maxbookeduser;
            if ($this->registereduser !== null) {
                $placesavailableuser = $this->item->maxbookeduser - ($this->registers[$this->registereduser]->status > 0 ? $this->registers[$this->registereduser]->places : 0);
            } else if ($this->item->waitinglist && $this->registration != null) {
                if ($this->registration->status == 2) {
                    $placesavailableuser = $this->item->maxbookeduser - $this->registration->places;
                    $waitingPlacesUser = $this->registration->places;
                    $statusRegistrationUser = $this->registration->status;
                }
            }
        } else {
            $placesavailableuser = null;
        }

        //EVENT
        if ($this->item->maxplaces) {
            $placesavailableevent = $this->item->maxplaces - $this->item->booked - $this->item->reservedplaces;
            if ($placesavailableuser === null) {
                $placesavailableuser = $placesavailableevent;
            }
        } else {
            $placesavailableevent = false;
        }
        if (empty($this->waitingListPriority) && $placesavailableevent != false) {
            if ($placesavailableuser > 0 && ($placesavailableuser > $placesavailableevent)) {
                $placesavailableuser = $placesavailableevent;
            }
        }

        //BOOKED PLACES BY USER
        if ($this->registereduser !== null) {
            $statusRegistrationUser = $this->registers[$this->registereduser]->status;
            if ($statusRegistrationUser == 1) {
                $placesBookedUser = $this->registers[$this->registereduser]->places;
            } else {
                $placesBookedUser = 0;
            }
            $placesRegisteredUser = $this->registers[$this->registereduser]->places;
        }

        $seriesEvents = array();
        if ($this->item->seriesbooking) {
            $seriesEvents = $model->getListRecurrenceEventsbyId($this->item->id, $this->item->recurrence_first_id, time(), $this->user->id);
        }

        $seriesStatus = static function ($event) {
            if (!$event->waiting && $event->status == 1) {
                return Text::_('COM_JEM_ATTENDEES_ATTENDING');
            }
            if ($event->waiting == 1 && $event->status == 1) {
                return Text::_('COM_JEM_ATTENDEES_ON_WAITINGLIST');
            }
            if (!$event->status) {
                return Text::_('COM_JEM_ATTENDEES_INVITED');
            }
            if ($event->status == -1) {
                return Text::_('COM_JEM_ATTENDEES_NOT_ATTENDING');
            }

            return Text::_('COM_JEM_ATTENDEES_STATUS_UNKNOWN');
        };

        $renderSeriesSummary = function ($events) use ($seriesStatus) {
            if (empty($events)) {
                return;
            }

            echo '<div class="pt-3">' . Text::_('COM_JEM_I_WILL_NOT_GO_SERIES_4') . '</div>';
            echo '<div><table id="table-series"><thead><tr><th>' . Text::_('COM_JEM_DATE') . '</th><th>' . Text::_('COM_JEM_TITLE') . '</th><th>' . Text::_('COM_JEM_STATUS') . '</th><th>' . Text::_('COM_JEM_YOUR_PLACES') . '</th></tr></thead><tbody>';

            foreach ($events as $event) {
                $date = $event->dates . ' [' . ($event->times ? substr($event->times, 0, 5) : '') . ($event->endtimes ? '-' . substr($event->endtimes, 0, 5) : '') . ']';
                $places = !empty($event->places) ? $event->places : '-';

                echo '<tr><td nowrap>' . $date . '</td><td>' . $event->title . '</td><td>' . $seriesStatus($event) . '</td><td>' . $places . '</td></tr>';
            }

            echo '</tbody></table></div>';
            echo '<div>&nbsp;</div>';
        };
        ?>

        <form id="JEM" action="<?php echo Route::_('index.php?option=com_jem&view=event&id=' . (int)$this->item->id); ?>"  name="adminForm" id="adminForm" method="post">
            <div>
                <?php
                if ($this->isregistered === false) {
                    if ($this->item->requestanswer) {
                        echo Text::_('COM_JEM_SEND_UNREGISTRATION');
                    }
                    if ($this->item->registra == 3) {
                        echo Text::_('COM_JEM_NOT_INVITED');
                    } else {
                        echo Text::_('COM_JEM_YOU_ARE_UNREGISTERED');
                    }
                } else {
                    switch ($this->isregistered) :
                        case -1:
                            //You are NOT attending
                            echo Text::_(!empty($this->hasCancellationHistory) ? 'COM_JEM_RESERVATION_CANCELLED' : 'COM_JEM_YOU_ARE_NOT_ATTENDING');
                            break;
                        case  0:
                            //You're invited
                            echo Text::_('COM_JEM_YOU_ARE_INVITED');
                            break;
                        case  1:
                            //You're attending
                            if ($this->allowAnnulation) {
                                echo Text::_('COM_JEM_YOU_ARE_ATTENDING');
                            } else {
                                echo substr(Text::_('COM_JEM_YOU_ARE_ATTENDING'), 0,strpos(Text::_('COM_JEM_YOU_ARE_ATTENDING'), "<br>"));
                            }
                            break;
                        case  2:
                            //You're on Waitinglist
                            echo Text::_('COM_JEM_YOU_ARE_ON_WAITINGLIST');
                            break;
                        default:
                            //You didn't answer!
                            echo Text::_('COM_JEM_YOU_ARE_UNREGISTERED');
                            break;
                    endswitch;
                }

                $renderSeriesSummary($seriesEvents);
                ?>
            </div>

            <ul class="eventlist">
                <li class="jem-event jem-booking-action" onclick="document.getElementById('jem_register_event').click();">
                    <input id="jem_register_event" type="radio" name="reg_check" value="1" onclick="check(this, document.getElementById('jem_send_attend'));"
                        <?php if ($this->isregistered !== false
                            && (!empty($this->waitingListPriority) || $placesavailableevent === 0 || ($placesavailableuser === 0 && $statusRegistrationUser != 0))
                            && (!$this->item->waitinglist || ($this->item->waitinglist && ($placesBookedUser || $placesavailableuser === 0)))
                            || !$this->allowRegistration) {
                            echo 'disabled="disabled"';
                        } else {
                            echo 'checked="checked"';
                        } ?>
                    />
                    <i class="fa fa-check-circle-o fa-lg jem-registerbutton" aria-hidden="true"></i>
                    <?php

                    //FULL AND WAITLIST
                    if ((!empty($this->waitingListPriority) || ($this->item->maxplaces && ($this->item->booked + $this->item->reservedplaces) >= $this->item->maxplaces)) && $placesavailableuser !== 0) {
                        if ($this->item->waitinglist) {
                            if ($placesBookedUser) {
                                $placesavailableuser = 0;
                                echo Text::_(!empty($this->waitingListPriority) ? 'COM_JEM_WAITINGLIST_NO_EXTENSION' : 'COM_JEM_EVENT_FULL_USER_REGISTERED_NO_WAITING_LIST');
                            } else {
                                echo Text::_(!empty($this->waitingListPriority) ? 'COM_JEM_WAITINGLIST_JOIN' : 'COM_JEM_EVENT_FULL_REGISTER_TO_WAITING_LIST');
                            }
                        } else {
                            if ($placesavailableevent === 0) {
                                echo Text::_('COM_JEM_NOT_AVAILABLE_PLACES_EVENT');
                                $placesavailableuser = 0;
                            }
                        }
                    } else {
                        //Option: I will attend
                        if ($this->registereduser !== null) {
                            if (!$placesBookedUser) {
                                echo Text::_('COM_JEM_I_WILL_GO');
                            }
                        } else {
                            echo Text::_('COM_JEM_I_WILL_GO');
                            if(!$this->allowRegistration){
                                echo '<span class="badge bg-warning text-light" role="alert">' . Text::_('COM_JEM_EVENT_REGISTRATION_CLOSED') . '</span>';
                            }
                        }
                    }

                    // for this user no additional places
                    if ($placesavailableuser === 0 || $this->registration === false) {
                        echo '<span class="badge bg-warning text-light" role="alert">' . Text::_('COM_JEM_NOT_AVAILABLE_PLACES_USER') . '</span>';
                    } else {
                        // Booking places
                        if (!empty($this->capacityRegistration->enabled)) {
                            echo ' ' . Text::_('COM_JEM_CAPACITY_REGISTRATION_HELP');
                            echo '<input id="addplaces" type="hidden" name="addplaces" value="0">';
                        } elseif ($this->item->maxbookeduser > 1) {
                            echo ' ' . Text::_('COM_JEM_I_WILL_GO_2');
                            echo ' <input id="addplaces" style="text-align: center; width:auto;" type="number" name="addplaces" '
                                . 'value="' . ($placesavailableuser > 0 ? ($this->item->maxbookeduser - $placesBookedUser < $placesavailableuser ? $this->item->minbookeduser - $placesBookedUser : 1) : ($placesavailableuser ?? 1))
                                . '" max="' . ($placesavailableuser > 0 ? ($this->item->maxbookeduser - $placesBookedUser < $placesavailableuser ? $this->item->maxbookeduser - $placesBookedUser : $placesavailableuser) : ($placesavailableuser ?? ''))
                                . '" min="' . ($placesavailableuser > 0 ? ($placesBookedUser - $this->item->minbookeduser >= 0 ? 1 : $this->item->minbookeduser - $placesBookedUser) : 0) . '">';
                            if ($this->registereduser != null) {
                                //Places
                                if ($placesBookedUser && $statusRegistrationUser == 1) {
                                    echo ' ' . Text::_('COM_JEM_I_WILL_GO_3');
                                } else {
                                    //Place
                                    echo ' ' . Text::_('COM_JEM_PLACES_REG') . '.';
                                }
                            } else {
                                //Place
                                if ($this->item->maxbookeduser == $placesavailableuser) {
                                    echo ' ' . Text::_('COM_JEM_PLACES_REG') . '.';
                                } else {
                                    //Places
                                    echo ' ' . Text::_('COM_JEM_I_WILL_GO_3');
                                }
                            }
                        } else {
                            echo ' <input id="addplaces" style="text-align: center; width:auto;" type="hidden" name="addplaces" value="1">';
                        }
                    }
                    if (!empty($this->seriesRegistrationClosed) && $this->allowRegistration) {
                        echo '<div class="px-3 pt-3">' . Text::_('COM_JEM_SERIES_PERIOD_CLOSED') . '</div>';
                    } elseif (empty($this->seriesRegistrationClosed) && $this->item->seriesbooking && ($this->item->recurrence_type || !empty($this->item->series_id))) {
                        if (!empty($this->seriesOnlyNow)) {
                            echo '<input type="hidden" data-registration-action="1" name="reg_check_series" value="1">';
                            echo '<div class="alert alert-info">' . Text::_('COM_JEM_SERIES_PERIOD_ONLY') . '</div>';
                        } elseif ($this->item->singlebooking) {
                            echo '<div class="px-3 pt-3"><input data-registration-action="1" id="jem_registration_series_1" type="checkbox" name="reg_check_series"> ' . Text::_('COM_JEM_I_WILL_GO_SERIES_2') . '</div>';
                        } else {
                            echo '<div class="px-3 pt-3">' . Text::_('COM_JEM_I_WILL_GO_SERIES_3') . '</div>';
                        }
                        $preview = $model->getSeriesBookingPreview($this->item, $seriesEvents ?: []);
                        echo '<input type="hidden" name="series_revision" value="' . $preview['revision'] . '">';
                        if ($preview['dates']) {
                            echo '<div class="px-3 py-2"><strong>' . Text::_('COM_JEM_SERIES_BOOKING_DATES') . '</strong>';
                            echo '<ul class="d-flex flex-wrap gap-2 list-unstyled mb-0">';
                            foreach ($preview['dates'] as $date) {
                                echo '<li class="border rounded px-2">' . htmlspecialchars($date, ENT_QUOTES, 'UTF-8') . '</li>';
                            }
                            echo '</ul></div>';
                        } else {
                            echo '<div class="px-3">' . Text::_('COM_JEM_EVENT_REGISTRATION_CLOSED') . '</div>';
                        }
                        echo '<div class="px-3 small">' . Text::_('COM_JEM_SERIES_BOOKING_SUSPENDED_NOTICE') . '</div>';
                        echo '<div class="px-3 small">' . Text::_('COM_JEM_SERIES_BOOKING_AGE_NOTICE') . '</div>';
                    }
                    ?>
                    <?php echo $this->loadTemplate('capacityareas'); ?>
                </li>
                <?php if ($placesRegisteredUser || $waitingPlacesUser || $this->item->requestanswer) {?>
                    <li class="jem-event jem-cancellation-action" onclick="document.getElementById('jem_unregister_event')?.click();">

                        <?php if ($this->allowAnnulation || ($this->isregistered != 1) || $waitingPlacesUser) : ?>
                            <input id="jem_unregister_event" type="radio" name="reg_check" value="-1" onclick="check(this, document.getElementById('jem_send_attend'));"
                                <?php if ($this->isregistered !== false && $statusRegistrationUser>0  && $placesavailableuser==0) { echo 'checked="checked"'; } ?>
                            />
                            <i class="fa fa-times-circle-o fa-lg jem-unregisterbutton" aria-hidden="true"></i>
                            <?php
                            //Option: I don't attend
                            echo ' ' . Text::_(is_object($this->registration) && (int) $this->registration->places > 0
                            ? 'COM_JEM_CANCELLATION_ACTION' : 'COM_JEM_I_WILL_NOT_GO');
                            if ($this->registereduser !== null || $waitingPlacesUser) {
                                if ($placesRegisteredUser || $waitingPlacesUser) {
                                    if ($statusRegistrationUser == 1) {
                                        // Booked places
                                        $cancelplaces = ($placesRegisteredUser - 1 > 1 ? Text::_('COM_JEM_BOOKED_PLACES') : Text::_('COM_JEM_BOOKED_PLACE'));
                                    } else if ($statusRegistrationUser == -1) {
                                        $cancelplaces = '';
                                        //Booked places for invited users
                                    } else if ($statusRegistrationUser == 0) {
                                        $cancelplaces = ($placesRegisteredUser - 1 > 1 ? Text::_('COM_JEM_INVITED_PLACES') : Text::_('COM_JEM_INVITED_PLACE'));
                                        //Booked places for waiting users
                                    } else if ($statusRegistrationUser == 2) {
                                        $cancelplaces = ($waitingPlacesUser - 1 > 1 ? Text::_('COM_JEM_WAITING_PLACES') : Text::_('COM_JEM_WAITING_PLACE'));
                                    }

                                    //Canceling...
                                    echo ' ' . Text::_('COM_JEM_I_WILL_NOT_GO_2');
                                    echo ' <input id="cancelplaces" style="text-align: center;" type="number" name="cancelplaces" value="' . ($placesRegisteredUser ? $placesRegisteredUser : $waitingPlacesUser) . '" max="' . ($placesRegisteredUser ? $placesRegisteredUser : $waitingPlacesUser) . '" min="1">' . ' ' . $cancelplaces;
                                }
                                if ($this->item->recurrence_type || !empty($this->item->series_id)) {
                                    echo '<div class="pt-3 pl-3">' . Text::_('COM_JEM_I_WILL_NOT_GO_SERIES_1') . '</div>';
                                    if ($this->item->seriesbooking && empty($this->seriesCancellationClosed)) {
                                        if($seriesEvents) {
                                            if ($this->item->singlebooking) {
                                                echo '<div class="px-3 pt-3"> <input data-registration-action="-1" id="jem_registration_series_2" type = "checkbox"  name = "reg_check_series"> ' . Text::_('COM_JEM_I_WILL_NOT_GO_SERIES_2') . '</input ></div>';
                                            } else {
                                                echo '<div class="px-3">' . Text::_('COM_JEM_I_WILL_NOT_GO_SERIES_3') . '</div>';
                                            }
                                        }else{
                                            echo '<div class="px-3">' . Text::_('COM_JEM_I_WILL_NOT_GO_SERIES_5') . '</div>';
                                        }
                                    }
                                }
                            } else {
                                //...booked places
                                $cancelplaces = Text::_('COM_JEM_I_WILL_NOT_GO_3');
                            }
                            ?>
                        <?php else :
                            //Unregistration is not possible?>
                            <input type="radio" name="reg_dummy" value="" disabled="disabled" />
                            <i class="fa fa-times-circle-o fa-lg jem-unregisterbutton" aria-hidden="true"></i>
                            <?php echo ' ' . Text::_('COM_JEM_NOT_ALLOWED_TO_ANNULATE'); ?>
                        <?php endif; ?>
                        <?php echo $this->loadTemplate('cancellationareas'); ?>
                        <?php echo $this->loadTemplate('cancellationdeadline'); ?>
                    </li>
                <?php }

                $canSendExplicitNoAnswer = !empty($this->item->requestanswer) && $this->isregistered === false;
                $disabledOptions = (($placesavailableuser && !$this->allowRegistration) || (!$placesavailableuser && $this->allowRegistration && !$this->allowAnnulation) || (!$this->allowAnnulation && !$this->allowRegistration)) && !$canSendExplicitNoAnswer;

                //Comment?>
                <?php if (!empty($this->jemsettings->regallowcomments)) { ?>
                    <li class="jem-event jem-nopointer jem-nohover">
                        <p><?php echo Text::_('COM_JEM_OPTIONAL_COMMENT') . ':'; ?></p>
                        <div class="jem-regcomment">
                            <textarea class="inputbox" name="reg_comment" id="reg_comment" rows="3" cols="30" maxlength="255" <?php echo ($disabledOptions ? 'disabled="disabled"':'');?>><?php
                                if (is_object($this->registration) && isset($this->registration->comment)) {
                                    echo $this->escape((string) $this->registration->comment);
                                } ?></textarea>
                        </div>
                    </li>
                <?php } ?>
            </ul>
            <?php echo $this->loadTemplate('cancellation'); ?>
            <input class="btn btn-sm btn-primary" type="submit" id="jem_send_attend" name="jem_send_attend"
                <?php echo ($disabledOptions? 'disabled="disabled"':'');?>
                   value="<?php echo ($placesRegisteredUser ? Text::_('COM_JEM_SEND_REGISTER') : Text::_('COM_JEM_REGISTER')); ?>"  />

            <input type="hidden" name="rdid" value="<?php echo $this->item->did; ?>" />
            <input type="hidden" name="regid" value="<?php echo (is_object($this->registration) ? $this->registration->id : 0); ?>" />
            <input type="hidden" name="task" value="event.userregister"/>
            <?php echo HTMLHelper::_('form.token'); ?>
        </form>
    <?php
    endif; // full?

endif; // registra and not print
