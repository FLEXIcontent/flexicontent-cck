<?php
defined('_JEXEC') or die('Restricted access');

/**
 * Unpublishing a field switches its search and filter flags off, so that its values leave the search index. This class
 * remembers which of them were on, in the configuration of the field, so that they can be switched back on with one
 * click after the field is published again.
 *
 * Values of a flag: 0 off, 1 on, 2 on and waiting for the indexer, -1 off and waiting for the indexer
 */
class flexicontent_fieldsearch
{
	const FLAGS  = array('issearch', 'isadvsearch', 'isadvfilter');
	const MEMORY = 'search_flags_before_unpublish';

	/** The configuration of a field as an object, null if it cannot be read */
	protected static function config($attribs)
	{
		if ($attribs instanceof \Joomla\Registry\Registry)
		{
			$attribs = $attribs->toString();
		}
		if (is_string($attribs) && trim($attribs) === '')
		{
			return new \stdClass;
		}
		$config = is_string($attribs) ? json_decode($attribs) : (is_object($attribs) || is_array($attribs) ? json_decode(json_encode($attribs)) : null);

		return is_object($config) ? $config : null;
	}


	/** The flags that are remembered in the configuration of a field */
	public static function remembered($attribs)
	{
		$config = self::config($attribs);
		$memory = $config && isset($config->{self::MEMORY}) && is_string($config->{self::MEMORY}) ? explode(',', $config->{self::MEMORY}) : array();

		return array_values(array_intersect(self::FLAGS, $memory));
	}


	/** What to remember when the field is unpublished: the flags that are on now, else what was remembered before */
	public static function memoryFor($row, $attribs)
	{
		$on = array();

		foreach (self::FLAGS as $flag)
		{
			if (in_array((int) ($row->$flag ?? 0), array(1, 2), true))
			{
				$on[] = $flag;
			}
		}

		return implode(',', $on ?: self::remembered($attribs));
	}


	/** The remembered flags that are off now */
	public static function toRestore($row, $attribs)
	{
		$flags = array();

		foreach (self::remembered($attribs) as $flag)
		{
			if (in_array((int) ($row->$flag ?? 0), array(0, -1), true))
			{
				$flags[] = $flag;
			}
		}

		return $flags;
	}


	protected static function rows($ids, $db)
	{
		$ids = array_filter(array_map('intval', (array) $ids));

		return !$ids ? array() : $db->setQuery(
			'SELECT id, label, published, attribs, ' . implode(', ', self::FLAGS)
			. ' FROM #__flexicontent_fields WHERE id IN (' . implode(',', $ids) . ')'
		)->loadObjectList('id');
	}


	/** Call before fields are unpublished. Returns the number of fields for which flags were remembered */
	public static function rememberBeforeUnpublish($ids, $db = null)
	{
		$db    = $db ?: \Joomla\CMS\Factory::getContainer()->get('DatabaseDriver');
		$count = 0;

		foreach (self::rows($ids, $db) as $row)
		{
			$config = self::config($row->attribs);
			$memory = (int) $row->published === 1 && $config ? self::memoryFor($row, $row->attribs) : '';

			if ($memory === '' || (isset($config->{self::MEMORY}) && $config->{self::MEMORY} === $memory))
			{
				continue;
			}

			$config->{self::MEMORY} = $memory;
			$db->setQuery('UPDATE #__flexicontent_fields SET attribs = ' . $db->quote(json_encode($config)) . ' WHERE id = ' . (int) $row->id)->execute();
			$count++;
		}

		return $count;
	}


	/** The published fields among the given ones that have remembered flags which are off: id => object (id, label, flags) */
	public static function fieldsToRestore($ids, $db = null)
	{
		$db     = $db ?: \Joomla\CMS\Factory::getContainer()->get('DatabaseDriver');
		$fields = array();

		foreach (self::rows($ids, $db) as $row)
		{
			$flags = (int) $row->published === 1 ? self::toRestore($row, $row->attribs) : array();

			if ($flags)
			{
				$fields[(int) $row->id] = (object) array('id' => (int) $row->id, 'label' => $row->label, 'flags' => $flags);
			}
		}

		return $fields;
	}


	/**
	 * Switches the remembered flags of the given fields back on (waiting for the indexer) and forgets them.
	 * Returns the labels of the fields that were changed, by id. Fields that another user is editing are left alone
	 */
	public static function restore($ids, $user_id, $db = null)
	{
		$db     = $db ?: \Joomla\CMS\Factory::getContainer()->get('DatabaseDriver');
		$labels = array();

		foreach (self::fieldsToRestore($ids, $db) as $id => $field)
		{
			$row    = $db->setQuery('SELECT attribs FROM #__flexicontent_fields WHERE id = ' . $id)->loadObject();
			$config = self::config($row->attribs);
			unset($config->{self::MEMORY});
			$set = array('attribs = ' . $db->quote(json_encode($config)));

			foreach ($field->flags as $flag)
			{
				$set[] = $flag . ' = CASE WHEN ' . $flag . ' IN (0, -1) THEN 2 ELSE ' . $flag . ' END';
			}

			$db->setQuery('UPDATE #__flexicontent_fields SET ' . implode(', ', $set) . ' WHERE id = ' . $id . ' AND published = 1'
				. ' AND (checked_out = 0 OR checked_out IS NULL OR checked_out = ' . (int) $user_id . ')')->execute();

			if ($db->getAffectedRows())
			{
				$labels[$id] = $field->label;
			}
		}

		return $labels;
	}


	/** The text of the notice for fields that were published and have search or filter still off, with the button. HTML */
	public static function notice($fields)
	{
		$names = array();
		$url   = 'index.php?option=com_flexicontent&task=fields.restoresearch';

		foreach ($fields as $field)
		{
			$names[] = '<b>' . htmlspecialchars((string) $field->label, ENT_QUOTES, 'UTF-8') . '</b>';
			$url    .= '&cid[]=' . (int) $field->id;
		}
		$url .= '&' . \Joomla\CMS\Session\Session::getFormToken() . '=1';

		return \Joomla\CMS\Language\Text::sprintf(count($names) === 1 ? 'FLEXI_FIELD_SEARCH_STILL_OFF' : 'FLEXI_FIELDS_SEARCH_STILL_OFF', implode(', ', $names))
			. ' <a class="btn btn-sm btn-primary" href="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '">'
			. \Joomla\CMS\Language\Text::_('FLEXI_FIELD_SEARCH_SWITCH_BACK_ON') . '</a>';
	}
}
