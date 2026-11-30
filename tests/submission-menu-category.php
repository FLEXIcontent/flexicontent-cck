<?php
/** Run setup then submit against an empty, disposable Joomla installation with FLEXIcontent installed. */
use Joomla\CMS\Application\AdministratorApplication;
use Joomla\CMS\Application\SiteApplication;
use Joomla\CMS\Component\ComponentHelper;
use Joomla\CMS\Factory;
use Joomla\CMS\MVC\Model\BaseDatabaseModel;
use Joomla\CMS\Plugin\PluginHelper;
use Joomla\CMS\Session\Session;
use Joomla\CMS\Table\Table;
use Joomla\CMS\User\User;
use Joomla\CMS\User\UserFactoryInterface;
use Joomla\Database\DatabaseInterface;

if (PHP_SAPI !== 'cli' || $argc !== 3 || !in_array($argv[2], ['setup', 'submit'], true)) {
	throw new RuntimeException('Usage: php submission-menu-category.php DISPOSABLE_JOOMLA_ROOT setup|submit');
}
$setup = $argv[2] === 'setup';
define('_JEXEC', 1);
define('JPATH_BASE', realpath($argv[1]) . ($setup ? '/administrator' : ''));
chdir(JPATH_BASE);
$_SERVER += [
	'HTTP_HOST' => 'localhost', 'SERVER_NAME' => 'localhost', 'SERVER_PORT' => 80, 'HTTP_USER_AGENT' => 'Regression test',
	'REQUEST_METHOD' => 'POST', 'REQUEST_URI' => '/index.php', 'REMOTE_ADDR' => '127.0.0.1',
];
require JPATH_BASE . '/includes/defines.php';
require JPATH_BASE . '/includes/framework.php';
$container = Factory::getContainer();
$sessionService = $setup ? 'session.web.administrator' : 'session.web.site';
foreach (['session.web', 'session', 'JSession', Session::class, \Joomla\Session\SessionInterface::class] as $alias) {
	$container->alias($alias, $sessionService);
}
$app = Factory::$application = $container->get($setup ? AdministratorApplication::class : SiteApplication::class);
$app->createExtensionNamespaceMap();
$db = $container->get(DatabaseInterface::class);
$username = $setup ? 'fixtureadmin' : 'listingcontributor';
$userId = (int) $db->setQuery('SELECT id FROM #__users WHERE username = ' . $db->quote($username))->loadResult();
$user = $container->get(UserFactoryInterface::class)->loadUserById($userId);
$app->loadIdentity($user);
$app->loadLanguage();
$app->loadDocument();
define('JPATH_COMPONENT', JPATH_ADMINISTRATOR . '/components/com_flexicontent');
defined('DS') || define('DS', DIRECTORY_SEPARATOR);
$input = $app->getInput();
$input->set('option', 'com_flexicontent');
require JPATH_COMPONENT . '/defineconstants.php';
foreach (['classes/flexicontent.helper.php', 'classes/flexicontent.categories.php', 'classes/flexicontent.fields.php', 'helpers/permission.php', 'helpers/route.php'] as $file) {
	require_once JPATH_SITE . '/components/com_flexicontent/' . $file;
}
Table::addIncludePath(JPATH_COMPONENT . '/tables');
BaseDatabaseModel::addIncludePath(JPATH_COMPONENT . '/models', 'FlexicontentModel');
PluginHelper::importPlugin('system');
PluginHelper::importPlugin('content');
$GLOBALS['globalcats'] = plgSystemFlexisystem::getCategoriesTree();
$app->getSession()->start();
$token = Session::getFormToken();
$input->set($token, 1);
$input->request->set($token, 1);
$input->post->set($token, 1);

$catId = (int) $db->setQuery("SELECT MIN(id) FROM #__categories WHERE extension = 'com_content'")->loadResult();
if ($setup) {
	require_once JPATH_COMPONENT . '/controllers/flexicontent.raw.php';
	$installer = new FlexicontentControllerFlexicontent();
	$db->setQuery("SET SESSION sql_mode='NO_ENGINE_SUBSTITUTION'")->execute();
	if (!(int) $db->setQuery('SELECT COUNT(*) FROM #__flexicontent_fields')->loadResult()) $installer->createDefaultFields();
	if (!(int) $db->setQuery('SELECT COUNT(*) FROM #__flexicontent_types')->loadResult()) $installer->createDefaultType();
	$installer->publishPlugins();

	$menu = Table::getInstance('Menu', 'JTable');
	$menu->load((int) $db->setQuery("SELECT id FROM #__menu WHERE home = 1 AND client_id = 0")->loadResult());
	$menu->id = $menu->home = 0;
	$menu->title = 'Add listing';
	$menu->alias = 'test-add-listing';
	$menu->link = 'index.php?option=com_flexicontent&view=item&layout=form&typeid=1';
	$menu->component_id = ComponentHelper::getComponent('com_flexicontent')->id;
	$menu->params = json_encode(['allowunauthorize' => 1, 'overridecatperms' => 1, 'maincat_show' => 1, 'maincatid' => $catId, 'cid' => [$catId], 'postcats' => 1]);
	$menu->setLocation(1, 'last-child');
	if (!$menu->check() || !$menu->store()) throw new RuntimeException('Could not create submit menu');

	$contributor = new User();
	$password = bin2hex(random_bytes(16));
	$account = ['name' => 'Listing Contributor', 'username' => 'listingcontributor', 'email' => 'listing@example.invalid', 'password' => $password, 'password2' => $password, 'groups' => [2]];
	if (!$contributor->bind($account) || !$contributor->save()) throw new RuntimeException('Could not create contributor');
	return;
}

require_once JPATH_SITE . '/components/com_flexicontent/models/item.php';
require_once JPATH_COMPONENT . '/views/item/view.html.php';
require_once JPATH_COMPONENT . '/controllers/items.php';
$menuId = (int) $db->setQuery("SELECT id FROM #__menu WHERE alias='test-add-listing'")->loadResult();
$input->set('Itemid', $menuId);
$input->set('task', 'save');
$input->set('typeid', 1);
$input->set('view', 'item');
$app->getMenu()->setActive($menuId);
$model = new FlexicontentModelItem();
if ($user->authorise('core.create', 'com_content.category.' . $catId) || $model->getComponentTypeParams(1)->get('catid_default')) {
	throw new RuntimeException('This test requires a contributor without category create rights and a type without a default category');
}
$view = (new ReflectionClass(FlexicontentViewItem::class))->newInstanceWithoutConstructor();
$item = (object) ['id' => 0, 'type_id' => 1];
$permissions = ['multicat' => false];
if (!preg_match('/value="([a-f0-9]{32})"/', $view->_createSubmitConf($item, $permissions), $match)) {
	throw new RuntimeException('The submission form did not issue menu settings');
}
$input->post->set('jform', [
	'id' => 0, 'title' => 'Menu category regression', 'type_id' => 1, 'language' => '*', 'vstate' => 1,
	'text' => 'Submitted by the listing owner', 'submit_conf' => $match[1],
]);
$controller = new FlexicontentControllerItems(['base_path' => JPATH_COMPONENT]);
$controller->execute('save');
$rows = $db->setQuery("SELECT catid, created_by FROM #__content WHERE title='Menu category regression'")->loadObjectList();
if (count($rows) !== 1 || (int) $rows[0]->catid !== $catId || (int) $rows[0]->created_by !== $userId) {
	throw new RuntimeException('Expected one saved listing in the fixed category. ' . json_encode($app->getMessageQueue()));
}
echo "Contributor listing saved in the fixed menu category\n";
