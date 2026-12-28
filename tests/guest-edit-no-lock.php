<?php
/** A guest who continues editing his submission ('Apply') has no user ID: the record is not locked and no error is raised. */
namespace Joomla\CMS {
	class Factory
	{
		public static $userId;
		public static function getApplication() { return new self; }
		public function getIdentity() { return new class { public function get($name) { return Factory::$userId; } }; }
	}
}
namespace Joomla\CMS\Language {
	class Text { public static function _($text) { return $text; } }
}
namespace {
	use Joomla\CMS\Factory;

	$source = file_get_contents(__DIR__ . '/../admin/models/base/base.php');
	$start = strpos($source, 'function checkout($pk = null)');
	$end = $start === false ? false : strpos($source, '/**', $start);
	if ($start === false || $end === false) throw new RuntimeException('Missing checkout method');
	$body = substr($source, $start, $end - $start);

	// The table refuses an ID that is not an integer, as Joomla's table events do
	class LockTable
	{
		public $locks = array();
		public function checkout($userId, $pk) { if (!is_int($userId)) throw new BadMethodCallException("Argument 'userId' of event onTableBeforeCheckout must be an integer"); $this->locks[] = array($userId, $pk); return true; }
		public function getError() { return ''; }
	}
	eval('class LockModel { public $_id = 12; public $table; public function getTable() { return $this->table; } public function setError($e) {} ' . $body . ' }');

	$model = new LockModel; $model->table = new LockTable;
	foreach (array(null, 0, '0') as $guest)
	{
		Factory::$userId = $guest;
		if ($model->checkout() !== true || $model->table->locks) throw new RuntimeException('A guest must continue without a lock and without an error');
	}
	Factory::$userId = '42';
	if ($model->checkout() !== true || $model->table->locks !== array(array(42, 12))) throw new RuntimeException('A logged-in user must lock the record with his integer ID');
	$model->_id = 0;
	if ($model->checkout() !== true || count($model->table->locks) !== 1) throw new RuntimeException('A new record needs no lock');
	echo "Guest edit without lock passed\n";
}
