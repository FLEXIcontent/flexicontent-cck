<?php
/**
 * @package         FLEXIcontent
 * @version         5.5
 *
 * @link            https://flexicontent.org
 * @copyright       Copyright © 2026, FLEXIcontent team, All Rights Reserved
 * @license         http://www.gnu.org/licenses/gpl-2.0.html GNU/GPL
 */

defined('_JEXEC') or die('Restricted access');

require_once('flexicontent_basetable.php');

/**
 * Comments and questions of the 'discussion' field. Every comment belongs to a field (field_id), so an item can have
 * both a comments field and a questions field. A reply has a parent (parent_id) and belongs to the thread of its
 * top level comment (thread_id, a top level comment is its own thread).
 */
class flexicontent_comments extends flexicontent_basetable
{
	// Non-table (private) properties
	var $_record_name = 'comment';
	var $_title = 'text';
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
	 * Load a record, always with its original (not translated) text: on the frontend Falang may replace it with
	 * a translation, then storing the record would overwrite the original comment with the translation
	 */
	public function load($keys = null, $reset = true)
	{
		$found = parent::load($keys, $reset);

		if ($found && $this->id)
		{
			$query = $this->_db->getQuery(true)
				->select('title, text')
				->from('#__flexicontent_comments')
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


	public function check()
	{
		if (empty($this->submit_date))
		{
			$this->submit_date = \Joomla\CMS\Factory::getDate()->toSql();
		}

		if (empty($this->update_date))
		{
			$this->update_date = '1000-01-01 00:00:00';
		}

		$this->depth = max(0, (int) $this->depth);

		return true;
	}


	/**
	 * Store the record, a top level comment is its own thread
	 */
	public function store($updateNulls = false)
	{
		if (!parent::store($updateNulls))
		{
			return false;
		}

		if (!(int) $this->parent_id && (int) $this->thread_id !== (int) $this->id)
		{
			$this->thread_id = (int) $this->id;

			$this->_db->setQuery(
				'UPDATE #__flexicontent_comments SET thread_id = ' . (int) $this->id . ' WHERE id = ' . (int) $this->id
			)->execute();
		}

		return true;
	}
}
