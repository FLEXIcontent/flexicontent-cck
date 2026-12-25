<?php
/**
 * Back-end lists: 'filter_order' reaches the query only when it is a sort key of the list, 'filter_order_Dir' only when it is a direction.
 * Runs the real _setStateOrder() of the base, Items and Fields list models, and compares every column header with the model's sort keys.
 */

namespace Joomla\CMS
{
	class Factory
	{
		public static $app;

		public static function getApplication()
		{
			return self::$app;
		}
	}
}

namespace
{
	set_error_handler(static function ($severity, $message, $file, $line) {
		if (!(error_reporting() & $severity)) return false;
		throw new ErrorException($message, 0, $severity, $file, $line);
	});

	$root = dirname(__DIR__);
	$read = static function ($path) use ($root) {
		$source = file_get_contents($root . '/' . $path);
		if ($source === false) throw new RuntimeException('Cannot read ' . $path);
		return $source;
	};

	// The source of one method of a class file
	$method = static function ($source, $name) {
		if (!preg_match('/\R\t(?:protected |public |private )?function ' . preg_quote($name, '/') . '\(/', $source, $match, PREG_OFFSET_CAPTURE)) return null;
		$code = ''; $depth = 0; $opened = false;
		foreach (token_get_all('<?php ' . substr($source, $match[0][1])) as $token) {
			if (is_array($token) && $token[0] === T_OPEN_TAG) continue;
			$code .= is_array($token) ? $token[1] : $token;
			if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) { ++$depth; $opened = true; }
			if ($token === '}' && --$depth === 0 && $opened) break;
		}
		return $code;
	};

	// A property of a class file that holds a string, null or a flat array of strings
	$property = static function ($source, $name) {
		if (!preg_match('/\R\tvar \$' . $name . '\s*=\s*(null|\'[^\']*\'|array\([^()]*\));/', $source, $match)) return null;
		return eval('return ' . $match[1] . ';');
	};

	final class OrderTestInput
	{
		public $request = [];
		public function get($name, $default = null, $filter = 'cmd') { return array_key_exists($name, $this->request) ? $this->request[$name] : $default; }
		public function getCmd($name, $default = '') { return $this->get($name, $default); }
		public function getInt($name, $default = 0) { return (int) $this->get($name, $default); }
		public function set($name, $value) { $this->request[$name] = $value; }
	}

	final class OrderTestApp
	{
		public $input;
		public $userState = [];
		public function __construct() { $this->input = new OrderTestInput; }
		public function getUserStateFromRequest($key, $request, $default = null, $type = 'none')
		{
			if (array_key_exists($request, $this->input->request)) return $this->input->request[$request];
			return array_key_exists($key, $this->userState) ? $this->userState[$key] : $default;
		}
		public function setUserState($key, $value) { $this->userState[$key] = $value; }
	}

	final class OrderTestParams
	{
		public $values = [];
		public function get($name, $default = null) { return array_key_exists($name, $this->values) ? $this->values[$name] : $default; }
	}

	$base = $read('admin/models/base/baselist.php');
	$checks = $method($base, '_checkOrderCol') . "\n" . $method($base, '_checkOrderDir');
	if ($method($base, '_checkOrderCol') === null || $method($base, '_checkOrderDir') === null)
	{
		throw new RuntimeException('The base list model does not check the order column and direction against the list');
	}

	$fixture = static function ($class, $setStateOrder) use ($checks) {
		eval('class ' . $class . ' {
			public $order_cols = array(); public $default_order = "a.title"; public $default_order_dir = "ASC";
			public $cparams; public $ovid = "com_flexicontent.test."; public $state = array();
			public function setState($key, $value) { $this->state[$key] = $value; }
			public function getState($key) { return $this->state[$key] ?? null; }
			public function run() { $this->_setStateOrder(); return $this->state["filter_order"] . " " . $this->state["filter_order_Dir"]; }
			' . $setStateOrder . "\n" . $checks . '
		}');
	};

	// Runs one request against a model and returns "order direction" as it is stored in the model state and in the session
	$run = static function ($class, array $props, array $request, array $config = [], array $session = []) {
		$app = \Joomla\CMS\Factory::$app = new OrderTestApp;
		$app->input->request = $request;
		$model = new $class;
		foreach ($props as $name => $value) $model->$name = $value;
		$model->cparams = new OrderTestParams;
		$model->cparams->values = $config;
		foreach ($session as $name => $value) $app->userState[$model->ovid . $name] = $value;
		$result = $model->run();
		if ($app->userState[$model->ovid . 'filter_order'] . ' ' . $app->userState[$model->ovid . 'filter_order_Dir'] !== $result)
		{
			throw new RuntimeException($class . ': the order kept in the session differs from the order of the list');
		}
		return $result;
	};

	$expect = static function ($got, $want, $what) {
		if ($got !== $want) throw new RuntimeException($what . ': got "' . $got . '", expected "' . $want . '"');
	};

	/**
	 * Base list model
	 */
	$fixture('BaseOrderFixture', $method($base, '_setStateOrder'));
	$tags = ['order_cols' => ['a.published', 'a.name', 'nrassigned', 'a.id'], 'default_order' => 'a.name', 'default_order_dir' => 'ASC'];
	$post = static fn ($order, $dir = 'desc') => ['view' => 'tags', 'fcform' => 1, 'filter_order' => $order, 'filter_order_Dir' => $dir];

	$expect($run('BaseOrderFixture', $tags, $post('nrassigned')), 'nrassigned desc', 'base: a sort key of the list');
	$expect($run('BaseOrderFixture', $tags, $post('a.id', 'ASC')), 'a.id ASC', 'base: a sort key of the list, ascending');
	foreach (['c.lft', 'a.nosuchcolumn', 'a.title', 'nosuchalias', 'A.ID', 'a.id-1', '1', 'a.password', ['a.id']] as $bad)
	{
		$expect($run('BaseOrderFixture', $tags, $post($bad)), 'a.name desc', 'base: ' . json_encode($bad) . ' is not a sort key of the list');
	}
	foreach (['foo', 'ascx', 'desc1', '', ['asc']] as $bad)
	{
		$expect($run('BaseOrderFixture', $tags, $post('a.id', $bad)), 'a.id ASC', 'base: ' . json_encode($bad) . ' is not a direction');
	}
	// An order that an older session still holds is checked too
	$expect($run('BaseOrderFixture', $tags, ['view' => 'tags'], [], ['filter_order' => 'c.lft', 'filter_order_Dir' => 'foo']), 'a.name ASC', 'base: order kept in the session');
	$expect($run('BaseOrderFixture', $tags, ['view' => 'tags'], [], ['filter_order' => 'a.id', 'filter_order_Dir' => 'DESC']), 'a.id DESC', 'base: sort key kept in the session');
	// The default order comes from the configuration and is always accepted
	$expect($run('BaseOrderFixture', $tags, ['view' => 'tags'], ['tags_manager_order' => 'a.alias', 'tags_manager_order_dir' => 'DESC']), 'a.alias DESC', 'base: configured default order');
	$expect($run('BaseOrderFixture', $tags, $post('c.lft', 'foo'), ['tags_manager_order' => 'a.alias', 'tags_manager_order_dir' => 'DESC']), 'a.alias DESC', 'base: fall back to the configured default order');
	// A list model (of another extension) that names no sort keys works as before: any column name, but no credential columns
	$expect($run('BaseOrderFixture', ['default_order' => 'a.name'], $post('c.lft')), 'c.lft desc', 'base: list without sort keys');
	$expect($run('BaseOrderFixture', ['default_order' => 'a.name'], $post('ua.password')), 'a.name desc', 'base: list without sort keys, credential column');
	$expect($run('BaseOrderFixture', ['default_order' => 'a.name'], $post('a.id', 'foo')), 'a.id ASC', 'base: list without sort keys, direction');
	// Contact data and dates of a user account: only a list that names the column as its own sort key orders by it
	foreach (['a.email', 'ua.email', 'a.username', 'a.activation', 'a.registerDate', 'a.lastvisitDate'] as $key)
	{
		$expect($run('BaseOrderFixture', ['default_order' => 'a.name'], $post($key)), 'a.name desc', 'base: list without sort keys, contact data column ' . $key);
		$expect($run('BaseOrderFixture', $tags, $post($key)), 'a.name desc', 'base: list that does not name the contact data column ' . $key);
	}
	$users = ['order_cols' => ['a.name', 'a.username', 'a.email', 'a.registerDate'], 'default_order' => 'a.id', 'default_order_dir' => 'DESC'];
	$expect($run('BaseOrderFixture', $users, $post('a.email', 'asc')), 'a.email asc', 'base: a list that names a.email orders by it');
	$expect($run('BaseOrderFixture', $users, $post('a.registerDate')), 'a.registerDate desc', 'base: a list that names a.registerDate orders by it');
	$expect($run('BaseOrderFixture', $users, $post('ua.email')), 'a.id desc', 'base: the same column of another table alias is not named');
	$expect($run('BaseOrderFixture', $users, $post('a.lastvisitDate')), 'a.id desc', 'base: a contact data column that the list does not name');
	// A credential column is never a sort key, also when a list names it
	$expect($run('BaseOrderFixture', ['order_cols' => ['a.name', 'a.password', 'a.otpKey', 'a.params'], 'default_order' => 'a.id'], $post('a.password')), 'a.id desc', 'base: a named credential column');
	$expect($run('BaseOrderFixture', ['order_cols' => ['a.name', 'a.password', 'a.otpKey', 'a.params'], 'default_order' => 'a.id'], $post('a.otpKey')), 'a.id desc', 'base: a named one-time password column');

	/**
	 * Items and Fields list models have their own _setStateOrder()
	 */
	$itemsSource  = $read('admin/models/items.php');
	$fieldsSource = $read('admin/models/fields.php');
	$fixture('ItemsOrderFixture', $method($itemsSource, '_setStateOrder'));
	$fixture('FieldsOrderFixture', $method($fieldsSource, '_setStateOrder'));

	$items = ['order_cols' => $property($itemsSource, 'order_cols'), 'default_order' => $property($itemsSource, 'default_order'), 'default_order_dir' => $property($itemsSource, 'default_order_dir')];
	$post  = static fn ($order, $dir = 'asc', $more = []) => $more + ['view' => 'items', 'fcform' => 1, 'filter_order' => $order, 'filter_order_Dir' => $dir];

	$expect($run('ItemsOrderFixture', $items, $post('rating')), 'rating asc', 'items: a sort key of the list');
	$expect($run('ItemsOrderFixture', $items, $post('a.ordering')), 'catsordering asc', 'items: order inside the category');
	$expect($run('ItemsOrderFixture', $items, $post('catsordering', 'asc', ['filter_order_type' => 0])), 'a.ordering asc', 'items: global order');
	foreach (['c.lft', 'a.nosuchcolumn', 'i.hits', 'ua.password', 'a.id-1', '1'] as $bad)
	{
		$expect($run('ItemsOrderFixture', $items, $post($bad)), 'a.id asc', 'items: ' . $bad . ' is not a sort key of the list');
	}
	$expect($run('ItemsOrderFixture', $items, $post('a.title', 'foo')), 'a.title DESC', 'items: "foo" is not a direction');
	$expect($run('ItemsOrderFixture', $items, $post('c.lft'), ['items_manager_order' => 'i.modified', 'items_manager_order_dir' => 'ASC']), 'a.modified asc', 'items: configured default order');
	$expect($run('ItemsOrderFixture', $items, ['view' => 'items'], ['items_manager_order' => '1']), ' DESC', 'items: configured as unordered');
	$expect($run('ItemsOrderFixture', $items, $post('c.lft'), ['items_manager_order' => '1']), ' asc', 'items: fall back to unordered');

	$fields = ['order_cols' => $property($fieldsSource, 'order_cols'), 'default_order' => $property($fieldsSource, 'default_order'), 'default_order_dir' => $property($fieldsSource, 'default_order_dir')];
	$post   = static fn ($order, $dir = 'desc', $more = []) => $more + ['view' => 'fields', 'fcform' => 1, 'filter_order' => $order, 'filter_order_Dir' => $dir];

	$expect($run('FieldsOrderFixture', $fields, $post('a.field_type')), 'a.field_type desc', 'fields: a sort key of the list');
	$expect($run('FieldsOrderFixture', $fields, $post('a.ordering', 'asc', ['filter_type' => 2])), 'typeordering asc', 'fields: order inside the type');
	$expect($run('FieldsOrderFixture', $fields, $post('typeordering')), 'a.ordering desc', 'fields: global order');
	foreach (['c.lft', 'a.nosuchcolumn', 'ua.password', 'a.id-1'] as $bad)
	{
		$expect($run('FieldsOrderFixture', $fields, $post($bad)), 'a.id desc', 'fields: ' . $bad . ' is not a sort key of the list');
	}
	$expect($run('FieldsOrderFixture', $fields, $post('a.id', 'foo')), 'a.id DESC', 'fields: "foo" is not a direction');
	// Sorting by the order columns turns the ordering mode on, so the list must not open with it, with or without a type filter
	$expect($run('FieldsOrderFixture', $fields, ['view' => 'fields']), 'a.id DESC', 'fields: opens outside the ordering mode');
	$expect($run('FieldsOrderFixture', $fields, ['view' => 'fields', 'filter_type' => 2]), 'a.id DESC', 'fields: opens outside the ordering mode with a type filter');

	/**
	 * Search index list: the basic and the advanced index have different columns, an order of the other index type is cleared
	 */
	if (!preg_match('/\R\t\tif \((\$isADV \? [^\r\n]+)\)\R\t\t\{\R\t\t\t\$this->setState\(\'filter_order\', \'a\.title\'\);/', $read('admin/models/search.php'), $m))
	{
		throw new RuntimeException('search: an order of the other index type is not cleared');
	}
	eval('class SearchOrderFixture {
		public $order;
		public function getState($key) { return $this->order; }
		public function cleared($isADV) { return (bool) (' . $m[1] . '); }
	}');
	$search = new SearchOrderFixture;
	foreach ([
		['ext.search_index', true, true], ['ai.search_index', true, false], ['f.label', true, false], ['a.id', true, false], ['a.language', true, false],
		['ai.search_index', false, true], ['f.label', false, true], ['ai.value_id', false, true], ['ext.search_index', false, false], ['a.id', false, false], ['a.title', false, false], ['a.language', false, false],
	] as [$order, $isADV, $cleared])
	{
		$search->order = $order;
		if ($search->cleared($isADV) !== $cleared) throw new RuntimeException('search: order ' . $order . ' of the ' . ($isADV ? 'advanced' : 'basic') . ' index is ' . ($cleared ? 'not cleared' : 'cleared'));
	}

	// The query that finds the rows of the page joins the item for every sort key that is a column of the item
	if (!preg_match('/\R\t\t\t\tif \(in_array\(\$filter_order, array\(([^)]+)\), true\) \|\| \$filter_state[^\r\n]*\R\t\t\t\t\t\$query \.= \' JOIN #__flexicontent_items_tmp as a ON \'/', $read('admin/models/search.php'), $m))
	{
		throw new RuntimeException('search: the item is not joined by a list of sort keys');
	}
	preg_match_all('/\'(a\.[a-z_]+)\'/', $m[1], $joined);
	preg_match('/var \$order_cols\s*=\s*array\(([^)]+)\);/', $read('admin/models/search.php'), $cols);
	preg_match_all('/\'(a\.[a-z_]+)\'/', $cols[1], $item_keys);
	if (array_diff($item_keys[1], $joined[1])) throw new RuntimeException('search: the item is not joined for the sort key ' . implode(', ', array_diff($item_keys[1], $joined[1])));

	/**
	 * Every list model names its sort keys, and every column header of its list is one of them
	 */

	// Splits the arguments of a call at the commas that are not inside quotes or brackets
	$arguments = static function ($code) {
		$parts = []; $part = ''; $depth = 0; $quote = '';
		foreach (str_split($code) as $char) {
			if ($quote !== '') { if ($char === $quote) $quote = ''; }
			elseif ($char === "'" || $char === '"') $quote = $char;
			elseif ($char === '(' || $char === '[') ++$depth;
			elseif ($char === ')' || $char === ']') --$depth;
			elseif ($char === ',' && $depth === 0) { $parts[] = trim($part); $part = ''; continue; }
			$part .= $char;
		}
		$parts[] = trim($part);
		return $parts;
	};

	// The sort keys that a header expression of a list template can give
	$headerKeys = static function ($expression, array $view) {
		$expression = strtr($expression, ['$this->state_propname' => var_export($view['state'], true), '$this->title_propname' => var_export($view['title'], true)]);
		if (preg_match('/^\'([^\']+)\'$/', $expression, $m)) return [$m[1]];
		if (preg_match('/^\'([^\']+)\'\s*\.\s*\'([^\']+)\'$/', $expression, $m)) return [$m[1] . $m[2]];
		if ($expression === "'a.custom' . \$n") return ['a.custom1', 'a.custom2'];
		if (preg_match('/^\(\s*!?\$this->\w+\s*\?\s*\'([^\']+)\'\s*:\s*\'([^\']+)\'\s*\)(?:\s*\.\s*\'([^\']+)\')?$/', $expression, $m)) return [$m[1] . ($m[3] ?? ''), $m[2] . ($m[3] ?? '')];
		throw new RuntimeException('Unknown form of a sort key in a list template: ' . $expression);
	};

	/**
	 * The base model never orders a list by a column that holds credentials. It orders by a column that holds contact data
	 * or dates of a user account only in a list that names the column as its own sort key.
	 * A header of any other such column must not be a sort link: it would only reload the list in its default order
	 */
	if (!preg_match('/\|\|\s*preg_match\(\'([^\']+)\',\s*\$filter_order\)\s*\|\|\s*\(preg_match\(\'([^\']+)\',\s*\$filter_order\)\s*&&\s*!in_array\(\$filter_order, \(array\) \$this->order_cols, true\)\)/', (string) $method($base, '_setStateOrder'), $m))
	{
		throw new RuntimeException('The base list model has no rule for the columns that are never sort keys and for those that a list must name');
	}
	$neverSortKey = $m[1];
	$namedSortKey = $m[2];
	foreach (['a.password', 'password', 'u.password', 'a.otpKey', 'a.otep', 'a.authProvider', 'a.params', 'A.PASSWORD'] as $key)
	{
		if (!preg_match($neverSortKey, $key)) throw new RuntimeException('The base list model orders by ' . $key);
	}
	foreach (['a.email', 'email', 'u.username', 'a.activation', 'a.registerDate', 'a.lastvisitDate', 'A.EMAIL'] as $key)
	{
		if (preg_match($neverSortKey, $key)) throw new RuntimeException('The base list model never orders by ' . $key . ', also in a list that names it');
		if (!preg_match($namedSortKey, $key)) throw new RuntimeException('Any list can be ordered by ' . $key);
	}
	foreach (['a.name', 'a.id', 'a.user_id', 'a.submit_date', 'emails', 'a.email_count', 'loggedin'] as $key)
	{
		if (preg_match($neverSortKey, $key) || preg_match($namedSortKey, $key)) throw new RuntimeException('The base list model does not order by ' . $key);
	}

	// The lists that name contact data columns as sort keys: the user accounts, the reviews and the comments with the author's e-mail
	$namingLists = [];
	foreach (glob($root . '/admin/models/*.php') as $modelFile)
	{
		$named = array_values(array_filter((array) $property(file_get_contents($modelFile), 'order_cols'), static fn ($key) => preg_match($namedSortKey, $key)));
		foreach ($named as $key)
		{
			if (preg_match($neverSortKey, $key)) throw new RuntimeException(basename($modelFile) . ' names the credential column ' . $key . ' as a sort key');
		}
		if ($named) $namingLists[basename($modelFile, '.php')] = $named;
	}
	ksort($namingLists);
	if ($namingLists !== ['discussions' => ['a.email'], 'reviews' => ['a.email'], 'users' => ['a.username', 'a.activation', 'a.email', 'a.registerDate', 'a.lastvisitDate']])
	{
		throw new RuntimeException('Other lists than expected name contact data columns as sort keys: ' . json_encode($namingLists));
	}

	// Every template of the extension: the sort key is the second argument of grid.sort / searchtools.sort
	$sortLinks = 0;
	foreach (['admin', 'site', 'modules', 'plugins'] as $folder)
	{
		foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $folder, FilesystemIterator::SKIP_DOTS)) as $file)
		{
			if ($file->getExtension() !== 'php' || strpos(str_replace('\\', '/', $file->getPathname()), '/librairies/') !== false) continue;
			$code = file_get_contents($file->getPathname());
			if (strpos($code, ".sort'") === false) continue;

			preg_match_all('/\'(?:grid|searchtools)\.sort\'\s*,(.*?)\)\s*;/s', $code, $calls);
			foreach ($calls[1] as $call)
			{
				$args = $arguments($call);
				$path = substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1);
				if (count($args) < 3) throw new RuntimeException('Cannot read a sort header in ' . $path);
				++$sortLinks;

				// The key as it is written, also when it is put together: 'a.' . 'email'
				preg_match_all('/\'([^\']*)\'/', $args[1], $literals);
				foreach (array_merge($literals[1], [implode('', $literals[1])]) as $key)
				{
					if (preg_match($neverSortKey, $key))
					{
						throw new RuntimeException($path . ': the column header "' . $key . '" is a sort link, but the base list model never orders by this column. Print it as a plain column title');
					}

					// A contact data column: only in a template of the list whose model names it
					if (preg_match($namedSortKey, $key))
					{
						$list = preg_match('#^admin/views/([a-z]+)/tmpl/#', $path, $view) ? $view[1] : '';
						if (!in_array($key, $namingLists[$list] ?? [], true))
						{
							throw new RuntimeException($path . ': the column header "' . $key . '" is a sort link, but its list model does not name this column as a sort key');
						}
					}
				}
			}
		}
	}
	if ($sortLinks < 120) throw new RuntimeException('Found only ' . $sortLinks . ' sort links in the templates');

	/**
	 * Headers that do not sort their list (the list falls back to its default order).
	 * They name no column of their query and gave an SQL error
	 */
	$notSortable = [
		'categories' => ['nrassigned', 'a.created_by'],
		'mediadatas' => ['a.title'],
		'filemanager' => ['estorage'],
		'fileselement' => ['estorage'],
	];

	$lists = 0; $headers = 0;
	foreach (glob($root . '/admin/models/*.php') as $file)
	{
		$name   = basename($file, '.php');
		$source = file_get_contents($file);
		if (!preg_match('/\Rclass \w+ extends (FCModelAdminList|FlexicontentModelFilemanager)\b/', $source, $m)) continue;
		if ($m[1] === 'FlexicontentModelFilemanager') $source = $read('admin/models/filemanager.php');

		$keys = $property($source, 'order_cols');
		if (!is_array($keys) || !$keys) throw new RuntimeException($name . ': the list model names no sort keys');
		foreach ($keys as $key)
		{
			if (!is_string($key) || !preg_match('/^(?:[A-Za-z_][A-Za-z0-9_]*\.)?[A-Za-z_][A-Za-z0-9_]*$/D', $key)) throw new RuntimeException($name . ': sort key is not a column name: ' . var_export($key, true));
		}
		if (!in_array($property($source, 'default_order'), $keys, true)) throw new RuntimeException($name . ': the default order is not one of the sort keys');
		++$lists;

		$viewFile = $root . '/admin/views/' . $name . '/view.html.php';
		if (!is_file($viewFile)) continue;
		$viewSource = file_get_contents($viewFile);
		$view = ['state' => $property($viewSource, 'state_propname'), 'title' => $property($viewSource, 'title_propname')];

		$templates = glob($root . '/admin/views/' . $name . '/tmpl/*.php');
		if ($name === 'fileselement') $templates = glob($root . '/admin/views/filemanager/tmpl/*.php');
		foreach ($templates as $template)
		{
			$code  = file_get_contents($template);
			$found = [];
			preg_match_all('/\'(?:grid|searchtools)\.sort\'\s*,(.*?),\s*@?\$(?:this->lists\[\'order_Dir\'\]|listDirn)\s*,/s', $code, $calls);
			foreach ($calls[1] as $call)
			{
				$args = $arguments($call);
				if (count($args) < 2) throw new RuntimeException($name . ': cannot read a sort header in ' . basename($template));
				$found = array_merge($found, $headerKeys(end($args), $view));
			}
			// The sort select of the file picker
			if (preg_match('/\$sorts = \[(.*?)\];/s', $code, $m) && preg_match_all('/\'([a-z_.]+)\'\s*=>/', $m[1], $options)) $found = array_merge($found, $options[1], ['a.custom1', 'a.custom2']);

			foreach ($found as $key)
			{
				++$headers;
				if (preg_match($neverSortKey, $key))
				{
					throw new RuntimeException($name . ': the column header "' . $key . '" of ' . basename($template) . ' is a sort link, but the base list model never orders by this column');
				}
				if (!in_array($key, $keys, true) && !in_array($key, $notSortable[$name] ?? [], true))
				{
					throw new RuntimeException($name . ': the column header "' . $key . '" of ' . basename($template) . ' is not a sort key of the list model');
				}
			}
		}
	}
	if ($lists < 15 || $headers < 140) throw new RuntimeException('Found only ' . $lists . ' list models and ' . $headers . ' column headers');

	echo "PASS: back-end lists order only by their own sort keys ($lists list models, $headers column headers)\n";
}
