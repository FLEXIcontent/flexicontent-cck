<?php
/**
 * @version		$Id: search.php 14401 2010-01-26 14:10:00Z louis $
 * @package  Joomla
 * @subpackage	Search
 * @copyright	Copyright (C) 2005 - 2010 Open Source Matters. All rights reserved.
 * @license		GNU/GPL, see LICENSE.php
 * Joomla! is free software. This version may have been modified pursuant to the
 * GNU General Public License, and as distributed it includes or is derivative
 * of works licensed under the GNU General Public License or other free or open
 * source software licenses. See COPYRIGHT.php for copyright notices and
 * details.
 */

// Check to ensure this file is included in Joomla!
defined('_JEXEC') or die( 'Restricted access' );

use Joomla\String\StringHelper;
use Joomla\CMS\Language\LanguageHelper;

if (!defined('DS'))  define('DS',DIRECTORY_SEPARATOR);
require_once (JPATH_ADMINISTRATOR.DS.'components'.DS.'com_flexicontent'.DS.'defineconstants.php');

/**
 * @package		Joomla
 * @subpackage	Search
 */
class FLEXIadvsearchHelper
{
	static function santiseSearchWord(&$searchword, $searchphrase, $min=2)
	{
		$ignored = false;
		$pruned  = array();
		$lang = \Joomla\CMS\Factory::getApplication()->getLanguage();
		$lang_tag = $lang->getTag();

		$search_ignore = array();
		$ignoreFile = LanguageHelper::getLanguagePath().DS.$lang_tag.DS.$lang_tag.'.ignore.php';

		if (file_exists($ignoreFile))
		{
			include $ignoreFile;
		}

	 	// check for words to ignore
		$aterms = explode(' ', StringHelper::strtolower($searchword));

		// first case is single ignored word
		if (count($aterms) === 1 && in_array(StringHelper::strtolower($searchword), $search_ignore))
		{
			$ignored = true;
		}

		// A short search term is not removed here: the text search looks it up as a whole word, or it reports
		// that it could not, see flexicontent_db::getFulltextSearch(). The category view does the same

		// next is to remove ignored words from type 'all' or 'any' (not exact) searches with multiple words
		if (count($aterms) > 1 && $searchphrase !== 'exact' && array_intersect($aterms, $search_ignore))
		{
			$pruned = array_values(array_intersect($aterms, $search_ignore));
			$searchword = implode(' ', array_diff($aterms, $search_ignore));
		}

		// Set the words that were removed, to tell the visitor about them
		\Joomla\CMS\Factory::getApplication()->input->set('shortwords_sanitize', implode(' ', $pruned));

		return $ignored;
	}

	static function limitSearchWord(&$searchword, $min=2, $max=20)
	{
		$restriction = false;

		// maximum searchword length character limit
		if (StringHelper::strlen($searchword) > $max)
		{
			$searchword 	= StringHelper::substr( $searchword, 0, $max );
			$restriction 	= true;
		}

		// minimum searchword length character limit
		if ($searchword && StringHelper::strlen($searchword) < $min)
		{
			$searchword 	= '';
			$restriction 	= true;
		}

		return $restriction;
	}

	static function logSearch( $search_term )
	{
		if (!\Joomla\CMS\Component\ComponentHelper::getParams('com_flexicontent')->get('log_search_queries', 0))
		{
			return;
		}

		$search_term = \Joomla\String\StringHelper::substr(trim(\Joomla\String\StringHelper::strtolower($search_term)), 0, 128);

		if ($search_term === '')
		{
			return;
		}

		$db = \Joomla\CMS\Factory::getContainer()->get(\Joomla\Database\DatabaseInterface::class);

		$insert = 'INSERT INTO #__flexicontent_search_log (search_term, hits) VALUES (' . $db->Quote($search_term) . ', 1)'
			. ' ON DUPLICATE KEY UPDATE hits = hits + 1';

		try
		{
			$db->setQuery($insert)->execute();
		}
		catch (\Exception $e)
		{
			// Most likely the table does not exist yet: create it on first use, so that updated sites need no manual SQL
			try
			{
				$db->setQuery(
					'CREATE TABLE IF NOT EXISTS `#__flexicontent_search_log` ('
					. ' `search_term` varchar(128) NOT NULL default \'\','
					. ' `hits` int(11) unsigned NOT NULL default \'1\','
					. ' PRIMARY KEY (`search_term`), KEY `hits` (`hits`)'
					. ') ENGINE=MyISAM CHARACTER SET `utf8mb4` COLLATE `utf8mb4_unicode_ci`'
				)->execute();

				// A new table must not come back as MyISAM on a site that was moved to InnoDB
				require_once JPATH_ADMINISTRATOR . '/components/com_flexicontent/helpers/dbengine.php';
				\FlexicontentDbEngine::followSiteEngine($db, '#__flexicontent_search_log');

				$db->setQuery($insert)->execute();
			}
			catch (\Exception $e2)
			{
				// Never break search because of logging
			}
		}
	}

	/**
	 * Prepares results from search for display
	 *
	 * @param string The source string
	 * @param int Number of chars to trim
	 * @param string The searchword to select around
	 * @return string
	 */
	static function prepareSearchContent( $text, $length, $searchword_arr )
	{
		// strips tags won't remove the actual jscript
		$text = preg_replace( "'<script[^>]*>.*?</script>'si", "", $text );
		$text = preg_replace( '/{.+?}/', '', $text);
		//$text = preg_replace( '/<a\s+.*?href="([^"]+)"[^>]*>([^<]+)<\/a>/is','\2', $text );
		// replace line breaking tags with whitespace
		$text = preg_replace( "'<(br[^/>]*?/|hr[^/>]*?/|/(div|h[1-6]|li|p|td))>'si", ' ', $text );

		// Do not try past the text's length
		$length = min(StringHelper::strlen($text), $length);

		if (($wordpos = StringHelper::strpos($text, ' ', $length)) !== false) {
			$start_part = StringHelper::substr($text, 0, $wordpos) . '&nbsp;...';
		} else {
			$start_part = StringHelper::substr($text, 0, $length);
		}

		if ($searchword_arr === []) {
			return array('' => $start_part);
		}

		$parts = array();
		$plain = strip_tags($text);
		// A capital sigma at a chunk boundary can lowercase differently from the same letter in the full text.
		$lower = str_contains($plain, "\u{03A3}") ? null : StringHelper::strtolower($plain);
		$plainLength = StringHelper::strlen($plain);
		$fallback = null;
		foreach ($searchword_arr as $searchword) {
			$wordpos = false;
			$part = self::snippetForWord($plain, $length, $searchword, $wordpos, $lower, $plainLength, $fallback);
			if ($wordpos !== false) {
				$parts[$searchword] = $part;
				$positions[$wordpos] = $searchword;
			}
		}

		if ( count($parts) ) {
			$oparts = array();
			ksort($positions);
			foreach ($positions as $wordpos => $searchword) {
				$oparts[ $searchword ] = $parts[$searchword];
			}
			return $oparts;
		} else {
			return array('' => $start_part);
		}
	}

	/**
	 * Checks an object for search terms (after stripping fields of HTML)
	 *
	 * @param object The object to check
	 * @param string Search words to check for
	 * @param array List of object variables to check against
	 * @returns boolean True if searchTerm is in object, false otherwise
	 */
	static function checkNoHtml($object, $searchTerm, $fields) {
		$searchRegex = array(
				'#<script[^>]*>.*?</script>#si',
				'#<style[^>]*>.*?</style>#si',
				'#<!.*?(--|]])>#si',
				'#<[^>]*>#i'
				);
		$terms = explode(' ', $searchTerm);
		if(empty($fields)) return false;
		foreach($fields AS $field) {
			if(!isset($object->$field)) continue;
			$text = $object->$field;
			foreach($searchRegex As $regex) {
				$text = preg_replace($regex, '', $text);
			}
			foreach($terms AS $term) {
				if(StringHelper::stristr($text, $term) !== false) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * returns substring of characters around a searchword
	 *
	 * @param string The source string
	 * @param int Number of chars to return
	 * @param string The searchword to select around
	 * @return string
	 */
	static function _smartSubstr($text, $length, $searchword, &$wordpos, $lower = null)
	{
		$fallback = null;
		return self::snippetForWord($text, $length, $searchword, $wordpos, $lower, StringHelper::strlen($text), $fallback);
	}

	private static function snippetForWord($text, $length, $searchword, &$wordpos, $lower, $textlen, &$fallback)
	{
		// The snippet's text may be shorter after its HTML tags have been stripped.
		$length = min($length, $textlen);
		$lsearchword = StringHelper::strtolower($searchword);
		$wordpos = false;
		// Byte offsets only match character offsets on single-byte input.
		$ascii = strlen($text) === $textlen;
		// Missing words use the existing leading-text fallback without walking every chunk.
		$pos = $lower !== null && strpos($lower, $lsearchword) === false ? $textlen : 0;
		while ($wordpos === false && $pos < $textlen)
		{
			// Do not try past the text's length
			$offset = min($textlen, $pos + $length);

			$end = $ascii ? strpos($text, ' ', $offset) : StringHelper::strpos($text, ' ', $offset);
			$chunk_size = $end === false ? $length : $end - $pos;
			$chunk = $ascii ? substr($text, $pos, $chunk_size) : StringHelper::substr($text, $pos, $chunk_size);
			$wordpos = StringHelper::strpos(StringHelper::strtolower($chunk), $lsearchword);
			if ($wordpos === false) {
				$pos += $chunk_size + 1;
			}
		}

		if ($wordpos !== false) {
			return (($pos > 0) ? '...&nbsp;' : '') . $chunk . '&nbsp;...';
		}

		// Missing words share a fallback within this result. Its position affects snippet ordering.
		if ($fallback === null) {
			$space = @StringHelper::strpos($text, ' ', $length);
			$fallback = [$space, $space === false
				? StringHelper::substr($text, 0, $length)
				: StringHelper::substr($text, 0, $space) . '&nbsp;...'];
		}
		$wordpos = $fallback[0];
		return $fallback[1];
	}

	static function decideCats(& $params)
	{
		global $globalcats;
		
		$display_cat_list = (int) $params->get('display_cat_list', 0);
		$catids = $params->get('catids', array());
		$usesubcats = (int) $params->get('usesubcats', 0);

		// Get user's allowed categories
		if ($display_cat_list)
		{
			$tree = flexicontent_cats::getCategoriesTree();

			// (only) For include mode, use all categories if no cats were selected via configuration
			if ($display_cat_list === 1 && empty($catids))
			{
				global $globalcats;
				$catids = array_keys($globalcats);
			}
		}

		// Find descendants of the categories
		if ($usesubcats)
		{
			$subcats = array();

			foreach ($catids as $catid)
			{
				$subcats = array_merge($subcats, array_map('trim', explode(',', $globalcats[$catid]->descendants)) );
			}

			$catids = array_unique($subcats);
		}
		
		switch ($display_cat_list)
		{
			// Include method
			case 1:
				$allowedtree = array();

				foreach ($catids as $catid)
				{
					$allowedtree[$catid] = $tree[$catid];
				}
				break;

			// Exclude method
			case 2:
				foreach ($catids as $catid)
				{
					unset($tree[$catid]);
				}
				$allowedtree = & $tree;
				break;

			// Not using category selector
			case 0:
			default:
				$allowedtree = array();
				break;
		}

		return $allowedtree;
	}
}
