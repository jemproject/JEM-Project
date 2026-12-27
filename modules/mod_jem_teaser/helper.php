<?php
/**
 * @package    JEM
 * @subpackage JEM Teaser Module
 * @copyright  (C) 2013-2026 joomlaeventmanager.net
 * @copyright  (C) 2005-2009 Christoph Lukes
 * @license    https://www.gnu.org/licenses/gpl-3.0 GNU/GPL
 */

defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Router\Route;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Uri\Uri;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Date\Date;

BaseDatabaseModel::addIncludePath(JPATH_SITE.'/components/com_jem/models', 'JemModel');

/**
 * Module-Teaser
 */
abstract class ModJemTeaserHelper
{
    /**
     * Method to get the events
     *
     * @access public
     * @return array
     */
    public static function getList(&$params)
    {
        mb_internal_encoding('UTF-8');

        static $formats  = array('year' => 'Y', 'month' => 'F', 'day' => 'j', 'weekday' => 'l');
        static $defaults = array('year' => '&nbsp;', 'month' => '', 'day' => '?', 'weekday' => '');

        $db     = Factory::getContainer()->get('DatabaseDriver');
        $user   = JemFactory::getUser();
        $levels = $user->getAuthorisedViewLevels();

        # Retrieve Eventslist model for the data
        $model = BaseDatabaseModel::getInstance('Eventslist', 'JemModel', array('ignore_request' => true));

        # Set params for the model
        # has to go before the getItems function
        $model->setState('params', $params);

        # filter published
        #  0: unpublished
        #  1: published
        #  2: archived
        # -2: trashed

        # type:
        #  0: upcoming (not started) - dates,times > now+offset
        #  1: unfinished (not ended) - enddates,endtimes > now+offset
        #  2: archived               - no limit, but from now back to the past
        #  3: running (today)        - enddates,endtimes > today+offset AND dates,times < tomorrow+offset
        #  4: featured               - ? (same as upcoming yet)
        #  5: open date              - no limit
        $type = (int)$params->get('type');
        $offset_hours = $params->get('offset_hours', 0);
        $max_title_length = (int)$params->get('cuttitle', '25');
        $max_desc_length  = (int)$params->get('descriptionlength', 300);

        # clean parameter data
        $catids = JemHelper::getValidIds($params->get('catid'));
        $venids = JemHelper::getValidIds($params->get('venid'));
        $eventids = JemHelper::getValidIds($params->get('eventid'));
        $countryids = $params->get('couid');
        $stateloc      = $params->get('stateloc');
        $stateloc_mode = $params->get('stateloc_mode', 0);

        # Open date support
        $opendates = empty($eventids) ? 0 : 1; // allow open dates if limited to specific events
        $model->setState('filter.opendates', $opendates);

        # all upcoming or unfinished events
        if (($type == 0) || ($type == 1)) {
            $offset_minutes = JemHelper::normaliseHourOffsetMinutes($offset_hours);

            $model->setState('filter.published', 1);
            $model->setState('filter.orderby', array('a.start_utc ASC', 'a.dates ASC', 'a.times ASC', 'a.created ASC'));

            $cal_from = '(' . JemHelper::getEventDateTimeWhere('start', '>', $offset_minutes, 'a', true);
            $cal_from .= ($type == 1)
                ? ' OR ' . JemHelper::getEventDateTimeWhere('end', '>', $offset_minutes) . ')'
                : ')';
        }

        # archived events only
        elseif ($type == 2) {
            $model->setState('filter.published', 2);
            $model->setState('filter.orderby', array('a.dates DESC', 'a.times DESC', 'a.created DESC'));
            $cal_from = "";
        }

        # Events occurring on the Joomla-local date reached by the hour offset.
        elseif ($type == 3) {
            $model->setState('filter.published', 1);
            $model->setState('filter.orderby', array('a.start_utc ASC', 'a.dates ASC', 'a.times ASC', 'a.created ASC'));

            $targetDate = $db->quote(JemHelper::getJoomlaDateWithHourOffset($offset_hours));
            $cal_from = ' (a.dates <= ' . $targetDate . ' AND IFNULL(a.enddates,a.dates) >= ' . $targetDate . ')';
        }

        # featured
        elseif ($type == 4) {
            $offset_minutes = JemHelper::normaliseHourOffsetMinutes($offset_hours);

            $model->setState('filter.featured', 1);
            $model->setState('filter.orderby', array('a.start_utc ASC', 'a.dates ASC', 'a.times ASC', 'a.created ASC'));

            $cal_from  = '(' . JemHelper::getEventDateTimeWhere('start', '>', $offset_minutes);
            $cal_from .= ' OR ' . JemHelper::getEventDateTimeWhere('end', '>', $offset_minutes) . ')';
        }

        $model->setState('filter.calendar_from', $cal_from);
        $model->setState('filter.groupby', 'a.id');

        # filter category's
        if ($catids) {
            $model->setState('filter.category_id', $catids);
            $model->setState('filter.category_id.include', true);
        }

        # filter venue's
        if ($venids) {
            $model->setState('filter.venue_id', $venids);
            $model->setState('filter.venue_id.include', true);
        }

        # filter event id's
        if ($eventids) {
            $model->setState('filter.event_id', $eventids);
            $model->setState('filter.event_id.include', true);
        }

        # filter venue's state/province
        if ($stateloc) {
            $model->setState('filter.venue_state', $stateloc);
            $model->setState('filter.venue_state.mode', $stateloc_mode); // 0: exact, 1: partial
        }

        # filter country's
        if ($countryids) {
            $model->setState('filter.country_id', $countryids);
            $model->setState('filter.country_id.include', true);
        }

        # count
        $count = $params->get('count', '2');
        $model->setState('list.limit', $count);

        # date/time
        $dateFormat = $params->get('formatdate', '');
        $timeFormat = $params->get('formattime', '');
        $addSuffix  = empty($timeFormat); // if we use component's default time format we can also add corresponding suffix

        # Retrieve the available Events
        $events = $model->getItems();
        if ((int) $params->get('show_status_indicators', 1) === 1) {
            JemOutput::prepareModuleEventStatuses($events);
        }
        $associatedArticles = JemHelper::getAssociatedArticles($events, $levels);

        $module_color = $params->get('color');
        $module_fallback_color = $params->get('fallbackcolor', '#EEEEEE');
        $module_fallback_color_is_dark = self::_is_dark($module_fallback_color);
        $linkcategory = $params->get('linkcategory', 0);
        $linkvenue = $params->get('linkvenue', 0);
        $module_catcolorMode = $params->get('catcolor', 'none'); // none, text, background
        $module_venuecolorMode = $params->get('venuecolor', 'none'); // none, text, background
        $moduleStatusRibbonScale = JemOutput::moduleStatusRibbonScale($params);

        # Read More must open the full event in one action, even when the title uses Compact.
        $readMoreParams = clone $params;
        $readMoreParams->set('event_link_event_layout', 'details');

        # Loop through the result rows and prepare data
        // Keep one site-local calendar day for the whole list, independent of the selection offset.
        $today = JemHelper::getJoomlaDate();
        $lists = array();
        $i     = -1; // it's easier to increment first

        foreach ($events as $row)
        {
            $hasEventAccess = !isset($row->user_has_access_event) || (bool) $row->user_has_access_event;
            $hasVenueAccess = !isset($row->user_has_access_venue) || (bool) $row->user_has_access_venue;

            # create thumbnails if needed and receive imagedata
            $dimage = JemImage::getModuleEventImageData($row, $params, 'thumbnail');
            $limage = $row->locimage ? JemImage::flyercreator($row->locimage, 'venue') : null;

            #################
            ## DEFINE LIST ##
            #################

            $lists[++$i] = new stdClass();

            # check view access
            if ($hasEventAccess) {
                # We know that user has the privilege to view the event
                $lists[$i]->link = Route::_(JemHelper::applyEventRouteLayout(JemHelperRoute::getEventRoute($row->slug), $readMoreParams));
                $lists[$i]->linkText = Text::_('MOD_JEM_TEASER_READMORE');
            } else {
                $lists[$i]->link = Route::_('index.php?option=com_users&view=login');
                $lists[$i]->linkText = Text::_('MOD_JEM_TEASER_READMORE_REGISTER');
            }

            # cut title
            $fulltitle = htmlspecialchars($row->title, ENT_COMPAT, 'UTF-8');
            if (mb_strlen($row->title, 'UTF-8') > $max_title_length) {
                $title = htmlspecialchars(
                    mb_substr($row->title, 0, $max_title_length, 'UTF-8'),
                    ENT_COMPAT,
                    'UTF-8'
                ) . '&hellip;';
            } else {
                $title = $fulltitle;
            }

            # get category colors
            $coloredCategories = [];

            if (!empty($row->categories) && is_array($row->categories)) {
                foreach ($row->categories as $cat) {
                    // --- ID ---
                    $catId = isset($cat->id) ? (int)$cat->id : (isset($cat->catid) ? (int)$cat->catid : 0);

                    // --- alias (generate if not yet available) ---
                    if (!empty($cat->alias)) {
                        $catAlias = $cat->alias;
                    } elseif (!empty($cat->slug)) {
                        $catAlias = $cat->slug;
                    } else {
                        // Fallback: generate URL safe string from name
                        $rawName = isset($cat->catname) ? $cat->catname : (isset($cat->title) ? $cat->title : 'category');
                        $catAlias = strtolower($rawName);
                        $catAlias = preg_replace('/[^a-z0-9]+/i', '-', $catAlias);
                        $catAlias = trim($catAlias, '-');
                        if ($catAlias === '') {
                            $catAlias = 'cat-' . ($catId ?: time());
                        }
                    }

                    // --- generate link ---
                    $hasCategoryAccess = !isset($cat->user_has_access_category) || (bool) $cat->user_has_access_category;

                    if ($linkcategory && $hasCategoryAccess) {
                        $link = Route::_('index.php?option=com_jem&view=category&id=' . $catId . ':' . $catAlias, false);
                        $link = htmlspecialchars($link, ENT_QUOTES, 'UTF-8');
                    } else {
                        $link = null;
                    }

                    // --- name and color category ---
                    $catName = isset($cat->catname) ? $cat->catname : (isset($cat->title) ? $cat->title : '');
                    $escapedName = htmlspecialchars($catName, ENT_COMPAT, 'UTF-8');

                    $colorRaw = isset($cat->color) ? trim($cat->color) : '';

                    // Only accept valid hex colors (#rgb or #rrggbb) for category
                    $color = '';
                    if (preg_match('/^#([A-Fa-f0-9]{3}|[A-Fa-f0-9]{6})$/', $colorRaw)) {
                        $color = $colorRaw;
                    }

                    // --- Generate output category ---
                    $styles = '';
                    $classes = 'category-link';

                    switch ($module_catcolorMode) {
                        case 'text':
                            if ($color) {
                                $classes .= ' category-link-textcolor';
                                $isDark = self::_is_dark($color);
                                $styles = 'color:' . $color . ';';
                                if (!$isDark) {
                                    $styles .= 'font-weight:bold;';
                                }
                            }
                            break;

                        case 'background':
                            $classes .= ' category-link-bgcolor';
                            if ($color) {
                                $textColor = self::_is_dark($color) ? '#fff' : '#000';
                                $styles = 'background-color:' . $color . ';color:' . $textColor . ';padding:0.15em 0.4em;border-radius:0.25em;';
                            } else {
                                $styles = 'background-color:transparent;box-shadow:0 0 3px rgba(0,0,0,0.5);padding:0.15em 0.4em;border-radius:0.25em;';
                            }
                            break;
                    }

                    if ($module_catcolorMode !== 'none' && $styles) {
                        $styles .= 'text-decoration:none;';
                    }

                    $styleAttr = $styles ? ' style="' . $styles . '"' : '';
                    $classAttr = ' class="' . $classes . '"';

                    if ($link) {
                        $coloredCategories[] = '<a href="' . $link . '"' . $classAttr . $styleAttr . '>' . $escapedName . '</a>';
                    } else {
                        $coloredCategories[] = '<span' . $classAttr . $styleAttr . '>' . $escapedName . '</span>';
                    }
                }
            }

            $lists[$i]->eventid     = $row->id;
            $lists[$i]->event_status = $row->event_status ?? 'scheduled';
            $lists[$i]->module_event_status = $row->module_event_status ?? null;
            $lists[$i]->module_status_ribbon_scale = $moduleStatusRibbonScale;
            $lists[$i]->title       = $title;
            $lists[$i]->fulltitle   = $fulltitle;
            $lists[$i]->venue       = htmlspecialchars($row->venue ?? '', ENT_COMPAT, 'UTF-8');
            $lists[$i]->catname     = implode('<span class="catseparator"></span>', $coloredCategories);
            $lists[$i]->state       = htmlspecialchars($row->state ?? '', ENT_COMPAT, 'UTF-8');
            $lists[$i]->postalCode  = htmlspecialchars($row->postalCode ?? '', ENT_COMPAT, 'UTF-8');
            $lists[$i]->street      = htmlspecialchars($row->street ?? '', ENT_COMPAT, 'UTF-8');
            $lists[$i]->city        = htmlspecialchars($row->city ?? '', ENT_COMPAT, 'UTF-8');
            $lists[$i]->country     = htmlspecialchars($row->country ?? '', ENT_COMPAT, 'UTF-8');
            $lists[$i]->venuecolor  = !empty($row->venuecolor) ? $row->venuecolor : '';
            $lists[$i]->eventlink   = ($hasEventAccess && $params->get('linkevent', 1)) ? Route::_(JemHelper::applyEventRouteLayout(JemHelperRoute::getEventRoute($row->slug), $params)) : '';
            $lists[$i]->venuelink   = ($hasVenueAccess && $params->get('linkvenue', 1)) ? Route::_(JemHelperRoute::getVenueRoute($row->venueslug)) : '';
            $lists[$i]->articlelink = '';
            $lists[$i]->articletitle = '';
            if (!empty($row->article_id) && isset($associatedArticles[(int) $row->article_id])) {
                $articleLink = JemHelper::getAssociatedArticleLink($associatedArticles[(int) $row->article_id]);
                $lists[$i]->articlelink = $articleLink['link'];
                $lists[$i]->articletitle = $articleLink['title'];
            }
            $lists[$i]->showimageevent   = $params->get('showimageevent', 1);
            $lists[$i]->showimagevenue   = $params->get('showimagevenue', 1);
            $lists[$i]->showdescriptionevent   = $params->get('showdescriptionevent', 1);

            # time/date
            $lists[$i]->day         = self::_format_day($row, $params, $today);
            $tmpdate                = empty($row->dates) ? $defaults : self::_format_date_fields($row->dates, $formats);
            $lists[$i]->dayname     = $tmpdate['weekday']; // keep them for backward compatibility
            $lists[$i]->daynum      = $tmpdate['day'];
            $lists[$i]->month       = $tmpdate['month'];
            $lists[$i]->year        = $tmpdate['year'];
            $lists[$i]->startdate   = $tmpdate;
            $lists[$i]->enddate     = empty($row->enddates) ? $defaults : self::_format_date_fields($row->enddates, $formats);
            list($lists[$i]->date,
                $lists[$i]->time)  = self::_format_date_time($row, $params->get('datemethod', 1), $dateFormat, $timeFormat, $addSuffix, $today);
            $lists[$i]->dateinfo    = JemOutput::formatDateTime($row->dates, $row->times, $row->enddates, $row->endtimes, $dateFormat, $timeFormat, $addSuffix);
            $lists[$i]->dateschema  = JEMOutput::formatSchemaOrgDateTime($row->dates, $row->times, $row->enddates, $row->endtimes, $showTime = true, $row);

            if ($dimage == null) {
                $lists[$i]->eventimage     = Uri::base(true) . '/media/com_jem/images/blank.webp';
                $lists[$i]->eventimageorig = Uri::base(true) . '/media/com_jem/images/blank.webp';
                $lists[$i]->eventimagedisplay = Uri::base(true) . '/media/com_jem/images/blank.webp';
                $lists[$i]->eventimagestyle = '';
                $lists[$i]->eventimagecontainerstyle = '';
                $lists[$i]->eventimagewidth = 0;
                $lists[$i]->eventimageheight = 0;
                $lists[$i]->eventimagethumbfallback = false;
            } else {
                $lists[$i]->eventimage     = Uri::base(true) . '/' . $dimage['thumb'];
                $lists[$i]->eventimageorig = Uri::base(true) . '/' . $dimage['original'];
                $lists[$i]->eventimagedisplay = Uri::base(true) . '/' . $dimage['display'];
                $lists[$i]->eventimagestyle = $dimage['display_style'];
                $lists[$i]->eventimagecontainerstyle = $dimage['display_container_style'];
                $lists[$i]->eventimagewidth = (int) ($dimage['thumbwidth'] ?? $dimage['width'] ?? 0);
                $lists[$i]->eventimageheight = (int) ($dimage['thumbheight'] ?? $dimage['height'] ?? 0);
                $lists[$i]->eventimagethumbfallback = !empty($dimage['thumb_is_original']);
            }

            if ($limage == null) {
                $lists[$i]->venueimage     = Uri::base(true) . '/media/com_jem/images/blank.webp';
                $lists[$i]->venueimageorig = Uri::base(true) . '/media/com_jem/images/blank.webp';
                $lists[$i]->venueimagewidth = 0;
                $lists[$i]->venueimageheight = 0;
                $lists[$i]->venueimagethumbfallback = false;
            } else {
                $lists[$i]->venueimage     = Uri::base(true) . '/' . $limage['thumb'];
                $lists[$i]->venueimageorig = Uri::base(true) . '/' . $limage['original'];
                $lists[$i]->venueimagewidth = (int) ($limage['thumbwidth'] ?? $limage['width'] ?? 0);
                $lists[$i]->venueimageheight = (int) ($limage['thumbheight'] ?? $limage['height'] ?? 0);
                $lists[$i]->venueimagethumbfallback = !empty($limage['thumb_is_original']);
            }

            if ($max_desc_length != 1208) {
                # append <br> tags on line breaking tags so they can be stripped below
                $description = preg_replace("'<(hr[^/>]*?/|/(div|h[1-6]|li|p|tr))>'si", "$0<br>", $row->introtext);

                # strip html tags but leave <br> tags
                $description = strip_tags($description, '<br>');

                # switch <br> tags to space character
                if ($params->get('br') == 0) {
                    $description = mb_ereg_replace('<br[ /]*>', ' ', $description);
                }

                if (empty($description)) {
                    $lists[$i]->eventdescription = Text::_('MOD_JEM_TEASER_NO_DESCRIPTION');
                } elseif (mb_strlen($description) > $max_desc_length) {
                    $lists[$i]->eventdescription = mb_substr($description, 0, $max_desc_length) . '&hellip;';
                } else {
                    $lists[$i]->eventdescription = $description;
                }
            } else {
                $description = $row->introtext;
                if (empty($description)) {
                    $lists[$i]->eventdescription = Text::_('MOD_JEM_TEASER_NO_DESCRIPTION');
                } else {
                    $lists[$i]->eventdescription = $description;
                }
            }

            $lists[$i]->readmore = mb_strlen(trim($row->fulltext));

            $lists[$i]->colorclass = $module_color;
            if (($module_color == 'alpha') || (($module_color == 'category') && empty($row->categories)) || (($module_color == 'venue') && empty($row->venuecolor))) {
                $lists[$i]->color = $module_fallback_color;
                $lists[$i]->color_is_dark = $module_fallback_color_is_dark;
            }
            elseif (($module_color == 'category') && !empty($row->categories)) {
                $colors = array();
                foreach ($row->categories as $category) {
                    if (!empty($category->color)) {
                        $colors[$category->color] = $category->color;
                    }
                }

                if (count($colors) == 1) {
                    $lists[$i]->color = array_pop($colors);
                    $lists[$i]->color_is_dark = self::_is_dark($lists[$i]->color);
                } else {
                    $lists[$i]->color = $module_fallback_color;
                    $lists[$i]->color_is_dark = $module_fallback_color_is_dark;
                }
            }
            elseif ($module_color == 'venue') {
                if (!empty($row->venuecolor)) {
                    $lists[$i]->color = $row->venuecolor;
                    $lists[$i]->color_is_dark = self::_is_dark($lists[$i]->color);
                } else {
                    $lists[$i]->color = $module_fallback_color;
                    $lists[$i]->color_is_dark = $module_fallback_color_is_dark;
                }
            }

            # get category colors
            $coloredVenue = [];

            // --- name and color venues ---
            $venueName = isset($row->venue) ? $row->venue : '';
            $escapedName = htmlspecialchars($venueName, ENT_COMPAT, 'UTF-8');

            $colorRaw = isset($row->l_color) ? trim($row->l_color) : '';

            // Only accept valid hex colors (#rgb or #rrggbb) for venue
            $color = '';
            if (preg_match('/^#([A-Fa-f0-9]{3}|[A-Fa-f0-9]{6})$/', $colorRaw)) {
                $color = $colorRaw;
            }

            // --- Generate output venue ---
            $styles = '';
            $classes = 'venue-link';

            // --- generate link ---
            if ($linkvenue && $hasVenueAccess) {
                $link = Route::_('index.php?option=com_jem&view=venue&id=' . $row->locid . ':' . $row->l_alias, false);
                $link = htmlspecialchars($link, ENT_QUOTES, 'UTF-8');
            } else {
                $link = null;
            }

            switch ($module_venuecolorMode) {
                case 'text':
                    if ($color) {
                        $classes .= ' venue-link-textcolor';
                        $isDark = self::_is_dark($color);
                        $styles = 'color:' . $color . ';';
                        if (!$isDark) {
                            $styles .= 'font-weight:bold;';
                        }
                    }
                    break;

                case 'background':
                    $classes .= ' venue-link-bgcolor';
                    if ($color) {
                        $textColor = self::_is_dark($color) ? '#fff' : '#000';
                        $styles = 'background-color:' . $color . ';color:' . $textColor . ';padding:0.15em 0.4em;border-radius:0.25em;';
                    } else {
                        $styles = 'background-color:transparent;box-shadow:0 0 3px rgba(0,0,0,0.5);padding:0.15em 0.4em;border-radius:0.25em;';
                    }
                    break;
            }

            if ($module_venuecolorMode !== 'none' && $styles) {
                $styles .= 'text-decoration:none;';
            }

            $styleAttr = $styles ? ' style="' . $styles . '"' : '';
            $classAttr = ' class="' . $classes . '"';

            if ($link) {
                $coloredVenue[] = '<a href="' . $link . '"' . $classAttr . $styleAttr . '>' . $escapedName . '</a>';
            } else {
                $coloredVenue[] = '<span' . $classAttr . $styleAttr . '>' . $escapedName . '</span>';
            }

            $lists[$i]->venuename     = implode('<span class="venueseparator"></span>', $coloredVenue);


            # user has access
            $lists[$i]->user_has_access_category = $row->user_has_access_category;
            $lists[$i]->user_has_access_event = $row->user_has_access_event;
            $lists[$i]->user_has_access_venue = $row->user_has_access_venue;

            # provide custom fields
            for ($n = 1; $n <= 10; ++$n) {
                $var = 'custom' . $n;
                $lists[$i]->$var = htmlspecialchars($row->$var, ENT_COMPAT, 'UTF-8');
            }
        }

        return $lists;
    }

    /**
     * Method to decide if given color is dark.
     *
     * @access protected
     *
     * @param  string  $color  color value in form '#rgb' or '#rrggbb'
     *
     * @return bool  given color is dark (true) or not (false)
     *
     * @since  2.2.1
     */
    protected static function _is_dark($color)
    {
        $gray = false;

        # we understand '#rgb' or '#rrggbb' colors only
        # r:77, g:150, b:28
        if (strlen($color) < 5) {
            $scan = sscanf($color, '#%1x%1x%1x');
            if (is_array($scan) && count($scan) == 3) {
                $gray = (17 * $scan[0] *  77) / 255
                    + (17 * $scan[1] * 150) / 255
                    + (17 * $scan[2] *  28) / 255;
            }
        } else {
            $scan = sscanf($color, '#%2x%2x%2x');
            if (is_array($scan) && count($scan) == 3) {
                $gray = ($scan[0] *  77) / 255
                    + ($scan[1] * 150) / 255
                    + ($scan[2] *  28) / 255;
            }
        }
        return ($gray <= 160) ? 1 : 0;
    }
    /**
     * Format the day for layouts that display the separate day field.
     *
     * @param string|null $today Site-local date in Y-m-d format.
     */
    protected static function _format_day($row, &$params, ?string $today = null)
    {
        $today ??= JemHelper::getJoomlaDate();
        $today_stamp     = strtotime($today);
        $yesterday_stamp = strtotime('-1 day', $today_stamp);
        $tomorrow_stamp  = strtotime('+1 day', $today_stamp);
        $yesterday       = date('Y-m-d', $yesterday_stamp);
        $tomorrow        = date('Y-m-d', $tomorrow_stamp);

        $dates_stamp     = $row->dates ? strtotime($row->dates) : null;
        $enddates_stamp  = $row->enddates ? strtotime($row->enddates) : null;

        //check if today or tomorrow or yesterday and no current running multiday event
        if (($row->dates == $today) && empty($enddates_stamp)) {
            $result = Text::_('MOD_JEM_TEASER_TODAY');
        } elseif ($row->dates == $tomorrow) {
            $result = Text::_('MOD_JEM_TEASER_TOMORROW');
        } elseif ($row->dates == $yesterday) {
            $result = Text::_('MOD_JEM_TEASER_YESTERDAY');
        } else {
            //if daymethod show day
            if ($params->get('daymethod', 1) == 1) {
                //single day event
                $date = $row->dates ? date('l', strtotime($row->dates)) : null;
                $result = Text::sprintf('MOD_JEM_TEASER_ON_DATE', $date);

                //Upcoming multidayevent (From 16.10.2010 Until 18.10.2010)
                if (($dates_stamp > $tomorrow_stamp) && $enddates_stamp) {
                    $startdate = $row->dates ? date('l', strtotime($row->dates)) : null;
                    $result = Text::sprintf('MOD_JEM_TEASER_FROM', $startdate);
                }

                //current multidayevent (Until 18.08.2008)
                if ($row->enddates && ($enddates_stamp > $today_stamp) && ($dates_stamp <= $today_stamp)) {
                    //format date
                    $enddate = date('l', strtotime($row->enddates ?? ''));
                    $result = Text::sprintf('MOD_JEM_TEASER_UNTIL', $enddate);
                }
            } else { // show day difference
                //the event has an enddate and it's earlier than yesterday
                if ($row->enddates && ($enddates_stamp < $yesterday_stamp)) {
                    $days = round( ($today_stamp - $enddates_stamp) / 86400 );
                    $result = Text::sprintf('MOD_JEM_TEASER_ENDED_DAYS_AGO', $days);

                    //the event has an enddate and it's later than today but the startdate is today or earlier than today
                    //means a currently running event with startdate = today
                } elseif ($row->enddates && ($enddates_stamp > $today_stamp) && ($dates_stamp <= $today_stamp)) {
                    $days = round( ($enddates_stamp - $today_stamp) / 86400 );
                    $result = Text::sprintf('MOD_JEM_TEASER_DAYS_LEFT', $days);

                    //the events date is earlier than yesterday
                } elseif ($dates_stamp < $yesterday_stamp) {
                    $days = round( ($today_stamp - $dates_stamp) / 86400 );
                    $result = Text::sprintf('MOD_JEM_TEASER_DAYS_AGO', $days );

                    //the events date is later than tomorrow
                } elseif ($dates_stamp > $tomorrow_stamp) {
                    $days = round( ($dates_stamp - $today_stamp) / 86400 );
                    $result = Text::sprintf('MOD_JEM_TEASER_DAYS_AHEAD', $days);
                }
            }
        }

        return $result;
    }

    /**
     * Method to format date and time information
     *
     * @access protected
     *
     * @param  object  $row  event as got from db
     * @param  int     $method  1 for absolute date, or 2 for relative date
     * @param  string  $dateFormat format string for date (optional)
     * @param  string  $timeFormat format string for time (optional)
     * @param  bool    $addSuffix  show or hide (default) time suffix, e.g. 'h' (optional)
     * @param  string|null $today  Site-local date in Y-m-d format.
     *
     * @return array(string, string) returns date and time strings as array
     */
    protected static function _format_date_time($row, $method, $dateFormat = '', $timeFormat = '', $addSuffix = false, ?string $today = null)
    {
        if (empty($row->dates)) {
            # open date
            $date  = JemOutput::formatDateTime('', ''); // "Open date"
            $times = $row->times;
            $endtimes = $row->endtimes;
        } else {
            # Get needed timestamps and format
            $today ??= JemHelper::getJoomlaDate();
            $today_stamp     = strtotime($today);
            $yesterday_stamp = strtotime('-1 day', $today_stamp);
            $tomorrow_stamp  = strtotime('+1 day', $today_stamp);
            $yesterday       = date('Y-m-d', $yesterday_stamp);
            $tomorrow        = date('Y-m-d', $tomorrow_stamp);

            $dates_stamp     = $row->dates ? strtotime($row->dates) : null;
            $enddates_stamp  = $row->enddates ? strtotime($row->enddates) : null;

            $times = $row->times; // show starttime by default

            # datemethod show day difference
            if ($method == 2) {
                # Check if today, tomorrow, or yesterday
                if ($row->dates == $today) {
                    $date = Text::_('MOD_JEM_TEASER_TODAY');
                } elseif ($row->dates == $tomorrow) {
                    $date = Text::_('MOD_JEM_TEASER_TOMORROW');
                } elseif ($row->dates == $yesterday) {
                    $date = Text::_('MOD_JEM_TEASER_YESTERDAY');
                }
                # This one isn't very different from the DAYS AGO output but it seems
                # adequate to use different language strings here.
                #
                # The event has an enddate and it's earlier than yesterday
                elseif ($row->enddates && ($enddates_stamp < $yesterday_stamp)) {
                    $days = round(($today_stamp - $enddates_stamp) / 86400);
                    $date = Text::sprintf('MOD_JEM_TEASER_ENDED_DAYS_AGO', $days);
                    # show endtime instead of starttime
                    $times = false;
                    $endtimes = $row->endtimes;
                }
                # The event has an enddate and it's later than today but the startdate is earlier than today
                # means a currently running event
                elseif ($row->dates && $row->enddates && ($enddates_stamp > $today_stamp) && ($dates_stamp < $today_stamp)) {
                    $days = round(($today_stamp - $dates_stamp) / 86400);
                    $date = Text::sprintf('MOD_JEM_TEASER_STARTED_DAYS_AGO', $days);
                }
                # The events date is earlier than yesterday
                elseif ($row->dates && ($dates_stamp < $yesterday_stamp)) {
                    $days = round(($today_stamp - $dates_stamp) / 86400);
                    $date = Text::sprintf('MOD_JEM_TEASER_DAYS_AGO', $days);
                }
                # The events date is later than tomorrow
                elseif ($row->dates && ($dates_stamp > $tomorrow_stamp)) {
                    $days = round(($dates_stamp - $today_stamp) / 86400);
                    $date = Text::sprintf('MOD_JEM_TEASER_DAYS_AHEAD', $days);
                }
                else {
                    $date = JemOutput::formatDateTime('', ''); // Oops - say "Open date"
                }
            }
            # datemethod show date - not shown beause there is a calendar image
            else {
                ///@todo check date+time to be more acurate
                # Upcoming multidayevent (From 16.10.2008 Until 18.08.2008)
                if (($dates_stamp >= $today_stamp) && ($enddates_stamp > $dates_stamp)) {
                    $startdate = JemOutput::formatdate($row->dates, $dateFormat);
                    $enddate = JemOutput::formatdate($row->enddates, $dateFormat);
                    $date = Text::sprintf('MOD_JEM_TEASER_FROM_UNTIL', $startdate, $enddate);
                    # don't show endtime because calendar is shown
                }
                # Current multidayevent (Until 18.08.2008)
                elseif ($row->enddates && ($enddates_stamp >= $today_stamp) && ($dates_stamp < $today_stamp)) {
                    $enddate = JEMOutput::formatdate($row->enddates, $dateFormat);
                    $date = Text::sprintf('MOD_JEM_TEASER_UNTIL', $enddate);
                    # don't show endtime because calendar is shown
                }
                # Single day event
                else {
                    $startdate = JEMOutput::formatdate($row->dates, $dateFormat);
                    $date = Text::sprintf('MOD_JEM_TEASER_ON_DATE', $startdate);
                    # additionally show endtime, but on single day events only to prevent user confusion
                    if (empty($row->enddates) || $row->enddates === $row->dates) {
                        $endtimes = $row->endtimes;
                    }
                }
            }
        }

        $time  = empty($times)    ? '' : JemOutput::formattime($times, $timeFormat, $addSuffix);
        $time .= empty($endtimes) ? '' : ('&nbsp;-&nbsp;' . JemOutput::formattime($row->endtimes, $timeFormat, $addSuffix));

        return array($date, $time);
    }

    /**
     * Method to format different parts of a date as array
     *
     * @access public
     *
     * @param  mixed  date in form 'yyyy-mm-dd' or as Date object
     * @param  array  formats to get as assotiative array (e.g. 'day' => 'j'; see {@link PHP_MANUAL#date})
     *
     * @return mixed  array of formatted date parts or false
     */
    protected static function _format_date_fields($date, array $formats)
    {
        if (empty($formats)) {
            return false;
        }

        $result = array();
        $jdate = ($date instanceof Date) ? $date : new Date($date);

        foreach ($formats as $k => $v) {
            $result[$k] = $jdate->format($v, false, true);
        }

        return $result;
    }
}
