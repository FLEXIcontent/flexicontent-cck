<?php
namespace Joomla\CMS\User {
	class User {
		public $id = 0, $guest = true, $username = '', $calls = 0;
		public function get($key) { return $this->$key; }
		public function authorise($action, $asset) { $this->calls++; return false; }
	}
}
namespace Joomla\CMS\Access {
	class Access { static function getGroupsByUser($id) { return [1, 9]; } }
}
namespace Joomla\CMS {
	class Factory {
		static $fixture;
		static function getApplication() { return self::$fixture; }
		static function getContainer() { return self::$fixture; }
	}
}
namespace Joomla\Registry {
	class Registry {
		public $data=[];
		function set($key,$value) { $this->data[$key]=$value; }
	}
}
namespace {
	use Joomla\CMS\Factory;
	$fixture = Factory::$fixture = new class {
		public $user, $queries = 0, $coupon = 0, $superGuest = false;
		function get($key, ...$args) { return $key === 'rendered_uneditable' ? [5=>$this->coupon] : $this; }
		function has($key,...$args) { return $this->coupon !== 0; }
		function getSession() { return $this; }
		function getIdentity() { return $this->user; }
		function setQuery($sql) {
			if (!str_contains($sql, 'parent_id = 0') || !str_contains($sql, "name = 'com_content'")
				|| !str_contains($sql, "name LIKE 'com_content.%'")) throw new RuntimeException('Missing inherited assets');
			$this->queries++;
			return $this;
		}
		function getIterator() {
			if ($this->superGuest) { yield (object) ['rules'=>'{"core.admin":{"9":1}}']; return; }
			yield (object) ['rules'=>'{"core.create":{"1":1},"core.delete":{"8":1},"core.edit":{"9":0}}'];
			yield (object) ['rules'=>'{"core.edit":{"9":1},"core.edit.own":{"0":1},"core.edit.state":{"9":0}}'];
		}
	};
	function checkGuest($ok,$message) { if (!$ok) throw new RuntimeException($message); }
	$source = file_get_contents(__DIR__.'/../site/helpers/permission.php');
	$from = strpos($source,'public static function itemActionsPossible');
	$to = strpos($source,'public static function canWriteTemplates', $from);
	eval('class FlexicontentHelperPerm { '.substr($source,$from,$to-$from).' }');
	$user = $fixture->user = new Joomla\CMS\User\User();
	$member = clone $user;
	$member->guest=false;
	$member->id=7;
	checkGuest(FlexicontentHelperPerm::itemActionsPossible(['core.delete'],$member) && !$fixture->queries,'Signed-in users keep Joomla checks');
	foreach (['core.edit','core.create','core.edit.own'] as $action)
		checkGuest(FlexicontentHelperPerm::itemActionsPossible([$action],$user),'Possible grant for '.$action);
	checkGuest(!FlexicontentHelperPerm::itemActionsPossible(['core.edit.state','core.delete'],$user),'Unrelated group and deny');
	checkGuest($fixture->queries===1,'One asset query per request');

	// A Super User grant for the guest group allows every action.
	eval('class SuperGuestPerm { '.substr($source,$from,$to-$from).' }');
	$fixture->superGuest = true;
	checkGuest(SuperGuestPerm::itemActionsPossible(['core.delete'],$user),'Super User guest group');
	$fixture->superGuest = false;

	// Exercise the real item access method without any applicable edit, state or delete grant.
	$source = file_get_contents(__DIR__.'/../admin/models/parentclassitem.php');
	$from = strpos($source,'function getItemAccess()');
	$to = strpos($source,"\n\t}",$from);
	$method = substr($source,$from,$to-$from+3);
	$method = str_replace('FlexicontentHelperPerm::','NoGrants::',$method);
	class NoGrants { static function itemActionsPossible($actions,$user) { return false; } }
	eval('class GuestItem {
		public $_id=5, $type_alias="com_content.article", $_record;
		function canView($record) { return false; }
		public '.$method.' }');
	$model = new GuestItem;
	$model->_record=(object)['id'=>5,'created_by'=>12];
	foreach ([0,1,2] as $fixture->coupon)
	{
		$data = $model->getItemAccess()->data;
		checkGuest(($data['access-edit']??false) === (bool) $fixture->coupon,'Temporary edit permission');
		checkGuest(!$data['access-view'] && !$data['access-edit-state'] && empty($data['access-delete']),'No extra permissions');
	}
	checkGuest(!$user->calls,'No impossible article permission lookup');
	echo "Guest identities, grants, denies and temporary edits passed\n";
}
