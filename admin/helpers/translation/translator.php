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

use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Language\Text;

require_once __DIR__ . '/engine.php';
require_once __DIR__ . '/rotation.php';
require_once __DIR__ . '/llm.php';

/**
 * Machine translation, by the services enabled in the configuration of the component.
 * It is not tied to a kind of content: it translates plain or HTML strings between two languages
 */
class FlexicontentTranslator
{
	/**
	 * The available services: name => class, in the order of the rotation across services. The class is in
	 * engines/<name>.php, see FlexicontentTranslationEngine for what a new service needs
	 */
	const ENGINES = array(
		'deepl'     => 'FlexicontentTranslationDeepl',
		'google'    => 'FlexicontentTranslationGoogle',
		'openai'    => 'FlexicontentTranslationOpenai',
		'anthropic' => 'FlexicontentTranslationAnthropic',
	);

	/**
	 * Key rotation of the configuration: none, the keys of a service, the keys of all the enabled services
	 */
	const ROTATION_OFF      = 0;
	const ROTATION_KEYS     = 1;
	const ROTATION_SERVICES = 2;


	/**
	 * Get what translates: a service, or the rotation across the enabled services
	 *
	 * @param   string|null  $name    Service to use, or to start the rotation with, instead of the default one
	 * @param   string|null  $key     API key to use instead of the configured ones, only this service is then used
	 * @param   string|null  $model   Model to use instead of the default one, of a language model service
	 *
	 * @return  FlexicontentTranslationEngine
	 *
	 * @throws  FlexicontentTranslationException  if no service / API key is configured
	 */
	public static function getEngine($name = null, $key = null, $model = null)
	{
		$first = $name === null ? self::getDefaultName() : (string) $name;

		if ($key !== null || self::getRotation() !== self::ROTATION_SERVICES || !self::rotates($first) || !self::isEnabled($first))
		{
			return self::getService($first, $key, $model);
		}

		$engines = array();

		foreach (array_unique(array_merge(array($first), array_keys(self::ENGINES))) as $service)
		{
			if (self::rotates($service) && self::isEnabled($service) && self::getKeys($service))
			{
				$engines[] = self::getService($service);
			}
		}

		if (!$engines)
		{
			return self::getService($first);
		}

		return count($engines) > 1 ? new FlexicontentTranslationRotation($engines) : $engines[0];
	}


	/**
	 * Get a single service
	 *
	 * @param   string|null  $name    The service, null: the default one
	 * @param   string|null  $key     API key to use instead of the configured ones, the service need not be enabled then
	 * @param   string|null  $model   Model to use instead of the default one, of a language model service
	 *
	 * @return  FlexicontentTranslationEngine
	 *
	 * @throws  FlexicontentTranslationException  if the service is unknown, switched off, without an API key or a model
	 */
	public static function getService($name = null, $key = null, $model = null)
	{
		$name = $name === null ? self::getDefaultName() : (string) $name;

		if (!isset(self::ENGINES[$name]))
		{
			throw new FlexicontentTranslationException(Text::_('FLEXI_TRANSLATION_ERR_NO_ENGINE'), true);
		}

		if ($key === null && !self::isEnabled($name))
		{
			throw new FlexicontentTranslationException(Text::sprintf('FLEXI_TRANSLATION_ERR_SERVICE_OFF', self::getLabel($name)), true);
		}

		$keys = $key === null ? self::getKeys($name) : self::cleanKeys(array($key));

		if (!$keys)
		{
			throw new FlexicontentTranslationException(Text::sprintf('FLEXI_TRANSLATION_ERR_NO_KEY', self::getLabel($name)), true);
		}

		$class  = self::ENGINES[$name];
		$engine = new $class($keys);
		$engine->setSwitchReasons(self::getSwitchReasons($name));

		if ($engine instanceof FlexicontentTranslationLlm)
		{
			// A typed key can be tested with typed models, which are set afterwards
			if ($key === null && !self::getModels($name))
			{
				throw new FlexicontentTranslationException(Text::sprintf('FLEXI_TRANSLATION_ERR_NO_MODEL', self::getLabel($name)), true);
			}

			if ($model !== null && $model !== '')
			{
				$engine->setModel($model);
			}
		}

		return $engine;
	}


	/**
	 * The service used when none is chosen: the one selected in the configuration. If it is switched off,
	 * the first enabled service that is ready to translate
	 *
	 * @return  string  Empty if machine translation is turned off, i.e. no service is selected
	 */
	public static function getDefaultName()
	{
		$selected = (string) ComponentHelper::getParams('com_flexicontent')->get('translation_engine', '');

		if (!isset(self::ENGINES[$selected]))
		{
			return '';
		}

		if (!self::isEnabled($selected))
		{
			foreach (array_keys(self::ENGINES) as $name)
			{
				if (self::isReady($name))
				{
					return $name;
				}
			}
		}

		return $selected;
	}


	/**
	 * Is a service switched on in the configuration
	 */
	public static function isEnabled($name)
	{
		$default = isset(self::ENGINES[$name]) ? (int) constant(self::ENGINES[$name] . '::ENABLED') : 0;

		return (bool) (int) ComponentHelper::getParams('com_flexicontent')->get('translation_' . $name . '_on', $default);
	}


	/**
	 * Can a service translate: it is enabled, has a key and, a language model service, a model
	 */
	public static function isReady($name)
	{
		return self::isEnabled($name) && self::getKeys($name) && (!self::isLanguageModel($name) || self::getModels($name));
	}


	/**
	 * Do the keys of a service take part in the rotation
	 */
	public static function rotates($name)
	{
		return isset(self::ENGINES[$name]) && constant(self::ENGINES[$name] . '::ROTATES');
	}


	public static function isLanguageModel($name)
	{
		return isset(self::ENGINES[$name]) && is_subclass_of(self::ENGINES[$name], 'FlexicontentTranslationLlm');
	}


	/**
	 * The configured models of a language model service, the first one is the default
	 *
	 * @return  array   Empty for other services
	 */
	public static function getModels($name)
	{
		return self::isLanguageModel($name) ? call_user_func(array(self::ENGINES[$name], 'configuredModels')) : array();
	}


	/**
	 * One of the ROTATION_ values
	 */
	public static function getRotation()
	{
		return (int) ComponentHelper::getParams('com_flexicontent')->get('translation_rotation', self::ROTATION_OFF);
	}


	/**
	 * The failures after which the rotation goes on from a key of a service, as chosen in the configuration
	 *
	 * @param   string  $name   The service
	 *
	 * @return  array   Reasons of FlexicontentTranslationException, all of them if nothing has been saved yet
	 */
	public static function getSwitchReasons($name)
	{
		$chosen = ComponentHelper::getParams('com_flexicontent')->get('translation_' . $name . '_switch', null);

		// A saved choice is a list, which is empty if nothing is checked
		if (!is_array($chosen) && !is_object($chosen))
		{
			return FlexicontentTranslationException::REASONS;
		}

		return array_values(array_intersect(FlexicontentTranslationException::REASONS, (array) $chosen));
	}


	/**
	 * The configured API keys of a service: its key, followed by the further ones if its keys are rotated
	 *
	 * @param   string  $name   The service
	 *
	 * @return  array
	 */
	public static function getKeys($name)
	{
		if (!isset(self::ENGINES[$name]))
		{
			return array();
		}

		$params = ComponentHelper::getParams('com_flexicontent');
		$keys   = array($params->get('translation_' . $name . '_key', ''));

		if (self::getRotation() !== self::ROTATION_OFF && self::rotates($name))
		{
			$keys = array_merge($keys, array_values((array) $params->get('translation_' . $name . '_keys', array())));
		}

		return self::cleanKeys($keys);
	}


	private static function cleanKeys(array $keys)
	{
		$keys = array_map(function ($key) {
			return is_string($key) ? trim($key) : '';
		}, $keys);

		return array_values(array_unique(array_filter($keys, 'strlen')));
	}


	/**
	 * The services that can be chosen for a translation: the enabled ones that are ready.
	 * None when machine translation is turned off
	 *
	 * @return  array   name => label, the default service is the first
	 */
	public static function getAvailableEngines()
	{
		$default = self::getDefaultName();
		$engines = array();

		if ($default === '')
		{
			return $engines;
		}

		foreach (array_unique(array_merge(array($default), array_keys(self::ENGINES))) as $name)
		{
			if (self::isReady($name))
			{
				$engines[$name] = self::getLabel($name);
			}
		}

		return $engines;
	}


	/**
	 * Can the configuration translate
	 */
	public static function isConfigured()
	{
		try
		{
			self::getEngine();
		}
		catch (FlexicontentTranslationException $e)
		{
			return false;
		}

		return true;
	}


	/**
	 * Describe the usage that an engine reports for its API keys
	 *
	 * @param   FlexicontentTranslationEngine  $engine
	 *
	 * @return  string  Lines of text, empty if the service does not report its usage
	 *
	 * @throws  FlexicontentTranslationException
	 */
	public static function describeUsage($engine)
	{
		if ($engine->countKeys() > 1)
		{
			return self::describeAllKeys($engine);
		}

		return self::formatUsage($engine, $engine->getUsage());
	}


	/**
	 * Check the key of an engine, without translating anything
	 *
	 * @param   FlexicontentTranslationEngine  $engine   An engine with a single key
	 *
	 * @return  array   state: 'ok' or 'limit' (no characters left), usage: the lines of describeUsage()
	 *
	 * @throws  FlexicontentTranslationException  if the service does not accept the key
	 */
	public static function checkKey($engine)
	{
		$usage = $engine->verify();

		return array(
			'state' => $usage && self::left($usage) === 0 ? 'limit' : 'ok',
			'usage' => self::formatUsage($engine, $usage),
		);
	}


	private static function formatUsage($engine, $usage)
	{
		if (!$usage)
		{
			return '';
		}

		$lines = array($usage['limit'] === null
			? Text::sprintf('FLEXI_TRANSLATION_USAGE_NO_LIMIT', $engine->getName(), number_format($usage['used']))
			: Text::sprintf('FLEXI_TRANSLATION_USAGE', $engine->getName(), number_format($usage['used']), number_format($usage['limit']),
				number_format(max(0, $usage['limit'] - $usage['used']))));

		// A limit of the API key, besides the limit of the account
		if ($usage['key_limit'] !== null)
		{
			$lines[] = Text::sprintf('FLEXI_TRANSLATION_USAGE_KEY', number_format($usage['key_used']), number_format($usage['key_limit']),
				number_format(max(0, $usage['key_limit'] - $usage['key_used'])));
		}

		if ($usage['period_end'] !== '')
		{
			$lines[] = Text::sprintf('FLEXI_TRANSLATION_USAGE_PERIOD_END', $usage['period_end']);
		}

		return implode("\n", $lines);
	}


	/**
	 * The characters left to a key: what is left to the account, or less if the key has its own limit
	 *
	 * @return  int|null   null: there is no limit
	 */
	private static function left(array $usage)
	{
		$rest = array();

		foreach (array(array('limit', 'used'), array('key_limit', 'key_used')) as $names)
		{
			if ($usage[$names[0]] !== null)
			{
				$rest[] = max(0, $usage[$names[0]] - $usage[$names[1]]);
			}
		}

		return $rest ? min($rest) : null;
	}


	/**
	 * The characters left to all the keys of a rotation together
	 */
	private static function describeAllKeys($engine)
	{
		$current = $engine->currentKey();
		$left    = 0;
		$limited = true;
		$answers = 0;
		$failure = null;

		for ($n = 0; $n < $engine->countKeys(); $n++)
		{
			$engine->useKey($n);

			try
			{
				$usage = $engine->getUsage();
			}
			catch (FlexicontentTranslationException $e)
			{
				$failure = $e;
				continue;
			}

			if (!$usage)
			{
				break;
			}

			$answers++;
			$rest    = self::left($usage);
			$limited = $limited && $rest !== null;
			$left   += (int) $rest;
		}

		$engine->useKey($current);

		if (!$answers)
		{
			if ($failure)
			{
				throw $failure;
			}

			return '';
		}

		$lines = array($limited
			? Text::sprintf('FLEXI_TRANSLATION_USAGE_ALL', $engine->getName(), $engine->countKeys(), number_format($left))
			: Text::sprintf('FLEXI_TRANSLATION_USAGE_ALL_NO_LIMIT', $engine->getName(), $engine->countKeys()));
		$lines[] = Text::sprintf('FLEXI_TRANSLATION_USAGE_CURRENT', $current + 1);

		if ($answers < $engine->countKeys())
		{
			$lines[] = Text::sprintf('FLEXI_TRANSLATION_USAGE_NO_ANSWER', $engine->countKeys() - $answers);
		}

		return implode("\n", $lines);
	}


	/**
	 * The label of a service, e.g. 'DeepL'
	 */
	public static function getLabel($name)
	{
		return isset(self::ENGINES[$name]) ? constant(self::ENGINES[$name] . '::LABEL') : (string) $name;
	}
}


// The classes of the services, they extend the base class loaded above
foreach (array_keys(FlexicontentTranslator::ENGINES) as $name)
{
	require_once __DIR__ . '/engines/' . $name . '.php';
}
