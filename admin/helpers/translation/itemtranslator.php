<?php
/**
 * @package         FLEXIcontent
 * @version         5.3
 *
 * @link            https://flexicontent.org
 * @copyright       Copyright © 2026, FLEXIcontent team, All Rights Reserved
 * @license         http://www.gnu.org/licenses/gpl-2.0.html GNU/GPL
 */

defined('_JEXEC') or die('Restricted access');

use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\String\StringHelper;

require_once __DIR__ . '/translator.php';

/**
 * Machine translation of items.
 *
 * Translating an item creates a copy of it: the texts are translated first, and the copy is stored with them
 * in place of the originals. Everything that is not translated is copied as it is.
 */
class FlexicontentItemTranslator
{
	/**
	 * The parts of an item that can be translated, besides its custom fields.
	 * 'alias': the alias of the new item is made from its translated title
	 */
	const PARTS = array('title', 'description', 'seo', 'alias');

	/**
	 * Types of the fields that have a free text entered in the item form
	 */
	const FIELD_TYPES = array('text', 'textarea');


	/**
	 * Get the custom fields that can be translated, for items of the given types. Fields that are
	 * configured as non-translatable have the same value in all languages, they are not included
	 *
	 * @param   array   $type_ids   The item types
	 *
	 * @return  array   field id => field (id, name, label, field_type, type_ids)
	 */
	public static function getTranslatableFields(array $type_ids)
	{
		$type_ids = array_values(array_unique(array_filter(array_map('intval', $type_ids))));

		if (!$type_ids)
		{
			return array();
		}

		$db    = Factory::getContainer()->get(DatabaseInterface::class);
		$types = array();

		foreach (self::FIELD_TYPES as $type)
		{
			$types[] = $db->Quote($type);
		}

		$query = $db->getQuery(true)
			->select('f.id, f.name, f.label, f.field_type, ftr.type_id')
			->from('#__flexicontent_fields AS f')
			->join('INNER', '#__flexicontent_fields_type_relations AS ftr ON ftr.field_id = f.id')
			->where('f.published = 1')
			->where('f.iscore = 0')
			->where('f.untranslatable = 0')
			->where('f.field_type IN (' . implode(',', $types) . ')')
			->where('ftr.type_id IN (' . implode(',', $type_ids) . ')')
			->order('f.label, f.id');

		$fields = array();

		foreach ($db->setQuery($query)->loadObjectList() ?: array() as $row)
		{
			$id = (int) $row->id;

			if (!isset($fields[$id]))
			{
				$fields[$id]           = $row;
				$fields[$id]->type_ids = array();
			}

			$fields[$id]->type_ids[] = (int) $row->type_id;
		}

		return $fields;
	}


	/**
	 * Translate the chosen texts of an item, nothing is saved
	 *
	 * @param   object   $engine   The translation engine
	 * @param   object   $item     The item (title, introtext, fulltext, metadesc, metakey, attribs)
	 * @param   array    $values   The field values of the item: objects (field_id, valueorder, suborder, value)
	 * @param   array    $parts    The chosen parts, see PARTS
	 * @param   array    $fields   The ids of the chosen fields
	 * @param   string   $source   The language of the item
	 * @param   string   $target   The language of the translation
	 *
	 * @return  object   properties: translated properties of the item, fields: translated field values,
	 *                   new_alias: the alias is to be made from the translated title
	 *
	 * @throws  FlexicontentTranslationException
	 */
	public static function translate($engine, $item, array $values, array $parts, array $fields, $source, $target)
	{
		$strings = array();
		$fields  = array_flip(array_map('intval', $fields));

		$properties = array();

		if (in_array('title', $parts, true))
		{
			$properties['title'] = $item->title;
		}

		if (in_array('description', $parts, true))
		{
			$properties['introtext'] = $item->introtext;
			$properties['fulltext']  = $item->fulltext;
		}

		if (in_array('seo', $parts, true))
		{
			$attribs = json_decode((string) $item->attribs, true);

			$properties['metadesc']      = $item->metadesc;
			$properties['metakey']       = $item->metakey;
			$properties['custom_ititle'] = is_array($attribs) ? ($attribs['custom_ititle'] ?? '') : '';
		}

		foreach ($properties as $name => $value)
		{
			if (self::hasText($value))
			{
				$strings['p:' . $name] = $value;
			}
		}

		foreach ($values as $value)
		{
			if (isset($fields[(int) $value->field_id]) && self::hasText($value->value))
			{
				$strings['f:' . self::key($value)] = $value->value;
			}
		}

		$result = (object) array('properties' => array(), 'fields' => array(), 'new_alias' => false);

		foreach ($strings ? $engine->translate($strings, $source, $target) : array() as $key => $text)
		{
			$name = substr($key, 2);

			// A translation that came back empty does not replace the original
			if (trim($text) === '')
			{
				continue;
			}

			if ($key[0] === 'f')
			{
				$result->fields[$name] = $text;
			}
			else
			{
				$result->properties[$name] = $name === 'title' ? StringHelper::substr(trim($text), 0, 255) : $text;
			}
		}

		$result->new_alias = in_array('alias', $parts, true) && isset($result->properties['title']);

		return $result;
	}


	/**
	 * Put the translated properties into the new item (the title is set by the caller, which may add to it)
	 *
	 * @param   object   $row           The new item
	 * @param   object   $translation   The result of translate()
	 *
	 * @return  void
	 */
	public static function applyProperties($row, $translation)
	{
		foreach (array('introtext', 'fulltext', 'metadesc', 'metakey') as $name)
		{
			if (isset($translation->properties[$name]))
			{
				$row->{$name} = $translation->properties[$name];
			}
		}

		if (isset($translation->properties['custom_ititle']))
		{
			$attribs = json_decode((string) $row->attribs, true);
			$attribs['custom_ititle'] = trim($translation->properties['custom_ititle']);
			$row->attribs = json_encode($attribs);
		}

		// An empty alias is made from the title when the item is checked
		if ($translation->new_alias)
		{
			$row->alias = '';
		}
	}


	/**
	 * The value that the new item gets in place of a field value of the original
	 *
	 * @param   object       $translation   The result of translate()
	 * @param   object       $value         The original value (field_id, valueorder, suborder, value)
	 *
	 * @return  string
	 */
	public static function fieldValue($translation, $value)
	{
		return $translation->fields[self::key($value)] ?? $value->value;
	}


	/**
	 * The value that the new item gets in its version history in place of a versioned value of the original
	 *
	 * @param   object   $translation   The result of translate()
	 * @param   object   $value         The versioned value (field_id, valueorder, suborder, value)
	 * @param   object   $row           The stored new item
	 * @param   array    $core_ids      'title' and 'text' => the id of the core field
	 *
	 * @return  string
	 */
	public static function versionValue($translation, $value, $row, array $core_ids)
	{
		$field_id = (int) $value->field_id;

		if ($field_id === (int) ($core_ids['title'] ?? 0))
		{
			return isset($translation->properties['title']) ? $row->title : $value->value;
		}

		if ($field_id === (int) ($core_ids['text'] ?? 0))
		{
			if (!isset($translation->properties['introtext']) && !isset($translation->properties['fulltext']))
			{
				return $value->value;
			}

			return $row->introtext . (trim((string) $row->fulltext) !== '' ? '<hr id="system-readmore" />' . $row->fulltext : '');
		}

		// Properties of the item that have no core field, versioned together
		if ($field_id === -2)
		{
			$data = @unserialize($value->value, array('allowed_classes' => false));

			if (!is_array($data))
			{
				return $value->value;
			}

			foreach (array('alias', 'metadesc', 'metakey', 'attribs') as $name)
			{
				if (array_key_exists($name, $data))
				{
					$data[$name] = $row->{$name};
				}
			}

			return serialize($data);
		}

		return self::fieldValue($translation, $value);
	}


	/**
	 * Has a value something to translate: letters, and it is not just an address
	 */
	public static function hasText($value)
	{
		$value = trim((string) $value);

		return $value !== ''
			&& preg_match('/\p{L}/u', $value)
			&& !preg_match('~^(?:[a-z][a-z0-9+.-]*://|www\.|mailto:)\S+$~i', $value)
			&& !preg_match('/^[aOs]:\d+:/', $value);
	}


	private static function key($value)
	{
		return (int) $value->field_id . '.' . (int) $value->valueorder . '.' . (int) $value->suborder;
	}
}
