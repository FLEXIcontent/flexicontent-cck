<?php
/**
 * Fresh requests to the standalone suggestion endpoint and modules with just one control.
 * No Joomla installation or database required.
 */
namespace Joomla\CMS\Component {
	final class ComponentHelper
	{
		public static $options;
		public static function getParams($component) { return self::$options; }
	}
}

namespace {
	use Joomla\CMS\Component\ComponentHelper;
	define('_JEXEC', 1);

	final class SearchOptions
	{
		public function __construct(private array $values) {}
		public function get($name, $default = null) { return $this->values[$name] ?? $default; }
		public function set($name, $value) { $this->values[$name] = $value; }
	}

	// The standalone task skips initialiseApp(). Reading user state starts the session and loads the visitor.
	final class VisitorRequest
	{
		public $identity;
		public function __construct(public SearchOptions $input) {}
		public function isClient($client) { return $client === 'site'; }
		public function getUserState($name, $default) { $this->identity = new stdClass; return $default; }
	}

	final class flexicontent_db
	{
		public static $app;
		public static $lookups;
		public static function getBooleanSearchWords($words, $table)
		{
			if (!self::$app->identity) throw new RuntimeException("No visitor at first lookup in $table");
			++self::$lookups;
			return array();
		}
	}

	// Stop at the endpoint's normal empty-result response.
	final class Response extends RuntimeException {}
	function jexit($body = '') { throw new Response($body); }

	$core = file_get_contents(__DIR__ . '/../site/tasks/core.php');
	if (!preg_match('/^\tpublic function txtautocomplete\(\).*?^\t}\R/ms', $core, $method)) throw new RuntimeException('Suggestion task missing');
	eval('final class SuggestionTask {
		public $option = "com_flexicontent";
		private function _getApp() { return flexicontent_db::$app; }
		' . $method[0] . '
	}');

	foreach (array(1, 0) as $enabled)
	{
		ComponentHelper::$options = new SearchOptions($enabled ? array() : array('frontend_text_search' => 0));
		foreach (array(array('basic_index', 0), array('basic_index', 9), array('adv_index', 0)) as [$type, $cid])
		{
			flexicontent_db::$app = new VisitorRequest(new SearchOptions(compact('type', 'cid') + array('usesubs' => 0, 'text' => 'kit')));
			flexicontent_db::$lookups = 0;
			try {
				(new SuggestionTask)->txtautocomplete();
				throw new RuntimeException('Missing response');
			} catch (Response $response) {
				if (json_decode($response->getMessage(), true) !== array('Total' => 0, 'Matches' => array())
					|| flexicontent_db::$lookups !== $enabled) throw new RuntimeException("Unexpected response for $type, cid=$cid");
			}
		}
	}

	// Run the module's early return logic before it loads Joomla and sets up the category model.
	$source = file_get_contents(__DIR__ . '/../modules/mod_flexifilter/mod_flexifilter.php');
	$end = strpos($source, 'require_once');
	if ($end === false) throw new RuntimeException('Module bootstrap missing');
	$continues = eval('return static function ($params) {' . substr($source, 5, $end - 5) . 'return true; };');
	foreach (array(0, 1) as $filters)
	{
		ComponentHelper::$options = new SearchOptions(array('frontend_text_search' => 0, 'frontend_field_filters' => $filters));
		if ($continues(new SearchOptions(array()))) throw new RuntimeException('Empty module rendered');
		if (!$continues(new SearchOptions(array('display_cat_list' => 1)))) throw new RuntimeException('Category selector lost');
		if ((int) $continues(new SearchOptions(array('use_filters' => 1))) !== $filters) throw new RuntimeException('Field module visibility');
	}
	ComponentHelper::$options = new SearchOptions(array('frontend_field_filters' => 0));
	if (!$continues(new SearchOptions(array('use_search' => 0, 'display_cat_list' => 1)))) throw new RuntimeException('Navigation-only module lost');

	// Check the flag passed to getSEFurl after the global switches and field selection take effect.
	$start = strpos($source, 'if ($display_cat_list && !$mcats_selection)');
	if ($start === false) throw new RuntimeException('Category change handler missing');
	$end = strpos($source, 'if ($js)', $start);
	if ($end === false) throw new RuntimeException('Category script missing');
	$handler = substr($source, $start, $end - $start);
	$display_cat_list = 1;
	$mcats_selection = 0;
	$module = (object) array('id' => 112);
	$form_name = 'moduleFCform_112';
	$catid_fieldname = 'cid';
	$loader_html = $url_to_load = $autosubmit_msg = $default_mcats_target = '';
	foreach (array(
		// Site options, module options, available filters, expected auto-submit.
		array(array(), array('use_search' => 0), array(), 1),
		array(array('frontend_text_search' => 0), array(), array(), 1),
		array(array('frontend_field_filters' => 0), array('use_search' => 0, 'use_filters' => 1), array(), 1),
		array(array('frontend_text_search' => 0, 'frontend_field_filters' => 0), array('use_filters' => 1), array(), 1),
		array(array(), array('use_search' => 0, 'use_filters' => 1), array(), 1),
		array(array(), array(), array(), 0),
		array(array('frontend_text_search' => 0), array('use_filters' => 1), array(44), 0),
		array(array('frontend_field_filters' => 0), array('use_filters' => 1), array(), 0),
		array(array(), array('filter_autosubmit' => 1), array(), 1),
	) as [$site, $settings, $filters, $expected])
	{
		ComponentHelper::$options = new SearchOptions($site);
		$params = new SearchOptions($settings + array('display_cat_list' => 1));
		if (!$continues($params)) throw new RuntimeException('Category selector lost');
		$autosubmit = $params->get('filter_autosubmit', 0);
		$js = '';
		eval($handler);
		if (!preg_match('/getSEFurl\(.*?, (\d+), ""\);/', $js, $match) || (int) $match[1] !== $expected)
			throw new RuntimeException('Unexpected category submission for ' . json_encode(array($site, $settings, $filters)));
	}
	echo "Frontend suggestions and Filters module checks passed\n";
}
