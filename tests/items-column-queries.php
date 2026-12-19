<?php
/** Exercise the manager's generated SQL for each of its three query roles. */
namespace Joomla\CMS {
	class Factory {
		public static function getDate() { return new self; }
		public function toSql() { return '2026-01-01'; }
	}
}
namespace {
	define('FLEXI_J40GE', true);
	class ArrayHelper {
		public static function toInteger($ids) { return array_map('intval', (array) $ids); }
	}
	class flexicontent_db {
		public static function buildRatingOrderingColumn(&$join, $name, $alias) {
			$join = '#__content_rating AS cr ON cr.content_id = ' . $alias . '.id';
			return 'weighted_score AS ' . $name;
		}
	}

	$source = file_get_contents(__DIR__ . '/../admin/models/items.php');
	$start = strpos($source, 'protected function _buildQuery(');
	$end = strpos($source, 'function _buildContentJoinsWhere(', $start);
	if ($start === false || $end === false) throw new RuntimeException('Items query methods missing');
	$methods = substr($source, $start, $end - $start);
	eval('class ItemsQueryFixture {
		public $state = array(), $records_dbtbl = "content", $cparams, $_db;
		public function __construct() { $this->cparams = $this->_db = $this; }
		public function get($key, $default) { return $default; }
		public function getState($key, $default = null) { return $this->state[$key] ?? $default; }
		public function getNullDate() { return "0000-00-00"; }
		public function quote($value) { return $value; }
		public function getCustomFilts() { return array(); }
		protected function _buildContentJoinsWhere(&$joins, $tmp, &$rel) { return ""; }
		public function sql($ids = false, $count = false) { return $this->_buildQuery($ids, $count); }
		' . $methods . '
	}');

	function checkQuery($sql, $tags, $ratings, $score)
	{
		if (str_contains($sql, 'JOIN #__flexicontent_tags_item_relations') !== $tags
			|| str_contains($sql, 'JOIN #__content_rating') !== $ratings
			|| str_contains($sql, 'weighted_score') !== $score
			|| (!$ratings && str_contains($sql, 'cr.'))
			|| (!$tags && str_contains($sql, 'tg.')))
		{
			throw new RuntimeException($sql);
		}
	}

	$model = new ItemsQueryFixture;
	$model->state = ['filter_order' => 'a.id', 'filter_order_Dir' => 'DESC'];
	checkQuery($model->sql([2]), true, true, true);
	$model->state['items_skip_columns'] = ['ratings'];
	checkQuery($model->sql([2]), true, true, false);
	$model->state['items_skip_columns'] = ['votes', 'tags'];
	checkQuery($model->sql([2]), false, true, true);
	$model->state['items_skip_columns'] = ['tags', 'votes', 'ratings'];
	foreach (['a.id', 'rating', 'rating_count'] as $order)
	{
		$model->state['filter_order'] = $order;
		foreach ([[], [1], [-1]] as $tags)
		{
			$model->state['filter_tag'] = $tags;
			checkQuery($model->sql(), (bool) $tags, $order !== 'a.id', $order === 'rating');
			checkQuery($model->sql(false, true), (bool) $tags, false, false);
			$sql = $model->sql([2]);
			checkQuery($sql, false, false, false);
			foreach (['taglist', 'rating_count', 'rating'] as $column)
			{
				if (!str_contains($sql, 'NULL AS ' . $column)) throw new RuntimeException($column);
			}
		}
	}
	echo "Items manager column and ordering checks passed\n";
}

// The standard manager may use a child style whose parent supplies the layout.
namespace {
	$source = file_get_contents(__DIR__ . '/../admin/views/items/view.html.php');
	$start = strpos($source, '// Overrides, extra fields');
	$end = strpos($source, '$rows        = $model->getItems();', $start);
	if ($start === false || $end === false) throw new RuntimeException('Missing column selection');
	$select = substr($source, $start, $end - $start);
	$view = new class {
		public $tparams, $style, $skipped;
		public function getTemplate($full = false) { return $full ? $this->style : $this->style->template; }
		public function getLayout() { return 'default'; }
		public function get($name) { return $name === 'iman_skip_cols' ? ['tags', 'ratings'] : null; }
		public function setState($name, $value) { if ($name === 'items_skip_columns') $this->skipped = $value; }
		public function run($code, $template, $parent) {
			$isAdmin = true;
			$isCtmpl = false;
			$layout = 'default';
			$app = $model = $this->tparams = $this;
			$this->style = (object) compact('template', 'parent');
			$this->skipped = [];
			eval($code);
			return $this->skipped;
		}
	};
	define('JPATH_ADMINISTRATOR', sys_get_temp_dir() . '/fc-manager-' . bin2hex(random_bytes(6)));
	define('JPATH_THEMES', JPATH_ADMINISTRATOR . '/templates');
	$folder = JPATH_THEMES . '/with_override/html/com_flexicontent/items';
	mkdir($folder, 0700, true);
	touch($folder . '/default.php');
	try {
		if ($view->run($select, 'child', 'with_override') || $view->run($select, 'with_override', ''))
			throw new RuntimeException('An override must receive complete rows');
		if ($view->run($select, 'child', 'atum') !== ['tags', 'ratings'])
			throw new RuntimeException('A child without overrides should use the standard query');
	} finally {
		unlink($folder . '/default.php');
		rmdir($folder);
		for ($level = 1; $level <= 5; ++$level) rmdir(dirname($folder, $level));
	}
	echo "Items manager template inheritance checks passed\n";
}
