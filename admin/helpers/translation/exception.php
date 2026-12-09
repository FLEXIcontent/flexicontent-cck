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

/**
 * Translation failure
 */
class FlexicontentTranslationException extends \RuntimeException
{
	/**
	 * Why a key can fail: its limit is reached, the service refuses the key, anything else.
	 * The key rotation can switch keys on each of them
	 */
	const REASONS = array('limit', 'key', 'other');

	/**
	 * One of REASONS. Language models also report a wrong 'model' or a refused 'reasoning' effort
	 *
	 * @var string
	 */
	public $reason = 'other';

	/**
	 * The HTTP status of a refused request, 0 if it is something else
	 *
	 * @var int
	 */
	public $status = 0;

	/**
	 * A fatal failure affects every further request too (configuration, API key, quota, connection)
	 *
	 * @var boolean
	 */
	public $fatal;

	public function __construct($message, $fatal = false)
	{
		parent::__construct($message);

		$this->fatal = (bool) $fatal;
	}
}
