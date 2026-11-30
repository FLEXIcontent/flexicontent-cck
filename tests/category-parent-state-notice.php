<?php
/** Run the category model's real notice for a category that was stored with the state of a parent category. */
namespace Joomla\CMS\Language {
	class Text
	{
		public static function _($key) { return ['JPUBLISHED' => 'Published', 'JUNPUBLISHED' => 'Unpublished', 'JARCHIVED' => 'Archived', 'JTRASHED' => 'Trashed'][$key] ?? $key; }
		public static function sprintf($key, ...$args) { return $key . '|' . implode('|', $args); }
	}
}
namespace Joomla\CMS {
	class Factory { public static function getApplication() { return $GLOBALS['noticeApp']; } }
}
namespace {
	set_error_handler(static function ($severity, $message, $file, $line) {
		if (!(error_reporting() & $severity)) return false;
		throw new ErrorException($message, 0, $severity, $file, $line);
	});

	$source = file_get_contents(__DIR__ . '/../admin/models/category.php');
	if (!preg_match('/\tprotected function getParentStateNotice\(\$record\)\R\t\{.*?\R\t\}\R/s', $source, $method)) throw new RuntimeException('Missing getParentStateNotice()');
	if (!preg_match('/\t\t\$notice = \$this->getParentStateNotice\(\$record\);.*?\R\t\t\}\R/s', $source, $call)) throw new RuntimeException('The notice is not shown after the category is stored');
	if (!preg_match('/protected function _afterStore\(\$record, & \$data\)\R\t\{.*?\R\t\}\R/s', $source, $afterStore) || strpos($afterStore[0], $call[0]) === false) throw new RuntimeException('The notice is not part of _afterStore()');

	eval('class CategoryNoticeProbe { public $_db; ' . $method[0] . ' public function afterStore($record) {' . $call[0] . '} }');

	$language = file_get_contents(__DIR__ . '/../admin/language/en-GB/en-GB.com_flexicontent.ini');
	if (!preg_match('/^FLEXI_CATEGORY_STATE_FOLLOWS_PARENT="[^"\r\n]*%1\$s[^"\r\n]*%2\$s[^"\r\n]*%3\$s[^"\r\n]*"\r?$/m', $language)) throw new RuntimeException('Missing language string FLEXI_CATEGORY_STATE_FOLLOWS_PARENT');

	/** A query on the categories table: only the clauses that the notice uses */
	final class NoticeQuery
	{
		public $where = [];
		public function select($columns) { return $this; }
		public function from($table) { return $this; }
		public function where($clause) { $this->where[] = $clause; return $this; }
		public function order($order) { if ($order !== 'a.lft DESC') throw new RuntimeException('Unexpected order ' . $order); return $this; }
	}

	final class NoticeDb
	{
		public $rows;
		private $found = [];
		public function __construct(array $rows) { $this->rows = $rows; }
		public function getQuery($new = false) { return new NoticeQuery; }
		public function setQuery($query, $offset = 0, $limit = 0)
		{
			$rows = $this->rows;
			foreach ($query->where as $clause)
			{
				if (!preg_match('/^a\.(id|lft|rgt|level|published) (=|<|>) (-?\d+)$/', $clause, $m)) throw new RuntimeException('Unexpected clause ' . $clause);
				$rows = array_filter($rows, static function ($row) use ($m) {
					return $m[2] === '=' ? $row[$m[1]] === (int) $m[3] : ($m[2] === '<' ? $row[$m[1]] < (int) $m[3] : $row[$m[1]] > (int) $m[3]);
				});
			}
			usort($rows, static function ($a, $b) { return $b['lft'] <=> $a['lft']; });
			$this->found = $limit ? array_slice($rows, 0, $limit) : $rows;
			return $this;
		}
		public function loadObject() { return $this->found ? (object) $this->found[0] : null; }
		public function loadResult() { return $this->found ? $this->found[0]['title'] : null; }
	}

	/**
	 * Store a category as Joomla's nested table does: the state that was asked for becomes the lowest state of the
	 * category and its parents when one of them is 0 or lower, else the highest one. Returns what the model shows.
	 */
	$save = static function (array $parentStates, $asked, $parentTitle = null) {
		$rows  = [['id' => 1, 'title' => 'ROOT', 'level' => 0, 'published' => 1, 'lft' => 0, 'rgt' => 1000]];
		$depth = 0;
		foreach ($parentStates as $state)
		{
			$depth++;
			$rows[] = ['id' => 10 + $depth, 'title' => $parentTitle !== null && $depth === count($parentStates) ? $parentTitle : 'Parent ' . $depth, 'level' => $depth, 'published' => $state, 'lft' => $depth * 10, 'rgt' => 1000 - $depth * 10];
		}
		$states = array_merge([1], $parentStates, [$asked]);
		$stored = min($states) > 0 ? max($states) : min($states);
		$rows[] = ['id' => 50, 'title' => 'Child', 'level' => $depth + 1, 'published' => $stored, 'lft' => 500, 'rgt' => 501];
		// A sibling tree with other states, which must never be named
		$rows[] = ['id' => 60, 'title' => 'Other tree', 'level' => 1, 'published' => $stored, 'lft' => 600, 'rgt' => 601];

		$GLOBALS['noticeApp'] = new class { public $messages = []; public function enqueueMessage($text, $type) { $this->messages[] = [$type, $text]; } };
		$model = new CategoryNoticeProbe;
		$model->_db = new NoticeDb($rows);
		$model->afterStore((object) ['id' => 50, 'published' => $asked]);
		return [$stored, $GLOBALS['noticeApp']->messages];
	};

	$notice = static function ($stored, $asked, $parent) { return [['warning', 'FLEXI_CATEGORY_STATE_FOLLOWS_PARENT|' . $stored . '|' . $asked . '|' . $parent]]; };

	$cases = [
		// The reported case: saved as Published under an unpublished parent
		[[0], 1, 0, $notice('Unpublished', 'Published', 'Parent 1')],
		[[0], '1', 0, $notice('Unpublished', 'Published', 'Parent 1')],
		// The parent that causes it is named, also when it is not the direct parent
		[[0, 1], 1, 0, $notice('Unpublished', 'Published', 'Parent 1')],
		[[1, 0, 1], 1, 0, $notice('Unpublished', 'Published', 'Parent 2')],
		[[-2, 0], 1, -2, $notice('Trashed', 'Published', 'Parent 1')],
		[[0], 2, 0, $notice('Unpublished', 'Archived', 'Parent 1')],
		[[2], 1, 2, $notice('Archived', 'Published', 'Parent 1')],
		[[-2], 0, -2, $notice('Trashed', 'Unpublished', 'Parent 1')],
		// The state that was asked for is the stored state: no notice
		[[1], 1, 1, []], [[1], 0, 0, []], [[0], 0, 0, []], [[0], '0', 0, []], [[2], 2, 2, []], [[1, 1], -2, -2, []], [[2], 0, 0, []], [[], 1, 1, []], [[], 0, 0, []],
	];
	foreach ($cases as [$parents, $asked, $expectedState, $expected])
	{
		[$stored, $messages] = $save($parents, $asked);
		if ($stored !== $expectedState || $messages !== $expected) throw new RuntimeException('Parents ' . json_encode($parents) . ', asked ' . var_export($asked, true) . ': stored ' . $stored . ', messages ' . json_encode($messages));
	}

	// The title of the parent category is shown as text
	[, $messages] = $save([0], 1, 'Sales & <b>"Rentals"</b>');
	if ($messages !== $notice('Unpublished', 'Published', 'Sales &amp; &lt;b&gt;&quot;Rentals&quot;&lt;/b&gt;')) throw new RuntimeException('The parent title is not encoded: ' . json_encode($messages));

	echo "PASS: a category that is stored with the state of a parent category says so and names the parent\n";
}
