<?php
/**
 * The system plugin refuses a form that carries a PHP rule (jform[params][php_rule]) unless the user is a Super User
 * (site) or may administer templates (administrator). A request without that form value needs no permission answer:
 * the first permission question of a request makes Joomla read the access rules of all components (one statement).
 * A request on which no other code asks a permission then runs without it. That is so for a page answered by Joomla's
 * Page Cache plugin when this plugin is ordered before it and no earlier plugin asks one. Where the Page Cache plugin
 * is ordered first, its answer never reaches this code and there is nothing to save.
 *
 * Runs the real onAfterRoute() with small Joomla doubles.
 *
 *   php tests/php-rule-permission-on-demand.php
 */
namespace Joomla\CMS {
	class Factory {
		public static $app;
		public static function getApplication() { return self::$app; }
	}
}
namespace Joomla\CMS\Plugin { class CMSPlugin { public $params; } }
namespace Joomla\CMS\Router {
	class Route { public static function _($url) { return 'routed:' . $url; } }
}
namespace {
	use Joomla\CMS\Factory;

	error_reporting(E_ALL);
	set_error_handler(static function ($severity, $message, $file, $line) {
		if (!(error_reporting() & $severity)) return false;
		throw new \ErrorException($message, 0, $severity, $file, $line);
	});

	define('_JEXEC', 1);
	define('JPATH_ADMINISTRATOR', sys_get_temp_dir() . '/fc-phprule-' . bin2hex(random_bytes(6)));
	$folder = JPATH_ADMINISTRATOR . '/components/com_flexicontent';
	mkdir($folder, 0700, true);
	touch($folder . '/defineconstants.php');
	try {
		require dirname(__DIR__) . '/plugins/system/flexisystem/flexisystem.php';
	} finally {
		unlink($folder . '/defineconstants.php');
		rmdir($folder);
		rmdir(dirname($folder));
		rmdir(JPATH_ADMINISTRATOR);
	}

	class Settings {
		public $values;
		public function __construct(array $values = []) { $this->values = $values; }
		public function get($key, $default = null) { return $this->values[$key] ?? $default; }
		public function getCmd($key, $default = '') { return $this->get($key, $default); }
		public function set($key, $value) { $this->values[$key] = $value; }
	}
	// Joomla's redirect ends the request
	final class Redirected extends \Exception {}

	// The user: counts the permission questions and answers them from a list
	final class AskedUser {
		public $asked = [];
		private $allowed;
		public function __construct(array $allowed) { $this->allowed = $allowed; }
		public function authorise($action, $asset = null) {
			$this->asked[] = $question = $action . '@' . ($asset ?? 'root');
			return in_array($question, $this->allowed, true);
		}
	}

	$app = Factory::$app = new class {
		public $input, $client, $user, $messages = [];
		public function isClient($client) { return $client === $this->client; }
		public function getIdentity() { return $this->user; }
		public function getSession() { return new Settings; }
		public function enqueueMessage($text, $type = 'message') { $this->messages[] = $type . ': ' . $text; }
		public function redirect($url) { throw new Redirected($url); }
	};
	$plugin = new class extends plgSystemFlexisystem {
		public function __construct() { $this->extension = 'com_flexicontent'; $this->cparams = new Settings; }
	};

	$site  = 'warning: You can not edit this in frontend. Please login as a super admin';
	$admin = 'warning: In order to avoid configuration loss, form was not saved. Templates privilege is need to save php code of the form';
	$rule  = ['jform' => ['params' => ['php_rule' => 'return true;']]];
	$super = 'core.admin@root';
	$tmpl  = 'core.admin@com_templates';

	$cases = [
		// name, client, $_POST, $_REQUEST, what the user may do, the message that must come with a redirect, the questions
		['site page',                              'site',          [], [], [],              '', []],
		['site page, Super User',                  'site',          [], [], [$super, $tmpl], '', []],
		['administrator page',                     'administrator', [], [], [],              '', []],
		['administrator page, Super User',         'administrator', [], [], [$super, $tmpl], '', []],
		['site form without the rule',             'site',          ['jform' => ['params' => ['enable_php_rule' => '1']]], ['jform' => ['title' => 'x']], [], '', []],
		['administrator form without the rule',    'administrator', ['jform' => ['params' => ['enable_php_rule' => '1']]], ['jform' => ['title' => 'x']], [], '', []],
		['site, jform is plain text',              'site',          ['jform' => 'php_rule'], ['jform' => 'php_rule'], [], '', []],
		['site, the rule is null',                 'site',          ['jform' => ['params' => ['php_rule' => null]]], [], [], '', []],

		['site, rule posted, guest',               'site',          $rule, $rule, [],              $site,  [$super]],
		['site, rule posted, templates only',      'site',          $rule, $rule, [$tmpl],         $site,  [$super]],
		['site, rule posted, Super User',          'site',          $rule, $rule, [$super, $tmpl], '',     [$super]],
		['site, rule in the address, guest',       'site',          [],    $rule, [],              $site,  [$super]],
		['site, rule only in POST, guest',         'site',          $rule, [],    [],              $site,  [$super]],
		['site, empty rule posted, guest',         'site',          ['jform' => ['params' => ['php_rule' => '']]], [], [], $site, [$super]],
		['administrator, rule posted, no rights',  'administrator', $rule, $rule, [],              $admin, [$tmpl]],
		['administrator, rule posted, root only',  'administrator', $rule, $rule, [$super],        $admin, [$tmpl]],
		['administrator, rule posted, templates',  'administrator', $rule, $rule, [$tmpl],         '',     [$tmpl]],
		['administrator, rule in the address',     'administrator', [],    $rule, [],              $admin, [$tmpl]],
		['administrator, rule only in POST',       'administrator', $rule, [],    [],              $admin, [$tmpl]],
		['administrator, rule in the address, ok', 'administrator', [],    $rule, [$super, $tmpl], '',     [$tmpl]],
	];

	$wrongResult = $wrongQuestions = [];

	foreach ($cases as [$name, $client, $post, $request, $allowed, $message, $questions])
	{
		$_POST    = $post;
		$_REQUEST = $request;
		$app->client   = $client;
		$app->user     = new AskedUser($allowed);
		$app->messages = [];
		// The work of onAfterRoute() after the guard is for HTML pages only: stop there
		$app->input = new Settings(['option' => 'com_content', 'format' => 'raw']);

		$redirect = '';
		try {
			$plugin->onAfterRoute();
		} catch (Redirected $e) {
			$redirect = $e->getMessage();
		}

		// What the visitor gets: nothing, or the message and the way back to the front page
		$expected = $message ? [[$message], 'routed:index.php'] : [[], ''];
		if ([$app->messages, $redirect] !== $expected)
		{
			$wrongResult[] = $name . ': got ' . json_encode([$app->messages, $redirect]);
		}

		// What it costs: no question without the rule, and with it only the one that decides.
		// The answer must come from the right question: Super User on the site, templates in the administrator
		$decides = $questions ? in_array($questions[0], $app->user->asked, true) : true;
		if (!$decides)
		{
			$wrongResult[] = $name . ': the deciding question ' . $questions[0] . ' was not asked, asked ' . json_encode($app->user->asked);
		}
		if ($app->user->asked !== $questions)
		{
			$wrongQuestions[] = $name . ': asked ' . json_encode($app->user->asked) . ', expected ' . json_encode($questions);
		}
	}

	$_POST = $_REQUEST = [];

	if ($wrongResult || $wrongQuestions)
	{
		fwrite(STDERR, 'FAILED: ' . count($wrongResult) . ' wrong results, ' . count($wrongQuestions) . " cases with other permission questions\n"
			. ($wrongResult ? " Results:\n  - " . implode("\n  - ", $wrongResult) . "\n" : '')
			. ($wrongQuestions ? " Questions:\n  - " . implode("\n  - ", $wrongQuestions) . "\n" : ''));
		exit(1);
	}

	echo 'php-rule-permission-on-demand: ' . count($cases) . " cases passed (results and permission questions)\n";
}
