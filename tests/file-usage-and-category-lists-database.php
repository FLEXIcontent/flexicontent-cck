<?php
/**
 * Run against MySQL or MariaDB:
 *
 * 1. The install SQL of the files table, with its lookup indexes (uploader, extension, file name).
 * 2. FlexicontentModelFilemanager::countFieldRelationsMultiProp(): the usage count of the file manager for fields that
 *    keep the name of a file inside a serialized value (image field). The name is taken out of every value and
 *    compared by equality, where a LIKE of every file with every value took seconds per page.
 *    getItemsMultiprop(), the same for the check before files are deleted or unpublished.
 * 3. flexicontent_security::viewableCategoryIdList(): the ids of the sub-query of viewableCategoryQuery(), for
 *    category trees with unpublished and restricted branches and for lft / rgt values that are not a tree.
 *
 * Requires a disposable database named by FC_AUTOCOMPLETE_TEST_DATABASE. Optional connection variables:
 * HOST, PORT, SOCKET, USER, PASSWORD with the same FC_AUTOCOMPLETE_TEST_ prefix (the variables of basic-autocomplete.php).
 * Tables use a random prefix and are removed.
 */
namespace Joomla\CMS {
	class Factory
	{
		public static $db;

		public static function getContainer()
		{
			return new class {
				public function get($name) { return Factory::$db; }
			};
		}

		public static function getApplication()
		{
			return new class {
				public $input;
				public function __construct() { $this->input = new class { public function get($name, $default = null, $filter = 'cmd') { return 'com_flexicontent'; } }; }
				public function getIdentity() { return (object) array('id' => 42); }
			};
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

	// The part of Joomla's database driver that the model and the helper use
	$db = \Joomla\CMS\Factory::$db = new class ($link, 'fcfu_' . bin2hex(random_bytes(5)) . '_') {
		public array $log = array();
		private string $query = '';
		public function __construct(private mysqli $link, private string $prefix) {}
		public function getPrefix() { return $this->prefix; }
		public function escape($text, $extra = false)
		{
			$text = $this->link->real_escape_string((string) $text);

			return $extra ? addcslashes($text, '%_') : $text;
		}
		public function quote($text, $escape = true) { return "'" . ($escape ? $this->escape($text) : $text) . "'"; }
		public function getQuery($new = false)
		{
			return new class {
				private array $parts = array('select' => array(), 'from' => array(), 'where' => array());
				public function select($columns) { $this->parts['select'][] = $columns; return $this; }
				public function from($table) { $this->parts['from'][] = $table; return $this; }
				public function where($condition) { $this->parts['where'][] = $condition; return $this; }
				public function __toString()
				{
					return 'SELECT ' . implode(', ', $this->parts['select']) . ' FROM ' . implode(', ', $this->parts['from'])
						. ($this->parts['where'] ? ' WHERE ' . implode(' AND ', $this->parts['where']) : '');
				}
			};
		}
		public function setQuery($query, $offset = 0, $limit = 0)
		{
			$this->query = str_replace('#__', $this->prefix, (string) $query);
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
	};

	$root = dirname(__DIR__);
	require $root . '/site/classes/helpers/security.php';

	$checks = 0;
	$same = function ($expected, $actual, $what) use (&$checks) {
		if ($expected !== $actual)
		{
			throw new RuntimeException($what . ': ' . json_encode(array('expected' => $expected, 'actual' => $actual), JSON_UNESCAPED_UNICODE));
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

	// The usage methods of the file manager model, as they are in the model
	$model_source = str_replace("\r\n", "\n", file_get_contents($root . '/admin/models/filemanager.php'));
	final class StringHelper
	{
		public static function strtolower($text) { return mb_strtolower($text); }
	}
	final class ArrayHelper
	{
		public static function toInteger($values) { return array_map('intval', (array) $values); }
	}

	eval('final class FileUsageModel { public $_db, $_total, $fileValueIndex; public function getState($name) { return null; } '
		. $method_source($model_source, 'getFieldsUsingDBmode')
		. $method_source($model_source, '_getFilePropertyRows')
		. $method_source($model_source, 'countFieldRelationsSingleProp')
		. $method_source($model_source, 'countFieldRelationsMultiProp')
		. $method_source($model_source, 'getItemsMultiprop')
		. $method_source($model_source, 'getItemsSingleprop')
		. $method_source($model_source, 'getCustomLinksFileUsage')
		. $method_source($model_source, 'getDeletable')
		. $method_source($model_source, 'getWaitingUses')
		. $method_source($model_source, 'getOrphanFileIds')
		. $method_source($model_source, 'getFilesUsageItems')
		. '}');
	$model = new FileUsageModel;
	$model->_db = $db;

	$tables = array('flexicontent_files', 'flexicontent_fields', 'flexicontent_fields_item_relations', 'flexicontent_file_usage', 'flexicontent_items_versions', 'flexicontent_versions', 'content', 'categories');

	try
	{
		/**
		 * 1. The tables, as a new site gets them
		 */
		$install_sql = str_replace("\r\n", "\n", file_get_contents($root . '/admin/installation/install.mysql.utf8.sql'));

		foreach (array('flexicontent_files', 'flexicontent_fields', 'flexicontent_fields_item_relations', 'flexicontent_file_usage', 'flexicontent_items_versions', 'flexicontent_versions') as $table)
		{
			if (!preg_match('/CREATE TABLE IF NOT EXISTS `#__' . $table . '` \(.*?\n\) ENGINE=[^;]*;/s', $install_sql, $m))
			{
				throw new RuntimeException('Install SQL of ' . $table . ' not found');
			}

			$db->setQuery(rtrim($m[0], ';'))->execute();
		}

		$indexes = array();

		foreach ($db->setQuery('SHOW INDEX FROM #__flexicontent_files')->loadObjectList() as $index)
		{
			$indexes[$index->Key_name][(int) $index->Seq_in_index] = $index->Column_name;
		}

		$same(array(1 => 'uploaded_by', 2 => 'size'), $indexes['uploaded_by'] ?? null, 'files of an uploader and their size: index (uploaded_by, size)');
		$same(array(1 => 'ext'), $indexes['ext'] ?? null, 'file extensions: index (ext)');
		$same(array(1 => 'filename'), $indexes['filename'] ?? null, 'file by name: index (filename)');

		// The installer adds the same indexes to the table of an existing site
		$installer = str_replace("\r\n", "\n", file_get_contents($root . '/script.php'));

		foreach (array('ADD KEY `uploaded_by` (`uploaded_by`, `size`)', 'ADD KEY `ext` (`ext`)', 'ADD KEY `filename` (`filename`(191))') as $add_key)
		{
			$same(true, strpos($installer, $add_key) !== false, 'the installer adds a missing index: ' . $add_key);
		}

		/**
		 * 2. Usage count of files in image fields
		 */
		$image = function ($originalname, array $more = array()) {
			return serialize(array('originalname' => $originalname) + $more + array('alt' => '', 'title' => '', 'desc' => '', 'cust1' => '', 'cust2' => ''));
		};

		// Fields: 1 and 2 image fields that keep their files in the DB ("image_source":"0"), 3 an image field that does not, 4 another type
		$db->setQuery("INSERT INTO #__flexicontent_fields (id, field_type, name, label, description, positions, attribs) VALUES"
			. " (1, 'image', 'gallery', 'Gallery', '', '', " . $db->quote('{"image_source":"0","multiple":"1"}') . "),"
			. " (2, 'image', 'cover', 'Cover', '', '', " . $db->quote('{"image_source":"0"}') . "),"
			. " (3, 'image', 'folder_images', 'Folder images', '', '', " . $db->quote('{"image_source":"1"}') . "),"
			. " (4, 'textarea', 'notes', 'Notes', '', '', '{}')")->execute();

		$names = array(
			1  => 'photo.jpg',
			2  => 'a_b.jpg',
			3  => '100%.jpg',
			4  => 'Mixed-Case.JPG',
			5  => "e\u{0301}te\u{0301}-東京.jpg",
			6  => 'caption.jpg',
			7  => 'unused.jpg',
			8  => '',
			9  => 'twice.jpg',
			10 => 'it\'s "here".jpg',
			11 => 'old.jpg',
			12 => 'not-on-this-page.jpg',
		);
		$values = array();

		foreach ($names as $id => $name)
		{
			$values[] = '(' . $id . ', ' . $db->quote($name) . ', ' . $db->quote($name) . ", '', 'jpg', '')";
		}

		$db->setQuery('INSERT INTO #__flexicontent_files (id, filename, altname, description, ext, attribs) VALUES ' . implode(', ', $values))->execute();

		// [field, item, value order, value]
		$relations = array(
			// A file of 3 items, in two fields
			array(1, 101, 1, $image('photo.jpg', array('existingname' => ''))),
			array(1, 102, 1, $image('photo.jpg')),
			array(2, 103, 1, $image('photo.jpg')),
			// _ and % of a file name are characters of the name, not wildcards
			array(1, 104, 1, $image('a_b.jpg')),
			array(1, 105, 1, $image('aXb.jpg')),
			array(1, 106, 1, $image('100%.jpg')),
			array(1, 107, 1, $image('100 percent.jpg')),
			// Names are compared as the columns compare them: without case
			array(1, 108, 1, $image('mixed-case.jpg')),
			// Accents and other scripts
			array(1, 109, 1, $image("e\u{0301}te\u{0301}-東京.jpg")),
			// The name of a file in another property of a value is not a use of the file
			array(1, 110, 1, $image('other.jpg', array('alt' => 'caption.jpg', 'title' => 'see caption.jpg'))),
			// A value without file name is not a use of the file record without file name
			array(1, 111, 1, $image('')),
			// Twice in one item: 2 uses, 1 item
			array(1, 112, 1, $image('twice.jpg')),
			array(1, 112, 2, $image('twice.jpg')),
			// Quotes in a name
			array(1, 113, 1, $image('it\'s "here".jpg')),
			// The older property: a value that names an existing file
			array(1, 114, 1, serialize(array('existingname' => 'old.jpg', 'originalname' => ''))),
			array(1, 115, 1, serialize(array('originalname' => '', 'existingname' => 'old.jpg', 'alt' => ''))),
			// Fields that do not count: an image field that reads a folder, and a field of another type
			array(3, 116, 1, $image('photo.jpg')),
			array(4, 117, 1, $image('photo.jpg')),
			// A value that is not serialized
			array(1, 118, 1, 'photo.jpg'),
			// A file that is not in the rows of this page
			array(1, 119, 1, $image('not-on-this-page.jpg')),
		);
		$values = array();

		foreach ($relations as list($field_id, $item_id, $valueorder, $value))
		{
			$values[] = '(' . $field_id . ', ' . $item_id . ', ' . $valueorder . ', 1, ' . $db->quote($value) . ')';
		}

		$db->setQuery('INSERT INTO #__flexicontent_fields_item_relations (field_id, item_id, valueorder, suborder, value) VALUES ' . implode(', ', $values))->execute();

		// Exercise the opt-in migration on existing data and direct SQL writers.
		$indexed = getenv('FC_TEST_IMAGE_INDEX') === '1';
		if ($indexed)
		{
			$table = '#__flexicontent_fields_item_relations';
			require_once $root . '/admin/helpers/imageusageindex.php';
			$alter = static fn($sql) => $db->setQuery("ALTER TABLE $table " . $sql)->execute();
			$valuesBefore = static fn() => $db->setQuery("SELECT * FROM $table ORDER BY field_id, item_id, valueorder, suborder")->loadObjectList();
			$beforeInstall = $valuesBefore();
			$same('unsupported', FlexicontentImageUsageIndex::install($db), 'MyISAM is left alone');
			$alter('ENGINE=InnoDB, ROW_FORMAT=DYNAMIC');
			$same('available', FlexicontentImageUsageIndex::status($db), 'available on a compatible table');
			$same('installed', FlexicontentImageUsageIndex::install($db), 'create both indexes');
			$same('installed', FlexicontentImageUsageIndex::install($db), 'repeated request makes no schema change');

			// A foreign index on either column must not disappear as a side effect of removal.
			$alter('ADD INDEX custom_lookup (fc_img_existingname(32))');
			$same('conflict', FlexicontentImageUsageIndex::remove($db), 'refuse to change a custom index');
			$alter('DROP INDEX custom_lookup, DROP INDEX fc_img_existingname');
			$same('conflict', FlexicontentImageUsageIndex::remove($db), 'refuse a partial installation');
			$alter('ADD INDEX fc_img_existingname (fc_img_existingname(16), field_id)');
			$same('conflict', FlexicontentImageUsageIndex::remove($db), 'refuse a different definition');

			// The first version used full-length keys. These must still be removable.
			$alter('DROP INDEX fc_img_existingname, DROP INDEX fc_img_originalname,'
				. ' ADD INDEX fc_img_existingname (fc_img_existingname, field_id),'
				. ' ADD INDEX fc_img_originalname (fc_img_originalname, field_id)');
			$same('installed', FlexicontentImageUsageIndex::status($db), 'recognise original indexes');
			$alter('MODIFY value MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_general_ci NOT NULL');
			$same('incompatible', FlexicontentImageUsageIndex::status($db), 'changed collation still offers removal');
			$same('removed', FlexicontentImageUsageIndex::remove($db), 'remove both indexes and generated columns');
			$same('unsupported', FlexicontentImageUsageIndex::install($db), 'do not reinstall on incompatible collation');
			$same('absent', FlexicontentImageUsageIndex::remove($db), 'repeat removal is harmless');
			$alter('MODIFY value MEDIUMTEXT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL');
			$alter('ENGINE=MyISAM');
			$same(true, $beforeInstall == $valuesBefore(), 'all field values survive removal and MyISAM conversion');

			$alter('ENGINE=InnoDB, ROW_FORMAT=COMPACT');
			$alter('ADD COLUMN fc_img_originalname VARCHAR(20) NULL');
			$same('conflict', FlexicontentImageUsageIndex::remove($db), 'leave an unrelated same-name column alone');
			$alter('DROP COLUMN fc_img_originalname');
			$same('installed', FlexicontentImageUsageIndex::install($db), 'new indexes fit COMPACT tables');
			$same('removed', FlexicontentImageUsageIndex::remove($db), 'remove the new indexes');
			$same('available', FlexicontentImageUsageIndex::status($db), 'removal preserves InnoDB');
			$same('installed', FlexicontentImageUsageIndex::install($db), 'reinstall after removal');

			// The form leaves the other property empty. Only ambiguous or oversized names need the fallback.
			$same([null], $db->setQuery("SELECT fc_img_existingname FROM $table WHERE item_id=101")->loadColumn(),
				'empty existingname must stay out of the fallback on every File Manager page');
			$same([null], $db->setQuery("SELECT fc_img_originalname FROM $table WHERE item_id=114")->loadColumn(),
				'empty originalname must stay out of the fallback for an older value');
			$read = static function () use ($db, $table) {
				return $db->setQuery("SELECT fc_img_originalname FROM $table WHERE item_id=777")->loadColumn();
			};
			$db->setQuery("INSERT INTO $table (field_id,item_id,value) VALUES (1,777," . $db->quote($image('insert.jpg')) . ')')->execute();
			$same(['insert.jpg'], $read(), 'direct insert');
			foreach (['update.jpg', str_repeat('x', 256)] as $name)
			{
				$db->setQuery("UPDATE $table SET value=" . $db->quote($image($name)) . ' WHERE item_id=777')->execute();
				$same([strlen($name) > 255 ? '' : $name], $read(), 'direct update and long name fallback');
			}
			$db->setQuery("DELETE FROM $table WHERE item_id=777")->execute();
			$same([], $read(), 'direct delete');
		}

		$usage = function ($value_props, $field_props) use ($model, $names) {
			$rows = array();

			foreach (array_keys($names) as $id)
			{
				if ($id !== 12) $rows[] = (object) array('id' => $id);
			}

			$model->countFieldRelationsMultiProp($rows, $value_props, $field_props, 'image');
			$found = array();

			foreach ($rows as $row)
			{
				if ($row->assigned_image || isset($row->item_list) || isset($row->total_usage))
				{
					$found[$row->id] = array($row->assigned_image, $row->item_list['image'] ?? null, $row->total_usage ?? null);
				}
			}

			return $found;
		};

		// [uses, items, number of items]
		$same(array(
			1  => array(3, '101,102,103', 3),
			2  => array(1, '104', 1),
			3  => array(1, '106', 1),
			4  => array(1, '108', 1),
			5  => array(1, '109', 1),
			9  => array(2, '112', 1),
			10 => array(1, '113', 1),
		), $usage('filename', 'originalname'), 'files that image values name as their file');

		$same(array(11 => array(2, '114,115', 2)), $usage('filename', 'existingname'), 'files that image values name as an existing file');

		// As the file manager asks: both properties. The count shown is that of the last property, the items add up
		$both = $usage(array('filename', 'filename'), array('originalname', 'existingname'));
		$same(array(0, '101,102,103', 3), $both[1], 'both properties: a file named as file');
		$same(array(2, '114,115', 2), $both[11], 'both properties: a file named as existing file');
		$same(array(1, 2, 3, 4, 5, 9, 10, 11), array_keys($both), 'both properties: the files in use');

		$none = array();
		$same(array(), $model->countFieldRelationsMultiProp($none, 'filename', 'originalname', 'image'), 'no rows: no query');

		// One comparison per file and value was the cost: the query must not put a file column into a LIKE pattern again
		$usage_queries = array_values(array_filter($db->log, static function ($query) { return strpos($query, 'GROUP_CONCAT') !== false; }));
		$same(4, count($usage_queries), 'one usage query per property');

		foreach ($usage_queries as $query)
		{
			$same($indexed, strpos($query, 'rel.fc_img_') !== false, 'only narrow by image name with generated columns present');
			$same(0, preg_match('/LIKE\s+CONCAT|LIKE[^)]*\ba\.filename/i', $query), 'usage query compares the file name by equality');
			$same(1, preg_match("/ IN \\('photo\\.jpg','a_b\\.jpg',/", $query), 'usage query looks only at the values that name a file of the page');
		}

		// Even when the indexed prefixes are identical, only the full file name can match.
		$prefix = str_repeat('a', 191);
		$long = $prefix . '-one.jpg';
		$other = $prefix . '-two.jpg';
		$db->setQuery("INSERT INTO #__flexicontent_files (id,filename,altname,description,ext,attribs)"
			. " VALUES (778,'$long','long','','jpg',''),(779,'$other','other','','jpg','')")->execute();
		$db->setQuery("INSERT INTO #__flexicontent_fields_item_relations (field_id,item_id,value) VALUES "
			. '(1,778,' . $db->quote($image($long)) . '),(1,779,' . $db->quote(serialize(['existingname' => $other])) . ')')->execute();
		foreach (['originalname' => [1, 0], 'existingname' => [0, 1]] as $prop => $expected)
		{
			$longRows = [(object) ['id' => 778], (object) ['id' => 779]];
			$model->countFieldRelationsMultiProp($longRows, 'filename', $prop, 'image');
			$same($expected, array_column($longRows, 'assigned_image'), 'full filename comparison for ' . $prop);
		}
		$db->setQuery('DELETE FROM #__flexicontent_fields_item_relations WHERE item_id IN (778,779)')->execute();
		$db->setQuery('DELETE FROM #__flexicontent_files WHERE id IN (778,779)')->execute();

		// Files without a name: nothing to look for
		$before = count($db->log);
		$nameless = array((object) array('id' => 8));
		$model->countFieldRelationsMultiProp($nameless, 'filename', 'originalname', 'image');
		$same(array(0, false), array($nameless[0]->assigned_image, isset($nameless[0]->item_list)), 'a file record without file name: not in use');
		$same(0, count(array_filter(array_slice($db->log, $before), static function ($query) { return strpos($query, 'GROUP_CONCAT') !== false; })), 'a file record without file name: no usage query');

		/**
		 * The items that use files, for the check before files are deleted or unpublished. Item 103 does not exist any more
		 */
		$db->setQuery('CREATE TABLE #__content (id INT PRIMARY KEY, title VARCHAR(255) NOT NULL, version INT NOT NULL DEFAULT 1)')->execute();
		$values = array();

		for ($id = 101; $id <= 119; $id++)
		{
			if ($id !== 103) $values[] = '(' . $id . ", 'Item " . $id . "')";
		}

		$db->setQuery('INSERT INTO #__content (id, title) VALUES ' . implode(', ', $values))->execute();
		$before = count($db->log);
		$props  = array(array('image' => array('originalname', 'existingname')), array('image' => array('filename', 'filename')));

		$same(array(1 => 2, 2 => 1, 3 => 1, 4 => 1, 5 => 1, 9 => 2, 10 => 1, 11 => 2),
			array_map('intval', $model->getItemsMultiprop($props[0], $props[1], range(1, 11), true)), 'files in use: number of uses by items that exist, both properties');
		$same(array(1 => 1), array_map('intval', $model->getItemsMultiprop($props[0], $props[1], array(1, 6, 7, 8), true, array(101))), 'files in use: without the ignored item');
		$same(array(), $model->getItemsMultiprop($props[0], $props[1], array(6, 7, 8), true), 'unused files, a name in another property, a record without name: not in use');

		$items = $model->getItemsMultiprop($props[0], $props[1], array(1, 11));
		$same(array('Item 101', 'Item 102', 'Item 114', 'Item 115'), array_keys($items), 'the items that use the given files');
		$same(array(101, 'Item 101'), array((int) $items['Item 101']->id, $items['Item 101']->title), 'an item that uses a file: id and title');

		foreach (array_slice($db->log, $before) as $query)
		{
			$same(0, preg_match('/LIKE\s+CONCAT|LIKE[^)]*\ba\.filename/i', $query), 'in-use query compares the file name by equality');
		}

		// Only the fields that keep their files in the DB, when there are such fields
		$same(array('1', '2'), array_map('strval', $model->getFieldsUsingDBmode('image')), 'image fields in DB mode');

		// A value can equal a property name. If a string key follows it, the value has the same
		// serialized suffix as the property marker. The real reference must still protect the file.
		$shared = $image('unused.jpg', array('alt' => 'originalname', 'title' => 'A photo'));
		$legacy = serialize(array('existingname' => 'caption.jpg', 'originalname' => '', 'alt' => 'existingname', 'title' => 'A photo'));
		$db->setQuery('INSERT INTO #__flexicontent_fields_item_relations (field_id, item_id, valueorder, suborder, value) VALUES'
			. ' (1, 118, 2, 1, ' . $db->quote($shared) . '), (1, 119, 2, 1, ' . $db->quote($legacy) . ')')->execute();

		$protected = $usage(array('filename', 'filename'), array('originalname', 'existingname'));
		$same(array(), $model->getDeletable(array(6, 7)), 'metadata equal to a property name must not allow deletion of referenced images');
		$same('118', $protected[7][1] ?? null, 'the originalname key remains visible when alt contains originalname');
		$same('119', $protected[6][1] ?? null, 'the existingname key remains visible when alt contains existingname');

		$same(array(7), $model->getDeletable(array(6, 7), array(118)), 'only the ignored item stops protecting its image');
		$same(array(118, 119), array_keys($model->getFilesUsageItems(array(6, 7), $image_ids)), 'the warning lists the real uses, excluding caption text');
		sort($image_ids);
		$same(array(6, 7), $image_ids, 'image IDs in the warning');

		// File 2 is a_b.jpg. The deletion warning should list item 104 only, not item 105 (aXb.jpg).
		$same(array(104), array_keys($model->getFilesUsageItems(array(2))), 'warning and count must agree on a literal underscore');

		// Metadata before the key and after the key, with the same item in more than one batch.
		$reordered = serialize(array('alt' => 'originalname', 'originalname' => 'twice.jpg', 'title' => 'originalname', 'desc' => 'A photo'));
		$values = array();

		for ($n = 3; $n <= 103; $n++)
		{
			$values[] = '(1, 112, ' . $n . ', 1, ' . $db->quote($reordered) . ')';
		}

		$db->setQuery('INSERT INTO #__flexicontent_fields_item_relations (field_id, item_id, valueorder, suborder, value) VALUES ' . implode(', ', $values))->execute();
		$same(array(103, '112', 1), $usage('filename', 'originalname')[9], 'all uses count, without duplicating an item across batches');
		$same(array(9 => 103), $model->getItemsMultiprop($props[0], $props[1], array(9), true), 'in-use check includes the ordinary and decoded rows');
		$same(array(112), array_keys($model->getFilesUsageItems(array(9))), 'warning shows one item across batches');

		// A damaged caption length makes the row undecodable, but the filename is still present.
		$damaged = str_replace('s:7:"A photo"', 's:5:"A photo"', $shared);
		$db->setQuery('UPDATE #__flexicontent_fields_item_relations SET value = ' . $db->quote($damaged) . ' WHERE item_id = 118 AND valueorder = 2')->execute();
		$same(array(), $model->getDeletable(array(7)), 'preserve a possible reference if a repeated marker cannot be decoded');

		// A change that waits for approval is a version that is newer than the current one: its files are in use
		$db->setQuery("INSERT INTO #__flexicontent_fields (id, field_type, name, label, description, positions, attribs) VALUES (5, 'file', 'docs', 'Docs', '', '', '{}')")->execute();
		$db->setQuery("INSERT INTO #__flexicontent_files (id, filename, filename_original, altname, description, ext, attribs) VALUES"
			. " (901, 'waiting.jpg', '', '', '', '', ''), (902, 'waiting.pdf', '', '', '', '', ''),"
			. " (903, 'before.jpg', '', '', '', '', ''), (904, 'folder.jpg', '', '', '', '', '')")->execute();
		$db->setQuery('UPDATE #__content SET version = 3 WHERE id = 101')->execute();
		$db->setQuery('INSERT INTO #__flexicontent_items_versions (version, field_id, item_id, valueorder, suborder, value) VALUES'
			. ' (4, 1, 101, 1, 1, ' . $db->quote($image('Waiting.jpg')) . "), (4, 5, 101, 1, 1, '902'), (4, 3, 101, 1, 1, " . $db->quote($image('folder.jpg')) . '),'
			. ' (2, 1, 101, 1, 1, ' . $db->quote($image('before.jpg')) . ')')->execute();
		$db->setQuery("INSERT INTO #__flexicontent_versions (item_id, version_id, comment) VALUES (101, 2, ''), (101, 3, ''), (101, 4, '')")->execute();
		$new = array(901, 902, 903, 904);
		$same(array(903, 904), $model->getDeletable($new), 'files of a waiting change are in use, files of an older version and of a folder mode field are not');
		$same($new, $model->getDeletable($new, array(101)), 'the waiting change of an ignored item does not count');
		$same(array(101), array_keys($model->getFilesUsageItems(array(901, 902), $image_ids)), 'the warning names the item of the waiting change');
		$same(array(901), array_values($image_ids), 'the image of a waiting change can not be unlinked');
		$same(array(903, 904), array_values(array_intersect($new, $model->getOrphanFileIds(0)['ids'])), 'files of a waiting change are not orphans');
		$db->setQuery('UPDATE #__content SET version = 4 WHERE id = 101')->execute();
		$same($new, $model->getDeletable($new), 'an approved change is no longer waiting, the current values decide');

		/**
		 * 3. Ids of viewable categories: the list equals the sub-query
		 */
		$db->setQuery('CREATE TABLE #__categories (id INT PRIMARY KEY, extension VARCHAR(50) NOT NULL, lft INT NOT NULL, rgt INT NOT NULL, published TINYINT NOT NULL, access INT NOT NULL)')->execute();

		$visitor = function (array $levels) {
			return new class ($levels) {
				public $id = 0;
				public function __construct(private array $levels) {}
				public function getAuthorisedViewLevels() { return $this->levels; }
			};
		};

		$compare = function ($what) use ($db, $visitor, $same) {
			flexicontent_security::forgetArticleCategories();
			$lookups = function () use ($db) {
				return count(array_filter($db->log, static function ($query) { return strpos($query, 'SELECT c.id, c.lft, c.rgt, c.published, c.access FROM') === 0; }));
			};
			$before = $lookups();
			$lists  = array();

			foreach (array(array(), array(1), array(1, 2), array(2, 3), array(1, 2, 3, 5), array(1, 1, '2')) as $levels)
			{
				foreach (array(true, false) as $published_only)
				{
					foreach (array(false, true) as $include_restricted)
					{
						$user = $visitor($levels);
						$ids  = array_map('intval', $db->setQuery(flexicontent_security::viewableCategoryQuery($user, $published_only, $include_restricted))->loadColumn());
						sort($ids);
						$list = flexicontent_security::viewableCategoryIdList($user, $published_only, $include_restricted);
						$same($ids ? implode(',', $ids) : 'NULL', $list,
							$what . ', levels ' . json_encode($levels) . ($published_only ? ', published only' : '') . ($include_restricted ? ', any level' : ''));

						// As a condition of a list of items
						$same($ids, array_map('intval', $db->setQuery('SELECT c.id FROM #__categories AS c WHERE c.id IN (' . $list . ') ORDER BY c.id')->loadColumn()),
							$what . ': the list is a valid IN () list');
						$lists[$list] = true;
					}
				}
			}

			$same(1, $lookups() - $before, $what . ': the categories are read once for all lists');

			return count($lists);
		};

		$fill = function (array $rows) use ($db) {
			$db->setQuery('DELETE FROM #__categories')->execute();
			$values = array();

			foreach ($rows as $row)
			{
				$values[] = '(' . (int) $row[0] . ', ' . $db->quote($row[1]) . ', ' . (int) $row[2] . ', ' . (int) $row[3] . ', ' . (int) $row[4] . ', ' . (int) $row[5] . ')';
			}

			if ($values)
			{
				$db->setQuery('INSERT INTO #__categories VALUES ' . implode(', ', $values))->execute();
			}
		};

		// No article category at all
		$fill(array(array(1, 'system', 0, 1, 1, 1)));
		$same(1, $compare('no categories'), 'no categories: every list is the same');

		// With no visible categories, even a legacy item whose catid is zero must be excluded.
		$empty = flexicontent_security::viewableCategoryIdList($visitor(array(1)), true);
		$same(array(), $db->setQuery('SELECT 0 AS catid WHERE 0 IN (' . $empty . ')')->loadColumn(), 'an empty set must not select catid 0');

		// Trees of Joomla: [id, extension, lft, rgt, published, access], with the root and the categories of another extension
		mt_srand(20261214);

		foreach (array(40, 400) as $size)
		{
			$parents  = array();
			$children = array(0 => array());

			for ($id = 1; $id <= $size; $id++)
			{
				$parent = mt_rand(0, 3) ? mt_rand(0, $id - 1) : 0;
				$parents[$id] = $parent;
				$children[$parent][] = $id;
				$children[$id] = array();
			}

			$lft = $rgt = array();
			$n = 0;
			$walk = function ($id) use (&$walk, &$lft, &$rgt, &$n, $children) {
				$lft[$id] = $n++;

				foreach ($children[$id] as $child)
				{
					$walk($child);
				}

				$rgt[$id] = $n++;
			};
			$walk(0);

			$rows = array(array(1000000, 'system', $lft[0], $rgt[0], 1, 1));
			$states = array(1, 1, 1, 1, 1, 1, 0, 2, -2);
			$access = array(1, 1, 1, 1, 1, 2, 3, 5);

			for ($id = 1; $id <= $size; $id++)
			{
				// A branch of another extension, unpublished: it is not a parent of article categories
				$extension = $id % 17 === 0 ? 'com_contact' : 'com_content';
				$rows[] = array($id, $extension, $lft[$id], $rgt[$id], $extension === 'com_content' ? $states[mt_rand(0, 8)] : 0, $access[mt_rand(0, 7)]);
			}

			$fill($rows);
			$same(true, $compare('tree of ' . $size . ' categories') > 3, 'tree of ' . $size . ' categories: the lists differ by user');
		}

		// lft / rgt values of a table that was not rebuilt: equal lft, equal ranges, crossing ranges
		$rows = array();

		for ($id = 1; $id <= 150; $id++)
		{
			$from = mt_rand(1, 40);
			$rows[] = array($id, 'com_content', $from, $from + mt_rand(0, 12), mt_rand(0, 3) ? 1 : 0, mt_rand(0, 3) ? 1 : 3);
		}

		$fill($rows);
		$compare('lft / rgt that are not a tree');

		// The category itself decides too, and a parent decides for all below it
		$fill(array(
			array(1, 'system', 0, 13, 1, 1),
			array(10, 'com_content', 1, 2, 1, 1),
			array(20, 'com_content', 3, 8, 0, 1),
			array(21, 'com_content', 4, 7, 1, 1),
			array(22, 'com_content', 5, 6, 1, 1),
			array(30, 'com_content', 9, 12, 1, 5),
			array(31, 'com_content', 10, 11, 1, 1),
		));
		flexicontent_security::forgetArticleCategories();
		$same('10', flexicontent_security::viewableCategoryIdList($visitor(array(1)), true), 'a visitor: not below an unpublished or a restricted category');
		$same('10,30,31', flexicontent_security::viewableCategoryIdList($visitor(array(1, 5)), true), 'a user of the level: the restricted branch too');
		$same('10,20,21,22', flexicontent_security::viewableCategoryIdList($visitor(array(1)), false), 'any state: the unpublished branch too');
		$same('10,20,21,22,30,31', flexicontent_security::viewableCategoryIdList($visitor(array(1)), false, true), 'any state and level: all article categories');
		$same(array('i.access IN (0,1)', '(ty.id IS NULL OR (ty.published = 1 AND ty.access IN (0,1)))', 'i.catid IN (10)'),
			flexicontent_security::viewableItemConditions($visitor(array(1))), 'conditions of viewable items: the list, not a sub-query per item');

		// Imported file IDs must count the same on indexed pages, complete lists and older schemas.
		$db->setQuery("INSERT INTO #__flexicontent_fields (id, field_type, name, label, description, positions, attribs)"
			. " VALUES (20, 'file', 'docs', 'Documents', '', '', '{}'), (21, 'mediafile', 'audio', 'Audio', '', '', '{}')")->execute();
		$values = array();
		foreach (array('01', '2.0', ' 3', '4:suffix', '+5', "\t6", '7', '8.5', '91', '0010:old', '11.00') as $i => $value)
		{
			$values[] = "(20, " . (201 + $i) . ", 1, 1, " . $db->quote($value) . ")";
		}
		$db->setQuery('INSERT INTO #__flexicontent_fields_item_relations (field_id, item_id, valueorder, suborder, value) VALUES '
			. implode(', ', $values) . ", (21, 212, 1, 1, '012')")->execute();

		$fileCounts = function ($model, $size, $type = 'file') use ($db) {
			$model->_db = $db;
			$model->_total = 101;
			$rows = array_map(static function ($id) { return (object) array('id' => $id); }, range(1, $size));
			$model->countFieldRelationsSingleProp($rows, $type);
			return array_slice(array_column($rows, 'assigned_' . $type), 0, 12);
		};
		$expected = array(1, 1, 1, 1, 1, 1, 1, 0, 0, 1, 1, 0);
		$same($expected, $fileCounts($model, 12), 'indexed page keeps padded, decimal, signed and suffixed IDs');
		$same($expected, $fileCounts($model, 100), 'partial page at the threshold');
		$same($expected, $fileCounts($model, 101), 'complete list over the threshold');
		$same(1, $fileCounts($model, 12, 'mediafile')[11], 'legacy media file ID');
		$db->setQuery('ALTER TABLE #__flexicontent_fields_item_relations DROP INDEX value')->execute();
		$same($expected, $fileCounts(new FileUsageModel, 12), 'missing text index');
		$db->setQuery('ALTER TABLE #__flexicontent_fields_item_relations DROP INDEX value_decimal, DROP INDEX value_datetime, DROP INDEX valueorder')->execute();
		$same($expected, $fileCounts(new FileUsageModel, 12), 'value_integer alone is not the value index');

		echo $checks . ' file usage and category list checks passed on ' . $link->server_info . "\n";
	}
	finally
	{
		foreach ($tables as $table)
		{
			$db->setQuery('DROP TABLE IF EXISTS #__' . $table)->execute();
		}
	}
}
