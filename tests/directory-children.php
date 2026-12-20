<?php
namespace Joomla\CMS\MVC\Model {
	class BaseDatabaseModel {}
}
namespace {
	define('_JEXEC', 1);
	require dirname(__DIR__) . '/site/models/flexicontent.php';

	$model = new class extends FlexicontentModelFlexicontent {
		public $pages = 0, $batches = [], $rows = [];

		public function __construct() {}
		public function getState($name) { return $name === 'limitstart' ? 10 : 501; }
		public function _buildQuery($type = '') { return 'parents'; }
		public function _getList($query, $offset, $limit)
		{
			if ($query !== 'parents' || $offset !== 10 || $limit !== 501) throw new RuntimeException('Parent pagination changed');
			$this->pages++;
			return $this->rows;
		}
		public function _getsubs($ids)
		{
			$this->batches[] = $ids;
			$children = [];
			foreach (['first', 'second'] as $title)
			{
				foreach (array_reverse($ids) as $id)
				{
					if ($id !== 12) $children[] = (object) ['parent_id' => $id, 'title' => $title];
				}
			}
			return $children;
		}
	};

	$model->getData();
	$model->getData();
	if ($model->pages !== 1 || $model->batches) throw new RuntimeException('Empty directory reloaded');

	$model->_data = null;
	foreach (range(11, 511) as $id) $model->rows[] = (object) ['id' => $id];
	$parents = $model->getData();
	$model->getData();
	if ($model->pages !== 2 || $model->batches !== [range(11, 510), [511]]) throw new RuntimeException('Unexpected child queries');
	foreach ($parents as $index => $parent)
	{
		$titles = $parent->id === 12 ? [] : ['first', 'second'];
		if ($parent->id !== $index + 11 || array_column($parent->subcats, 'title') !== $titles
			|| array_diff(array_column($parent->subcats, 'parent_id'), [$parent->id]))
		{
			throw new RuntimeException('Incorrect directory order or grouping');
		}
	}

	echo "Directory pagination, grouping, order and batch boundaries passed\n";
}
