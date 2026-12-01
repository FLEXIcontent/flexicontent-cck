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

use Joomla\String\StringHelper;
require_once('flexicontent_basetable.php');

class flexicontent_reviews extends flexicontent_basetable
{
	// Non-table (private) properties
	var $_record_name = 'review';
	var $_title = 'title';
	var $_alias = null;
	var $_force_ascii_alias = false;
	var $_allow_underscore = false;

	public function __construct(& $db)
	{
		$this->_records_dbtbl  = 'flexicontent_' . $this->_record_name . 's';
		$this->_NAME = strtoupper($this->_record_name);

		parent::__construct('#__' . $this->_records_dbtbl, 'id', $db);

		// Set the alias since the column is called state
		$this->setColumnAlias('published', 'state');
	}


	/**
	 * Load a record, always with its original (not translated) title and text.
	 * On the frontend Falang replaces them with the translation of the current language,
	 * then storing the record would overwrite the original review with the translation
	 */
	public function load($keys = null, $reset = true)
	{
		$found = parent::load($keys, $reset);

		if ($found && $this->id)
		{
			$query = $this->_db->getQuery(true)
				->select('title, text')
				->from('#__flexicontent_reviews')
				->where('id = ' . (int) $this->id);

			// The 2nd argument asks the Falang database driver to not translate, other drivers ignore it
			$original = $this->_db->setQuery($query)->loadObject('stdClass', false);

			if ($original)
			{
				$this->title = $original->title;
				$this->text  = $original->text;
			}
		}

		return $found;
	}


	/**
	 * Get the language that a new review of an item is written in: the language of the item,
	 * if the item is for all languages then the current language of the visitor (frontend only)
	 *
	 * @param   int      $content_id    The id of the reviewed item
	 * @param   boolean  $use_visitor   Allow using the language of the visitor
	 *
	 * @return  string   The language tag, empty if unknown
	 */
	public static function getOriginalLanguage($content_id, $use_visitor = true)
	{
		$db  = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$app = \Joomla\CMS\Factory::getApplication();

		$language = (string) $db->setQuery('SELECT language FROM #__content WHERE id = ' . (int) $content_id)->loadResult();

		if ($language !== '' && $language !== '*')
		{
			return $language;
		}

		return $use_visitor && $app->isClient('site') ? $app->getLanguage()->getTag() : '';
	}


	// overloaded check function
	public function check()
	{
		// Language of the original title / text, set it if it is empty (the visitor's language is used only for new reviews)
		if (empty($this->language) && $this->content_id)
		{
			$this->language = static::getOriginalLanguage($this->content_id, !$this->id);
		}

		// Set submit date if it is empty
		if ( !$this->submit_date )
		{
			$datenow = \Joomla\CMS\Factory::getDate();
			$this->submit_date = $datenow->toSql();
		}

		// If edited by review submitter then also set the update_date
		if ( $this->id && $this->user_id == \Joomla\CMS\Factory::getApplication()->getIdentity()->id )
		{
			$datenow = \Joomla\CMS\Factory::getDate();
			$this->update_date = $datenow->toSql();
		}

		return true;
	}
}
