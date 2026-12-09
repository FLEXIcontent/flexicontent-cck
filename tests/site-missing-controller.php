<?php
/**
 * Site entry file: a task of a controller that the site does not have (e.g. the back-end task 'fields.save') is answered with 404,
 * before the controller loader of Joomla answers it with a server error. Runs the real check of site/flexicontent.php.
 */

namespace Joomla\CMS\Language
{
	class Text
	{
		public static function sprintf($key, ...$args)
		{
			return $key . ': ' . implode(', ', $args);
		}
	}
}

namespace
{
	set_error_handler(static function ($severity, $message, $file, $line) {
		if (!(error_reporting() & $severity)) return false;
		throw new ErrorException($message, 0, $severity, $file, $line);
	});

	define('JPATH_COMPONENT', dirname(__DIR__) . '/site');

	$source = file_get_contents(JPATH_COMPONENT . '/flexicontent.php');
	if (!preg_match('/\R(\$controller_type\s*=.*?)\R\/\*\*\R \* Create a controller instance\R/s', $source, $match))
	{
		throw new RuntimeException('The site entry file does not check that the controller of the task exists');
	}
	if (strpos($source, $match[1]) > strpos($source, 'BaseController::getInstance(')) throw new RuntimeException('The check runs after the controller was loaded');

	final class MissingControllerInput
	{
		public $format;
		public function getWord($name, $default = null) { return $name === 'format' ? $this->format : $default; }
	}

	// Returns the HTTP status of the check for a 'task' request value as the entry file hands it to Joomla, 200 = the controller is loaded
	$status = static function ($controller_task, $format = null) use ($match) {
		$jinput = new MissingControllerInput;
		$jinput->format = $format;
		try
		{
			eval($match[1]);
		}
		catch (\Exception $e)
		{
			if (strpos($e->getMessage(), 'JLIB_APPLICATION_ERROR_INVALID_CONTROLLER') !== 0) throw $e;
			return $e->getCode();
		}
		return 200;
	};

	$expect = static function ($got, $want, $what) {
		if ($got !== $want) throw new RuntimeException($what . ': got ' . $got . ', expected ' . $want);
	};

	// Controllers that only the back end has, or that do not exist at all
	foreach (['fields.save', 'fields.edit', 'types.save', 'users.save', 'tags.remove', 'nosuch.save', 'Fields.save', 'fields.a.b'] as $task)
	{
		$expect($status($task), 404, 'task ' . $task);
		$expect($status($task, 'html'), 404, 'task ' . $task . ', format html');
		$expect($status($task, 'raw'), 404, 'task ' . $task . ', format raw');
	}

	// A controller file that the site has for another format only
	$expect($status('templates.duplicate'), 404, 'task templates.duplicate, no format');
	$expect($status('items.edit', 'json'), 404, 'task items.edit, format json');

	// Every controller file of the site is still loaded, whatever its task is
	$controllers = 0;
	foreach (glob(JPATH_COMPONENT . '/controllers/*.php') as $file)
	{
		$parts = explode('.', basename($file, '.php'));
		$name  = $parts[0];
		$format = $parts[1] ?? null;
		foreach (['save', 'edit', 'nosuchtask'] as $task)
		{
			$expect($status($name . '.' . $task, $format), 200, 'task ' . $name . '.' . $task . ', format ' . var_export($format, true));
			if ($format === null) $expect($status($name . '.' . $task, 'html'), 200, 'task ' . $name . '.' . $task . ', format html');
		}
		++$controllers;
	}
	if ($controllers < 5) throw new RuntimeException('Found only ' . $controllers . ' site controllers');

	// Tasks of the base controller and requests without a task are not checked
	foreach (['', 'display', 'search', 'ajaxfav', 'download', 'nosuchtask'] as $task)
	{
		$expect($status($task), 200, 'base task "' . $task . '"');
		$expect($status($task, 'raw'), 200, 'base task "' . $task . '", format raw');
	}

	echo "PASS: a task of a controller that the site does not have is answered with 404 ($controllers site controllers still load)\n";
}
