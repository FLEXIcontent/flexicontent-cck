<?php
defined( '_JEXEC' ) or die( 'Restricted access' );
require_once __DIR__ . '/security.php';

use Joomla\String\StringHelper;
use Joomla\Utilities\ArrayHelper;
use Joomla\CMS\Table\Table;

/*
 * CLASS with common methods for handling interaction with DB
 */
class flexicontent_db
{
	/** Cache only deterministic, unfiltered guest lists. The page cache is independent. */
	public static function navigationColumn($db, $query, $limit = 0)
	{
		$load = static function () use ($db, $query, $limit) {
			return $db->setQuery($query, 0, $limit)->loadColumn();
		};

		global $fc_catview;
		if (!FLEXI_CACHE || !empty($fc_catview['filters_where']) || !empty($fc_catview['search'])
			|| preg_match('/\bRAND\s*\(/i', $query))
		{
			return $load();
		}

		$params = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');
		$app = \Joomla\CMS\Factory::getApplication();
		if (!$params->get('cache_guest_navigation', 0) || $app->getIdentity()->id)
		{
			return $load();
		}

		$minutes = (int) $params->get('guest_navigation_minutes', 0);
		if ($minutes < 1)
		{
			$minutes = (int) $app->get('cachetime', 15);
		}
		if ($minutes < 1) return $load();

		$group = $limit ? 'com_flexicontent_items' : 'com_flexicontent_filters';
		$cache = \Joomla\CMS\Factory::getContainer()->get(\Joomla\CMS\Cache\CacheControllerFactoryInterface::class)
			->createCacheController('callback', ['defaultgroup' => $group]);
		$cache->setCaching(true);
		$cache->setLifeTime($minutes);
		$key = hash('sha256', 'fcnav2:' . $minutes . ':' . $limit . ':' . $query);

		// Scheduled changes have no save event. Check the next transition only on
		// a miss. A site-wide deadline also covers child and multi-category lists.
		$build = static function () use ($db, $load, $minutes) {
			$now = time();
			// The category includes an item through the last second of publish_down.
			$sql = 'SELECT LEAST('
				. ' COALESCE(MIN(IF(publish_up > UTC_TIMESTAMP(), TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), publish_up), NULL)), ' . ($minutes * 60) . '),'
				. ' COALESCE(MIN(IF(publish_down >= UTC_TIMESTAMP(), TIMESTAMPDIFF(SECOND, UTC_TIMESTAMP(), publish_down) + 1, NULL)), ' . ($minutes * 60) . ')'
				. ') FROM #__flexicontent_items_tmp'
				. ' WHERE publish_up > UTC_TIMESTAMP() OR publish_down >= UTC_TIMESTAMP()';
			$seconds = (int) $db->setQuery($sql)->loadResult();
			return [$now + min($seconds, $minutes * 60), $load()];
		};

		[$expires, $rows] = $cache->get($build, [], $key);
		if ($expires <= time())
		{
			$cache->remove($key);
			return $load();
		}

		return $rows;
	}

	/** A module can narrow the menu's types. A visitor selection can narrow them further. */
	public static function searchTypes(array $types, array $scope, array $requested)
	{
		$ids = static function ($values) {
			return array_filter(array_map('intval', array_filter($values, 'is_scalar')));
		};
		$scope = $ids($scope);
		if ($scope)
		{
			$types = array_intersect_key($types, array_flip($scope));
		}
		$allowed = array_keys($types);
		$selected = array_values(array_intersect($allowed, $ids($requested)));

		if ($scope && count($allowed) === 1)
		{
			// A single module type must expose its own filters even without a visible selector.
			$selected = $allowed;
		}

		return array($types, $selected ?: $allowed, $selected, array_unique($scope));
	}

	/** Replace field-attributed basic-index text for approved item saves / indexer batches. */
	static function replaceBasicSearchIndex($item_ids, array $rows)
	{
		$item_ids = array_values(array_unique(array_filter(array_map('intval', $item_ids))));
		if (!$item_ids) return;
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$db->setQuery('DELETE FROM #__flexicontent_basicsearch_index WHERE item_id IN (' . implode(',', $item_ids) . ')')->execute();
		$prefix = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent')->get('add_search_prefix') ? 'vvv' : '';
		$values = array();
		$bytes = 0;
		foreach ($rows as $item_id => $fields)
		{
			if (!in_array((int) $item_id, $item_ids, true)) continue;
			foreach ($fields as $field_id => $text)
			{
				if (!(int) $field_id || !strlen((string) $text)) continue;
				if ($prefix) $text = preg_replace('/(\b[^\s,\.]+\b)/u', $prefix . '$0', trim($text));
				$value = '(' . (int) $item_id . ',' . (int) $field_id . ',' . $db->quote($text) . ')';
				$values[] = $value;
				$bytes += strlen($value);
				if ($bytes >= 1000000)
				{
					$db->setQuery('INSERT INTO #__flexicontent_basicsearch_index (item_id,field_id,search_index) VALUES ' . implode(',', $values))->execute();
					$values = array(); $bytes = 0;
				}
			}
		}
		if ($values) $db->setQuery('INSERT INTO #__flexicontent_basicsearch_index (item_id,field_id,search_index) VALUES ' . implode(',', $values))->execute();
	}

	/**
	 * Method to get the overridden language string (frontend in backend and backend in frontend)
	 *
	 * @return string
	 * @since 4.2
	 */
	static function fe_be_lang_override($str, $oLang = null, $use_fe = true, $use_be = true)
	{
		// static variable (array) so that we load overrides only once per language
		static $lang_overrides_site;
		static $lang_overrides_admin;
		$oLang = $oLang ?: \Joomla\CMS\Factory::getApplication()->getLanguage()->getTag();

		// Check if we have loaded the override file already, (aka we load it only once)
		if ($oLang && (!isset($lang_overrides_site[$oLang]) || !isset($lang_overrides_site[$oLang])))
		{
			$fe_file = JPATH_SITE . '/language/overrides/' . $oLang . '.override.ini';
			$be_file = JPATH_ADMINISTRATOR . '/language/overrides/' . $oLang . '.override.ini';
			$lang_overrides_site[$oLang]  = file_exists($fe_file) ? \Joomla\CMS\Language\LanguageHelper::parseIniFile($fe_file) : [];
			$lang_overrides_admin[$oLang] = file_exists($be_file) ? \Joomla\CMS\Language\LanguageHelper::parseIniFile($be_file) : [];
		}

		// Get overridden string, otherwise do not change
		$isSite   = \Joomla\CMS\Factory::getApplication()->isClient('site');
		$isAdmin  = \Joomla\CMS\Factory::getApplication()->isClient('administrator');
		$strUpper = strtoupper($str);
		$str_fe = $use_be || (!$isSite && !$isAdmin)
			? ($lang_overrides_admin[$oLang][$strUpper] ?? $str)
			: $str;
		$str_be = $use_fe || (!$isSite && !$isAdmin)
			? ($lang_overrides_site[$oLang][$strUpper] ?? $str)
			: $str;

		if ($isSite)
		{
			return $str_fe !== $str ? $str_fe : $str_be;
		}
		elseif ($isAdmin)
		{
			return $str_be !== $str ? $str_be : $str_fe;
		}
		else
		{
			// Prefer site
			return $str_fe !== $str ? $str_fe : $str_be;
		}
	}


	/**
	 * Method to set value for custom field 's common data types (INTEGER, DECIMAL(65,15), DATETIME)
	 *
	 * @return string
	 * @since 1.5
	 */
	static function setValues_commonDataTypes($obj, $all=false)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$query = 'UPDATE IGNORE #__flexicontent_fields_item_relations'
			. ' SET value_integer = CAST(value AS SIGNED), value_decimal = CAST(value AS DECIMAL(65,15)), value_datetime = CAST(value AS DATETIME) ';
		if (!$all)
		{
			if (!$obj) return;
			$keys = array();
			foreach (is_array($obj) ? $obj : array($obj) as $record)
			{
				$keys[] = sprintf('(%d,%d,%d,%d)', $record->item_id, $record->field_id, $record->valueorder, $record->suborder);
			}
			$query .= ' WHERE (item_id,field_id,valueorder,suborder) IN (' . implode(',', $keys) . ')';
		}
		$db->setQuery($query);
		$db->execute();
	}


	/**
	 * Method to verify a record has valid JSON data for the given column
	 *
	 * @return string
	 * @since 3.1
	 */
	static function check_fix_JSON_column($colname, $tblname, $idname, $id, & $attribs=null)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		// This extra may seem redudant, but it is to avoid clearing valid data, due to coding or other errors
		$db->setQuery('SELECT '.$colname.' FROM #__'.$tblname.' WHERE '.$idname.' = ' . $db->Quote($id));
		$attribs = $db->loadResult();

		try {
			$json_data = new \Joomla\Registry\Registry($attribs);
		}
		catch (Exception $e)
		{
			$attribs = '{}';
			$json_data = new \Joomla\Registry\Registry($attribs);
			$db->setQuery('UPDATE #__'.$tblname.' SET '.$colname.' = '.$db->Quote($attribs).' WHERE '.$idname.' = ' .  $db->Quote($id));
			$db->execute();
			$app = \Joomla\CMS\Factory::getApplication();
			if ($app->isClient('administrator'))
			{
				$app->enqueueMessage('Cleared bad JSON COLUMN: <b>'.$colname.'</b>, DB TABLE: <b>'.$tblname.'</b>, RECORD: <b>'.$id.'</b>', 'warning');
			}
		}

		return $json_data;
	}


	/**
	 * Method to verify a workflow association exists for given record, and add it
	 *
	 * @return string
	 * @since 3.1
	 */
	static function assign_default_WF($pk, $record = null, $extension = 'com_content.article', $stage_id = 0)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		if (!FLEXI_J40GE || !$pk) return;

		// This extra may seem redudant, but it is to avoid clearing valid data, due to coding or other errors
		if (!$record)
		{
			$query = $db->getQuery(true)
				->select('i.id AS i, wa.stage_id AS stage_id')
				->from('#__content AS i')
				->join('LEFT', '#__workflow_associations AS wa ON wa.item_id = i.id')
				->where('i.id = ' . (int) $pk);
			$record = $db->setQuery($query)->loadObject();
		}

		if ($record->stage_id === null)
		{
			if (!$stage_id)
			{
				$query = $db->getQuery(true)
					->select('ws.id AS id')
					->from('#__workflows AS w')
					->join('INNER', '#__workflow_stages AS ws ON ws.workflow_id = w.id AND ws.default = 1')
					->where('w.extension = ' . $db->Quote($extension))
					->where('w.default = 1');
				$stage_id = $db->setQuery($query)->loadResult();
			}
			if ($stage_id)
			{
				$record->stage_id = $stage_id;
				$obj = (object) array(
					'item_id' => (int) $record->id,
					'stage_id' => (int) $record->stage_id,
					'extension' => $extension,
				);
				$db->insertObject('#__workflow_associations', $obj);
			}
		}

		if (JDEBUG) \Joomla\CMS\Factory::getApplication()->enqueueMessage('Assigned item to Default Workflow', 'notice');
	}


	/**
	 * Method to get the (language filtered) name of all access levels
	 *
	 * @return string
	 * @since 1.5
	 */
	static function getAccessNames($accessid=null)
	{
		static $access_names = array();
		static $loaded = false;

		if ( $accessid!==null && isset($access_names[$accessid]) ) return $access_names[$accessid];

		// The table was read in this request already: serve the map, or the "not found" text, from memory
		if ( $loaded ) return $accessid ? 'not found access id: '.$accessid : $access_names;

		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$db->setQuery('SELECT id, title FROM #__viewlevels');
		$_arr = $db->loadObjectList();
		$loaded = true;
		$access_names = array(0=>'Public');  // zero does not exist in J2.5+ but we set it for compatibility
		foreach ($_arr as $o) $access_names[$o->id] = \Joomla\CMS\Language\Text::_($o->title);

		if ( $accessid )
			return isset($access_names[$accessid]) ? $access_names[$accessid] : 'not found access id: '.$accessid;
		else
			return $access_names;
	}


	/**
	 * Method to get the type parameters of an item
	 *
	 * @return string
	 * @since 1.5
	 */
	static function getTypeAttribs($force = false, $typeid = 0, $itemid = 0)
	{
		static $typeparams = array();
		static $item_to_type = array();
		static $_tbl_loaded = null;

		$typeid = !$typeid && isset($item_to_type[$itemid])
			? $item_to_type[$itemid]
			: $typeid;

		if (!$force && isset($typeparams[$typeid]))
		{
			return $typeparams[$typeid];
		}

		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$query	= 'SELECT t.id, t.attribs'
			. ' FROM #__flexicontent_types AS t'
			. ($itemid ? ' JOIN #__flexicontent_items_ext as ie ON ie.type_id = t.id' : '')
			. ' WHERE 1'
			. ($typeid ? ' AND t.id = ' . (int) $typeid : '')
			. ($itemid ? ' AND ie.item_id = ' . (int) $itemid : '')
			;
		$db->setQuery($query);

		// Select specific type for the given typeid or the type used by the given content itemid
		if ($typeid || $itemid)
		{
			$data = $db->loadObject();

			if (!$data)
			{
				return false;
			}

			$typeid = $data->id;
			$typeparams[$typeid] = $data->attribs;

			// If loading type of specific item then cache item to type mapping
			if ($itemid)
			{
				$item_to_type[$itemid] = $typeid;
			}

			return $typeparams[$typeid];
		}

		// Select all types
		else
		{
			if (!$_tbl_loaded)
			{
				$_tbl_loaded = true;
				$rows = $db->loadObjectList();

				foreach($rows as $data)
				{
					$typeid = $data->id;
					$typeparams[$typeid] = $data->attribs;
				}
			}

			return $typeparams;
		}
	}

	/**
	 * Method to get the nr of favourites of anitem
	 *
	 * @access	public
	 * @return	integer on success
	 * @since	1.0
	 */
	static function getFavourites($type, $item_id)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$query = '
			SELECT COUNT(id) AS favs
			FROM #__flexicontent_favourites
			WHERE itemid = '.(int)$item_id.'
				AND type = '.(int)$type;
		$db->setQuery($query);

		return $db->loadResult();
	}


	/**
	 * Method to get the nr of favourites of an user
	 *
	 * @access	public
	 * @since	1.0
	 */
	static function getFavoured($type, $item_id, $user_id)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$query = '
			SELECT COUNT(id) AS fav
			FROM #__flexicontent_favourites
			WHERE itemid = '.(int)$item_id.'
				AND userid = '.(int)$user_id.'
				AND type = '.(int)$type;
		$db->setQuery($query);

		return $db->loadResult();
	}


	/**
	 * Method to remove a favourite
	 *
	 * @access	public
	 * @return	boolean	True on success
	 * @since	1.0
	 */
	static function removefav($type, $item_id, $user_id)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$query = '
			DELETE FROM #__flexicontent_favourites
			WHERE itemid = '.(int)$item_id.'
				AND userid = '.(int)$user_id.'
				AND type = '.(int)$type;
		$db->setQuery($query);

		return $db->execute();
	}


	/**
	 * Method to add a favourite
	 *
	 * @access	public
	 * @return	boolean	True on success
	 * @since	1.0
	 */
	static function addfav($type, $item_id, $user_id)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$obj = new stdClass();
		$obj->itemid = (int)$item_id;
		$obj->userid = (int)$user_id;
		$obj->type   = (int)$type;

		return $db->insertObject('#__flexicontent_favourites', $obj);
	}


	/*
	 * Retrieve author/user configuration
	 *
	 * @return object
	 * @since 1.5
	 */
	static function getUserConfig($user_id)
	{
		static $userConfig = array();

		if (isset($userConfig[$user_id]))
		{
			return $userConfig[$user_id];
		}

		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$query = 'SELECT author_basicparams'
			. ' FROM #__flexicontent_authors_ext'
			. ' WHERE user_id = ' . $user_id;
		$authorparams = $db->setQuery($query)->loadResult();

		$userConfig[$user_id] = new \Joomla\Registry\Registry($authorparams);

		return $userConfig[$user_id];
	}


	/**
	 * The storage engine of a FLEXIcontent table, in lower case: 'myisam', 'innodb', ...
	 *
	 * @param   string  $tbl  The table name without prefix, e.g. 'flexicontent_items_ext'
	 */
	static function getTableEngine($tbl = 'flexicontent_items_ext')
	{
		static $engines = null;

		// One query per request for all FLEXIcontent tables
		if ($engines === null)
		{
			$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
			$engines = $db->setQuery(
				'SELECT t.TABLE_NAME AS name, LOWER(t.ENGINE) AS engine FROM information_schema.TABLES AS t'
				. ' WHERE t.TABLE_SCHEMA = DATABASE()'
				. '  AND t.TABLE_NAME LIKE ' . $db->quote($db->escape($db->getPrefix() . 'flexicontent_', true) . '%', false)
			)->loadAssocList('name', 'engine');
		}

		$name = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class)->getPrefix() . $tbl;

		return isset($engines[$name]) ? $engines[$name] : '';
	}


	/**
	 * The shortest word that the database adds to the FULLTEXT index of a table.
	 * MyISAM and InnoDB each have their own server setting for it (defaults: 4 and 3 characters)
	 *
	 * @param   string  $tbl  The table name without prefix
	 */
	static function getMinWordLen($tbl = 'flexicontent_items_ext')
	{
		static $lengths = array();

		$variable = self::getTableEngine($tbl) === 'innodb' ? 'innodb_ft_min_token_size' : 'ft_min_word_len';

		if (!isset($lengths[$variable]))
		{
			$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
			$_dbvariable = $db->setQuery("SHOW VARIABLES LIKE '" . $variable . "'")->loadObject();
			$lengths[$variable] = (int) @ $_dbvariable->Value;
		}

		return $lengths[$variable];
	}


	/**
	 * Whether a text search runs as LIKE %text% and not on the FULLTEXT index ("No space languages" setting).
	 *
	 * The FULLTEXT index holds text of a language that does not separate its words with spaces as whole phrases,
	 * so a word inside a phrase is never found there. With the setting enabled the LIKE search is used when
	 * - the language of the page is Chinese, Japanese or Thai, or
	 * - the searched text itself is Chinese or Japanese: a site can show its interface in another language
	 *   and hold Chinese content,
	 * unless the page language has a dictionary word splitter (Thai), which makes the index usable.
	 *
	 * @param   mixed   $like_any  The "filter_word_like_any" parameter
	 * @param   string  $text      The searched text
	 *
	 * @return  bool
	 */
	static function useLikeSearch($like_any, $text)
	{
		if (!(int) $like_any)
		{
			return false;
		}

		if (FlexicontentFields::getLangHandler(\Joomla\CMS\Factory::getApplication()->getLanguage()->getTag(), $_hasHandlerOnly = true))
		{
			return false;
		}

		return in_array(flexicontent_html::getUserCurrentLang(), array('zh', 'jp', 'ja', 'th'))
			|| preg_match('/[\p{Han}\p{Hiragana}\p{Katakana}]/u', (string) $text) === 1;
	}


	/** Split all/any searches into ordinary words and double-quoted phrases. */
	static function getQuotedSearchTerms($text, $phrase)
	{
		if (!in_array($phrase, array('all', 'any'), true) || !preg_match('/"[^"]+"|(?:^|\s)[^\p{L}\p{M}\p{N}_\s]+(?:\s|$)/u', $text))
		{
			return null;
		}

		preg_match_all('/"(?<quoted>[^"]+)"|(?<word>[^"\s]+)/u', $text, $matches, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
		return $matches;
	}

	/**
	 * Build one boolean expression, keeping the words in a quoted phrase together.
	 * $conditions gets, for "all words", one condition per term, see getFieldScopeSearchCondition()
	 */
	static function getQuotedFulltextCondition($column, $terms, $phrase, $prefix = '', $table = 'flexicontent_items_ext', &$conditions = null)
	{
		$conditions = array();
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$required = $phrase === 'all' ? '+' : '';
		$groups = array();
		$shortConditions = array();
		$minLength = self::getMinWordLen($table);

		foreach ($terms as $term)
		{
			// Use the same prefix boundaries as the indexer: "QA-test" is stored as "vvvQA-test".
			$text = $term['quoted'] ?? $term['word'];
			$text = $prefix === '' ? $text : preg_replace('/(\b[^\s,\.]+\b)/u', $prefix . '$0', $text);
			preg_match_all('/[\p{L}\p{M}\p{N}_]+/u', $text, $matches);
			$words = $matches[0];
			if (!$words) continue;

			if ($term['quoted'] !== null)
			{
				$short = array_filter($words, static fn($word) => StringHelper::strlen($word) < $minLength);
				if ($short)
				{
					// Only the first WHOLE_WORD_MAX_WORDS whole-word conditions of a text are searched
					if (count($shortConditions) < self::WHOLE_WORD_MAX_WORDS)
					{
						$shortConditions[] = self::getWholeWordCondition($column, $words);
					}
				}
				else
				{
					$groups[] = $required . '"' . implode(' ', $words) . '"';
				}
				continue;
			}

			foreach ($words as $word)
			{
				$has_prefix = $prefix !== '' && strpos($word, $prefix) === 0;

				if (!self::isTooShortWord($has_prefix ? substr($word, strlen($prefix)) : $word, $minLength))
				{
					$groups[] = $required . $word . '*';
				}
				elseif ($has_prefix)
				{
					// The index holds a short word with its prefix: the whole word, not the longer words that start with it
					$groups[] = $required . $word;
				}
				elseif (count($shortConditions) < self::WHOLE_WORD_MAX_WORDS)
				{
					// A short word is absent from FULLTEXT: the whole word is looked up in the text
					$shortConditions[] = self::getWholeWordCondition($column, $word);
				}
			}
		}

		if ($phrase === 'all')
		{
			$conditions = $shortConditions;

			foreach ($groups as $group)
			{
				$conditions[] = 'MATCH (' . $column . ') AGAINST (' . $db->quote($group) . ' IN BOOLEAN MODE)';
			}
		}

		if ($groups)
		{
			$shortConditions[] = 'MATCH (' . $column . ') AGAINST (' . $db->quote(implode(' ', $groups)) . ' IN BOOLEAN MODE)';
		}
		return $shortConditions
			? ' (' . implode($phrase === 'all' ? ' AND ' : ' OR ', $shortConditions) . ') '
			: ' 0=1 ';
	}

	/**
	 * The largest table, in bytes of data, in which a short word is looked up without the help of the FULLTEXT index,
	 * see canScanWholeWords()
	 */
	const WHOLE_WORD_SCAN_MAX_BYTES = 33554432;

	/**
	 * The number of characters at the start of an index text in which a short word is looked up, see getWholeWordCondition()
	 */
	const WHOLE_WORD_TEXT_MAX_CHARS = 100000;

	/**
	 * The number of short words of one search text that are looked up as whole words, see getWholeWordCondition().
	 * Every such word is one more condition that reads the index text of every row that the list has left
	 */
	const WHOLE_WORD_MAX_WORDS = 10;

	/**
	 * The longest text of a list filter that is searched: the default of "Maximum characters" of the search view
	 */
	const SEARCH_TEXT_MAX_CHARS = 200;

	/**
	 * Store new items within the item limit of their authors ("Maximum number of items" of the author profile).
	 *
	 * For every author with a limit, a lock of that author is held from the count of the items to the end of the store,
	 * so that two saves at the same time can not both pass the count. Used by the item form, the batch copy and the CSV import.
	 *
	 * @param   object    $db                 The database driver
	 * @param   array     $newItemsByAuthor   Author id => number of items that the store will add for that author
	 * @param   callable  $store              Does the store, its result is returned
	 *
	 * @return  mixed
	 *
	 * @throws  DomainException  When a limit would be passed (403), or the lock of an author is busy (409)
	 */
	static function storeWithinAuthorQuotas($db, array $newItemsByAuthor, callable $store)
	{
		ksort($newItemsByAuthor, SORT_NUMERIC);
		$locks = array();
		$database = null;
		try
		{
			foreach ($newItemsByAuthor as $authorId => $newItems)
			{
				$limit = $authorId > 0 ? (int) flexicontent_db::getUserConfig($authorId)->get('max_auth_limit', 0) : 0;
				if ($limit <= 0)
				{
					continue;
				}

				$database ??= (string) $db->setQuery('SELECT DATABASE()')->loadResult();
				$lock = $db->quote('fc_item_quota_' . substr(hash('sha256', $database . ':' . $db->getPrefix() . ':' . $authorId), 0, 40));
				if (!$db->setQuery('SELECT GET_LOCK(' . $lock . ', 5)')->loadResult())
				{
					throw new \DomainException('Another item save is in progress. Please try again.', 409);
				}
				$locks[] = $lock;

				$count = (int) $db->setQuery('SELECT COUNT(id) FROM #__content WHERE created_by = ' . $authorId)->loadResult();
				if ($newItems > $limit - $count)
				{
					throw new \DomainException(\Joomla\CMS\Language\Text::sprintf('FLEXI_ALERTNOTAUTH_CREATE_MORE', $limit), 403);
				}
			}
			return $store();
		}
		finally
		{
			foreach (array_reverse($locks) as $lock)
			{
				$db->setQuery('SELECT RELEASE_LOCK(' . $lock . ')')->loadResult();
			}
		}
	}

	/**
	 * For the text filter of a list: where to search when the visitor may not view every text-searchable field.
	 *
	 * The merged basic index of an item (items_ext.search_index) has the text of all its text-searchable fields. A list
	 * that matched it would show, by listing an item or not, whether a field that the visitor may not view has a word.
	 * For such a visitor the list searches the basic index that has one row per field, in the fields of the visitor's
	 * levels, as the search view does. With "all words" every word is looked for in these fields on its own, so the words
	 * of a text can be in different fields of the item, see getFieldScopeSearchCondition().
	 *
	 * @param   object|null  $user  The visitor, the current user by default
	 *
	 * @return  string|null  Null when the visitor may view all text-searchable fields. Otherwise the FROM and WHERE of a
	 *                       sub-query on the per-field index (alias ts) for the item of the row (alias ie of items_ext)
	 */
	static function getViewableTextFieldsScope($user = null)
	{
		$user   = $user ?: \Joomla\CMS\Factory::getApplication()->getIdentity();
		$db     = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$levels = implode(',', array_unique(array_merge(array(0), array_map('intval', $user->getAuthorisedViewLevels()))));

		$restricted = $db->setQuery('SELECT 1 FROM #__flexicontent_fields'
			. ' WHERE published = 1 AND issearch IN (1,2) AND access NOT IN (' . $levels . ')', 0, 1)->loadResult();

		if (!$restricted)
		{
			return null;
		}

		return ' FROM #__flexicontent_basicsearch_index AS ts'
			. ' JOIN #__flexicontent_fields AS txtf ON txtf.id = ts.field_id AND txtf.published = 1 AND txtf.issearch IN (1,2)'
			. ' AND txtf.access IN (' . $levels . ')'
			. ' WHERE ts.item_id = ie.item_id';
	}

	/**
	 * The number of words of an "all words" search that the FULLTEXT index looks up first, see getFieldScopeSearchCondition()
	 */
	const FIELD_SCOPE_LOOKUPS = 3;

	/**
	 * The condition of a text search on the per-field index, see getViewableTextFieldsScope().
	 *
	 * One of the fields that the visitor may view has to match. With "all words" every word is a condition of its own,
	 * and each of them is looked for in the fields of the visitor: an item with one word in its title and another word
	 * in its description is found, as in the merged index. The other phrases are matched inside one field.
	 *
	 * How it is asked, for a query that every supported database server plans quickly and answers the same way:
	 *  - A condition that the FULLTEXT index can answer is a list of its own: the items that have it in a field of the
	 *    visitor, read from the index before the items of the page are joined. (Inside a sub-query per item, MariaDB 11.8
	 *    uses the index in a way that leaves rows out.)
	 *  - All words: the lists of the FIELD_SCOPE_LOOKUPS longest indexed words are joined in that order, then the field
	 *    rows of the items that are left are read once, and every word has to be in one of them. The number of
	 *    sub-queries does not grow with the number of words: a sub-query per word makes the planning of the query take
	 *    minutes for a long text.
	 *  - Conditions without the index (LIKE, a short whole word) are checked on the field rows of the item.
	 *
	 * @param   string  $scope       The FROM and WHERE of the sub-query, of getViewableTextFieldsScope()
	 * @param   string  $match       The condition on the index text of one field (alias ts)
	 * @param   array   $conditions  All words: the conditions of the words, see getFulltextSearch() 'terms',
	 *                               getQuotedFulltextCondition() and getLikeSearchCondition()
	 *
	 * @return  string
	 */
	static function getFieldScopeSearchCondition($scope, $match, $conditions = array())
	{
		$conditions = self::getFieldScopeConditions($conditions);

		// The tables of the scope without its condition on the item
		$item = ' WHERE ts.item_id = ie.item_id';
		$from = substr($scope, -strlen($item)) === $item ? substr($scope, 0, -strlen($item)) : null;

		// The items that have a condition in a field of the visitor. The index table is read first, by its FULLTEXT index
		$list = static function ($condition, $alias) use ($from)
		{
			return '(SELECT DISTINCT STRAIGHT_JOIN ts.item_id' . $from . ' WHERE ' . $condition . ') AS ' . $alias;
		};

		if (count($conditions) < 2)
		{
			return $from !== null && strpos($match, 'MATCH (') !== false
				? ' ie.item_id IN (SELECT fd.item_id FROM ' . $list('(' . trim($match) . ')', 'fd') . ') '
				: ' EXISTS (SELECT 1' . $scope . ' AND (' . $match . ')) ';
		}

		// Every word in one of the field rows of an item
		$having = array();

		foreach ($conditions as $condition)
		{
			$having[] = 'MAX(' . $condition . ') > 0';
		}

		$having = ' GROUP BY ts.item_id HAVING ' . implode(' AND ', $having);

		// The longest of the words that the index can look up
		$indexed = array_values(array_filter($conditions, static function ($condition)
		{
			return strpos($condition, 'MATCH (') === 0;
		}));

		usort($indexed, static function ($a, $b)
		{
			return strlen($b) <=> strlen($a);
		});

		$indexed = $from !== null ? array_slice($indexed, 0, self::FIELD_SCOPE_LOOKUPS) : array();

		if (!$indexed)
		{
			return ' EXISTS (SELECT ts.item_id' . $scope . $having . ') ';
		}

		$lists = '';

		foreach ($indexed as $n => $condition)
		{
			$lists .= $n === 0
				? $list($condition, 'f1')
				: ' JOIN ' . $list($condition, 'f' . ($n + 1)) . ' ON f' . ($n + 1) . '.item_id = f' . $n . '.item_id';
		}

		// The other words: checked on the items that all the lists have. Not needed when every word has a list
		$rows = count($indexed) < count($conditions)
			? ' WHERE EXISTS (SELECT ts.item_id' . $from . ' WHERE ts.item_id = f' . count($indexed) . '.item_id' . $having . ')'
			: '';

		return ' ie.item_id IN (SELECT fq.item_id FROM (SELECT DISTINCT STRAIGHT_JOIN f1.item_id FROM ' . $lists . $rows . ') AS fq) ';
	}

	/**
	 * The relevance of an item in a text search on the per-field index: its best field. With the conditions of
	 * "all words" a field counts the words that it has, because no single field needs to have all of them
	 *
	 * @param   string  $scope       The FROM and WHERE of the sub-query, of getViewableTextFieldsScope()
	 * @param   string  $relev       The relevance expression on the index text of one field (alias ts)
	 * @param   array   $conditions  All words: the conditions of the words
	 *
	 * @return  string
	 */
	static function getFieldScopeSearchRelevance($scope, $relev, $conditions = array())
	{
		return ' (SELECT MAX(' . self::getFieldRowRelevance($relev, $conditions) . ')' . $scope . ') ';
	}

	/**
	 * The relevance of one row of the per-field index, see getFieldScopeSearchRelevance()
	 *
	 * @param   string  $relev       The relevance expression on the index text of one field
	 * @param   array   $conditions  All words: the conditions of the words
	 *
	 * @return  string
	 */
	static function getFieldRowRelevance($relev, $conditions = array())
	{
		$conditions = self::getFieldScopeConditions($conditions);

		return count($conditions) > 1 ? '(' . implode(') + (', $conditions) . ')' : $relev;
	}

	/**
	 * The conditions of the words of an "all words" search, each of them once
	 *
	 * @param   array  $conditions  The conditions
	 *
	 * @return  array
	 */
	static function getFieldScopeConditions($conditions)
	{
		return array_values(array_unique(array_filter(array_map('trim', (array) $conditions), 'strlen')));
	}

	/**
	 * The text that the visitor typed into the filter of a list (category, tags, favourites), as their models read it
	 *
	 * @return  string
	 */
	static function getListFilterText()
	{
		if (!\Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent')->get('frontend_text_search', 1))
		{
			return '';
		}

		$input = \Joomla\CMS\Factory::getApplication()->input;
		$q = $input->getString('q', '');
		$q = $q !== parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_PATH) ? $q : '';

		return trim((string) $input->get('filter', $q, 'string'));
	}

	/**
	 * The "Unauthorised items: Show" setting of a list, for a request that may search a text.
	 *
	 * With the setting a list shows the title and intro of items that the visitor may not view. A text search looks
	 * into the whole text of an item, so with it the list would say which of these items have a word. A list that
	 * searches a text therefore shows only the items that the visitor may view. Without a text the setting applies.
	 *
	 * @param   mixed   $show_noauth  The setting
	 * @param   string  $text         The searched text
	 *
	 * @return  mixed   The setting, or 0 when a text is searched
	 */
	static function showUnauthorisedItems($show_noauth, $text)
	{
		return trim((string) $text) === '' ? $show_noauth : 0;
	}

	/**
	 * The text of a list filter, cut to SEARCH_TEXT_MAX_CHARS characters. The search view has its own setting for this
	 *
	 * @param   string  $text  The text that the visitor typed
	 *
	 * @return  string
	 */
	static function limitSearchText($text)
	{
		$text = (string) $text;

		return StringHelper::strlen($text) > self::SEARCH_TEXT_MAX_CHARS
			? StringHelper::substr($text, 0, self::SEARCH_TEXT_MAX_CHARS)
			: $text;
	}

	/**
	 * The condition that a row of a search index belongs to an item that the visitor of the site may view: published,
	 * inside its publishing dates, and with a level, content type and main category (with its parents) of the visitor.
	 *
	 * For the questions "does the index hold this word?", see removeInvalidWords() and getBooleanSearchWords(). A word
	 * that the index does not hold is left out of the search and named to the visitor. Asked of all rows, the answer
	 * would tell which words the items have that the visitor may not view.
	 *
	 * @param   string  $tbl    The table (without prefix) of the index
	 * @param   string  $alias  The alias of that table in the query
	 *
	 * @return  string  Starts with " AND ". Empty outside the site application: the back-end lists are for managers
	 */
	static function getVisibleIndexRowCondition($tbl, $alias)
	{
		$app = \Joomla\CMS\Factory::getApplication();

		if (!$app->isClient('site'))
		{
			return '';
		}

		$db   = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$key  = in_array($tbl, array('content', 'flexicontent_items_tmp'), true) ? 'id' : 'item_id';
		$now  = $db->quote(\Joomla\CMS\Factory::getDate()->toSql());

		// No date is NULL, or in rows of older versions the zero date. The zero date is not written here: with the
		// NO_ZERO_DATE mode MySQL 8 refuses a query that compares with it. It is earlier than any date, so it passes
		// "started" as it is, and "not ended" as a date before the year 1000
		$conditions = array_merge(
			array(
				'vi.id = ' . $alias . '.' . $key,
				'vi.state IN (1, -5)',
				'(vi.publish_up IS NULL OR vi.publish_up <= ' . $now . ')',
				"(vi.publish_down IS NULL OR vi.publish_down < '1000-01-01 00:00:00' OR vi.publish_down >= " . $now . ')',
			),
			flexicontent_security::viewableItemConditions($app->getIdentity(), 'vi', 'vty')
		);

		// The basic index that has a row per field: the row also has to be of a field that the visitor may view, as in
		// the search of a visitor who may not view every text-searchable field, see getViewableTextFieldsScope(). A word
		// that only a field of another level has is then left out like a word that no item has
		$field = '';

		if ($tbl === 'flexicontent_basicsearch_index')
		{
			$levels = implode(',', array_unique(array_merge(array(0), array_map('intval', $app->getIdentity()->getAuthorisedViewLevels()))));
			$field  = ' AND EXISTS (SELECT 1 FROM #__flexicontent_fields AS vf WHERE vf.id = ' . $alias . '.field_id'
				. ' AND vf.published = 1 AND vf.issearch IN (1,2) AND vf.access IN (' . $levels . '))';
		}

		return ' AND EXISTS (SELECT 1 FROM #__content AS vi'
			. ' LEFT JOIN #__flexicontent_items_ext AS vie ON vie.item_id = vi.id'
			. ' LEFT JOIN #__flexicontent_types AS vty ON vty.id = vie.type_id'
			. ' WHERE ' . implode(' AND ', $conditions) . ')' . $field;
	}

	/**
	 * The letters that the collation of the search index (utf8mb4_unicode_ci) compares as equal to a base letter.
	 * REGEXP does not use the collation for this, so getWholeWordCondition() lists them. Lower case only: REGEXP ignores case.
	 * Latin with Vietnamese, Greek with tonos, Cyrillic
	 */
	protected static $accent_folds = array(
		'a' => 'àáâãäåāăąǎạảấầẩẫậắằẳẵặ', 'c' => 'çćĉċč', 'd' => 'ď', 'e' => 'èéêëēĕėęěẹẻẽếềểễệ',
		'g' => 'ĝğġģǧ', 'h' => 'ĥ', 'i' => 'ìíîïĩīĭįǐỉị', 'j' => 'ĵ', 'k' => 'ķ', 'l' => 'ĺļľ', 'n' => 'ñńņňǹ',
		'o' => 'òóôõöōŏőơǒọỏốồổỗộớờởỡợ', 'r' => 'ŕŗř', 's' => 'śŝşšș', 't' => 'ţťț',
		'u' => 'ùúûüũūŭůűųưǔụủứừửữự', 'w' => 'ŵẁẃẅ', 'y' => 'ýÿŷỳỵỷỹ', 'z' => 'źżž',
		'α' => 'ά', 'ε' => 'έ', 'η' => 'ή', 'ι' => 'ίϊΐ', 'ο' => 'ό', 'υ' => 'ύϋΰ', 'ω' => 'ώ', 'σ' => 'ς', 'е' => 'ё',
	);

	/**
	 * The condition that the text of a column has a word, as a whole word, or several words that follow each other.
	 *
	 * For a word that the FULLTEXT index does not hold, because it is shorter than the minimum word length of the index.
	 * A word ends where a character follows that is not a letter, a digit, a combining mark or "_", so "un" is found in
	 * "un bol", "l'un" and "(un)" but not in "unicorn", "brun" or "un_x". The lookarounds and the classes are read
	 * the same way by MySQL 8 (ICU) and by MariaDB (PCRE), also for text that is not Latin.
	 *
	 * The index ignores accents and REGEXP does not, so a letter stands for itself and its accented forms: "ete" and
	 * "été" both become [eèé...]t[eèé...] and find each other, see $accent_folds.
	 *
	 * The word is looked up in the first WHOLE_WORD_TEXT_MAX_CHARS characters of the text (about 15,000 words).
	 * MySQL stops a regular expression that works too long on one text with the SQL error "Timeout exceeded in regular
	 * expression match" (regexp_time_limit, a setting of the server): with its default that is a text of 600,000 characters,
	 * or of 200,000 characters in which nearly every word starts like the searched word. MariaDB has no such limit.
	 *
	 * @param   string        $column  The column to search, e.g. ie.search_index
	 * @param   string|array  $words   A plain word (letters, digits, marks and "_" only), or the words of a phrase
	 *
	 * @return  string
	 */
	static function getWholeWordCondition($column, $words)
	{
		static $bases = null;

		if ($bases === null)
		{
			$bases = array();

			foreach (self::$accent_folds as $base => $letters)
			{
				foreach (preg_split('//u', $base . $letters, -1, PREG_SPLIT_NO_EMPTY) as $letter)
				{
					$bases[$letter] = $base;
				}
			}
		}

		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$patterns = array();

		foreach ((array) $words as $word)
		{
			$pattern = '';

			foreach (preg_split('//u', (string) $word, -1, PREG_SPLIT_NO_EMPTY) as $letter)
			{
				// With the marks that may follow the letter: an accent can also be stored as a character of its own (é as e + ´)
				$base = $bases[mb_strtolower($letter, 'UTF-8')] ?? null;
				$pattern .= $base === null ? $letter : '[' . $base . self::$accent_folds[$base] . ']\p{M}*';
			}

			$patterns[] = $pattern;
		}

		return 'LEFT(' . $column . ', ' . self::WHOLE_WORD_TEXT_MAX_CHARS . ') REGEXP '
			. $db->quote('(?<![[:alnum:]\p{M}_])' . implode('[^[:alnum:]\p{M}_]+', $patterns) . '(?![[:alnum:]\p{M}_])');
	}

	/**
	 * Whether a short word may be looked up in every row that a list query reads, without the help of the FULLTEXT index.
	 *
	 * A text of short words only (and any text in "any word" mode that has a short word) can not start from the index:
	 * the whole-word condition is then checked on every row that the other conditions of the list leave (category,
	 * state, access ...). That costs about as much as an index search for a very common word, and it grows with the
	 * size of the index text. Measured on MySQL 8 with 61,000 items and 55 MB of index text: 0.3 to 0.6 seconds for
	 * short words only, up to 2.5 seconds for "any word" with a longer word when every item is listed, against
	 * 0.7 to 1.3 seconds for an index search of a word that most items have. It is done up to
	 * WHOLE_WORD_SCAN_MAX_BYTES (32 MB) of table data, which keeps it near one second at most. A larger table
	 * falls back to the index: the start of a word, and the visitor is told so.
	 *
	 * @param   string  $tbl  The table name without prefix
	 *
	 * @return  bool
	 */
	static function canScanWholeWords($tbl = 'flexicontent_items_ext')
	{
		// Asked once per text search, and only for a search text that needs it
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$data_length = $db->setQuery(
			'SELECT t.DATA_LENGTH FROM information_schema.TABLES AS t'
			. ' WHERE t.TABLE_SCHEMA = DATABASE() AND t.TABLE_NAME = ' . $db->quote($db->getPrefix() . $tbl)
		)->loadResult();

		return (float) $data_length <= self::WHOLE_WORD_SCAN_MAX_BYTES;
	}

	/**
	 * Whether a word of a search text is too short for the FULLTEXT index.
	 * Only a plain word. Any other text (mid-century, O'Neill) is split by the database at its punctuation
	 */
	static function isTooShortWord($word, $min_word_len)
	{
		return preg_match('/^[\p{L}\p{M}\p{N}_]+$/u', (string) $word) && StringHelper::strlen($word) < $min_word_len;
	}

	/**
	 * The condition of a text search on a column with a FULLTEXT index, for the category text filter and for the search view.
	 *
	 * A word that is long enough for the index is searched as before: the start of a word in the "all words" and
	 * "any word" modes, the word itself in the other modes. A word that the index does not find at all (in no item,
	 * or too common) is left out and reported, also as before.
	 *
	 * A short word (shorter than the minimum word length of the index, see isTooShortWord()) is searched as a whole word:
	 *  - "Small / common words searchable" (the search prefix): the index holds the word with its prefix, so it is
	 *    required there without the trailing *.
	 *  - Otherwise the index does not hold it. It is never looked up there, and never dropped because no longer word
	 *    starts with it: it gets a whole-word condition of its own, see getWholeWordCondition().
	 *     - all words, next to a longer word: the index finds the rows of the longer words, the condition is checked on those.
	 *     - all words, short words only -and- any word: the condition is checked on every row that the list reads,
	 *       when canScanWholeWords() allows that. If not, the word is searched as before, as the start of an indexed word,
	 *       and returned in 'prefixwords' so that the visitor is told.
	 *     - exact phrase of short words only: the phrase is matched as whole words, when canScanWholeWords() allows that.
	 *     - natural language modes: the database leaves the word out, it is returned in 'skippedwords'.
	 *
	 * @param   string  $phrase       The search phrase: all, any, exact, natural, natural_expanded
	 * @param   string  $text         The search text, with the search prefix already added
	 * @param   array   $words        The words of the search text, with the search prefix already added
	 * @param   string  $column       The column with the FULLTEXT index, e.g. ie.search_index
	 * @param   string  $tbl          The table (without prefix) that will be searched
	 * @param   string  $prefix       The search prefix, when the words of the column have it
	 * @param   bool    $check_index  False to keep the longer words that the index does not find (the advanced index)
	 *
	 * @return  array   'match': the condition, empty when nothing can be searched
	 *                  'terms': all words: the same condition as one condition per searched word, for an index that has
	 *                           the text of an item in several rows, see getFieldScopeSearchCondition()
	 *                  'relev': the expression to order by relevance
	 *                  'hits': any word, when the text has a short word that is searched as a whole word: one 0/1 expression
	 *                          per searched word
	 *                  'stopwords': the longer words that were left out, missing or too common
	 *                  'prefixwords': the short words that were searched as the start of a word
	 *                  'skippedwords': the short words that were not searched
	 */
	static function getFulltextSearch($phrase, $text, $words, $column, $tbl = 'flexicontent_items_ext', $prefix = '', $check_index = true)
	{
		$db  = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$min = self::getMinWordLen($tbl);

		$search = array('match' => '', 'relev' => '', 'hits' => array(), 'stopwords' => array(), 'prefixwords' => array(), 'skippedwords' => array(), 'terms' => array());
		$match  = static function ($expression, $mode = 'IN BOOLEAN MODE') use ($db, $column)
		{
			return ' MATCH (' . $column . ') AGAINST (' . $db->quote($expression) . ' ' . $mode . ') ';
		};

		// The words in the order they were typed. A short word: the word without the search prefix => the word in the index text
		$long  = array();
		$short = array();
		$plain = true;

		foreach ($words as $word)
		{
			$word = (string) $word;
			$bare = $prefix !== '' && strpos($word, $prefix) === 0 ? substr($word, strlen($prefix)) : $word;
			$plain = $plain && preg_match('/^[\p{L}\p{M}\p{N}_]+$/u', $bare);

			if (self::isTooShortWord($bare, $min))
			{
				$short[$bare] = $word;
			}
			elseif ($word !== '')
			{
				$long[] = $word;
			}
		}

		$natural = array('natural' => 'IN NATURAL LANGUAGE MODE', 'natural_expanded' => 'WITH QUERY EXPANSION');
		$phrase  = isset($natural[$phrase]) || $phrase === 'exact' || $phrase === 'all' ? $phrase : 'any';
		$plus    = $phrase === 'all' ? '+' : '';

		// The index holds every word with the search prefix, also a short word
		if ($prefix !== '')
		{
			if (isset($natural[$phrase]))
			{
				$search['match'] = ' MATCH (' . $column . ') AGAINST (' . $db->quote($db->escape($text, true), false) . ' ' . $natural[$phrase] . ') ';
			}
			elseif ($phrase === 'exact')
			{
				$search['relev'] = $match('+' . implode(' +', $words));
				$search['match'] = $search['relev'] . 'AND ' . $column . ' LIKE ' . $db->quote('%' . $db->escape($text, true) . '%', false);
			}
			elseif ($long || $short)
			{
				$expression = array();

				foreach ($words as $word)
				{
					$expression[] = $plus . $word . (in_array($word, $short, true) ? '' : '*');
				}

				$search['match'] = $match(implode(' ', $expression));

				if ($phrase === 'all')
				{
					foreach (array_unique($expression) as $word)
					{
						$search['terms'][] = trim($match($word));
					}
				}

				// Any word with a short word: the number of the searched words that a row has, as without the search prefix,
				// so that the rows that have more of the words are listed first with and without it
				if ($phrase === 'any' && $short && count(array_unique($expression)) > 1)
				{
					foreach (array_unique($expression) as $word)
					{
						$search['hits'][] = '(' . trim($match($word)) . ' > 0)';
					}
				}
			}

			$search['relev'] = $search['relev'] ?: $search['match'];

			return $search;
		}

		// The longer words that the index does not find are left out: in no item, or too common. Short words are never asked for
		$dropped = array();

		if ($check_index && $long)
		{
			$long = self::removeInvalidWords($long, $search['stopwords'], $dropped, $tbl, 'search_index', $phrase !== 'exact');
		}

		// All words and any word: only the first WHOLE_WORD_MAX_WORDS short words are searched, the others are named to the
		// visitor as not searched. (An exact phrase of short words is one condition, the other modes do not search them)
		$unsearched = array();

		if (($phrase === 'all' || $phrase === 'any') && count($short) > self::WHOLE_WORD_MAX_WORDS)
		{
			$unsearched = array_map('strval', array_keys(array_slice($short, self::WHOLE_WORD_MAX_WORDS, null, true)));
			$short      = array_slice($short, 0, self::WHOLE_WORD_MAX_WORDS, true);
		}

		$whole = array();

		foreach ($short as $bare => $word)
		{
			$whole[$bare] = self::getWholeWordCondition($column, (string) $bare);
		}

		if (isset($natural[$phrase]))
		{
			if ($long)
			{
				$search['match'] = ' MATCH (' . $column . ') AGAINST (' . $db->quote($db->escape($text, true), false) . ' ' . $natural[$phrase] . ') ';
			}

			$search['skippedwords'] = array_keys($short);
		}
		elseif ($phrase === 'exact')
		{
			// 2 levels: the index finds the rows that have the longer words, then the phrase is matched as it was typed
			if ($long)
			{
				$search['relev'] = $match('+' . implode(' +', $long));
				$search['match'] = $search['relev'] . 'AND ' . $column . ' LIKE ' . $db->quote('%' . $db->escape($text, true) . '%', false);
				$search['stopwords'] = $dropped = array();
			}
			elseif ($short && $plain && self::canScanWholeWords($tbl))
			{
				$search['match'] = ' ' . self::getWholeWordCondition($column, $words) . ' ';
				$search['stopwords'] = $dropped = array();
			}
			else
			{
				$search['skippedwords'] = array_keys($short);
			}
		}
		elseif ($short && (!$long || $phrase === 'any') && !self::canScanWholeWords($tbl))
		{
			// As before: the longer words of the index that start with the short word
			$search['match'] = $match($plus . implode('* ' . $plus, array_merge($long, array_keys($short))) . '*');
			$search['prefixwords'] = array_keys($short);

			if ($phrase === 'all')
			{
				foreach (array_merge($long, array_keys($short)) as $word)
				{
					$search['terms'][] = trim($match('+' . $word . '*'));
				}
			}
		}
		else
		{
			if ($long)
			{
				$search['relev'] = $match($plus . implode('* ' . $plus, $long) . '*');
			}

			// All words: the index finds the rows of the longer words first. Any word: the short words are checked first
			$conditions = $phrase === 'all'
				? array_merge($long ? array(trim($search['relev'])) : array(), array_values($whole))
				: array_merge(array_values($whole), $long ? array(trim($search['relev'])) : array());

			$search['match'] = count($conditions) > 1
				? ' (' . implode($phrase === 'all' ? ' AND ' : ' OR ', $conditions) . ') '
				: ($conditions ? ' ' . $conditions[0] . ' ' : '');

			if ($phrase === 'all')
			{
				foreach ($long as $word)
				{
					$search['terms'][] = trim($match('+' . $word . '*'));
				}

				$search['terms'] = array_merge($search['terms'], array_values($whole));
			}

			// Any word: the number of the searched words that a row has, to list the rows that have more of them first
			if ($phrase === 'any' && $whole && count($long) + count($whole) > 1)
			{
				foreach ($long as $word)
				{
					$search['hits'][] = '(' . trim($match($word . '*')) . ' > 0)';
				}

				foreach ($whole as $condition)
				{
					$search['hits'][] = '(' . $condition . ')';
				}
			}
		}

		$search['relev'] = $search['relev'] ?: $search['match'];
		$search['skippedwords'] = array_merge($search['skippedwords'], $dropped, $unsearched);

		foreach (array('stopwords', 'prefixwords', 'skippedwords') as $list)
		{
			$search[$list] = array_values(array_unique($search[$list]));
		}

		return $search;
	}

	/**
	 * The expression to order the items of a text search by the relevance of their title.
	 *
	 * All words and any word: a word that is too short for the index of the titles counts when the title has it as
	 * a whole word. As the start of a word ("uk*") it would count the longer words of the index that start with it,
	 * and list a title with "Ukraine" before a title with "UK".
	 *
	 * @param   string  $phrase    The search phrase: all, any, exact, natural, natural_expanded
	 * @param   string  $text_np   The search text, without the search prefix
	 * @param   array   $words_np  The words of the search text, without the search prefix
	 *
	 * @return  string
	 */
	static function getTitleRelevance($phrase, $text_np, $words_np)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		switch ($phrase)
		{
			case 'natural':
				return ' MATCH (i.title) AGAINST (' . $db->quote($db->escape($text_np, true), false) . ' IN NATURAL LANGUAGE MODE) ';

			case 'natural_expanded':
				return ' MATCH (i.title) AGAINST (' . $db->quote($db->escape($text_np, true), false) . ' WITH QUERY EXPANSION) ';

			case 'exact':
				return ' MATCH (i.title) AGAINST (' . $db->quote(implode(' ', $words_np)) . ' IN BOOLEAN MODE) ';

			default:
				$min   = self::getMinWordLen('flexicontent_items_tmp');
				$long  = array();
				$short = array();

				foreach ($words_np as $word)
				{
					if (self::isTooShortWord($word, $min))
					{
						// As in getFulltextSearch(): the first WHOLE_WORD_MAX_WORDS short words count
						if (count($short) < self::WHOLE_WORD_MAX_WORDS || isset($short[(string) $word]))
						{
							$short[(string) $word] = '(' . self::getWholeWordCondition('i.title', $word) . ')';
						}
					}
					else
					{
						$long[] = $word;
					}
				}

				if (!$short)
				{
					return ' MATCH (i.title) AGAINST (' . $db->quote(implode('* ', $words_np) . '*') . ' IN BOOLEAN MODE) ';
				}

				$parts = $long ? array('MATCH (i.title) AGAINST (' . $db->quote(implode('* ', $long) . '*') . ' IN BOOLEAN MODE)') : array();

				return ' (' . implode(' + ', array_merge($parts, array_values($short))) . ') ';
		}
	}

	/**
	 * The condition of a LIKE %text% search on a column, see useLikeSearch().
	 *
	 * The words of the text are searched one by one: all of them must be found, or with the "any word" phrase
	 * at least one of them. The "exact" phrase searches the text as it was typed.
	 *
	 * @param   string  $column  The column to search, e.g. ie.search_index
	 * @param   string  $text    The searched text, without the search prefix: it is matched inside words
	 * @param   string  $phrase  The search phrase: all, any, exact ...
	 * @param   string  $prefix  The search prefix, when the words of the column have it ("Small / common words searchable")
	 * @param   array   $conditions  Gets the conditions of the words when all of them must be found, see getFieldScopeSearchCondition()
	 *
	 * @return  string
	 */
	static function getLikeSearchCondition($column, $text, $phrase = 'all', $prefix = '', &$conditions = null)
	{
		$conditions = array();
		$db    = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$text  = trim((string) $text);

		// A phrase in double quotes is searched as it was typed too
		if (preg_match('/^"([^"]+)"$/us', $text, $quoted))
		{
			$text   = trim($quoted[1]);
			$phrase = 'exact';
		}

		// In a column with prefixed words the words of a phrase follow each other as "one vvvtwo"
		if (($terms = self::getQuotedSearchTerms($text, $phrase)) !== null)
		{
			$words = array();
			foreach ($terms as $term)
			{
				$word = trim($term['quoted'] ?? $term['word']);
				if ($word !== '')
				{
					$words[] = $term['quoted'] === null || $prefix === '' ? $word : preg_replace('/\s+/u', ' ' . $prefix, $word);
				}
			}
		}
		else
		{
			$words = $phrase === 'exact'
				? array($prefix === '' ? $text : preg_replace('/\s+/u', ' ' . $prefix, $text))
				: array_unique(preg_split('/\s+/u', $text, -1, PREG_SPLIT_NO_EMPTY));
		}
		$conds = array();

		foreach ($words as $word)
		{
			$conds[] = 'LOWER (' . $column . ') LIKE ' . $db->Quote('%' . $db->escape($word, true) . '%', false);
		}

		if (!$conds)
		{
			return ' 0=1 ';
		}

		$conditions = $phrase === 'any' ? array() : $conds;

		return count($conds) === 1
			? ' ' . $conds[0]
			: ' (' . implode($phrase === 'any' ? ' OR ' : ' AND ', $conds) . ') ';
	}


	/**
	 * Make the words of a search text safe for a boolean FULLTEXT search on an InnoDB table.
	 *
	 * MyISAM reads a character such as - ' or @ inside a word as part of the word or as a word separator.
	 * InnoDB reads some of them as operators: "mid-century" then excludes "century", and "user@example.com",
	 * a lone "*" or a trailing "+" are SQL errors. Others split the word in the index, so that "O'Neill" or
	 * "l'atelier" are stored as "neill" and "atelier" and the full word finds nothing.
	 *
	 * So on InnoDB a word is split at every character that is not a letter, a digit or a combining mark,
	 * as InnoDB's own index does. The parts of such a word that the index does not hold are left out:
	 * parts shorter than the minimum word length, and parts (except the last, which may be unfinished)
	 * that the index does not find as a word, such as "com" or "the" from InnoDB's list of ignored words.
	 * Nothing is changed for a MyISAM table.
	 *
	 * @param   array   $words  The words of the search text, with the search prefix already added
	 * @param   string  $tbl    The table (without prefix) that will be searched
	 * @param   string  $col    The column with the FULLTEXT index
	 * @param   bool    $required_words  True when every word but the last will be a required whole word (search suggestions):
	 *                                   then also whole words that the index does not hold are left out
	 *
	 * @return  array
	 */
	static function getBooleanSearchWords($words, $tbl = 'flexicontent_items_ext', $col = 'search_index', $required_words = false)
	{
		// preg_split() with the u modifier returns false for text that is not valid UTF-8 (for example a link
		// pasted into the search box and cut in the middle of an encoded character): there is nothing to search for
		if (!is_array($words))
		{
			return array();
		}

		if (self::getTableEngine($tbl) !== 'innodb')
		{
			return $words;
		}

		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$min_word_len = self::getMinWordLen($tbl);
		$safe_words   = array();

		// Does the index hold this word, in an item that the visitor may view? See getVisibleIndexRowCondition()
		$visible = self::getVisibleIndexRowCondition($tbl, 'si');
		$is_indexed = function ($word) use ($db, $tbl, $col, $visible)
		{
			return (bool) $db->setQuery(
				'SELECT 1 FROM #__' . $tbl . ' AS si'
				. ' WHERE MATCH (si.' . $col . ') AGAINST (' . $db->quote('+' . $word) . ' IN BOOLEAN MODE)' . $visible, 0, 1
			)->loadResult();
		};

		$last_word = count($words) - 1;

		foreach (array_values($words) as $n => $word)
		{
			$parts = preg_split('/[^\p{L}\p{N}\p{M}_]+/u', (string) $word, -1, PREG_SPLIT_NO_EMPTY);

			// false: the word is not valid UTF-8 (a link pasted into the search box and cut in the middle of a
			// character, such as "%D0%"), it cannot match anything in the index
			if ($parts === false)
			{
				continue;
			}

			if ($parts === array((string) $word))
			{
				if (!$required_words || $n === $last_word || $is_indexed($word))
				{
					$safe_words[] = $word;
				}

				continue;
			}

			$last = count($parts) - 1;
			$kept = array();

			foreach ($parts as $i => $part)
			{
				if (StringHelper::strlen($part) < $min_word_len)
				{
					continue;
				}

				if (($i < $last || ($required_words && $n < $last_word)) && !$is_indexed($part))
				{
					continue;
				}

				$kept[] = $part;
			}

			// The last part may be the unfinished start of a word (mid-cent), so it was not checked above.
			// Leave it out if the index has no row with the parts before it and a word starting with it
			if (count($kept) > 1 && end($kept) === $parts[$last] && !$is_indexed(implode(' +', array_slice($kept, 0, -1)) . ' +' . $parts[$last] . '*'))
			{
				array_pop($kept);
			}

			$safe_words = array_merge($safe_words, $kept);
		}

		return $safe_words;
	}


	/*
	 * Find stopwords and too small words
	 *
	 * @return array
	 * @since 1.5
	 */
	static function removeInvalidWords($words, &$stopwords, &$shortwords, $tbl='flexicontent_items_ext', $col='search_index', $isprefix=1)
	{
		$db     = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$app    = \Joomla\CMS\Factory::getApplication();
		$option = $app->input->get('option', '', 'cmd');
		$min_word_len = $app->getUserState( $option.'.min_word_len', 0 );

		// The word is looked up in the items that the visitor may view, see getVisibleIndexRowCondition(). The result
		// decides what is searched and is named to the visitor, so it must not depend on the text of other items
		$visible = self::getVisibleIndexRowCondition($tbl, 'si');

		$_word_clause = $isprefix ? '+%s*' : '+%s';
		// Existence test only: do not read the (long) index text itself
		$query = 'SELECT 1'
			.' FROM #__'.$tbl.' AS si'
			.' WHERE MATCH (si.'.$col.') AGAINST ("'.$_word_clause.'" IN BOOLEAN MODE)';

		$_words = array();
		foreach ($words as $word)
		{
			$quoted_word = $db->escape($word);
			$q = sprintf($query, $quoted_word) . $visible . ' LIMIT 1';
			$result = $db->setQuery($q)->loadAssocList();

			// Word found
			if (!empty($result))
			{
				$_words[] = $word;
			}
			// Word not found and word too short
			elseif (StringHelper::strlen($word) < $min_word_len)
			{
				$shortwords[] = $word;
			}
			// Word not found
			else
			{
				$stopwords[] = $word;
			}
		}

		return $_words;
	}

	/**
	 * Helper method to execute an SQL file containing multiple queries
	 *
	 * @return object
	 * @since 1.5
	 */
	static function execute_sql_file($sql_file)
	{
		$queries = file_get_contents( $sql_file );
		$queries = preg_split("/;+(?=([^'|^\\\']*['|\\\'][^'|^\\\']*['|\\\'])*[^'|^\\\']*[^'|^\\\']$)/", $queries);

		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		foreach ($queries as $query)
		{
			$query = trim($query);
			if (!$query) continue;

			$result = $db->setQuery($query)->execute();
		}
	}


	/**
	 * Helper method to execute a query directly, bypassing Joomla DB Layer
	 *
	 * @return object
	 * @since 1.5
	 */
	static function & directQuery($query, $assoc = false, $unbuffered = false)
	{
		$db   = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$app  = \Joomla\CMS\Factory::getApplication();
		$dbprefix = $app->get('dbprefix');
		$dbtype   = $app->get('dbtype');
		$dbtype   = $dbtype == 'mysql' && !function_exists('mysql_query') ? 'mysqli' : $dbtype;  // PHP 7 removes mysql but 'mysql' database may still be in the configuration file

		$query = $db->replacePrefix($query);  //echo "<pre>"; print_r($query); echo "\n\n";
		$db_connection = $db->getConnection();

		if ($dbtype === 'pdomysql' && is_a($db_connection, 'mysqli'))
		{
			$dbtype = 'mysqli';
		}

		$data = array();

		if ($dbtype === 'mysqli')
		{
			$result = $unbuffered
				? mysqli_query($db_connection , $query, MYSQLI_USE_RESULT)
				: mysqli_query($db_connection , $query);

			if ($result === false)
			{
				throw new Exception('error '.__FUNCTION__.'():: '.mysqli_error($db_connection));
			}

			while ($row = $assoc ? mysqli_fetch_assoc($result) : mysqli_fetch_object($result))
			{
				$data[] = $row;
			}

			mysqli_free_result($result);
		}

		elseif ($dbtype === 'mysql')
		{
			$result = $unbuffered
				? mysql_unbuffered_query($query, $db_connection)
				: mysql_query($query, $db_connection);

			if ($result===false)
			{
				throw new Exception('error '.__FUNCTION__.'():: '.mysql_error($db_connection));
			}

			while ($row = $assoc ? mysql_fetch_assoc($result) : mysql_fetch_object($result))
			{
				$data[] = $row;
			}

			mysql_free_result($result);
		}

		elseif ($dbtype === 'pdomysql')
		{
			// Exceptions maybe thrown by the below statements
			if (!$unbuffered)
			{
				$result = $db_connection->query($query);
				$data = $assoc
					? $result->fetchAll(PDO::FETCH_ASSOC)
					: $result->fetchAll(PDO::FETCH_OBJ);
			}
			else
			{
				$result = $db_connection->prepare(
					$query,
					array(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY => false)
				);
				$result->execute();

				while ($row = $assoc ? $result->fetch(PDO::FETCH_ASSOC) : $result->fetch(PDO::FETCH_OBJ))
				{
					$data[] = $row;
				}
			}
		}

		else
		{
			throw new Exception( __FUNCTION__.'(): direct db query, unsupported DB TYPE' );
		}

		return $data;
	}


	/**
	 * Build the calculation of the rating column used for ordering an item listing
	 * @access public
	 * @return string
	 */
	static function buildRatingOrderingColumn(& $rating_join = null, $colname = 'votes', $ta = 'i')
	{
		$params = new \Joomla\Registry\Registry(FlexicontentFields::optionalCoreFields()['voting_attribs']);

		$rating_resolution = (int) $params->get('rating_resolution', 5);
		$rating_resolution = $rating_resolution >= 5 ? $rating_resolution : 5;
		$rating_resolution = $rating_resolution <= 100 ? $rating_resolution : 100;
		$default_rating    = (int) $params->get('default_rating', 70);

		$_weights = array();

		for ($i = 1; $i <= 9; $i++)
		{
			$weight_factor = round(((int) $params->get('vote_'.$i.'_weight', 100)) / 100, 2);
			//$_weights[] = 'WHEN ' . $i . ' THEN ROUND(' . $weight_factor . ' * cr.rating_sum / cr.rating_count * ' . (100 / $rating_resolution / $rating_resolution) . ') * ' . $rating_resolution;
			$_weights[] = 'WHEN ' . $i . ' THEN ROUND(' . $weight_factor . ' * cr.rating_sum / cr.rating_count * ' . (100 / $rating_resolution) . ')';
		}

		$rating_join = '#__content_rating AS cr ON cr.content_id = ' . $ta . '.id';
		$_rating_percentage = 'CASE cr.rating_count'
			. ' ' . implode(' ', $_weights)
			. ' ELSE IF (ISNULL (cr.rating_count)'
			. '   , ' . round($default_rating / $rating_resolution) * $rating_resolution
			//. '   , ROUND(cr.rating_sum / cr.rating_count * ' . (100 / $rating_resolution / $rating_resolution) . ') * ' . $rating_resolution
			. '   , ROUND(cr.rating_sum / cr.rating_count * ' . (100 / $rating_resolution) . ')'
			. ' )'
			. ' END AS ' . $colname;

		return $_rating_percentage;
	}


	/**
	 * Build the order clause of item listings
	 * precedence: $request_var ==> $order ==> $config_param ==> $default_order_col (& $default_order_dir)
	 * @access private
	 * @return string
	 */
	static function buildItemOrderBy(&$params=null, &$order='', $request_var='orderby', $config_param='orderby', $i_as='i', $rel_as='rel', $default_order_col_1st='', $default_order_dir_1st='', $sfx='', $support_2nd_lvl=false)
	{
		// Use global params ordering if parameters were not given
		if (!$params) $params = \Joomla\CMS\Component\ComponentHelper::getParams( 'com_flexicontent' );

		$order_fallback = 'rdate';  // Use as default or when an invalid ordering is requested
		$orderbycustomfield   = (int) $params->get('orderbycustomfield'.$sfx, 1);    // Backwards compatibility, defaults to enabled *
		$orderbycustomfieldid = (int) $params->get('orderbycustomfieldid'.$sfx, 0);  // * but this needs to be set in order for field ordering to be used

		// 1. If a FORCED -ORDER- is not given, then use ordering parameters from configuration. NOTE: custom field ordering takes priority
		if (!$order)
		{
			$order = ($orderbycustomfield && $orderbycustomfieldid)  ?  'field'  :  $params->get($config_param.$sfx, $order_fallback);
		}

		// 2. If allowing user ordering override, then get ordering from HTTP request variable
		$order = self::getRequestedItemOrder($params, $request_var, $sfx, $order);

		// 3. Check various cases of invalid order, print warning, and reset ordering to default
		if ($order=='field' && !$orderbycustomfieldid )
		{
			// This can occur only if field ordering was requested explicitly, otherwise an not set 'orderbycustomfieldid' will prevent 'field' ordering
			echo "Custom field ordering was selected, but no custom field is selected to be used for ordering<br/>";
			$order = $order_fallback;
		}
		if ($order=='commented')
		{
			if (!file_exists(JPATH_SITE.DS.'components'.DS.'com_jcomments'.DS.'jcomments.php')) {
				echo "jcomments not installed, you need jcomments to use 'Most commented' ordering OR display comments information.<br/>\n";
				$order = $order_fallback;
			}
		}

		$order_col_1st = $default_order_col_1st;
		$order_dir_1st = $default_order_dir_1st;
		flexicontent_db::_getOrderByClause($params, $order, $i_as, $rel_as, $order_col_1st, $order_dir_1st, $sfx);
		$order_arr = array(1 => $order, 2 => '');
		$orderby = ' ORDER BY '.$order_col_1st.' '.$order_dir_1st;


		// ***
		// *** 2nd level ordering, (currently only supported when no SFX given)
		// ***

		if ($sfx!='' || !$support_2nd_lvl)
		{
			$orderby .= $order_col_1st != $i_as.'.title'  ?  ', '.$i_as.'.title'  :  '';
			$order = $order_arr;
			return $orderby;
		}

		$order = '';  // Clear this, thus force retrieval from parameters (below)
		$sfx='_2nd';  // Set suffix of second level ordering
		$order_fallback = 'alpha';  // Use as default or when an invalid ordering is requested
		$orderbycustomfield   = (int) $params->get('orderbycustomfield'.$sfx, 1);    // Backwards compatibility, defaults to enabled *
		$orderbycustomfieldid = (int) $params->get('orderbycustomfieldid'.$sfx, 0);  // * but this needs to be set in order for field ordering to be used

		// 1. If a FORCED -ORDER- is not given, then use ordering parameters from configuration. NOTE: custom field ordering takes priority
		if (!$order)
		{
			$order = ($orderbycustomfield && $orderbycustomfieldid)  ?  'field'  :  $params->get($config_param.$sfx, $order_fallback);
		}

		// 2. If allowing user ordering override, then get ordering from HTTP request variable
		$order = self::getRequestedItemOrder($params, $request_var, $sfx, $order);

		// 3. Check various cases of invalid order, print warning, and reset ordering to default
		if ($order=='field' && !$orderbycustomfieldid )
		{
			// This can occur only if field ordering was requested explicitly, otherwise an not set 'orderbycustomfieldid' will prevent 'field' ordering
			echo "Custom field ordering was selected, but no custom field is selected to be used for ordering<br/>";
			$order = $order_fallback;
		}
		if ($order=='commented')
		{
			if (!file_exists(JPATH_SITE.DS.'components'.DS.'com_jcomments'.DS.'jcomments.php'))
			{
				echo "jcomments not installed, you need jcomments to use 'Most commented' ordering OR display comments information.<br/>\n";
				$order = $order_fallback;
			}
		}

		$order_col_2nd = '';
		$order_dir_2nd = '';
		if ($order!='default')
		{
			flexicontent_db::_getOrderByClause($params, $order, $i_as, $rel_as, $order_col_2nd, $order_dir_2nd, $sfx);
			$order_arr[2] = $order;
			$orderby .= ', '.$order_col_2nd.' '.$order_dir_2nd;
		}

		// Order by title after default ordering
		$orderby .= ($order_col_1st != $i_as.'.title' && $order_col_2nd != $i_as.'.title')  ?  ', '.$i_as.'.title'  :  '';
		$order = $order_arr;
		return $orderby;
	}

	private static function getRequestedItemOrder($params, $requestVar, $sfx, $fallback)
	{
		if (!$requestVar || !$params->get('orderby_override' . $sfx, 0)) return $fallback;

		$requested = \Joomla\CMS\Factory::getApplication()->getInput()->get($requestVar . $sfx, '', 'string');
		if (!is_string($requested) || $requested === '') return $fallback;

		$options = flexicontent_html::getOrderbyOptions($params, $sfx, str_starts_with($requested, 'custom:'));
		return array_key_exists($requested, $options) ? $requested : $fallback;
	}


	// Create order clause sub-parts
	static function _getOrderByClause(&$params, &$order='', $i_as='i', $rel_as='rel', &$order_col='', &$order_dir='', $sfx='')
	{
		// 'order' contains a symbolic order name to indicate using the category / global ordering setting
		switch ($order) {
			case 'date': case 'addedrev': /* 2nd is for module (PARAMETER FORM ELEMENT: fcordering) */
				$order_col	= $i_as.'.created';
				$order_dir	= 'ASC';
				break;
			case 'rdate': case 'added': /* 2nd is for module (PARAMETER FORM ELEMENT: fcordering) */
				$order_col	= $i_as.'.created';
				$order_dir	= 'DESC';
				break;
			case 'modified': case 'updated': /* 2nd is for module (PARAMETER FORM ELEMENT: fcordering) */
				$order_col	= $i_as.'.modified DESC, ' . $i_as.'.created';
				$order_dir	= 'DESC';
				break;
			case 'published':
				$order_col	= $i_as.'.publish_up';
				$order_dir	= 'DESC';
				break;
			case 'published_oldest':
				$order_col	= $i_as.'.publish_up';
				$order_dir	= 'ASC';
				break;
			case 'expired':
				$order_col	= $i_as.'.publish_down';
				$order_dir	= 'DESC';
				break;
			case 'expired_oldest':
				$order_col	= $i_as.'.publish_down';
				$order_dir	= 'ASC';
				break;
			case 'alpha':
				$order_col	= $i_as.'.title';
				$order_dir	= 'ASC';
				break;
			case 'ralpha': case 'alpharev': /* 2nd is for module (PARAMETER FORM ELEMENT: fcordering) */
				$order_col	= $i_as.'.title';
				$order_dir	= 'DESC';
				break;
			case 'author':
				$order_col	= 'u.name';
				$order_dir	= 'ASC';
				break;
			case 'rauthor':
				$order_col	= 'u.name';
				$order_dir	= 'DESC';
				break;
			case 'hits': case 'popular': /* 2nd is for module (PARAMETER FORM ELEMENT: fcordering) */
				$order_col	= $i_as.'.hits';
				$order_dir	= 'DESC';
				break;
			case 'rhits':
				$order_col	= $i_as.'.hits';
				$order_dir	= 'ASC';
				break;
			case 'order': case 'catorder': /* 2nd is for module (PARAMETER FORM ELEMENT: fcordering) */
				$order_col	= $rel_as.'.catid, '.$rel_as.'.ordering ASC, '.$i_as.'.id DESC';
				$order_dir	= '';
				break;
			case 'rorder':
				$order_col	= $rel_as.'.catid, '.$rel_as.'.ordering DESC, '.$i_as.'.id DESC';
				$order_dir	= '';
				break;
			case 'jorder':
				$order_col	= $i_as.'.ordering';
				$order_dir	= 'ASC';
				break;
			case 'rjorder':
				$order_col	= $i_as.'.ordering';
				$order_dir	= 'DESC';
				break;

			// SPECIAL case custom field
			case 'field':
				$cf = $sfx == '_2nd' ? 'f2' : 'f';
				$order_type = $params->get('orderbycustomfieldint'.$sfx, 0);
				switch( $order_type )
				{
					case 1:  $order_col = $cf.'.value_integer';  break;   // Integer  // 'CAST('.$cf.'.value AS SIGNED)'
					case 2:  $order_col = $cf.'.value_decimal'; break;    // Decimal  // 'CAST('.$cf.'.value AS DECIMAL(65,15))'
					case 3:  $order_col = $cf.'.value_datetime';  break;  // Date     // 'CAST('.$cf.'.value AS DATETIME)'
					case 4:  $order_col = ($sfx == '_2nd' ? 'file_hits2' : 'file_hits'); break;  // Download hits
					default: $order_col = $cf.'.value'; break;  // Text
				}
				$order_dir = strtoupper($params->get('orderbycustomfielddir'.$sfx, 'ASC')) == 'ASC' ? 'ASC' : 'DESC';
				if ($order_type != 4 && $order_dir=='ASC')
				{
					$order_col = 'ISNULL('.$cf.'.value), ' . $order_col;
				}
				break;

			// NEW ADDED
			case 'random_ppr':
				$order_col	= 'RAND()';
				$order_dir	= '';
				break;
			case 'random':
				// Convert session id to array of hex strings (4 bytes each)
				$sid = \Joomla\CMS\Factory::getApplication()->getSession()->getId();
				$sid = str_split(md5($sid), 8);
				// Create a SEED doing a XOR operation on session-ID to keep SEED to 4 bytes
				$seed = null;
				foreach($sid as $b)
				{
					$seed = ($seed == null)  ?  hexdec($b)  :  ($seed ^ hexdec($b));
				}
				$order_col	= 'RAND(' . $seed . ')';
				$order_dir	= '';
				break;
			case 'commented':
				$order_col	= 'comments_total';
				$order_dir	= 'DESC';
				break;
			case 'rated':
				$order_col	= 'votes DESC, rating_count';
				$order_dir	= 'DESC';
				break;
			case 'id':
				$order_col	= $i_as.'.id';
				$order_dir	= 'DESC';
				break;
			case 'rid':
				$order_col	= $i_as.'.id';
				$order_dir	= 'ASC';
				break;
			case 'alias':
				$order_col	= $i_as.'.alias';
				$order_dir	= 'ASC';
				break;
			case 'ralias':
				$order_col	= $i_as.'.alias';
				$order_dir	= 'DESC';
				break;

			case 'default':
			default:
				if (substr($order, 0, 7)=='custom:')
				{
					$order_parts = preg_split("/:/", $order);
					$_field_id = (int) @ $order_parts[1];
				}
				if (!empty($_field_id) && count($order_parts)==4)
				{
					$cf = $sfx == '_2nd' ? 'f2' : 'f';
					$order_type = strtolower($order_parts[2]);
					switch( $order_type )
					{
						case 'int':       $order_col = $cf.'.value_integer';  break;   // Integer  // 'CAST('.$cf.'.value AS SIGNED)'
						case 'decimal':   $order_col = $cf.'.value_decimal'; break;    // Decimal  // 'CAST('.$cf.'.value AS DECIMAL(65,15))'
						case 'date':      $order_col = $cf.'.value_datetime'; break;   // Date     // 'CAST('.$cf.'.value AS DATETIME)'
						case 'file_hits': $order_col = ($sfx == '_2nd' ? 'file_hits2' : 'file_hits'); break;  // Download hits
						default:          $order_col = $cf.'.value'; break;
					}
					$order_dir = strtoupper($order_parts[3])=='DESC' ? 'DESC' : 'ASC';
					if ($order_type != 'file_hits' && $order_dir=='ASC')
					{
						$order_col = 'ISNULL('.$cf.'.value), ' . $order_col;
					}
				} else {
					$sortable = array('id', 'title', 'alias', 'created', 'modified', 'publish_up', 'publish_down',
						'hits', 'ordering', 'state', 'catid', 'created_by', 'featured', 'access', 'language');
					$prefix = $i_as . '.';
					if (!is_string($order_col) || !str_starts_with($order_col, $prefix)
						|| !in_array(substr($order_col, strlen($prefix)), $sortable, true))
					{
						$order_col = $prefix . 'title';
					}
					$order_dir = is_string($order_dir) && strcasecmp($order_dir, 'DESC') === 0 ? 'DESC' : 'ASC';
				}
				break;
		}
		//echo "<br/>".$order_col." ".$order_dir."<br/>";
	}


	/**
	 * Build the order clause of category listings
	 *
	 * @access private
	 * @return string
	 */
	static function buildCatOrderBy(&$params, $order='', $request_var='', $config_param='cat_orderby', $c_as='c', $u_as='u', $default_order_col='', $default_order_dir='')
	{
		// Use global params ordering if parameters were not given
		if (!$params) $params = \Joomla\CMS\Component\ComponentHelper::getParams( 'com_flexicontent' );
		$app = \Joomla\CMS\Factory::getApplication();

		// 1. If forced ordering not given, then use ordering parameters from configuration
		if (!$order)
		{
			$order = $params->get($config_param, 'default');
		}

		// 2. If allowing user ordering override, then get ordering from HTTP request variable
		$request_order = $app->input->get($request_var, '', 'string');
		$order = $request_var && $request_order ? $request_order : $order;

		switch ($order)
		{
			case 'date':
				$order_col = $c_as.'.created_time';
				$order_dir = 'ASC';
				break;
			case 'rdate':
				$order_col = $c_as.'.created_time';
				$order_dir = 'DESC';
				break;
			case 'modified':
				$order_col = $c_as.'.modified_time DESC, ' . $c_as.'.created_time';
				$order_dir = 'DESC';
				break;
			case 'alpha':
				$order_col = $c_as.'.title';
				$order_dir = 'ASC';
				break;
			case 'ralpha':
				$order_col = $c_as.'.title';
				$order_dir = 'DESC';
				break;
			case 'author':
				$order_col = $u_as.'.name';
				$order_dir = 'ASC';
				break;
			case 'rauthor':
				$order_col = $u_as.'.name';
				$order_dir = 'DESC';
				break;
			case 'hits':
				$order_col = $c_as.'.hits';
				$order_dir = 'DESC';
				break;
			case 'rhits':
				$order_col = $c_as.'.hits';
				$order_dir = 'ASC';
				break;
			case 'order':
				$order_col = $c_as.'.lft';
				$order_dir = 'ASC';
				break;
			case 'random_ppr':
				$order_col	= 'RAND()';
				$order_dir	= '';
				break;
			case 'random':
				// Convert session id to array of hex strings (4 bytes each)
				$sid = \Joomla\CMS\Factory::getApplication()->getSession()->getId();
				$sid = str_split(md5($sid), 8);
				// Create a SEED doing a XOR operation on session-ID to keep SEED to 4 bytes
				$seed = null;
				foreach($sid as $b)
				{
					$seed = ($seed == null)  ?  hexdec($b)  :  ($seed ^ hexdec($b));
				}
				$order_col	= 'RAND(' . $seed . ')';
				$order_dir	= '';
				break;
			case 'default' :
			default:
				$order_col = $default_order_col ? $default_order_col : $i_as.'.title';
				$order_dir = $default_order_dir ? $default_order_dir : 'ASC';
				break;
		}

		$orderby 	= ' ORDER BY '.$order_col.' '.$order_dir;
		$orderby .= $order_col!=$c_as.'.title' ? ', '.$c_as.'.title' : '';   // Order by title after default ordering

		return $orderby;
	}


	/**
	 * Check in a record
	 *
	 * @param   string   $jtable_name    The name of the \Joomla\CMS\Table\Table class
	 * @param   string   $redirect_url   The redirect URL to set
	 * @param   object   $controller     The controller instance
	 *
	 * @since	1.5
	 */
	static function checkin($jtable_name, $redirect_url, $controller)
	{
		$cid = \Joomla\CMS\Factory::getApplication()->input->get('cid', array(0), 'array');
		$cid = ArrayHelper::toInteger($cid);

		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();
		$controller->setRedirect($redirect_url, '');

		static $canCheckinRecords = null;

		if ($canCheckinRecords === null)
		{
			$canCheckinRecords = $user->authorise('core.admin', 'com_checkin');
		}

		// Only attempt to check the row in if it exists.
		$checked_in = 0;
		$diff_user = array();
		$errors = array();

		foreach($cid as $pk)
		{
			if (!$pk)
			{
				continue;
			}

			// Get a new (DB) Table instance of the row to checkin.
			$__tblType = $jtable_name;
			$__tblPrefix = '';
			$__tblDb = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
			if ($__tblPrefix === 'TagsTable') {
				$table = \Joomla\CMS\Factory::getApplication()->bootComponent('com_tags')->getMVCFactory()->createTable($__tblType, 'Administrator');
			} elseif ($__tblPrefix === 'JTable') {
				$__tblClass = '\\Joomla\\CMS\\Table\\' . ucfirst($__tblType);
				$table = new $__tblClass($__tblDb);
			} else {
				$__tblClass = $__tblPrefix . ucfirst($__tblType);
				require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/tables/' . strtolower($__tblType) . '.php';
				$table = new $__tblClass($__tblDb);
			}

			if (!$table->load($pk))
			{
				$errors[] = 'ID: ' . $pk . ': ' . $table->getError();
				continue;
			}

			// Record check-in is allowed if either (a) current user has Global Checkin privilege OR (b) record checked out by current user
			if (!$table->checked_out)
			{
				continue;
			}

			if (!$canCheckinRecords && $table->checked_out != $user->id)
			{
				$diff_user[] = $pk;
				continue;
			}

			// Attempt to check the row in.
			if (!$table->checkin($pk))
			{
				// Do not add too many errors, limit to 3
				if (count($errors) < 3)
				{
					$errors[] = 'ID: ' . $pk . ': ' . $table->getError();
				}

				continue;
			}

			$checked_in++;
		}

		// Start by mentioning the successful checkins operations
		$msg = \Joomla\CMS\Language\Text::sprintf('FLEXI_RECORD_CHECKED_IN_SUCCESSFULLY', $checked_in);

		if (count($diff_user))
		{
			$msg .= '<br/><br/>IDs: ' . implode(', ', $diff_user) . ' -- ' . \Joomla\CMS\Language\Text::_('FLEXI_RECORD_CHECKED_OUT_DIFF_USER');
		}

		if (count($errors))
		{
			$msg .= '<br/><br/>' . implode('<br/> ', $errors);
		}

		$controller->setRedirect( $redirect_url, $msg, ($errors ? 'error' : 'message') );
	}


	/**
	 * Return field types grouped or not
	 *
	 * @return array
	 * @since 1.5
	 */
	static function getFieldTypes($group=false, $usage=false, $published=false)
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$query = 'SELECT plg.element AS field_type, plg.name as title'
			.($usage ? ', count(f.id) as assigned' : '')
			.' FROM #__extensions AS plg'
			.($usage ? ' LEFT JOIN #__flexicontent_fields AS f ON (plg.element = f.field_type AND f.iscore=0)' : '')
			.' WHERE '.($published ? 'plg.enabled=1' : '1')
			.'  AND plg.`type` = ' . $db->Quote('plugin')
			.'  AND plg.`folder` = ' . $db->Quote('flexicontent_fields')
			.'  AND plg.`element` <> ' . $db->Quote('core')
			.($usage ? ' GROUP BY plg.element, plg.name' : '')
			.' ORDER BY title ASC'
			;

		$db->setQuery($query);
		$field_types = $db->loadObjectList('field_type');
		$lang = \Joomla\CMS\Factory::getApplication()->getLanguage();

		foreach($field_types as $field_type) {
			// A plugin manifest may name the plugin with a language key, as Joomla's own do (the Comments field:
			// PLG_FLEXICONTENT_FIELDS_COMMENTS). That key is stored as the name, so load the plugin's language
			// (administrator folder first, then the plugin's own) and show its translation.
			if (preg_match('/^[A-Z][A-Z0-9_]*$/', $field_type->title)) {
				$extension = 'plg_flexicontent_fields_' . $field_type->field_type;

				foreach (array($extension, $extension . '.sys') as $file) {
					$lang->load($file, JPATH_ADMINISTRATOR)
						|| $lang->load($file, JPATH_PLUGINS . '/flexicontent_fields/' . $field_type->field_type);
				}

				$field_type->title = \Joomla\CMS\Language\Text::_($field_type->title);
			}

			$field_type->friendly = preg_replace("/FLEXIcontent[ \t]*-[ \t]*/i", "", $field_type->title);
		}
		if (!$group) return $field_types;

		$grps = array(
			\Joomla\CMS\Language\Text::_('FLEXI_SELECTION_FIELDS')          => array('radio', 'radioimage', 'checkbox', 'checkboximage', 'select', 'selectmultiple'),
			\Joomla\CMS\Language\Text::_('FLEXI_SINGLE_PROP_FIELDS')        => array('color', 'date', 'text', 'textarea', 'textselect'),
			\Joomla\CMS\Language\Text::_('FLEXI_MULTIPLE_PROP_FIELDS')      => array('weblink', 'email', 'phonenumbers', 'termlist'),
			\Joomla\CMS\Language\Text::_('FLEXI_MEDIA_MINI_APPS_FIELDS')    => array('file', 'image', 'mediafile', 'sharedmedia', 'addressint'),
			\Joomla\CMS\Language\Text::_('FLEXI_ITEM_FORM_FIELDS')          => array('subform', 'fieldgroup', 'account_via_submit', 'custom_form_html', 'coreprops'),
			\Joomla\CMS\Language\Text::_('FLEXI_DISPLAY_MANAGEMENT_FIELDS') => array('toolbar', 'fcloadmodule', 'fcpagenav', 'linkslist', 'authoritems', 'jprofile', 'comments', 'discussion'),
			\Joomla\CMS\Language\Text::_('FLEXI_ITEM_RELATION_FIELDS')      => array('relation', 'relation_reverse', 'autorelationfilters')
		);
		foreach($grps as $grpname => $field_type_arr)
		{
			$field_types_grp[$grpname] = array();
			foreach($field_type_arr as $field_type)
			{
				if ( !empty($field_types[$field_type]) ) {
					$field_types_grp[$grpname][$field_type] = $field_types[$field_type];
				}
				unset($field_types[$field_type]);
			}
		}
		// Remaining fields
		$field_types_grp['3rd-Party / Other Fields'] = $field_types;

		return $field_types_grp;
	}


	/**
	 * Method to get data/parameters of thie given or all types
	 *
	 * @access public
	 * @return object
	 */
	static function getTypeData($contenttypes_list = false, $state = null)
	{
		static $cached = null;

		if (is_array($contenttypes_list))
		{
			$contenttypes_list = ArrayHelper::toInteger($contenttypes_list);
			$contenttypes_list = implode(',', $contenttypes_list);
		}

		// The result depends on the state filter too (state 1 from the search view and flexiadvsearch, none from the module)
		$cache_key = $contenttypes_list . '|' . ($state === null ? '*' : (int) $state);

		if (isset($cached[$cache_key]))
		{
			return $cached[$cache_key];
		}

		// Retrieve item's Content Type parameters
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$query = $db->getQuery(true)
			->select('*')
			->from('#__flexicontent_types AS t');
		if ($state !== null) $query->where('t.published = ' . (int) $state);

		if ($contenttypes_list)
		{
			$query->where('id IN (' . $contenttypes_list . ')');
		}

		$types = $db->setQuery($query)->loadObjectList('id');

		foreach ($types as $type)
		{
			$type->params = new \Joomla\Registry\Registry($type->attribs);
		}

		$cached[$cache_key] = $types;
		return $types;
	}


	static function getOriginalContentItemids($_items, $ids=null)
	{
		if (empty($ids) && empty($_items)) return array();

		if (is_array($_items))
			$items = & $_items;
		else
			$items = array( & $_items );

		if (empty($ids))
		{
			$ids = array();
			foreach($items as $item) $ids[] = $item->id;
		}

		// Get associated translations
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		// Most relation lists on a single-language site have no associations at all.
		// Still assign each item's own ID below, just as an empty lookup would.
		static $hasItemAssociations = null;
		if ($hasItemAssociations === null)
		{
			$hasItemAssociations = (bool) $db->setQuery(
				"SELECT 1 FROM #__associations WHERE context = 'com_content.item' LIMIT 1"
			)->loadResult();
		}

		$assoc_keys = array();
		if ($hasItemAssociations)
		{
			$query = 'SELECT a.id as id, k.id as original_id'
				. ' FROM #__associations AS a'
				. ' JOIN #__associations AS k ON a.`key`=k.`key`'
				. ' JOIN #__content AS i ON i.id = k.id AND i.language = '. $db->Quote(flexicontent_html::getSiteDefaultLang())
				. ' WHERE a.id IN ('. implode(',', $ids) .') AND a.context = "com_content.item"'
			;
			$assoc_keys = $db->setQuery($query)->loadObjectList('id');
		}

		if (!empty($items))
		{
			foreach($items as $item) $item->lang_parent_id = isset($assoc_keys[$item->id]) ? $assoc_keys[$item->id]->original_id : $item->id;
		}
		else
			return $assoc_keys;
	}


	static function getLangAssocs($ids, $config = null)
	{
		$config = $config ?: (object) array(
			'table'    => 'content',
			'table_ext'=> null,
			'ext_id'   => null,
			'context'  => 'com_content.item',
			'created'  => 'created',
			'modified' => 'modified',
		);

		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$query = 'SELECT a.id as item_id, i.id as id, i.title, i.' . $config->created . ' as created, i.' . $config->modified . ' as modified, '
			. ' i.language as language, i.language as lang, ' . $db->qn('a.key') . ' as ' . $db->qn('key') 
			. (!empty($config->state) ?', i.' . $config->state . ' AS state ' : '')
			. (!empty($config->catid) ?', i.' . $config->catid . ' AS catid ' : '')
			. (!empty($config->is_uptodate) ?', ext.' . $config->is_uptodate . ' AS is_uptodate ' : '')
			. ' FROM #__associations AS a'
			. ' JOIN #__associations AS k ON a.`key`=k.`key`'
			. ' JOIN ' . $db->qn('#__' . $config->table) . ' AS i ON i.id = k.id'
			. (!empty($config->table_ext) ? ' JOIN ' . $db->qn('#__' . $config->table_ext) . ' AS ext ON i.id = ext.' . $config->ext_id : '')
			. ' WHERE a.id IN ('. implode(',', $ids) .') AND a.context = ' . $db->quote($config->context)
		;
		$associations = $db->setQuery($query)->loadObjectList();

		$translations = array();

		foreach ($associations as $assoc)
		{
			$assoc->shortcode = strpos($assoc->language,'-')  ?  substr($assoc->language, 0, strpos($assoc->language,'-'))  :  $assoc->language;
			$translations[$assoc->item_id][$assoc->id] = $assoc;
		}

		return $translations;
	}


	/**
	 * Method to save language associations
	 *
	 * @return  boolean True if successful
	 */
	static function saveAssociations(&$item, &$data, $context, $add_current = false)
	{
		// Check if associations are enabled, but also mantain associations if associations data are no present, 
		if (!flexicontent_db::useAssociations() || !isset($data['associations']))
		{
			return true;
		}


		/**
		 * Prepare / check associations array
		 */

		// Unset empty associations from associations array, to avoid save them in the associations table
		$associations = !empty($data['associations']) ? $data['associations'] : array();

		foreach ($associations as $tag => $id)
		{
			if (empty($id)) unset($associations[$tag]);
		}

		// Raise notice that associations should be empty if language of current item is '*' (ALL)
		$all_language = $item->language == '*';
		if ($all_language && !empty($associations))
		{
			\Joomla\CMS\Factory::getApplication()->enqueueMessage(\Joomla\CMS\Language\Text::_('FLEXI_ERROR_ALL_LANGUAGE_ASSOCIATED'), 'notice');
		}

		// Add current item to associations if this is desired
		if ($add_current)
		{
			$associations[$item->language] = $item->id;
		}

		// Make sure associations ids are integers
		$associations = ArrayHelper::toInteger($associations);

		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$query = $db->getQuery(true)
			->select($db->qn('key'))
			->from('#__associations')
			->where($db->qn('context') . ' = ' . $db->quote($context))
			->where($db->qn('id') . ' = ' . (int) $item->id)
		;
		$key = $db->setQuery($query)->loadResult();


		// ***
		// *** Delete old associations for item, and remove given associations for other association groups
		// ***
		if ($key || $associations)
		{
			$record_ids = ArrayHelper::toInteger($associations);
			$where = array();
			if ($key) $where[] = $db->qn('key') . ' = ' . $db->quote($key);
			if ($associations) $where[] = ' id IN (' . implode(',', $record_ids) . ')';

			$query = $db->getQuery(true)
				->delete('#__associations')
				->where($db->qn('context') . ' = ' . $db->quote($context))
				->where('(' . implode(' OR ', $where) . ')');
			$db->setQuery($query)->execute();

			if ($context === 'com_content.item')
			{
				$ocLang = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent')->get('original_content_language', '_site_default_');
				$ocLang = $ocLang === '_site_default_' ? \Joomla\CMS\Component\ComponentHelper::getParams('com_languages')->get('site', '*') : $ocLang;
				$ocLang = $ocLang !== '_disable_' && $ocLang !== '*' ? $ocLang : false;
				if ($item->language === $ocLang)
				{
					$query = $db->getQuery(true)
						->update('#__flexicontent_items_ext')
						->set($db->qn('is_uptodate') . ' = 0')
						->where($db->qn('item_id') . ' IN (' . implode(',', $record_ids) . ')');
					$db->setQuery($query)->execute();
				}
			}
		}


		// ***
		// *** Add new associations
		// ***

		// Only add language associations if item language is not '*' (ALL)
		if ($all_language || count($associations)<=1) return true;

		$key = md5(json_encode($associations));
		$query->clear()
			->insert('#__associations');

		foreach ($associations as $id)
		{
			$query->values($id . ',' . $db->quote($context) . ',' . $db->quote($key));
		}

		$db->setQuery($query);
		$db->execute();

		return true;
	}


	/**
	 * Get non-translatable flags of the category fields: 'main' (coreprops field 'form_category') and 'secondary' (core field 'categories')
	 *
	 * @return  array  array('main' => bool, 'secondary' => bool)
	 */
	static function getCategoriesUntranslatable()
	{
		static $flags = null;

		if ($flags === null)
		{
			$flags = array('main' => false, 'secondary' => false);

			if (static::useAssociations())
			{
				$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
				$rows = $db->setQuery(
					'SELECT name, untranslatable FROM #__flexicontent_fields'
					. ' WHERE (iscore = 1 AND field_type = ' . $db->quote('categories') . ')'
					. ' OR (field_type = ' . $db->quote('coreprops') . ' AND name = ' . $db->quote('form_category') . ')'
				)->loadObjectList();

				foreach ($rows as $row)
				{
					$key = $row->name === 'form_category' ? 'main' : 'secondary';
					$flags[$key] = $flags[$key] || (bool) $row->untranslatable;
				}
			}
		}

		return $flags;
	}


	/**
	 * Check if the user can modify an item that is associated (language association) with an item being saved
	 * Association membership does not grant permission to edit the target item, also skip items checked out by other users
	 *
	 * @param   int                           $item_id  The associated (target) item
	 * @param   \Joomla\CMS\User\User|null  $user     The user, defaults to the current user
	 *
	 * @return  boolean
	 */
	static function canEditAssocItem($item_id, $user = null, $mainCategoryChanges = false)
	{
		$item_id = (int) $item_id;
		$user = $user ?: \Joomla\CMS\Factory::getApplication()->getIdentity();
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$row = $db->setQuery('SELECT created_by, checked_out, state FROM #__content WHERE id = ' . $item_id)->loadObject();
		$asset = 'com_content.article.' . $item_id;

		if (!$row || (!empty($row->checked_out) && (int) $row->checked_out !== (int) $user->id))
		{
			return false;
		}

		$ownsItem = !empty($row->created_by) && (int) $row->created_by === (int) $user->id;
		if (!$user->authorise('core.edit', $asset) && !($ownsItem && $user->authorise('core.edit.own', $asset)))
		{
			return false;
		}

		// Synchronization writes directly to the live translation. Apply its own approval policy.
		$params = \Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent');
		$canPublish = $user->authorise('core.edit.state', $asset)
			|| ($ownsItem && $user->authorise('core.edit.state.own', $asset));
		if (!$params->get('use_versioning', 1))
		{
			return !$mainCategoryChanges || $canPublish || in_array((int) $row->state, array(-3, -4), true);
		}
		return $canPublish || in_array((int) $row->state, array(-3, -4), true)
			|| $user->authorise('flexicontent.autoapprovechanges', 'com_flexicontent');
	}


	/**
	 * Method to check if the main or the secondary categories are configured as non-translatable
	 *
	 * @return  boolean
	 */
	static function isCategoriesFieldUntranslatable()
	{
		$flags = static::getCategoriesUntranslatable();

		return $flags['main'] || $flags['secondary'];
	}


	/**
	 * Copy the main and/or secondary categories of an item to the items it is associated with (according to the non-translatable flags)
	 * If a category has an associated category in the language of the target item, then that category is used, otherwise the same category
	 *
	 * @param   int         $item_id       The item having the categories to be copied
	 * @param   int[]|null  $allowed_cats  Categories the saving user may newly assign, or null when the caller provides no restriction
	 * @param   int[]       $excluded_items  Items with their own authorization and update in the batch selection
	 *
	 * @return  int[]  IDs of items that were updated
	 */
	static function propagateCategoriesToAssocs($item_id, ?array $allowed_cats = null, array $excluded_items = array())
	{
		$item_id = (int) $item_id;
		$updated = array();
		$flags = static::getCategoriesUntranslatable();

		if (!$item_id || (!$flags['main'] && !$flags['secondary']))
		{
			return $updated;
		}

		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$assocs = static::getLangAssocs(array($item_id));
		$assoc_ids = isset($assocs[$item_id]) ? array_diff(array_keys($assocs[$item_id]), array($item_id), $excluded_items) : array();

		if (!$assoc_ids)
		{
			return $updated;
		}

		$catid = (int) $db->setQuery('SELECT catid FROM #__content WHERE id = ' . $item_id)->loadResult();
		$cats  = array_map('intval', (array) $db->setQuery('SELECT catid FROM #__flexicontent_cats_item_relations WHERE itemid = ' . $item_id)->loadColumn());

		if (!$catid)
		{
			return $updated;
		}

		$cats[] = $catid;
		$cats = array_values(array_unique($cats));
		$secondary_cats = array_values(array_diff($cats, array($catid)));
		$user = \Joomla\CMS\Factory::getApplication()->getIdentity();

		// Categories (and their associated categories by language)
		$cat_assocs = $db->setQuery(
			'SELECT a.id AS src_id, c.id, c.language'
			. ' FROM #__associations AS a'
			. ' JOIN #__associations AS k ON a.' . $db->qn('key') . ' = k.' . $db->qn('key') . ' AND k.context = a.context'
			. ' JOIN #__categories AS c ON c.id = k.id'
			. ' WHERE a.context = ' . $db->quote('com_categories.item') . ' AND a.id IN (' . implode(',', $cats) . ')'
		)->loadObjectList();

		$cat_map = array();
		foreach ($cat_assocs as $ca)
		{
			$cat_map[(int) $ca->src_id][$ca->language] = (int) $ca->id;
		}

		foreach ($assoc_ids as $assoc_id)
		{
			$assoc_id = (int) $assoc_id;

			$lang = $assocs[$item_id][$assoc_id]->language;

			$map = function ($cid) use ($cat_map, $lang)
			{
				return isset($cat_map[$cid][$lang]) ? $cat_map[$cid][$lang] : (int) $cid;
			};

			$t_catid_old = (int) $db->setQuery('SELECT catid FROM #__content WHERE id = ' . $assoc_id)->loadResult();

			$t_old   = array_map('intval', (array) $db->setQuery('SELECT catid FROM #__flexicontent_cats_item_relations WHERE itemid = ' . $assoc_id)->loadColumn());
			$t_catid = $flags['main'] ? $map($catid) : $t_catid_old;
			if (!static::canEditAssocItem($assoc_id, $user, $t_catid !== $t_catid_old))
			{
				continue;
			}

			if ($flags['secondary'])
			{
				$t_cats = array_map($map, $secondary_cats);
				// Main category was not shared: keep its own main category
				$t_cats[] = $t_catid;
			}
			else
			{
				// Secondary categories were not shared: keep the existing ones, only make sure the main category is in
				$t_cats = array_values(array_diff($t_old, array($t_catid_old)));
				$t_cats[] = $t_catid;
			}

			$t_cats = array_values(array_unique($t_cats));
			if ($allowed_cats !== null)
			{
				$added_cats = array_diff($t_cats, $t_old);
				if ($t_catid !== $t_catid_old)
				{
					$added_cats[] = $t_catid;
				}
				if (array_diff($added_cats, $allowed_cats))
				{
					continue;
				}
			}

			if ($flags['main'])
			{
				$db->setQuery('UPDATE #__content SET catid = ' . $t_catid . ' WHERE id = ' . $assoc_id)->execute();
				$db->setQuery('UPDATE #__flexicontent_items_tmp SET catid = ' . $t_catid . ' WHERE id = ' . $assoc_id)->execute();

				// Item permissions are inherited from the main category: move the item's asset under the new category's asset
				$asset     = new \Joomla\CMS\Table\Asset($db);
				$cat_asset = (int) $db->setQuery('SELECT asset_id FROM #__categories WHERE id = ' . $t_catid)->loadResult();

				if ($cat_asset && $asset->loadByName('com_content.article.' . $assoc_id) && (int) $asset->parent_id !== $cat_asset)
				{
					$asset->setLocation($cat_asset, 'last-child');
					$asset->store();
				}
			}

			$db->setQuery('DELETE FROM #__flexicontent_cats_item_relations WHERE itemid = ' . $assoc_id)->execute();

			$vals = array();
			foreach ($t_cats as $c)
			{
				$vals[] = '(' . (int) $c . ',' . $assoc_id . ')';
			}

			$db->setQuery('INSERT INTO #__flexicontent_cats_item_relations (catid, itemid) VALUES ' . implode(',', $vals))->execute();
			if ($t_catid !== $t_catid_old || array_diff($t_cats, $t_old) || array_diff($t_old, $t_cats))
			{
				static::reindexAssociatedArticle($assoc_id);
			}
			$updated[] = $assoc_id;
		}

		return $updated;
	}


	/** Association writes bypass the article model's normal after-save notification. */
	protected static function reindexAssociatedArticle($id)
	{
		require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/findervisibility.php';
		if (!FlexicontentFinderVisibility::indexingEnabled())
		{
			return;
		}

		$app = \Joomla\CMS\Factory::getApplication();
		$table = $app->bootComponent('com_content')->getMVCFactory()->createTable('Article', 'Administrator');
		if ($table->load($id))
		{
			FlexicontentFinderVisibility::notify('onFinderAfterSave', array('com_content.article', $table, false));
		}
	}

	/**
	 * Method to determine if J3.1+ associations should be used
	 *
	 * @return  boolean True if using J3 associations; false otherwise.
	 */
	static function useAssociations()
	{
		static $assoc = null;

		if (!is_null($assoc))
		{
			return $assoc;
		}

		$app = \Joomla\CMS\Factory::getApplication();

		$assoc = FLEXI_J30GE && \Joomla\CMS\Language\Associations::isEnabled();
		$component = 'com_flexicontent';
		$cname = str_replace('com_', '', $component);
		$j3x_assocs = true;

		if (!$assoc || !$component || !$cname || !$j3x_assocs)
		{
			$assoc = false;
		}
		else
		{
			$hname = $cname . 'HelperAssociation';
			// Lazy class loading (was JLoader::register): loaded only if/when used.
			spl_autoload_register(static function ($class) use ($component, $hname) {
				if ($class === $hname && is_file(JPATH_SITE . '/components/' . $component . '/helpers/association.php')) require_once JPATH_SITE . '/components/' . $component . '/helpers/association.php';
			}, true, true);

			$assoc = class_exists($hname) && !empty($hname::$category_association);
		}

		return $assoc;
	}


	/**
	 * Check and fix Joomla Tags table
	 *
	 * @return  void
	 *
	 * @since   3.3.8
	 */
	static function checkFixJTagsTable()
	{
		static $tags_table_fix_needed = null;

		if ($tags_table_fix_needed !== null)
		{
			return;
		}

		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		// A node must have a positive span even if its parent is correct.
		$query = 'SELECT 1 FROM #__tags WHERE (parent_id = 0 AND id <> 1) OR lft >= rgt LIMIT 1';
		$tags_table_fix_needed = (bool) $db->setQuery($query)->loadResult();

		// Fix Joomla tags table
		if ($tags_table_fix_needed)
		{
			$query = 'UPDATE #__tags SET parent_id = 1 WHERE parent_id = 0 AND id <> 1';
			$db->setQuery($query)->execute();

			if(FLEXI_J40GE)
			{
				$tbl = \Joomla\CMS\Factory::getApplication()
					->bootComponent('com_tags')
					->getMVCFactory()
					->createTable('Tag', 'Administrator');
			} else
			{
				$tbl = \Joomla\CMS\Factory::getApplication()->bootComponent('com_tags')->getMVCFactory()->createTable('Tag', 'Administrator');
			}

			$tbl->rebuild();
		}
	}


	/**
	 * Give a record the values that the database stores for it when strict mode is off, so that strict mode accepts it too.
	 *
	 * With strict mode off, the database cuts a text that is longer than its VARCHAR column, stores an empty string in
	 * a number column as 0, fills a NOT NULL column that has no default and that an INSERT leaves out with an empty
	 * string or 0, and stores the same for a NULL that an UPDATE writes into a NOT NULL column. With strict mode on
	 * (the mode Joomla sets on its connection) it refuses the statement in all four cases. Here the record gets those
	 * same values before it is stored.
	 *
	 * @param   object  $record       The record that will be stored
	 * @param   array   $columns      The columns of its table, as returned by getTableColumns($table, false)
	 * @param   bool    $isNew        True for an INSERT: the required columns that the record does not set are filled too
	 * @param   bool    $updateNulls  True for an UPDATE that also writes the properties that are NULL
	 *
	 * @return  void
	 */
	static function fitRecordToColumns($record, $columns, $isNew = false, $updateNulls = false)
	{
		foreach ($columns as $name => $column)
		{
			$type    = strtolower((string) $column->Type);
			$numeric = (bool) preg_match('/^(tinyint|smallint|mediumint|int|bigint|decimal|float|double|bit)/', $type);

			if (!isset($record->$name))
			{
				// Leave out: columns that may be NULL, the auto-increment key, and dates
				if ($column->Null !== 'NO' || stripos((string) $column->Extra, 'auto_increment') !== false || preg_match('/^(date|time|year)/', $type))
				{
					continue;
				}

				// An INSERT leaves the column out: the database needs a value only if the column has no default
				if ($isNew ? $column->Default !== null : (!$updateNulls || !property_exists($record, $name)))
				{
					continue;
				}

				$record->$name = $numeric ? 0 : '';
			}

			elseif ($numeric && $record->$name === '')
			{
				$record->$name = 0;
			}

			elseif (is_string($record->$name) && preg_match('/^(?:var)?char\((\d+)\)/', $type, $m) && StringHelper::strlen($record->$name) > (int) $m[1])
			{
				$record->$name = StringHelper::substr($record->$name, 0, (int) $m[1]);
			}
		}
	}


	/**
	 * The same for a record of the given table: see fitRecordToColumns()
	 *
	 * @param   object  $record  The record that will be stored
	 * @param   string  $table   The name of its table, e.g. '#__flexicontent_files'
	 * @param   bool    $isNew   True for an INSERT
	 *
	 * @return  void
	 */
	static function fitRecordToTable($record, $table, $isNew = false)
	{
		static $columns = array();

		if (!isset($columns[$table]))
		{
			$columns[$table] = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class)->getTableColumns($table, false);
		}

		self::fitRecordToColumns($record, $columns[$table], $isNew);
	}


	/**
	 * Find Joomla tags when given respective FC tags, creating them if they do not exist
	 *
	 * @param   array   $tags       Tags text array from the field
	 * @param   array   $checkACL   Flag to indicate if tag creation ACL should be used
	 * @param   string  $indexCol   Tag table column (name) whose value to use for indexing the return array
	 *
	 * @return  array   An array of tag data (or null tag data), indexed by the value of the given tag column
	 *
	 * @since   3.4.0
	 */
	static function createFindJoomlaTags($tags, $checkACL = true, $indexCol = 'null')
	{
		flexicontent_db::checkFixJTagsTable();

		$newTags = array();

		if (empty($tags) || (count($tags) === 1 && reset($tags) === ''))
		{
			return $newTags;
		}

		// We will use the tags table to store them
		$tagTable = \Joomla\CMS\Factory::getApplication()->bootComponent('com_tags')->getMVCFactory()->createTable('Tag', 'Administrator');

		if(FLEXI_J40GE && !$tagTable)
        {
			$tagTable = \Joomla\CMS\Factory::getApplication()
				->bootComponent('com_tags')
				->getMVCFactory()
				->createTable('Tag', 'Administrator');
		}

		$canCreate = \Joomla\CMS\Factory::getApplication()->getIdentity()->authorise('core.create', 'com_tags');

		foreach ($tags as $key => $tag)
		{
			// Get Tag Text, removing the #new# prefix that identifies new tags
			$tagText = is_object($tag) ? $tag->name : str_replace('#new#', '', $tag);

			$loaded = false;

			// Clear old data if exist
			$tagTable->reset();

			// (A) Try to load the selected tag via id
			$jtag_found = is_object($tag)
				? ((int) $tag->jtag_id && $tagTable->load((int) $tag->jtag_id))
				: ((int) $tag && $tagTable->load((int) $tag));

			$return_index = is_object($tag) && $indexCol
				? $tag->{$indexCol}
				: $tagText;

			if ($jtag_found)
			{
				$loaded = true;
			}

			// (B) Try to load the selected tag via title
			elseif ($tagTable->load(array('title' => $tagText)))
			{
				$loaded = true;
			}

			// (C) Try to load auto-created alias, and (D) Fail if not found
			else
			{
				// If user is not allowed to create tags, don't create new tag
				$is_new = is_object($tag) ? true : strpos($tag, '#new#') !== false;

				if ($checkACL && !$canCreate && $is_new)
				{
					$newTags[$return_index] = null;
					continue;
				}

				// Set title then call check() method to auto-create an alias
				$tagTable->title = $tagText;
				$tagTable->check();

				// (C) Try to load the selected tag, via auto-created alias
				if ($tagTable->alias && $tagTable->load(array('alias' => $tagTable->alias)))
				{
					$loaded = true;
				}

				// (D) Tag not found. Create a new tag at top-level with language 'ALL', with public access
				else
				{
					// Prepare tag data
					$tagTable->id        = 0;
					$tagTable->title     = $tagText;
					$tagTable->published = 1;

					// Language ALL, Public access (assumed ... 1)
					$tagTable->language = '*';
					$tagTable->access   = 1;

					// Make this item a child of the root tag
					$tagTable->parent_id = $tagTable->getRootId();
					$tagTable->setLocation($tagTable->getRootId(), 'last-child');

					// Try to store tag
					if ($tagTable->check())
					{
						// Assign the alias as path (autogenerated tags have always level 1)
						$tagTable->path = $tagTable->alias;

						// A new row of Joomla's tags table: its required columns (description, ...) need a value,
						// or strict mode refuses the INSERT
						self::fitRecordToColumns($tagTable, $tagTable->getFields(), true);

						if ($tagTable->store())
						{
							$loaded = true;
						}
					}
				}
			}

			if ($loaded)
			{
				$newTags[$return_index] = (object) array(
					'id'    => (int) $tagTable->id,
					'title' => $tagTable->title,
					'alias' => $tagTable->alias
				);
			}
			else
			{
				$newTags[$return_index] = null;
			}
		}

		return $newTags;
	}


	/**
	 * Method to unserialize arrays only
	 *
	 * @return  array or empty array if invalid data (serialized inner object is found)
	 */
	/** Decode legacy serialized data without constructing any PHP objects. */
	static function unserialize($value)
	{
		return flexicontent_security::unserialize($value);
	}

	static function unserialize_array($v, $force_array=false, $force_value = true)
	{
		if (is_array($v))
		{
			return flexicontent_security::isDataValue($v) ? $v : ($force_array ? array() : false);
		}
		if ($v === null || $v === '') return $force_array ? array() : false;
		if (is_object($v) || is_resource($v)) return $force_array ? array() : false;
		if ($v === false) return $force_array ? array() : false;
		if (!is_string($v)) return $force_value ? ($force_array ? array($v) : $v) : false;

		$result = preg_match('/^a:\d+:{.*}$/s', $v) ? self::unserialize($v) : false;
		if ($result !== false)
		{
			return $force_array && !is_array($result) ? array($result) : $result;
		}
		return $force_value ? ($force_array ? array($v) : $v) : false;
	}


	/**
	 * Get a list of the user groups.
	 *
	 * @return  array
	 * @since   3.2
	 */
	private static function _getUserGroupIDs()
	{
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$query = $db->getQuery(true);
		$query
			->select('a.id')
			->from('#__usergroups AS a');

		return $db->setQuery($query)->loadColumn();
	}


	/**
	 * Get a list of the user groups.
	 *
	 * @return  array
	 * @since   3.2
	 */
	static function getSuperUserID()
	{
		// Return already found super user ID
		static $superUserID = null;
		if ($superUserID !== null)
		{
			return $superUserID;
		}

		// Find usergroups with Super Admin privilege
		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);
		$groupIDs = flexicontent_db::_getUserGroupIDs();
		$suGroupIDs = array();

		foreach($groupIDs as $groupID)
		{
			if ( \Joomla\CMS\Access\Access::checkGroup($groupID, 'core.admin') )
			{
				$suGroupIDs[] = $groupID;
			}
		}

		// Find the fist user that is super id
		$query = 'SELECT DISTINCT id FROM #__users as u'
			. ' JOIN #__user_usergroup_map ugm ON u.id = ugm.user_id AND ugm.group_id IN (' . implode(',', $suGroupIDs) . ')'
			. ' LIMIT 1';

		return $superUserID = $db->setQuery($query)->loadResult();
	}
}
