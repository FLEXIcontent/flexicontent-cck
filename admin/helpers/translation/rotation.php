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

use Joomla\CMS\Language\Text;

require_once __DIR__ . '/engine.php';

/**
 * Rotation across several services: all the keys of the first service are used, then the keys of the next one.
 * It translates like a single engine, every request is made by the service of the key in use
 */
class FlexicontentTranslationRotation extends FlexicontentTranslationEngine
{
	/**
	 * Seconds for which another service is used first, after the first one has failed
	 */
	const MEMORY_TIME = 3600;

	/**
	 * The keys in the order they are tried: array(engine, number of its key)
	 */
	private $slots = array();

	private $slot = 0;


	/**
	 * @param   FlexicontentTranslationEngine[]   $engines   The services in their order, each with its keys
	 */
	public function __construct(array $engines)
	{
		foreach ($engines as $engine)
		{
			// The keys of a service start with the one that worked last time
			$count = $engine->countKeys();
			$start = $engine->currentKey();

			for ($n = 0; $n < $count; $n++)
			{
				$this->slots[] = array($engine, ($start + $n) % $count);
			}
		}

		// The service that took over from the first one is used first for a while
		$last  = explode(' ', self::memory($this->memoryId()));
		$start = 0;

		if (count($last) === 2 && time() - (int) $last[1] < self::MEMORY_TIME)
		{
			foreach ($this->slots as $n => $slot)
			{
				if ($slot[0]->serviceName() === $last[0])
				{
					$start = $n;
					break;
				}
			}
		}

		$this->useKey($start);
	}


	/**
	 * The engine of the key in use
	 */
	private function engine()
	{
		return $this->slots[$this->slot][0];
	}


	public function getName()
	{
		return $this->engine()->getName();
	}


	public function serviceName()
	{
		return $this->engine()->serviceName();
	}


	/**
	 * A request must fit every service, it can be repeated with any of them
	 */
	public function maxRequest()
	{
		return min(array_map(function ($slot) { return $slot[0]->maxRequest(); }, $this->slots));
	}


	public function maxStrings()
	{
		return min(array_map(function ($slot) { return $slot[0]->maxStrings(); }, $this->slots));
	}


	public function countKeys()
	{
		return count($this->slots);
	}


	public function currentKey()
	{
		return $this->slot;
	}


	public function useKey($n)
	{
		$this->slot = (int) $n;
		$this->engine()->useKey($this->slots[$this->slot][1]);
	}


	/**
	 * Each service has its own choice of failures
	 */
	public function switchesKey(FlexicontentTranslationException $e)
	{
		return $this->engine()->switchesKey($e);
	}


	public function setSpare($number)
	{
		$this->engine()->setSpare($number);
	}


	public function getUsage()
	{
		return $this->engine()->getUsage();
	}


	protected function request(array $texts, $source, $target, $html)
	{
		return $this->engine()->request($texts, $source, $target, $html);
	}


	protected function rememberSwitch()
	{
		$this->engine()->rememberKey();

		// Nothing is remembered when the first service works again
		$name = $this->serviceName();

		self::memory($this->memoryId(), $name === $this->slots[0][0]->serviceName() ? '' : $name . ' ' . time());
	}


	protected function allFailedMessage($count, FlexicontentTranslationException $e)
	{
		return Text::sprintf('FLEXI_TRANSLATION_ERR_ALL_SERVICES', $count, $e->getMessage());
	}


	/**
	 * What is remembered depends on the service that comes first
	 */
	private function memoryId()
	{
		return static::class . '-' . $this->slots[0][0]->serviceName();
	}
}
