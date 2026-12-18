<?php
/**
 * Run against MySQL or MariaDB:
 *
 * 1. FlexicontentModelFilemanager::_getListPage(): the rows of one page of the file list. The model takes the ids of
 *    the page first (the files alone, in the order of the list) and then the columns of these files with the joined
 *    tables. The rows and their order must be those of the one list query with a LIMIT, for every sort key of the list,
 *    both directions and every page.
 * 2. FlexicontentModelUsers::_getCountQuery(): the query that is counted for the total of the Authors list. It leaves
 *    out the columns that a sub-query per user works out (number of items, size of uploads). The total must be the
 *    number of rows of the list query, for every filter of the list.
 *
 * Requires a disposable database named by FC_AUTOCOMPLETE_TEST_DATABASE. Optional connection variables:
 * HOST, PORT, SOCKET, USER, PASSWORD with the same FC_AUTOCOMPLETE_TEST_ prefix (the variables of basic-autocomplete.php).
 * Tables use a random prefix and are removed.
 */
namespace Joomla\Database {
	// The part of Joomla's query object that the list models use
	class DatabaseQuery
	{
		private array $parts = array('select' => array(), 'from' => array(), 'join' => array(), 'where' => array(), 'group' => array(), 'having' => array(), 'order' => array());

		public function select($columns) { $this->parts['select'] = array_merge($this->parts['select'], (array) $columns); return $this; }
		public function from($table) { $this->parts['from'][] = $table; return $this; }
		public function join($type, $join) { $this->parts['join'][] = $type . ' JOIN ' . $join; return $this; }
		public function leftJoin($join) { $this->parts['join'][] = 'LEFT JOIN ' . $join; return $this; }
		public function rightJoin($join) { $this->parts['join'][] = 'RIGHT JOIN ' . $join; return $this; }
		public function where($conditions) { $this->parts['where'] = array_merge($this->parts['where'], (array) $conditions); return $this; }
		public function group($columns) { $this->parts['group'] = array_merge($this->parts['group'], (array) $columns); return $this; }
		public function having($conditions) { $this->parts['having'] = array_merge($this->parts['having'], (array) $conditions); return $this; }
		public function order($columns) { $this->parts['order'] = array_merge($this->parts['order'], (array) $columns); return $this; }

		public function clear($part = null)
		{
			if ($part === 'limit')
			{
				return $this;
			}

			if (!isset($this->parts[$part]))
			{
				throw new \RuntimeException('clear(): unknown part ' . var_export($part, true));
			}

			$this->parts[$part] = array();

			return $this;
		}

		public function __toString()
		{
			return 'SELECT ' . implode(', ', $this->parts['select'])
				. ' FROM ' . implode(', ', $this->parts['from'])
				. ($this->parts['join'] ? ' ' . implode(' ', $this->parts['join']) : '')
				. ($this->parts['where'] ? ' WHERE ' . implode(' AND ', $this->parts['where']) : '')
				. ($this->parts['group'] ? ' GROUP BY ' . implode(', ', $this->parts['group']) : '')
				. ($this->parts['having'] ? ' HAVING ' . implode(' AND ', $this->parts['having']) : '')
				. ($this->parts['order'] ? ' ORDER BY ' . implode(', ', $this->parts['order']) : '');
		}
	}
}

namespace {
	error_reporting(E_ALL);
	set_error_handler(static function ($severity, $message, $file, $line) {
		// Not what the model silences with @
		if (!(error_reporting() & $severity))
		{
			return false;
		}

		throw new ErrorException($message, 0, $severity, $file, $line);
	});
	define('_JEXEC', 1);
	define('FLEXI_J40GE', true);

	$database = getenv('FC_AUTOCOMPLETE_TEST_DATABASE');

	if (!$database)
	{
		throw new RuntimeException('Set FC_AUTOCOMPLETE_TEST_DATABASE to a disposable test database');
	}

	mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);
	$link = new mysqli(
		getenv('FC_AUTOCOMPLETE_TEST_HOST') ?: '127.0.0.1',
		getenv('FC_AUTOCOMPLETE_TEST_USER') ?: 'root',
		getenv('FC_AUTOCOMPLETE_TEST_PASSWORD') ?: '',
		$database,
		(int) (getenv('FC_AUTOCOMPLETE_TEST_PORT') ?: 3306),
		getenv('FC_AUTOCOMPLETE_TEST_SOCKET') ?: null
	);
	$link->set_charset('utf8mb4');

	// The SQL mode that Joomla's driver sets for its connection: the list query of the users groups by the user id alone
	$link->query("SET @@SESSION.sql_mode = 'STRICT_TRANS_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");

	// The part of Joomla's database driver that the models use
	$db = new class ($link, 'fclp_' . bin2hex(random_bytes(5)) . '_') {
		public array $log = array();
		private string $query = '';
		public function __construct(private mysqli $link, private string $prefix) {}
		public function escape($text, $extra = false)
		{
			$text = $this->link->real_escape_string((string) $text);

			return $extra ? addcslashes($text, '%_') : $text;
		}
		public function quote($text, $escape = true) { return "'" . ($escape ? $this->escape($text) : $text) . "'"; }
		public function quoteName($name) { return '`' . str_replace('.', '`.`', $name) . '`'; }
		public function getQuery($new = false) { return new \Joomla\Database\DatabaseQuery; }
		public function setQuery($query, $offset = 0, $limit = 0)
		{
			$this->query = str_replace('#__', $this->prefix, (string) $query) . ($limit > 0 ? ' LIMIT ' . (int) $offset . ', ' . (int) $limit : '');
			$this->log[] = $this->query;

			return $this;
		}
		public function execute() { return $this->link->query($this->query); }
		public function loadObjectList($key = null)
		{
			$rows = array();

			for ($result = $this->link->query($this->query); $row = $result->fetch_object();)
			{
				$key === null ? $rows[] = $row : $rows[$row->$key] = $row;
			}

			return $rows;
		}
		public function loadColumn() { return array_column($this->link->query($this->query)->fetch_all(MYSQLI_NUM), 0); }
		public function loadResult() { return $this->link->query($this->query)->fetch_row()[0] ?? null; }
	};

	$root = dirname(__DIR__);

	$checks = 0;
	$same = function ($expected, $actual, $what) use (&$checks) {
		if ($expected !== $actual)
		{
			throw new RuntimeException($what . ': ' . json_encode(array('expected' => $expected, 'actual' => $actual), JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
		}

		$checks++;
	};

	$method_source = function ($source, $name) {
		$start = strpos($source, 'function ' . $name . '(');

		if ($start === false)
		{
			throw new RuntimeException('method not found: ' . $name);
		}

		$method = '';
		$depth  = 0;
		$opened = false;

		foreach (token_get_all('<?php ' . substr($source, $start)) as $token)
		{
			if (is_array($token) && $token[0] === T_OPEN_TAG) continue;

			$method .= is_array($token) ? $token[1] : $token;

			if ($token === '{') { ++$depth; $opened = true; }
			if ($token === '}' && --$depth === 0 && $opened) break;
		}

		return $method . "\n";
	};

	final class ArrayHelper
	{
		public static function toInteger($values) { return array_map('intval', (array) $values); }
	}

	final class StringHelper
	{
		public static function trim($text) { return trim((string) $text); }
		public static function strtolower($text) { return strtolower((string) $text); }
	}

	$files_source = str_replace("\r\n", "\n", file_get_contents($root . '/admin/models/filemanager.php'));
	$base_source  = str_replace("\r\n", "\n", file_get_contents($root . '/admin/models/base/baselist.php'));
	$users_source = str_replace("\r\n", "\n", file_get_contents($root . '/admin/models/users.php'));

	// The methods of the file manager model that make the list, as they are in the model. The conditions of the list are given by the test
	eval('final class FileListModel {'
		. ' public $_db; public $_pending = false; public $state = array(); public $where = " WHERE 1=1";'
		. ' public function getState($name) { return $this->state[$name] ?? null; }'
		. ' public function _buildContentWhere() { return $this->where; }'
		. ' public function _getList($query, $limitstart = 0, $limit = 0) { return $this->_db->setQuery($query, $limitstart, $limit)->loadObjectList(); }'
		. ' public function page($assigned_fields = array()) { return $this->_getListPage($assigned_fields); }'
		. ' public function total() { return (int) $this->_getTotalOfQuery(); }'
		. $method_source($files_source, '_getListPage')
		. $method_source($files_source, '_getTotalOfQuery')
		. $method_source($files_source, '_buildQuery')
		. $method_source($files_source, '_buildContentJoin')
		. $method_source($files_source, '_buildContentOrderBy')
		. '}');

	// The methods of the users model and of its base that make the list query and the query for the total
	if (!preg_match('/^\tprotected \$itemscount_col = .*;$/m', $users_source, $itemscount_col))
	{
		throw new RuntimeException('users model: the column for the number of items was not found');
	}

	eval('abstract class RecordListBase {'
		. ' public $_db; public $query; public $state = array();'
		. ' public function getState($name) { return $this->state[$name] ?? null; }'
		. ' public function getTable($name = "", $prefix = "") { return new stdClass; }'
		// What the base model adds for a list of users with no state chosen (the state of a user is "block")
		. ' protected function _buildContentWhere($q = false) { return array("a.block <> -2", "a.block <> 2"); }'
		. ' protected ' . $method_source($base_source, '_getListQuery')
		. ' protected ' . $method_source($base_source, '_getCountQuery')
		. ' protected ' . $method_source($base_source, '_buildContentOrderBy')
		. ' protected ' . $method_source($base_source, '_buildContentHaving')
		. '}'
		. ' final class UsersListModel extends RecordListBase {'
		. ' public $records_dbtbl = "users"; public $records_jtable = "users"; public $created_by_col = null;'
		. $itemscount_col[0]
		. ' public function listQuery() { return $this->_getListQuery(); }'
		. ' public function countQuery() { return $this->_getCountQuery(); }'
		. ' protected ' . $method_source($users_source, 'getListQuery')
		. ' protected ' . $method_source($users_source, '_getCountQuery')
		. ' protected ' . $method_source($users_source, '_buildContentOrderBy')
		. ' protected ' . $method_source($users_source, '_buildContentWhere')
		. ' protected ' . $method_source($users_source, '_buildContentHaving')
		. '}');

	$tables = array('flexicontent_files', 'flexicontent_fields', 'flexicontent_fields_item_relations', 'flexicontent_mediadatas', 'flexicontent_authors_ext',
		'users', 'viewlevels', 'content', 'session', 'user_usergroup_map');

	try
	{
		/**
		 * The tables. Those of FLEXIcontent as a new site gets them, of the others the columns that the queries read
		 */
		$install_sql = str_replace("\r\n", "\n", file_get_contents($root . '/admin/installation/install.mysql.utf8.sql'));

		foreach (array('flexicontent_files', 'flexicontent_fields', 'flexicontent_fields_item_relations', 'flexicontent_mediadatas', 'flexicontent_authors_ext') as $table)
		{
			if (!preg_match('/CREATE TABLE IF NOT EXISTS `#__' . $table . '` \(.*?\n\) ENGINE=[^;]*;/s', $install_sql, $m))
			{
				throw new RuntimeException('Install SQL of ' . $table . ' not found');
			}

			$db->setQuery(rtrim($m[0], ';'))->execute();
		}

		$db->setQuery("CREATE TABLE #__users (id int NOT NULL, name varchar(400) NOT NULL DEFAULT '', username varchar(150) NOT NULL DEFAULT '', email varchar(100) NOT NULL DEFAULT '',"
			. " block tinyint NOT NULL DEFAULT 0, activation varchar(100) NOT NULL DEFAULT '', registerDate datetime NOT NULL, lastvisitDate datetime NULL, PRIMARY KEY (id))"
			. ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci')->execute();
		$db->setQuery("CREATE TABLE #__viewlevels (id int unsigned NOT NULL, title varchar(100) NOT NULL DEFAULT '', PRIMARY KEY (id)) DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci")->execute();
		$db->setQuery('CREATE TABLE #__content (id int unsigned NOT NULL, created_by int unsigned NOT NULL DEFAULT 0, PRIMARY KEY (id), KEY idx_createdby (created_by))')->execute();
		$db->setQuery('CREATE TABLE #__session (session_id varbinary(192) NOT NULL, userid int DEFAULT 0, PRIMARY KEY (session_id), KEY userid (userid))')->execute();
		$db->setQuery('CREATE TABLE #__user_usergroup_map (user_id int unsigned NOT NULL DEFAULT 0, group_id int unsigned NOT NULL DEFAULT 0, PRIMARY KEY (user_id, group_id))')->execute();

		mt_srand(20261214);

		// Users. Two share a name, one name needs the collation to sort
		$user_names = array(1 => 'Ann', 2 => 'Bob', 3 => 'ann', 4 => 'Émile', 5 => 'Zoe', 6 => 'Bob', 7 => 'Carl', 8 => 'Dana', 9 => 'Eve', 10 => 'Finn', 11 => 'Gus', 12 => 'Hal');
		$values = array();

		foreach ($user_names as $id => $name)
		{
			$values[] = '(' . $id . ', ' . $db->quote($name) . ", 'user" . $id . "', 'user" . $id . "@example.org', " . ($id === 9 ? 1 : 0) . ', '
				. $db->quote($id === 10 ? 'a1b2c3d4' : ($id === 11 ? '0' : '')) . ", '2026-01-" . sprintf('%02d', $id) . " 10:00:00', NULL)";
		}

		$db->setQuery('INSERT INTO #__users (id, name, username, email, block, activation, registerDate, lastvisitDate) VALUES ' . implode(', ', $values))->execute();
		$db->setQuery("INSERT INTO #__viewlevels (id, title) VALUES (1, 'Public'), (2, 'Registered'), (3, 'Special')")->execute();

		/**
		 * 1. The page of the file list
		 */
		$file_count = 137;
		$values     = array();

		for ($id = 1; $id <= $file_count; $id++)
		{
			// Many files share an upload time, a name, a size: the order inside such a group must hold from page to page
			$filename = 'file-' . sprintf('%02d', mt_rand(1, 60)) . '.' . array('jpg', 'JPG', 'pdf', 'zip')[mt_rand(0, 3)];
			$values[] = '(' . $id . ', ' . $db->quote($filename) . ', ' . $db->quote(mt_rand(0, 2) ? '' : 'Original ' . mt_rand(1, 30) . '.jpg') . ', '
				. $db->quote(mt_rand(0, 3) ? 'Title ' . mt_rand(1, 40) : '') . ", '', " . mt_rand(0, 1) . ', ' . $db->quote(substr($filename, -3)) . ', ' . (mt_rand(0, 4) ? 1 : 0) . ', '
				. $db->quote(array('*', 'en-GB', 'fr-FR')[mt_rand(0, 2)]) . ', ' . mt_rand(0, 5) . ', ' . (mt_rand(0, 3) ? mt_rand(1, 20) * 1000 : 0) . ', ' . mt_rand(0, 3) . ', ' . mt_rand(0, 1) . ', '
				. (mt_rand(0, 2) ? 'NULL' : $db->quote('c' . mt_rand(1, 5))) . ', ' . (mt_rand(0, 2) ? 'NULL' : $db->quote('d' . mt_rand(1, 5))) . ', '
				. $db->quote('2026-03-' . sprintf('%02d', mt_rand(1, 9)) . ' 12:00:00') . ', ' . mt_rand(0, 13) . ', ' . (mt_rand(0, 9) ? 0 : mt_rand(1, 12)) . ', ' . array(1, 1, 2, 3, 9)[mt_rand(0, 4)] . ", '')";
		}

		$db->setQuery('INSERT INTO #__flexicontent_files (id, filename, filename_original, altname, description, secure, ext, published, language, hits, size, assignments, stamp,'
			. ' custom1, custom2, uploaded, uploaded_by, checked_out, access, attribs) VALUES ' . implode(', ', $values))->execute();
		$db->setQuery('INSERT INTO #__flexicontent_mediadatas (file_id, state, duration) SELECT id, 1, 0 FROM #__flexicontent_files WHERE id % 4 = 0')->execute();

		// A file field with values: files 3 and 5 are files of item 501 (file 3 twice), file 3 also of item 502. A text field holds the same numbers
		$db->setQuery("INSERT INTO #__flexicontent_fields (id, field_type, name, label, description, positions, attribs) VALUES"
			. " (1, 'file', 'downloads', 'Downloads', '', '', '{}'), (2, 'text', 'notes', 'Notes', '', '', '{}')")->execute();
		$db->setQuery("INSERT INTO #__flexicontent_fields_item_relations (field_id, item_id, valueorder, suborder, value) VALUES"
			. " (1, 501, 1, 1, '3'), (1, 501, 2, 1, '5'), (1, 501, 3, 1, '3'), (1, 502, 1, 1, '3'), (2, 501, 1, 1, '7'), (2, 503, 1, 1, '3')")->execute();

		if (!preg_match('/var \$order_cols\s*=\s*array\((.*?)\);/s', $files_source, $m) || !preg_match_all("/'([A-Za-z0-9_.]+)'/", $m[1], $order_cols))
		{
			throw new RuntimeException('file manager model: the sort keys of the list were not found');
		}

		$order_cols = $order_cols[1];
		$same(true, in_array('uploader', $order_cols, true) && in_array('a.filename_displayed', $order_cols, true) && in_array('a.uploaded', $order_cols, true) && count($order_cols) >= 15, 'the sort keys of the file list');

		$model = function (array $state, $where = ' WHERE 1=1') use ($db) {
			$model = new FileListModel;
			$model->_db   = $db;
			$model->state = $state + array('filter_order' => 'a.uploaded', 'filter_order_Dir' => 'DESC', 'limitstart' => 0, 'limit' => 20);
			$model->where = $where;

			return $model;
		};

		$as_arrays = function (array $rows) {
			return array_map(function ($row) { return (array) $row; }, $rows);
		};

		// The rows as the list had them: the list query with a LIMIT
		$one_query = function ($model, $assigned_fields = array()) use ($db, $as_arrays) {
			return $as_arrays($db->setQuery($model->_buildQuery($assigned_fields), $model->state['limitstart'], $model->state['limit'])->loadObjectList());
		};

		$queries_of = function (callable $call) use ($db) {
			$from = count($db->log);
			$call();

			return array_slice($db->log, $from);
		};

		// Every sort key, both directions, every page: the last page is not full, the page after it is empty
		foreach ($order_cols as $order)
		{
			foreach (array('ASC', 'DESC') as $dir)
			{
				$seen = array();

				for ($limitstart = 0; $limitstart <= 140; $limitstart += 20)
				{
					$m = $model(array('filter_order' => $order, 'filter_order_Dir' => $dir, 'limitstart' => $limitstart));
					$expected = $one_query($m);
					$page     = $as_arrays($m->page());

					if ($expected !== $page)
					{
						throw new RuntimeException('page from ' . $limitstart . ' of the list by ' . $order . ' ' . $dir . ': ' . json_encode(array('expected' => array_column($expected, 'id'), 'actual' => array_column($page, 'id'))));
					}

					$seen = array_merge($seen, array_column($page, 'id'));
				}

				$checks++;
				sort($seen, SORT_NUMERIC);
				$same(range(1, $file_count), array_map('intval', $seen), 'the pages of the list by ' . $order . ' ' . $dir . ' have every file once');
			}
		}

		// The rows have the columns of the list: the names that other tables give, the name shown, the access level
		$m    = $model(array('filter_order' => 'a.id', 'filter_order_Dir' => 'ASC'));
		$page = $m->page();
		$same(range(1, 20), array_map('intval', array_column($as_arrays($page), 'id')), 'first page by id');

		foreach (array('filename', 'uploaded_by', 'editor', 'uploader', 'mm_id', 'filename_displayed', 'access_level') as $column)
		{
			$same(true, property_exists($page[0], $column), 'a row has the column ' . $column);
		}

		$by_id = array();

		foreach ($db->setQuery('SELECT a.id, a.uploaded_by, a.checked_out, a.access, a.filename, a.filename_original FROM #__flexicontent_files AS a')->loadObjectList() as $file)
		{
			$by_id[(int) $file->id] = $file;
		}

		foreach ($page as $row)
		{
			$file = $by_id[(int) $row->id];
			$same($user_names[(int) $file->uploaded_by] ?? null, $row->uploader, 'the uploader of file ' . $row->id);
			$same($user_names[(int) $file->checked_out] ?? null, $row->editor, 'the user who edits file ' . $row->id);
			$same($file->filename_original !== '' ? $file->filename_original : $file->filename, $row->filename_displayed, 'the name shown for file ' . $row->id);
			$same(array(1 => 'Public', 2 => 'Registered', 3 => 'Special')[(int) $file->access] ?? 'deleted:' . $file->access, $row->access_level, 'the access level of file ' . $row->id);
			$same((int) $row->id % 4 === 0, $row->mm_id !== null, 'the media data of file ' . $row->id);
		}

		// The two queries of a page: the ids from the files alone, then these files with the joined tables
		$m       = $model(array('limitstart' => 40));
		$queries = $queries_of(function () use ($m) { $m->page(); });
		$same(2, count($queries), 'a page takes two queries');
		$same(false, strpos($queries[0], 'JOIN'), 'the ids of a page are read from the files alone');
		$same(true, (bool) preg_match('/^SELECT a\.id FROM \S+flexicontent_files AS a WHERE 1=1 ORDER BY a\.uploaded DESC, a\.filename, a\.id LIMIT 40, 20$/', $queries[0]), 'the ids of a page, in the order of the list: ' . $queries[0]);
		$same(true, (bool) preg_match('/ WHERE a\.id IN \((\d+(?:,\d+){19})\) ORDER BY FIELD\(a\.id, \1\)$/', $queries[1]), 'the rows of a page: these files, in this order');
		$same(4, substr_count($queries[1], ' LEFT JOIN '), 'the rows of a page keep the joined tables: editor, uploader, media data, access level');

		// The order by uploader is the one that needs another table for the ids
		$m       = $model(array('filter_order' => 'uploader', 'filter_order_Dir' => 'ASC'));
		$queries = $queries_of(function () use ($m) { $m->page(); });
		$same(1, substr_count($queries[0], 'JOIN'), 'the ids by uploader: one joined table');
		$same(true, strpos($queries[0], 'users AS ua ON ua.id = a.uploaded_by') !== false && strpos($queries[0], 'ORDER BY uploader ASC, a.filename, a.id') !== false, 'the ids by uploader: the users table and the order of the list');

		// Conditions of the list: on the file, and on the uploader (text search by author)
		foreach (array(
			" WHERE a.published = 1 AND a.ext IN ('jpg', 'pdf')" => false,
			" WHERE ua.name LIKE '%ann%'" => true,
			" WHERE a.uploaded_by = 2 AND a.secure = 1" => false,
			' WHERE a.id IN (5, 9, 77, 130, 131, 4000)' => false,
			' WHERE a.id > 1000' => false,
		) as $where => $needs_users)
		{
			$total = (int) $db->setQuery('SELECT COUNT(*) FROM #__flexicontent_files AS a LEFT JOIN #__users AS ua ON ua.id = a.uploaded_by' . $where)->loadResult();

			foreach (array(array('a.size', 'DESC'), array('uploader', 'DESC'), array('a.filename_displayed', 'ASC')) as list($order, $dir))
			{
				for ($limitstart = 0; $limitstart <= $total; $limitstart += 10)
				{
					$m = $model(array('filter_order' => $order, 'filter_order_Dir' => $dir, 'limitstart' => $limitstart, 'limit' => 10), $where);
					$same($one_query($m), $as_arrays($m->page()), 'page from ' . $limitstart . ' by ' . $order . ' of the files' . $where);
					$same($total, $m->total(), 'total of the files' . $where);
				}
			}

			$m       = $model(array(), $where);
			$queries = $queries_of(function () use ($m) { $m->page(); });
			$same($needs_users ? 1 : 0, substr_count($queries[0], 'JOIN'), 'tables joined for the ids of the files' . $where);
		}

		$same(true, $model(array(), " WHERE ua.name LIKE '%ann%'")->total() > 5, 'files of the uploaders named Ann and ann');
		$same(array(), $model(array(), ' WHERE a.id > 1000')->page(), 'no file: no rows');
		$same(1, count($queries_of(function () use ($model) { $model(array(), ' WHERE a.id > 1000')->page(); })), 'no file: no second query');

		// A list that can have no rows at all
		$m = $model(array(), false);
		$same(array(), $m->page(), 'conditions that no file can meet: no rows');
		$same(0, $m->total(), 'conditions that no file can meet: total 0');

		// The usage count as a column of the list query
		$m = $model(array('filter_order' => 'a.id', 'filter_order_Dir' => 'ASC'));
		$page = $as_arrays($m->page(array('file')));
		$same($one_query($m, array('file')), $page, 'page with the usage count of file fields');
		$same(array('3', '0', '1'), array($page[2]['assigned_file'], $page[3]['assigned_file'], $page[4]['assigned_file']), 'usage count of files 3, 4 and 5');

		// The files of an item: a file is a row once per value that holds it. The list query as it is, one query
		$m       = $model(array('filter_item' => 501, 'filter_order' => 'a.id', 'filter_order_Dir' => 'ASC'));
		$queries = $queries_of(function () use ($m, &$page) { $page = $m->page(); });
		$same(array(3, 3, 5), array_map('intval', array_column($as_arrays($page), 'id')), 'the files of an item: one row per value');
		$same(1, count($queries), 'the files of an item: one query');
		$same($one_query($m), $as_arrays($page), 'the files of an item: the rows of the list query');

		// All the files in one page
		$m       = $model(array('limit' => 0, 'filter_order' => 'a.hits', 'filter_order_Dir' => 'DESC'));
		$queries = $queries_of(function () use ($m, &$page) { $page = $m->page(); });
		$same($file_count, count($page), 'no page limit: every file');
		$same(1, count($queries), 'no page limit: one query');
		$same($as_arrays($db->setQuery($m->_buildQuery())->loadObjectList()), $as_arrays($page), 'no page limit: the rows of the list query');

		// Files of the same sort value keep their place: the order ends with the id
		$same(true, (bool) preg_match('/ ORDER BY a\.published ASC, a\.filename, a\.id$/', $model(array('filter_order' => 'a.published', 'filter_order_Dir' => 'ASC'))->_buildContentOrderBy()), 'the order of the list ends with the id');

		/**
		 * 2. The total of the Authors list
		 */
		// Items: users 1, 2 and 5 have some. Uploads are the files above (uploaded_by 0 and 13 are not users). Authors data for two users
		$db->setQuery('INSERT INTO #__content (id, created_by) VALUES (1, 1), (2, 1), (3, 1), (4, 2), (5, 5), (6, 5), (7, 99)')->execute();
		$db->setQuery("INSERT INTO #__flexicontent_authors_ext (user_id, author_basicparams, author_catparams) VALUES (1, '', ''), (7, '', '')")->execute();
		// Sessions: user 2 has two, users 5 and 8 one, two visitors have none of a user
		$db->setQuery("INSERT INTO #__session (session_id, userid) VALUES ('s1', 2), ('s2', 2), ('s3', 5), ('s4', 8), ('s5', 0), ('s6', 0)")->execute();
		$db->setQuery('INSERT INTO #__user_usergroup_map (user_id, group_id) VALUES (1, 8), (1, 2), (2, 2), (3, 2), (4, 2), (5, 8), (5, 2), (6, 2), (7, 2), (8, 6), (9, 2), (10, 2), (11, 2), (12, 2)')->execute();

		$users = function (array $state) use ($db) {
			$model = new UsersListModel;
			$model->_db   = $db;
			// The filters as the model reads them from the request: a string each
			$model->state = $state + array('filter_order' => 'a.name', 'filter_order_Dir' => 'ASC', 'filter_logged' => '', 'filter_active' => '', 'startdate' => '', 'enddate' => '');

			return $model;
		};

		// [state of the list, the users that it lists]
		$lists = array(
			'all users'                      => array(array(), range(1, 12)),
			'users without items'            => array(array('filter_itemscount' => 1), array(3, 4, 6, 7, 8, 9, 10, 11, 12)),
			'users with items'               => array(array('filter_itemscount' => 2), array(1, 2, 5)),
			'logged in users'                => array(array('filter_logged' => '1'), array(2, 5, 8)),
			'users that are not logged in'   => array(array('filter_logged' => '0'), array(1, 3, 4, 6, 7, 9, 10, 11, 12)),
			'users of a group'               => array(array('filter_usergrp' => 8), array(1, 5)),
			'users that wait for activation' => array(array('filter_active' => '1'), array(10)),
			'activated users'                => array(array('filter_active' => '0'), array(1, 2, 3, 4, 5, 6, 7, 8, 9, 11, 12)),
			'logged in users with items'     => array(array('filter_itemscount' => 2, 'filter_logged' => '1'), array(2, 5)),
			'users of a group without items' => array(array('filter_itemscount' => 1, 'filter_usergrp' => 2), array(3, 4, 6, 7, 9, 10, 11, 12)),
			'users registered in a period'   => array(array('date' => 1, 'startdate' => '2026-01-03', 'enddate' => '2026-01-06 23:59:59'), array(3, 4, 5, 6)),
		);

		foreach ($lists as $what => list($state, $expected_ids))
		{
			foreach (array('a.name', 'itemscount', 'uploadssize', 'loggedin', 'a.activation', 'a.registerDate') as $order)
			{
				$m     = $users($state + array('filter_order' => $order, 'filter_order_Dir' => 'DESC'));
				$rows  = $db->setQuery($m->listQuery())->loadObjectList();
				$ids   = array_map('intval', array_column($as_arrays($rows), 'id'));
				sort($ids);
				$same($expected_ids, $ids, $what . ', by ' . $order . ': the rows of the list query');

				$count_query = (string) $m->countQuery();
				$same(count($rows), (int) $db->setQuery('SELECT COUNT(*) FROM (' . $count_query . ') AS fc_list')->loadResult(), $what . ', by ' . $order . ': the total that the list shows');
				$same(count($rows), count($db->setQuery($count_query)->loadColumn()), $what . ', by ' . $order . ': the total by the rows of the query');

				$same(false, strpos($count_query, 'flexicontent_files'), $what . ', by ' . $order . ': the total does not add up the uploads of every user');
				$same(false, strpos($count_query, ' ORDER BY '), $what . ', by ' . $order . ': the total is not sorted');
				$same(!empty($state['filter_itemscount']), strpos($count_query, '_content AS i') !== false, $what . ', by ' . $order . ': the items of every user are counted only for the filter by items');

				// The list query is the same as before: both columns for the rows of the page
				$same(true, strpos((string) $m->listQuery(), 'AS itemscount') !== false && strpos((string) $m->listQuery(), 'AS uploadssize') !== false, $what . ', by ' . $order . ': the list query keeps its columns');
			}
		}

		// The columns of the page: the numbers that the total leaves out
		$rows = $db->setQuery($users(array())->listQuery())->loadObjectList('id');
		$same(array('3', '1', '0', '2'), array($rows[1]->itemscount, $rows[2]->itemscount, $rows[3]->itemscount, $rows[5]->itemscount), 'the number of items of users 1, 2, 3 and 5');
		$same((string) $db->setQuery('SELECT SUM(size) FROM #__flexicontent_files WHERE uploaded_by = 2')->loadResult(), (string) $rows[2]->uploadssize, 'the size of the uploads of user 2');
		$same(array('1', '0'), array($rows[2]->loggedin, $rows[1]->loggedin), 'a user with two sessions is one row, and logged in');

		// The query of the page still has its LIMIT-less copy for other lists: a list without costly columns counts its list query
		$same(true, strpos($base_source, "\$count_query = clone \$this->_getListQuery();\n\t\t\$count_query->clear('limit');") !== false, 'record lists: the query for the total is the list query without LIMIT');
		$same(2, substr_count($base_source, '$this->_getCountQuery()'), 'record lists: the page and the total count the same query');

		// The item picker builds its own query, bypassing the usual ID tie-breaker in the base model.
		$picker_source = file_get_contents($root . '/admin/models/itemelement.php');
		eval('final class ItemPickerModel extends RecordListBase {'
			. ' public $created_by_col = "created_by";'
			. ' public function _buildHardFiltersWhere($q) { $q->where("c.id = 1"); }'
			. $method_source($picker_source, '_buildQuery')
			. '}');
		$picker = new ItemPickerModel;
		$picker->_db = $db;
		foreach (array('a.state', 'a.title', 'type_name', 'c.title', 'a.id') as $order)
		{
			foreach (array('ASC', 'DESC') as $dir)
			{
				$picker->state = array('filter_order' => $order, 'filter_order_Dir' => $dir);
				$expected = ' ORDER BY ' . $order . ' ' . $dir . ($order === 'a.id' ? '' : ', a.id');
				$same(true, str_ends_with((string) $picker->_buildQuery(), $expected), 'stable picker order ' . $expected);
				$same(false, str_contains((string) $picker->_buildQuery(false, true), ' ORDER BY '), 'picker total stays unsorted');
			}
		}

		echo $checks . ' file list, item picker and users total checks passed on ' . $link->server_info . "\n";
	}
	finally
	{
		foreach ($tables as $table)
		{
			$db->setQuery('DROP TABLE IF EXISTS #__' . $table)->execute();
		}
	}
}
