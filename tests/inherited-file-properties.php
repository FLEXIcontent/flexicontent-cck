<?php
/** Run each case in a fresh process against a disposable Joomla installation with FLEXIcontent installed. */
use Joomla\CMS\Access\Access;
use Joomla\CMS\Access\Rules;
use Joomla\CMS\Application\AdministratorApplication;
use Joomla\CMS\Factory;
use Joomla\Database\DatabaseInterface;
use Joomla\Session\SessionInterface;

$case = $argv[2] ?? '';
if (PHP_SAPI !== 'cli' || !in_array($case, ['inherited', 'repair', 'defaults'], true)) {
	throw new RuntimeException('Usage: php inherited-file-properties.php DISPOSABLE_JOOMLA_ROOT inherited|repair|defaults');
}
define('_JEXEC', 1);
define('JPATH_BASE', realpath($argv[1] . '/administrator'));
$_SERVER += ['HTTP_HOST' => 'localhost', 'REQUEST_URI' => '/administrator/index.php', 'REQUEST_METHOD' => 'GET'];
require JPATH_BASE . '/includes/defines.php';
require JPATH_BASE . '/includes/framework.php';
$container = Factory::getContainer();
foreach (['session.web', 'session', SessionInterface::class] as $alias) {
	$container->alias($alias, 'session.web.administrator');
}
$app = Factory::$application = $container->get(AdministratorApplication::class);
$app->getInput()->set('option', 'com_flexicontent');
require JPATH_BASE . '/components/com_flexicontent/models/flexicontent.php';
$model = new FlexicontentModelFlexicontent();
$db = $container->get(DatabaseInterface::class);
$action = 'flexicontent.editfileproperties';

$read = static function () use ($db) {
	return json_decode($db->setQuery("SELECT rules FROM #__assets WHERE name = 'com_flexicontent'")->loadResult(), true);
};
$save = static function ($rules) use ($db) {
	$db->setQuery('UPDATE #__assets SET rules = ' . $db->quote((string) new Rules($rules))
		. " WHERE name = 'com_flexicontent'")->execute();
};
$check = static function ($ok, $message) {
	if (!$ok) throw new RuntimeException($message);
};

$db->transactionStart();
try {
	$check($model->updateInitialPermission(), 'Could not initialise the fixture assets');
	// Isolate this action from site-specific extra rules carried over from the Articles component.
	$actions = Access::getActionsFromFile(JPATH_BASE . '/components/com_flexicontent/access.xml', "/access/section[@name='component']/");
	$rules = array_intersect_key($read(), array_flip(array_column($actions, 'name')));
	$rules['core.manage'] = [6 => 1];
	$rules['core.api'] = [6 => 0];
	$rules[$action] = [];

	if ($case === 'inherited') {
		$save($rules);
		$before = $read();
		$check(!array_key_exists($action, $before), 'Expected Joomla to omit the empty action');
		$check($model->checkInitialPermission(), 'Inherited advanced file properties blocked the post-install check');
		$check($model->updateInitialPermission() && $read() === $before, 'Repair changed inherited permissions');
	} elseif ($case === 'repair') {
		unset($rules['flexicontent.managetags']);
		$rules[$action] = [6 => 0, 7 => 1];
		$save($rules);
		$check(!$model->checkInitialPermission(), 'A missing required action should still trigger repair');
		$rules['flexicontent.retiredtestaction'] = [7 => 1];
		$save($rules);
		$check($model->updateInitialPermission(), 'Could not repair the missing required action');
		$after = $read();
		$check(isset($after['flexicontent.managetags']) && !isset($after['flexicontent.retiredtestaction']), 'Required or obsolete action handled incorrectly');
		$check($after[$action] === $rules[$action] && $after['core.api'] === $rules['core.api']
			&& $after['core.manage'] === $rules['core.manage'], 'Repair changed explicit permissions');
		$check($model->updateInitialPermission() && $read() === $after, 'Repeating repair changed the rules');
	} else {
		$save([]);
		$check($model->updateInitialPermission(), 'Could not create fresh permissions');
		$defaults = $read();
		$check(!isset($defaults[$action]), 'Fresh defaults granted advanced file properties');
		$check(isset($defaults['flexicontent.managetags']), 'Fresh defaults omitted a required action');
	}
} finally {
	$db->transactionRollback();
}
echo "PASS: advanced file properties ($case)\n";
