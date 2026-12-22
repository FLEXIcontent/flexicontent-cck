<?php
/** Simulate the two reads either side of a save in one request. */
namespace Joomla\CMS\MVC\Model { class AdminModel {} }
namespace Joomla\Registry { class Registry {} }

namespace {
	define('_JEXEC', 1);
	define('JPATH_ADMINISTRATOR', __DIR__);
	$file = dirname(__DIR__) . '/admin/models/parentclassitem.php';
	require $file;

	final class NotificationModel extends ParentClassItem
	{
		public $_db;
		public function __construct($db)
		{
			$this->_db = $db;
			$this->_cparams = new class {
				public function get($key, $default) { return $default; }
			};
			$this->_id = 32;
			$this->_typeid = 1;
		}
		public function get($property, $default = null) { return 1; }
		public function note() { return $this->getNotificationFields()['notes']->value; }
	}

	$db = new class {
		public $rows = [], $reads = 0;
		public function setQuery($query) { return $this; }
		public function loadObjectList($key = null)
		{
			if ($key === 'name') return ['notes' => (object) ['id' => 85, 'name' => 'notes', 'iscore' => 0, 'attribs' => '{}']];
			++$this->reads;
			return $this->rows;
		}
	};

	$model = new NotificationModel($db);
	$model->getCustomFieldsValues(91);
	if ($model->note() !== []) throw new RuntimeException('Expected a new item without saved values');

	// Run the end of saveFields() after the field inserts, up to the field events.
	$db->rows = [(object) ['field_id' => 85, 'valueorder' => 1, 'suborder' => 1, 'value' => 'saved note']];
	$source = file_get_contents($file);
	$end = strpos($source, "if ( \$print_logging_info ) @\$fc_run_times['fields_value_saving']");
	$start = strrpos(substr($source, 0, $end), "\n\t\t}\n");
	if ($start === false || $end === false) throw new RuntimeException('Field save block missing');
	$after = substr($source, $start + 4, $end - $start - 4);
	$finish = Closure::bind(static function ($item) use ($after) { eval($after); }, null, ParentClassItem::class);
	$finish((object) ['id' => 32]);

	if ($model->note() !== ['saved note']) throw new RuntimeException('Notification used stale values');
	if ($model->getCustomFieldsValues(91) !== [] || $db->reads !== 3) throw new RuntimeException('Unrelated item cache lost');
	echo "Notifications see saved field values and unrelated items stay cached\n";
}
