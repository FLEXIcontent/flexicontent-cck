<?php
/**
 * @package FLEXIcontent
 * @copyright (C) 2009 Emmanuel Danan, FLEXIcontent team
 * @license GNU/GPL v2
 */
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;

/** Only stored, Super User configured PHP is executable. Imported data stays in $values. */
final class FlexicontentFieldValues
{
	public static function onImport($field, $values, &$errors)
	{
		$params = $field->parameters;
		if ($params->get('import_fv_remap_mode', 0) && is_array($values))
		{
			$map = array();
			foreach (explode('%%', (string) $params->get('import_fv_remap', '')) as $pair)
			{
				$parts = explode('::', $pair, 2);
				if (count($parts) === 2)
				{
					$map[trim($parts[0])] = trim($parts[1]);
				}
			}

			foreach ($values as $key => $value)
			{
				if (is_scalar($value) && isset($map[$value]))
				{
					$values[$key] = $map[$value];
				}
			}
		}

		if ((int) $params->get('import_fv_ccode_mode', 0) !== 2)
		{
			return $values;
		}

		// Exceptions go to the importer's per-row handler. Never store a partial transformation.
		return self::evaluate($params->get('import_fv_ccode', ''), $field, $values, null, $errors);
	}

	public static function onSave($field, $item)
	{
		$app = Factory::getApplication();
		$messages = array();
		try
		{
			$field->postdata = self::evaluate($field->parameters->get('auto_value_code', ''), $field, $field->postdata, $item, $messages);
		}
		catch (\Throwable $e)
		{
			$app->enqueueMessage(Text::sprintf('FLEXI_AUTOMATIC_VALUE_FAILED', htmlspecialchars($field->label, ENT_QUOTES, 'UTF-8')), 'error');
			return 'abort';
		}

		foreach ($messages as $message)
		{
			$app->enqueueMessage(htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), 'notice');
		}
	}

	private static function evaluate($code, $field, $values, $item, &$messages)
	{
		$code = trim(preg_replace('/^<\?php\b|\?>$/i', '', trim((string) $code)));
		if ($code === '')
		{
			return $values;
		}

		$level = ob_get_level();
		ob_start();
		try
		{
			$result = eval($code);
			$output = trim(ob_get_contents());
			if ($output !== '')
			{
				$messages[] = $field->label . ' - ' . $output;
			}
			if ($result === null)
			{
				throw new \UnexpectedValueException('Field code must return a value');
			}

			return $result;
		}
		finally
		{
			while (ob_get_level() > $level)
			{
				ob_end_clean();
			}
		}
	}
}
