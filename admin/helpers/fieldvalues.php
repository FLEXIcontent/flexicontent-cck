<?php
/**
 * @package FLEXIcontent
 * @copyright (C) 2009 Emmanuel Danan, FLEXIcontent team
 * @license GNU/GPL v2
 */
defined('_JEXEC') or die;

use Joomla\CMS\Factory;
use Joomla\CMS\Language\Text;
use Joomla\CMS\Log\Log;

/** Only stored, Super User configured PHP is executable. Imported data stays in $values. */
final class FlexicontentFieldValues
{
	/** The sample code of the field types ('auto_value_code' and 'import_fv_ccode') without white space, as MD5 */
	private const SAMPLES = array('522a06daca30fa308f34f866cea25078', '4f4edc40a756032d58e41e47581b33bd');


	/** The configured code without the PHP tags. The untouched sample code is not a configuration, it counts as empty */
	private static function code($field, $name)
	{
		$code = trim(preg_replace('/^<\?php\b|\?>$/i', '', trim((string) $field->parameters->get($name, ''))));

		return in_array(md5(preg_replace('/\s+/', '', $code)), self::SAMPLES, true) ? '' : $code;
	}


	/** Whether the value of a field is really calculated, then the item form does not let the user enter it */
	public static function isAutomatic($field)
	{
		return (int) $field->parameters->get('auto_value', 0) === 2 && self::code($field, 'auto_value_code') !== '';
	}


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
		return self::evaluate(self::code($field, 'import_fv_ccode'), $field, $values, null, $errors);
	}

	public static function onSave($field, $item)
	{
		$app = Factory::getApplication();
		$user = $app->getIdentity();
		$isAdmin = $user && $user->authorise('core.admin');
		$messages = array();
		$code = self::code($field, 'auto_value_code');

		if ($code === '')
		{
			if ($isAdmin)
			{
				$app->enqueueMessage(Text::sprintf('FLEXI_AUTOMATIC_VALUE_NO_CODE', htmlspecialchars($field->label, ENT_QUOTES, 'UTF-8')), 'notice');
			}

			return;
		}

		try
		{
			$field->postdata = self::evaluate($code, $field, $field->postdata, $item, $messages);
		}
		catch (\Throwable $e)
		{
			Log::add('Automatic value of field ' . $field->name . ': ' . $e->getMessage() . ' (line ' . $e->getLine() . ')', Log::WARNING, 'com_flexicontent');

			// The reason can have details of the server, only a Super User sees it
			$app->enqueueMessage(Text::sprintf('FLEXI_AUTOMATIC_VALUE_FAILED', htmlspecialchars($field->label, ENT_QUOTES, 'UTF-8'))
				. ($isAdmin ? ' ' . htmlspecialchars($e->getMessage(), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : ''), 'error');
			return 'abort';
		}

		foreach ($messages as $message)
		{
			$app->enqueueMessage(htmlspecialchars($message, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), 'notice');
		}
	}

	private static function evaluate($code, $field, $values, $item, &$messages)
	{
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

			// Code that returns nothing means that there is no value
			return $result ?? array();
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
