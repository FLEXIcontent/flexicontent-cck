<?php
/**
 * @package         FLEXIcontent
 * @version         5.5
 *
 * @link            https://flexicontent.org
 * @copyright       Copyright © 2026, FLEXIcontent team, All Rights Reserved
 * @license         http://www.gnu.org/licenses/gpl-2.0.html GNU/GPL
 */

defined('_JEXEC') or die;

/**
 * FLEXIcontent Discussions Controller (RAW)
 *
 * The requests with format=raw (the quick state button of the lists) load the controller from the file with the '.raw'
 * suffix, without it Joomla answers them with an error. The controller is the same one, its tasks are the same
 */
require_once JPATH_ADMINISTRATOR . DS . 'components' . DS . 'com_flexicontent' . DS . 'controllers' . DS . 'discussions.php';
