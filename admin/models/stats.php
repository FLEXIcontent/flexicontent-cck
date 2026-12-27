<?php
/**
 * @package         FLEXIcontent
 * @version         3.3
 *
 * @author          Emmanuel Danan, Georgios Papadakis, Yannick Berges, others, see contributor page
 * @link            https://flexicontent.org
 * @copyright       Copyright © 2018, FLEXIcontent team, All Rights Reserved
 * @license         http://www.gnu.org/licenses/gpl-2.0.html GNU/GPL
 */

defined('_JEXEC') or die('Restricted access');


/**
 * FLEXIcontent Component stats Model
 *
 */
class FlexicontentModelStats extends \Joomla\CMS\MVC\Model\BaseDatabaseModel
{
	/**
	 * Rating resolution
	 *
	 * @var object
	 */
	var $_rating_resolution = null;

	/**
	 * Constructor
	 *
	 * @since 3.3.0
	 */
	public function __construct($config = array())
	{
		parent::__construct($config);

		$this->getRatingResolution();
	}

	/**
	* Method to get general stats
	*
	* @access public
	* @return array
	*/
	function getGeneralstats()
	{
		$_items = array();

		// Get total nr of items
		$query = 'SELECT count(i.id)'
			. ' FROM #__content as i'
			. ' JOIN #__categories as c ON i.catid = c.id'
			. ' WHERE c.extension="'.FLEXI_CAT_EXTENSION.'" AND c.lft >= ' . $this->_db->Quote(FLEXI_LFT_CATEGORY) . ' AND c.rgt <= ' . $this->_db->Quote(FLEXI_RGT_CATEGORY)
			;
		$this->_db->SetQuery($query);
		$_items[] = $this->_db->loadResult();


		// Get nr of all categories
		$query = 'SELECT count(id)'
			. ' FROM #__categories as c'
			. ' WHERE c.extension="'.FLEXI_CAT_EXTENSION.'" AND lft >= ' . $this->_db->Quote(FLEXI_LFT_CATEGORY) . ' AND rgt <= ' . $this->_db->Quote(FLEXI_RGT_CATEGORY)
			;
		$this->_db->SetQuery($query);
		$_items[] = $this->_db->loadResult();


		// Get nr of all tags
		$query = 'SELECT count(id) FROM #__flexicontent_tags';
		$this->_db->SetQuery($query);
		$_items[] = $this->_db->loadResult();


		// Get nr of all files
		$query = 'SELECT count(id) FROM #__flexicontent_files';
		$this->_db->SetQuery($query);
		$_items[] = $this->_db->loadResult();

		// Get nr of type
		$query = 'SELECT count(id) FROM #__flexicontent_types';
		$this->_db->SetQuery($query);
		$_items[] = $this->_db->loadResult();

		// Get nr of authors
		$query = 'SELECT COUNT(id) FROM #__users';
		$this->_db->SetQuery($query);
		$_items[] = $this->_db->loadResult();


		// Get nr of templates
		$query = 'SELECT count(DISTINCT template) FROM #__flexicontent_templates';
		$this->_db->SetQuery($query);
		$_items[] = $this->_db->loadResult();

		// Get nr of fields
		$query = 'SELECT count(id) FROM #__flexicontent_fields';
		$this->_db->SetQuery($query);
		$_items[] = $this->_db->loadResult();

		return $_items;
	}


	/**
	* Method to get items counts per month
	*
	* @access public
	* @return array
	*/
	function getItemsgraph(){
		$_items = array();

		// Get total nr of items
		$query = 'SELECT
				  COUNT(*) AS item_count,
				  DATE_FORMAT(i.created, "%Y-%m") as year_month_num,
				  MIN(DATE_FORMAT(i.created, "%Y-%b")) as year_month_text,
				  MIN(DATE_FORMAT(i.created, "%m")) as month_num,
				  MIN(DATE_FORMAT(i.created, "%b")) as month_txt

				FROM #__content AS i
				WHERE i.created > DATE_SUB(NOW(), INTERVAL 120 MONTH)
				GROUP BY DATE_FORMAT(i.created, "%Y-%m")

				';
		$this->_db->SetQuery($query);
		$_items[] = $this->_db->loadObjectList();

		return $_items;
	}


	/**
	 * Method to get popular data
	 *
	 * @access public
	 * @return array
	 */
	function getPopular()
	{
		$_df = 100 / $this->_rating_resolution;
		$query = 'SELECT (cr.rating_sum / cr.rating_count ) * '.$_df.' AS votes, i.title, i.id, i.hits'
			. ' FROM #__content AS i'
			. ' JOIN #__categories as c ON i.catid=c.id'
			. ' LEFT JOIN #__content_rating AS cr ON cr.content_id = i.id'
			. ' WHERE c.extension="'.FLEXI_CAT_EXTENSION.'" AND c.lft >= ' . $this->_db->Quote(FLEXI_LFT_CATEGORY) . ' AND c.rgt<=' . $this->_db->Quote(FLEXI_RGT_CATEGORY)
			. ' ORDER BY i.hits DESC'
			. ' LIMIT 5'
			;

		$this->_db->SetQuery($query);
		$hits = $this->_db->loadObjectList();

		return $hits;
	}

	/**
	 * Method to get popular data
	 *
	 * @access public
	 * @return array
	 */
	function getUnpopular()
	{
		$_df = 100 / $this->_rating_resolution;
		$query = 'SELECT (cr.rating_sum / cr.rating_count ) * '.$_df.' AS votes, i.title, i.id, i.hits'
			. ' FROM #__content AS i'
			. ' JOIN #__categories as c ON i.catid=c.id'
			. ' LEFT JOIN #__content_rating AS cr ON cr.content_id = i.id'
			. ' WHERE c.extension="'.FLEXI_CAT_EXTENSION.'" AND c.lft >= ' . $this->_db->Quote(FLEXI_LFT_CATEGORY) . ' AND c.rgt<=' . $this->_db->Quote(FLEXI_RGT_CATEGORY)
			. ' ORDER BY i.hits ASC'
			. ' LIMIT 5'
			;

		$this->_db->SetQuery($query);
		$hits = $this->_db->loadObjectList();

		return $hits;
	}

	/**
	 * Method to get rating data
	 *
	 * @access public
	 * @return array
	 */
	function getRating()
	{
		$_df = 100 / $this->_rating_resolution;
		$query = 'SELECT (cr.rating_sum / cr.rating_count ) * '.$_df.' AS votes, i.title, i.id'
			. ' FROM #__content AS i'
			. ' JOIN #__categories as c ON i.catid=c.id'
			. ' INNER JOIN #__content_rating AS cr ON cr.content_id = i.id'
			. ' WHERE c.extension="'.FLEXI_CAT_EXTENSION.'" AND c.lft >= ' . $this->_db->Quote(FLEXI_LFT_CATEGORY) . ' AND c.rgt<=' . $this->_db->Quote(FLEXI_RGT_CATEGORY)
			. ' ORDER BY votes DESC'
			. ' LIMIT 5'
			;

		$this->_db->SetQuery($query);
		$votes = $this->_db->loadObjectList();

		return $votes;
	}

	/**
	 * Method to get rating data
	 *
	 * @access public
	 * @return array
	 */
	function getWorstRating()
	{
		$_df = 100 / $this->_rating_resolution;
		$query = 'SELECT (cr.rating_sum / cr.rating_count ) * '.$_df.' AS votes, i.title, i.id'
			. ' FROM #__content AS i'
			. ' JOIN #__categories as c ON i.catid=c.id'
			. ' INNER JOIN #__content_rating AS cr ON cr.content_id = i.id'
			. ' WHERE c.extension="'.FLEXI_CAT_EXTENSION.'" AND c.lft >= ' . $this->_db->Quote(FLEXI_LFT_CATEGORY) . ' AND c.rgt<=' . $this->_db->Quote(FLEXI_RGT_CATEGORY)
			. ' ORDER BY votes ASC'
			. ' LIMIT 5'
			;

		$this->_db->SetQuery($query);
		$worstvotes = $this->_db->loadObjectList();

		return $worstvotes;
	}

	/**
	 * Method to get creators data
	 *
	 * @access public
	 * @return array
	 */
	function getCreators()
	{
		// One row per user name: MIN() names the user of the row, where the choice was left to the database before
		$query = 'SELECT COUNT(*) AS counter, MIN(i.created_by) AS id, ua.name, MIN(ua.username) AS username'
			. ' FROM #__content AS i'
			. ' JOIN #__categories as c ON i.catid=c.id'
			. ' LEFT JOIN #__users AS ua ON ua.id = i.created_by'
			. ' WHERE c.extension="'.FLEXI_CAT_EXTENSION.'" AND c.lft >= ' . $this->_db->Quote(FLEXI_LFT_CATEGORY) . ' AND c.rgt<=' . $this->_db->Quote(FLEXI_RGT_CATEGORY)
			. ' GROUP BY ua.name'
			. ' ORDER BY counter DESC'
			. ' LIMIT 5'
			;

		$this->_db->SetQuery($query);
		$usercreate = $this->_db->loadObjectList();

		return $usercreate;
	}

	/**
	 * Method to get editors data
	 *
	 * @access public
	 * @return array
	 */
	function getEditors()
	{
		$query = 'SELECT COUNT(*) AS counter, MIN(i.modified_by) AS id, ua.name, MIN(ua.username) AS username'
			. ' FROM #__content AS i'
			. ' JOIN #__categories as c ON i.catid=c.id'
			. ' LEFT JOIN #__users AS ua ON ua.id = i.modified_by'
			. ' WHERE c.extension="'.FLEXI_CAT_EXTENSION.'" AND i.modified_by > 0'
			. ' AND c.lft >= ' . $this->_db->Quote(FLEXI_LFT_CATEGORY) . ' AND c.rgt<=' . $this->_db->Quote(FLEXI_RGT_CATEGORY)
			. ' GROUP BY ua.name'
			. ' ORDER BY counter DESC'
			. ' LIMIT 5'
			;

		$this->_db->SetQuery($query);
		$usereditor = $this->_db->loadObjectList();

		return $usereditor;
	}

	/**
	 * Method to get favourites data
	 *
	 * @access public
	 * @return array
	 */
	function getFavoured()
	{
		$query = 'SELECT i.title, i.id, COUNT(f.itemid) AS favnr'
			. ' FROM #__content AS i'
			. ' JOIN #__categories as c ON i.catid=c.id'
			. ' INNER JOIN #__flexicontent_favourites AS f ON f.itemid = i.id AND f.type = 0'
			. ' WHERE c.extension="'.FLEXI_CAT_EXTENSION.'" AND c.lft >= ' . $this->_db->Quote(FLEXI_LFT_CATEGORY) . ' AND c.rgt<=' . $this->_db->Quote(FLEXI_RGT_CATEGORY)
			. ' GROUP BY f.itemid'
			. ' ORDER BY favnr DESC'
			. ' LIMIT 5'
			;

		$this->_db->SetQuery($query);
		$favnr = $this->_db->loadObjectList();

		return $favnr;
	}

	/**
	 * Method to get favourites data
	 * TODO: Clean up this mess
	 *
	 * @access public
	 * @return array
	 */
	function getStatestats()
	{
		//get states
		$query = 'SELECT i.state, COUNT(*) AS amount'
			. ' FROM #__content AS i'
			. ' JOIN #__categories as c ON i.catid=c.id'
			. ' WHERE c.extension="'.FLEXI_CAT_EXTENSION.'" AND c.lft >= ' . $this->_db->Quote(FLEXI_LFT_CATEGORY) . ' AND c.rgt<=' . $this->_db->Quote(FLEXI_RGT_CATEGORY)
			. ' GROUP BY i.state'
			;

		$this->_db->SetQuery($query);
		$states = $this->_db->loadObjectList();

		$total = 0;

		//initialize vars
		$collect = array();
		$collect['published'] = 0;
		$collect['unpublished'] = 0;
		$collect['archived'] = 0;
		$collect['pending'] = 0;
		$collect['open'] = 0;
		$collect['progress'] = 0;

		//count each states
		foreach ($states AS $state)
		{
			$total += (int) $state->amount;
			switch ($state->state)
			{
				case 1:
					$collect['published'] += (int) $state->amount;
					break;
				case 0:
					$collect['unpublished'] += (int) $state->amount;
					break;
				case -1:
					$collect['archived'] += (int) $state->amount;
					break;
				case -3:
					$collect['pending'] += (int) $state->amount;
					break;
				case -4:
					$collect['open'] += (int) $state->amount;
					break;
				case -5:
					$collect['progress'] += (int) $state->amount;
					break;
			}
		}

		//get percentage and label
		$val = array();
		$lab = array();
		$i = 0;
		foreach ($collect as $key => $proz)
		{
			if ($proz == 0)
			{
				unset($collect[$key]);
				continue;
			}

			$val[] = round($proz / $total * 100);

			switch ($key)
			{
				case 'published':
					$lab[] = \Joomla\CMS\Language\Text::_( 'FLEXI_PUBLISHED' ).' '.$val[$i].' %';
					break;
				case 'unpublished':
					$lab[] = \Joomla\CMS\Language\Text::_( 'FLEXI_UNPUBLISHED' ).' '.$val[$i].' %';
					break;
				case 'archived':
					$lab[] = \Joomla\CMS\Language\Text::_( 'FLEXI_ARCHIVED' ).' '.$val[$i].' %';
					break;
				case 'pending':
					$lab[] = \Joomla\CMS\Language\Text::_( 'FLEXI_PENDING' ).' '.$val[$i].' %';
					break;
				case 'open':
					$lab[] = \Joomla\CMS\Language\Text::_( 'FLEXI_TO_WRITE' ).' '.$val[$i].' %';
					break;
				case 'progress':
					$lab[] = \Joomla\CMS\Language\Text::_( 'FLEXI_IN_PROGRESS' ).' '.$val[$i].' %';
					break;
			}
			$i++;
		}

		$collect['values'] = implode(',', $val);
		$collect['labels'] = implode('|', $lab);

		return $collect;
	}

	/**
	 * Method to get votes data
	 *
	 * @access public
	 * @return array
	 */
	function getVotesstats()
	{
		// Round once, after scaling. Preserve unrated and out-of-range rows in the denominator.
		$resolution = (int) $this->_rating_resolution;
		$query = "SELECT CASE"
			. " WHEN pct IS NULL THEN 'novotes'"
			. " WHEN pct <= 0 OR pct > 100 THEN 'ignored'"
			. " WHEN pct < 20 THEN '020' WHEN pct < 40 THEN '040'"
			. " WHEN pct < 60 THEN '060' WHEN pct < 80 THEN '080' ELSE '100' END AS bucket,"
			. ' COUNT(*) AS amount FROM ('
			. ' SELECT ROUND(CAST(NULLIF(cr.rating_sum, 0) AS DECIMAL(40,15)) * 100'
			. ' / NULLIF(cr.rating_count * ' . $resolution . ', 0), 2) AS pct'
			. ' FROM #__content AS i'
			. ' JOIN #__categories as c ON i.catid=c.id'
			. ' LEFT JOIN #__content_rating AS cr ON cr.content_id = i.id'
			. ' WHERE c.extension="'.FLEXI_CAT_EXTENSION.'" AND c.lft >= ' . $this->_db->Quote(FLEXI_LFT_CATEGORY) . ' AND c.rgt<=' . $this->_db->Quote(FLEXI_RGT_CATEGORY)
			. ') AS votes GROUP BY bucket'
			;

		$this->_db->SetQuery($query);
		$votes = $this->_db->loadObjectList();
		$total = 0;

		//initialize vars
		$collect = array();
		$collect['020'] = 0;
		$collect['040'] = 0;
		$collect['060'] = 0;
		$collect['080'] = 0;
		$collect['100'] = 0;
		$collect['novotes'] = 0;
		$collect['negative'] = 0;

		foreach ($votes as $vote)
		{
			$total += (int) $vote->amount;

			if (isset($collect[$vote->bucket]))
			{
				$collect[$vote->bucket] = (int) $vote->amount;
			}
		}

		//get votes and label
		$val = array();
		$lab = array();
		$i = 0;
		foreach ($collect as $key => $value) {

			if ($value == 0) {
				unset($collect[$key]);
				continue;
			}
			$val[]	= $value;
			$proz	= round($value / $total * 100);

			switch ($key)
			{
				case '020':
					$lab[] = \Joomla\CMS\Language\Text::_( 'FLEXI_VOTES_BEETWEEN_020' ).' '.$proz.' % ('.$val[$i].')';
					break;
				case '040':
					$lab[] = \Joomla\CMS\Language\Text::_( 'FLEXI_VOTES_BEETWEEN_040' ).' '.$proz.' % ('.$val[$i].')';
					break;
				case '060':
					$lab[] = \Joomla\CMS\Language\Text::_( 'FLEXI_VOTES_BEETWEEN_060' ).' '.$proz.' % ('.$val[$i].')';
					break;
				case '080':
					$lab[] = \Joomla\CMS\Language\Text::_( 'FLEXI_VOTES_BEETWEEN_080' ).' '.$proz.' % ('.$val[$i].')';
					break;
				case '100':
					$lab[] = \Joomla\CMS\Language\Text::_( 'FLEXI_VOTES_BEETWEEN_100' ).' '.$proz.' % ('.$val[$i].')';
					break;
				case 'novotes':
					$lab[] = \Joomla\CMS\Language\Text::_( 'FLEXI_NOVOTES' ).' '.$proz.' % ('.$val[$i].')';
					break;
			}

			$i++;
		}

		$collect['values'] = implode( ',', $val );
		$collect['labels'] = implode( '|', $lab );

		return $collect;
	}

	function getRatingResolution()
	{
		if ($this->_rating_resolution)
		{
			return $this->_rating_resolution;
		}

		$this->_db->setQuery('SELECT * FROM #__flexicontent_fields WHERE field_type="voting"');
		$field = $this->_db->loadObject();
		$__tblType = $type = 'flexicontent_items';
		$__tblPrefix = $prefix = '';
		$__tblDb = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		if ($__tblPrefix === 'TagsTable') {
			$item = \Joomla\CMS\Factory::getApplication()->bootComponent('com_tags')->getMVCFactory()->createTable($__tblType, 'Administrator');
		} elseif ($__tblPrefix === 'JTable') {
			$__tblClass = '\\Joomla\\CMS\\Table\\' . ucfirst($__tblType);
			$item = new $__tblClass($__tblDb);
		} else {
			$__tblClass = $__tblPrefix . ucfirst($__tblType);
			require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/' . strtolower($__tblType) . '.php';
			$item = new $__tblClass($__tblDb);
		}
		//$item->load( $id );
		FlexicontentFields::loadFieldConfig($field, $item);

		$rating_resolution = (int)$field->parameters->get('rating_resolution', 5);
		$rating_resolution = $rating_resolution >= 5   ?  $rating_resolution  :  5;
		$rating_resolution = $rating_resolution <= 100  ?  $rating_resolution  :  100;
		$this->_rating_resolution = $rating_resolution;
	}

	/**
	 * Method to get item count of published items
	 *
	 * @access public
	 * @return array
	 */
	function getItemspublish()
	{
		$query = 'SELECT COUNT(*) AS itemspub '
			. ' FROM #__content AS i'
			. ' WHERE i.state = 1'
			;

		$this->_db->SetQuery($query);
		$itemspub = $this->_db->loadObjectList();

		return $itemspub;
	}

	/**
	 * Method to get item count of unpublished items
	 *
	 * @access public
	 * @return array
	 */
	function getItemsunpublish()
	{
		$query = 'SELECT COUNT(*) AS itemsunpub '
			. ' FROM #__content AS i'
			. ' JOIN #__categories as c ON i.catid = c.id'
			. ' WHERE i.state = 0'
			;

		$this->_db->SetQuery($query);
		$itemsunpub = $this->_db->loadObjectList();

		return $itemsunpub;
	}
	/**
	 * Method to get item count of items waiting approval
	 *
	 * @access public
	 * @return array
	 */
	function getItemswaiting()
	{
		$query = 'SELECT COUNT(*) AS itemswaiting '
			. ' FROM #__content AS i'
			. ' JOIN #__categories as c ON i.catid = c.id'
			. ' WHERE i.state = -3'
			;

		$this->_db->SetQuery($query);
		$itemswaiting = $this->_db->loadObjectList();

		return $itemswaiting;
	}

	/**
	 * Method to get item count of items in progress
	 *
	 * @access public
	 * @return array
	 */
	function getItemsprogress()
	{
		$query = 'SELECT COUNT(*) AS itemsprogress '
			. ' FROM #__content AS i'
			. ' JOIN #__categories as c ON i.catid = c.id'
			. ' WHERE i.state = -5'
			;

		$this->_db->SetQuery($query);
		$itemsprogress = $this->_db->loadObjectList();

		return $itemsprogress;
	}

	/**
	 * Method to get item count of items without Meta-Description
	 *
	 * @access public
	 * @return array
	 */
	function getItemsmetadescription()
	{
		$query = 'SELECT COUNT(*) AS itemsmetadesc '
			. ' FROM #__content AS i'
			. ' JOIN #__categories as c ON i.catid = c.id'
			. ' WHERE i.metadesc = ""'
			;

		$this->_db->SetQuery($query);
		$itemsmetadesc = $this->_db->loadObjectList();

		return $itemsmetadesc;
	}

	/**
	 * Method to get without Meta Keywords
	 *
	 * @access public
	 * @return array
	 */
	function getItemsmetakeywords()
	{
		$query = 'SELECT COUNT(i.state) AS itemsmetakey '
			. ' FROM #__content AS i'
			. ' JOIN #__categories as c ON i.catid = c.id'
			. ' WHERE i.metakey = ""'
			;

		$this->_db->SetQuery($query);
		$itemsmetakey = $this->_db->loadObjectList();

		return $itemsmetakey;
	}

}
?>
