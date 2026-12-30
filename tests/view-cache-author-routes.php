<?php
/**
 * The view cache id is built from a fixed list of request variables, a link with tracking names may display the stored
 * copy of its page but never stores one, the author layout names an author only when the
 * visitor is listed an item of that author, and the author segment of a SEF URL does not confirm login names.
 * Runs the real methods (controller display(), category model getAuthorName(), the two record lookups of the router)
 * with doubles; no Joomla, no database.
 */
namespace Joomla\CMS\User {
    class UserHelper { public static function getShortHashedUserAgent() { return 'test-agent'; } }
}
namespace Joomla\CMS {
    class Factory {
        public static $app, $services = array();
        public static function getApplication() { return self::$app; }
        public static function getContainer() { return new class { public function get($service) { return Factory::$services[$service]; } }; }
    }
}
namespace Joomla\Registry {
    class Registry {
        private $data;
        public function __construct($data = array()) { $this->data = (array) $data; }
        public function get($name, $default = null) { return isset($this->data[$name]) ? $this->data[$name] : $default; }
    }
}
namespace Joomla\CMS\Component {
    class ComponentHelper {
        public static $params = array();
        public static function getParams($component) { return new \Joomla\Registry\Registry(self::$params); }
    }
}
namespace Joomla\CMS\Document {
    interface DocumentAwareInterface {}
}
namespace Joomla\CMS\Cache {
    // makeId() as Joomla: the values of the registered names and of the platform names
    class Cache {
        public static function makeId() {
            $app = \Joomla\CMS\Factory::$app;
            $values = array();
            foreach ((array) $app->registeredurlparams + array('format' => 'CMD', 'option' => 'CMD', 'view' => 'CMD', 'layout' => 'CMD', 'tpl' => 'CMD', 'id' => 'STRING') as $name => $filter) $values[$name] = $app->input->get($name, null, $filter);
            ksort($values);
            return md5(serialize($values));
        }
        public static function getWorkarounds($data) { return $data['body']; }
    }
}
namespace Joomla\CMS\Log {
    class Log {
        const WARNING = 16;
        public static $entries = array();
        public static function add($entry, $priority = 64, $category = '') { self::$entries[] = array($entry, $priority, $category); }
    }
}
namespace Joomla\CMS\Language {
    class Text {
        public static function _($key) { return $key; }
        public static function sprintf($key, ...$args) { return $key . ':' . implode(',', $args); }
    }
}
namespace {
    error_reporting(E_ALL);
    set_error_handler(static function ($severity, $message, $file, $line) { throw new \ErrorException($message, 0, $severity, $file, $line); });
    define('_JEXEC', 1);
    define('JPATH_SITE', dirname(__DIR__));

    $checks = 0;
    $failures = array();
    $check = function ($condition, $message) use (&$checks, &$failures) {
        $checks++;
        if (!$condition) $failures[] = $message;
    };
    function methodSource($source, $name) {
        $start = strpos($source, 'function ' . $name . '(');
        if ($start === false) throw new \RuntimeException('Method not found: ' . $name);
        $method = ''; $depth = 0; $opened = false;
        foreach (token_get_all('<?php ' . substr($source, $start)) as $token) {
            if (is_array($token) && $token[0] === T_OPEN_TAG) continue;
            $method .= is_array($token) ? $token[1] : $token;
            if ($token === '{') { ++$depth; $opened = true; }
            if ($token === '}' && --$depth === 0 && $opened) break;
        }
        return $method;
    }
    function source($path) { return str_replace("\r\n", "\n", file_get_contents(JPATH_SITE . '/' . $path)); }

    final class InputDouble {
        public $data;
        public function __construct(array $data) { $this->data = $data; }
        public function get($name, $default = null, $filter = 'cmd') {
            if (!isset($this->data[$name])) return $default;
            return strtolower((string) $filter) === 'int' ? (int) $this->data[$name] : $this->data[$name];
        }
        public function set($name, $value) { $this->data[$name] = $value; }
        public function getArray() { return $this->data; }
    }
    // This fixture exercises ordinary category listings with no landing item selected.
    final class FlexicontentCategoryLanding { public static function itemId($id) { return 0; } }
    final class AppDouble {
        public $user_id = 0, $menu = null, $session = array(), $input, $caching = 1, $document_type = 'html', $registeredurlparams = null;
        public function get($name, $default = null) { return $name === 'caching' ? $this->caching : $default; }
        public function getDocument() { $type = $this->document_type; return new class($type) { private $t; public function __construct($t) { $this->t = $t; } public function getType() { return $this->t; } }; }
        public function getIdentity() { $id = $this->user_id; return new class($id) { public $id; public function __construct($id) { $this->id = $id; } public function getAuthorisedViewLevels() { return array(1); } public function get($name) { return $this->$name; } }; }
        public function getMenu() { $menu = $this->menu; return new class($menu) { private $m; public function __construct($m) { $this->m = $m; } public function getActive() { return $this->m; } }; }
        public function getSession() { $data = $this->session; return new class($data) { private $d; public function __construct($d) { $this->d = $d; }
            public function has($name, $ns = 'default') { return isset($this->d[$name]); } public function get($name, $default = null, $ns = 'default') { return isset($this->d[$name]) ? $this->d[$name] : $default; } }; }
        public function getLanguage() { return new class { public function load() { return true; } public function getTag() { return 'en-GB'; } }; }
    }
    final class flexicontent_html { public static $mobile = false; public static function getMobileDetector() { $m = self::$mobile; return new class($m) { private $m; public function __construct($m) { $this->m = $m; } public function isMobile() { return $this->m; } public function isTablet() { return false; } }; } }


    /**
     * 1. View cache id
     */

    // What the parent controller and Joomla's Cache::makeId() do with the registered names
    final class ViewDouble implements \Joomla\CMS\Document\DocumentAwareInterface {
        // $error: the page can not be displayed any more (e.g. the item has expired). $own_links: the page prints links with its own address, as the print link and the page numbers do
        public static $error = 0, $own_links = false;
        public $displayed = 0, $steps = array();
        public function setDocument($document) { $this->steps[] = 'document'; }
        public function display() {
            $this->displayed++; $this->steps[] = 'display';
            if (self::$error) throw new \RuntimeException('Item not found', self::$error);
            echo 'CREATED PAGE' . (self::$own_links ? ' <a href="?' . http_build_query(array_diff_key($_GET, array('option' => 1, 'view' => 1, 'cid' => 1, 'Itemid' => 1)) + array('start' => '20')) . '">2</a>' : '');
        }
    }
    // Joomla's view cache controller: a protected id method, and the storage behind the public property "cache"
    final class ViewCacheDouble {
        public $cache;
        public function __construct($store) { $this->cache = $store; }
        protected function _makeId($view, $method) { return md5(serialize(array(\Joomla\CMS\Cache\Cache::makeId(), get_class($view), $method))); }
    }
    // The same after a Joomla release that has renamed the id method
    final class ViewCacheRenamedDouble {
        public $cache;
        public function __construct($store) { $this->cache = $store; }
        protected function makeViewId($view, $method) { return ''; }
    }
    final class CacheStoreDouble {
        public $entries = array(), $reads = array(), $other_calls = array(), $group = null, $type = null, $fails = false, $renamed = false;
        public function get($id) { if ($this->fails) throw new \RuntimeException('Cache storage is not available'); $this->reads[] = $id; return isset($this->entries[$id]) ? $this->entries[$id] : false; }
        public function __call($name, $arguments) { $this->other_calls[] = $name; return false; }
        public function createCacheController($type, $options) { $this->type = $type; $this->group = $options['defaultgroup']; return $this->renamed ? new ViewCacheRenamedDouble($this) : new ViewCacheDouble($this); }
    }
    class ControllerBaseDouble {
        public $input, $cachable, $names, $id, $edited = false, $output, $store, $app, $view, $error = 0, $log = array(), $default_view = 'flexicontent', $basePath = '';
        public function getView($name = '', $type = '', $prefix = '', $config = array()) { return $this->view ?: ($this->view = new ViewDouble); }
        protected function prepareViewModel($view) { $view->steps[] = 'model'; }
        public function display($cachable = false, $urlparams = array()) {
            $this->cachable = $cachable;
            $this->names = array_keys($urlparams);
            $values = array();
            foreach ($urlparams + array('format' => 'CMD', 'option' => 'CMD', 'view' => 'CMD', 'layout' => 'CMD', 'tpl' => 'CMD', 'id' => 'STRING') as $name => $filter) $values[$name] = $this->input->get($name, null, $filter);
            ksort($values);
            $this->id = md5(serialize($values));
        }
        public function edit() { $this->edited = true; }
    }
    $controller = source('site/controller.php');
    eval('final class DisplayFixture extends ControllerBaseDouble { ' . methodSource($controller, 'display')
        . ' private static ' . methodSource($controller, 'isTrackingVar') . ' private ' . methodSource($controller, '_displayWithoutStoring') . ' }');

    /**
     * One request: $get and $post are the request, $routed are variables that URL routing added, $cookies are cookies.
     * $cookies_in_request puts the cookies into the request variables too, as PHP does with a request_order that has "C"
     */
    $request = function (array $get, array $post = array(), array $routed = array(), array $options = array()) {
        $options += array('user' => 0, 'menu' => null, 'session' => array(), 'cookies' => array(), 'cookies_in_request' => false, 'mobile' => false,
            'params' => array(), 'caching' => 1, 'document_type' => 'html', 'entries' => array(), 'registered' => null, 'cache_fails' => false, 'cache_renamed' => false, 'view_error' => 0, 'own_links' => false);
        $_GET = $get; $_POST = $post; $_COOKIE = $options['cookies'];
        $app = \Joomla\CMS\Factory::$app = new AppDouble;
        $app->user_id = $options['user']; $app->menu = $options['menu']; $app->session = $options['session'];
        $app->caching = $options['caching']; $app->document_type = $options['document_type']; $app->registeredurlparams = $options['registered'];
        \Joomla\CMS\Factory::$services['Joomla\CMS\Cache\CacheControllerFactoryInterface'] = $store = new CacheStoreDouble;
        $store->entries = $options['entries']; $store->fails = $options['cache_fails']; $store->renamed = $options['cache_renamed'];
        ViewDouble::$error = $options['view_error']; ViewDouble::$own_links = $options['own_links'];
        \Joomla\CMS\Log\Log::$entries = array();
        flexicontent_html::$mobile = $options['mobile'];
        \Joomla\CMS\Component\ComponentHelper::$params = array('use_mobile_layouts' => 1) + $options['params'];
        $fixture = new DisplayFixture;
        $fixture->input = $app->input = new InputDouble($get + $post + $routed + ($options['cookies_in_request'] ? $options['cookies'] : array()));
        ob_start();
        try { $fixture->display(); }
        catch (\RuntimeException $e) { if (!$options['view_error']) throw $e; $fixture->error = $e->getCode(); }
        finally { $fixture->output = ob_get_clean(); }
        $fixture->store = $store; $fixture->app = $app; $fixture->log = \Joomla\CMS\Log\Log::$entries;
        return $fixture;
    };
    $category = array('option' => 'com_flexicontent', 'view' => 'category', 'cid' => '5', 'Itemid' => '101');

    $plain = $request($category);
    // The component dispatcher sets both keys even on a plain public route.
    $dispatched = $request($category, array(), array('controller' => '', 'task' => ''));
    $check($dispatched->cachable === true, 'cache: an ordinary dispatched category page is cached');
    $check($plain->cachable === true, 'cache: an ordinary category page is cached');
    $check($request($category + array('limitstart' => '20'))->cachable === true && $request($category + array('limitstart' => '20'))->id !== $plain->id, 'cache: another page of the list has its own cache entry');
    $check($request(array('option' => 'com_flexicontent', 'view' => 'item', 'cid' => '5', 'id' => '31', 'Itemid' => '101'))->cachable === true, 'cache: an ordinary item page is cached');
    $check($request(array('option' => 'com_flexicontent', 'view' => 'tags', 'id' => '7', 'Itemid' => '101'))->cachable === true, 'cache: an ordinary tags page is cached');

    // A name that the views do not read: not cached, and never a part of the cache id
    $unknown = $request($category + array('anything' => '1'));
    $check($unknown->cachable === false, 'cache: a request with an unknown variable is displayed without the cache');
    $check(!in_array('anything', $unknown->names, true) && $unknown->names === $plain->names, 'cache: the unknown name is not registered as a part of the cache id');
    $names = array();
    for ($i = 0; $i < 40; $i++) {
        $made_up = $request($category + array('x' . $i . '_' . md5((string) $i) => (string) $i, 'y' . $i => array('a' => 'b')));
        $check($made_up->cachable === false, 'cache: made-up variable ' . $i . ' is not cached');
        $names[serialize($made_up->names)] = 1;
        $names[$made_up->id] = 1;
    }
    $check(count($names) === 2 && isset($names[$plain->id]), 'cache: made-up names give neither new registered names nor new cache ids');
    $check($request($category, array('posted_name' => '1'))->cachable === false, 'cache: an unknown variable of a form (POST) is not cached either');
    $check($request($category, array(), array('added_by_plugin' => '1'))->cachable === false, 'cache: an unknown variable added during routing is not cached');

    // The variables that the views read keep the page in the cache, each value with its own entry
    $check($request($category, [], [], ['cookies' => ['fcfavs' => '{"item":[5]}']])->cachable === false, 'bypass personalized guest page');
    $check($request($category + ['limit' => '020'])->id === $request($category + ['limit' => '20'])->id, 'fold padded limit');
    $check($request($category + ['cc' => 'unknown'])->cachable === false, 'bypass unknown cc');
    $check($request($category + ['cc' => 'test-agent'])->cachable, 'cache visitor cc');
    $layout_values = array('cc' => 'p', 'layout' => 'author', 'format' => 'html', 'lang' => 'en', 'language' => 'en-GB', 'tmpl' => 'component');
    foreach (array('view', 'cid', 'catid', 'id', 'layout', 'clayout', 'ilayout', 'limit', 'limitstart', 'start', 'letter', 'tagid', 'authorid',
        'lang', 'language', 'Itemid', 'print', 'pop', 'format', 'cids', 'excl_cids', 'rootcat', 'orderby', 'orderby_2nd', 'listall', 'showall', 'tmpl', 'type', 'task', 'cc') as $name) {
        $value = isset($layout_values[$name]) ? $layout_values[$name] : '3';
        $known = $request(array($name => $value) + $category);
        $check($known->cachable === true && in_array($name, $known->names, true), 'cache: a page with the variable "' . $name . '" is cached, the variable is a part of the cache id');
        $other = $request(array($name => $value . '1') + $category);
        $check($other->id !== $known->id, 'cache: another value of "' . $name . '" is another cache entry');
    }

    // SEF and non-SEF requests of the same page share the entry
    $sef = $request(array(), array(), $category);
    $check($sef->cachable === true && $sef->id === $plain->id, 'cache: a SEF URL and its non-SEF URL have the same cache id');
    $check($request(array(), array(), $category + array('lang' => 'en', 'language' => 'en-GB'))->cachable === true, 'cache: the variables of the language filter keep the page cached');

    // The query of the active menu item
    $menu = (object) array('query' => array('option' => 'com_flexicontent', 'view' => 'category', 'layout' => 'author', 'authorid' => '42', 'menu_only_var' => '1'));
    $menu_request = $request(array(), array(), $menu->query + array('Itemid' => '101'), array('menu' => $menu));
    $check($menu_request->cachable === true && in_array('menu_only_var', $menu_request->names, true), 'cache: the variables of the active menu item are known variables');
    $check($request(array(), array(), $menu->query + array('Itemid' => '101'))->cachable === false, 'cache: the same variable without that menu item is an unknown variable');
    $check($request($category, array(), array(), array('menu' => (object) array('query' => null)))->cachable === true, 'cache: a menu item without query is accepted');

    // The rules that existed before
    $check($request($category + array('filter_12' => 'a'))->cachable === false, 'cache: a field filter in the URL is not cached');
    $check($request($category, array('filter_12' => 'a'))->cachable === false, 'cache: a field filter of a form is not cached');
    $check($request($category + array('filter_order' => 'i.title', 'filter_order_Dir' => 'ASC'))->cachable === false, 'cache: as before, a list order in the URL is not cached');
    $ordered = $request($category, array('filter_order' => 'i.title', 'filter_order_Dir' => 'ASC'));
    $check($ordered->cachable === true && $ordered->id !== $plain->id, 'cache: as before, a list order of a form has its own cache entry');
    $check($request($category + array('filter' => 'word'))->cachable === false, 'cache: a text search is not cached');
    $check($request($category + array('q' => 'word'))->cachable === false, 'cache: a text search with the variable q is not cached');
    foreach (array(array('view' => 'search'), array('view' => 'favourites'), array('view' => 'review'), array('view' => 'category', 'layout' => 'favs')) as $vars) {
        $check($request($vars + $category)->cachable === false, 'cache: view is never cached: ' . json_encode($vars));
    }
    $check($request($category, array(), array(), array('session' => array('rendered_uneditable' => array(31 => 1))))->cachable === false, 'cache: a session with an edit grant is never served from the cache');
    $check($request($category, array(), array(), array('session' => array('rendered_uneditable' => array())))->cachable === true, 'cache: an empty list of edit grants does not matter');
    $form = $request(array('layout' => 'form') + $category);
    $check($form->edited === true && $form->cachable === null, 'cache: the item form is not displayed by display()');

    // The identity of the cache entry belongs to the server
    $member = $request($category, array(), array(), array('user' => 31));
    $forged = $request($category + array('__fc_user_id__' => '31'));
    $check($member->cachable === true && $member->id !== $plain->id, 'cache: a member has an own cache entry');
    $check($forged->id === $plain->id && $forged->id !== $member->id && $forged->input->data['__fc_user_id__'] === 0, 'cache: a guest can not select the cache entry of a member');
    $check($forged->cachable === true, 'cache: the variable that display() itself replaces is not an unknown variable');
    $mobile = $request($category, array(), array(), array('mobile' => true));
    $check($mobile->cachable === true && $mobile->id !== $plain->id, 'cache: a mobile device has an own cache entry');
    $check($request($category + array('__fc_client__' => 'Mobile'))->cachable === false, 'cache: a desktop request can not store its page as the mobile page');

    // Cookies are not URL variables (PHP may list them in the request variables)
    $cookies = array('0123456789abcdef' => 'session', 'fc_uid' => 'x');
    $with_cookies = $request($category, array(), array(), array('cookies' => $cookies, 'cookies_in_request' => true));
    $check($with_cookies->cachable === true && $with_cookies->id === $plain->id, 'cache: cookies in the request variables neither stop caching nor change the cache id');
    $check($request($category + array('fc_uid' => 'x'), array(), array(), array('cookies' => $cookies, 'cookies_in_request' => true))->cachable === false, 'cache: a cookie name sent as URL variable is an unknown variable');

    /**
     * Links with tracking names (utm_*, gclid, fbclid, ...)
     */

    $tracking = array('utm_source' => 'news', 'gclid' => 'Cj0KCQiA');
    $on = array('params' => array('cache_tracking_links' => 1));
    // The id of the cache entry that Joomla's display task reads and stores for a request, and an entry for it
    $entry_id = function ($fixture) { return md5(serialize(array($fixture->id, 'ViewDouble', 'display'))); };
    $stored = function ($fixture, $body = 'STORED PAGE') use ($entry_id) { return array($entry_id($fixture) => serialize(array('body' => $body)) . "\n"); };
    // The request went the old road: displayed by the parent without the cache, and the cache was not even read
    $not_cached = function ($fixture) { return $fixture->cachable === false && $fixture->store->reads === array() && $fixture->store->other_calls === array() && $fixture->view === null; };

    // Default (option off): as before
    $off = $request($category + $tracking, array(), array(), array('entries' => $stored($plain)));
    $check($not_cached($off) && $off->names === $plain->names, 'tracking: by default a tracking link is displayed without the cache, as before');
    $check($not_cached($request($category + $tracking, array(), array(), array('params' => array('cache_tracking_links' => 0), 'entries' => $stored($plain)))), 'tracking: the same with the option set to No');
    $config = simplexml_load_file(JPATH_SITE . '/admin/config.xml');
    $fields = $config->xpath('//field[@name="cache_tracking_links"]');
    $check(count($fields) === 1 && (string) $fields[0]['default'] === '0' && strpos($controller, "->get('cache_tracking_links', 0)") !== false, 'tracking: the option exists once and its default is No, in the form and in the code');
    $language = source('admin/language/en-GB/en-GB.com_flexicontent.ini');
    $check(count($fields) === 1 && strpos($language, "\n" . $fields[0]['label'] . '="') !== false && strpos($language, "\n" . $fields[0]['description'] . '="') !== false, 'tracking: the option has its language strings');
    $description = preg_match('/^FLEXI_CACHE_TRACKING_LINKS_DESC="(.*)"\s*$/m', $language, $m) ? $m[1] : '';
    $check(strpos($description, 'The stored copy can be out of date, exactly as for the link without these variables') !== false, 'tracking: the description says that the stored copy can be out of date');
    $check(strpos($description, '(print link, page numbers) are the links of the stored copy') !== false, 'tracking: the description names the links of the page that lose the variables');
    $before = $config->xpath('//field[@name="cache_tracking_links"]/preceding-sibling::field[1]');
    $note = preg_match('/^FLEXI_CACHE_TRACKING_LINKS_INFO="(.*)"\s*$/m', $language, $m) ? $m[1] : '';
    $check(count($before) === 1 && (string) $before[0]['type'] === 'separator' && (string) $before[0]['default'] === 'FLEXI_CACHE_TRACKING_LINKS_INFO' && strpos($note, "Joomla 'view' caching") !== false,
        'tracking: a note of its own stands between the data cache options and this option, it names the view cache of Joomla');

    // Option on, a stored copy of the page exists: it is displayed, nothing is created and nothing is stored
    $hit = $request($category + $tracking, array(), array(), $on + array('entries' => $stored($plain)));
    $check($hit->output === 'STORED PAGE' && $hit->view->displayed === 0, 'tracking: a tracking link displays the stored copy of the page');
    $check($hit->store->reads === array($entry_id($plain)), 'tracking: the copy is read once, with the cache id of the same link without the tracking names');
    $check($hit->cachable === null && $hit->store->other_calls === array(), 'tracking: a tracking link is never handed to the cache for storing, and nothing is stored or locked');
    $check($hit->store->type === 'view' && $hit->store->group === 'com_flexicontent', 'tracking: the copy is read from the view cache of the component');
    $check($hit->view->steps === array('model', 'document'), 'tracking: on a hit the view gets its model and the document, as in the display task');
    $check(isset($hit->app->registeredurlparams->Itemid, $hit->app->registeredurlparams->__fc_user_id__) && !isset($hit->app->registeredurlparams->utm_source) && !isset($hit->app->registeredurlparams->gclid),
        'tracking: on a hit the names of the cache id are registered, the tracking names are not');

    // Option on, no stored copy: created as before, and not stored
    $miss = $request($category + $tracking, array(), array(), $on);
    $check($miss->output === 'CREATED PAGE' && $miss->view->displayed === 1 && $miss->view->steps === array('model', 'document', 'display'), 'tracking: without a stored copy the page is created, once');
    $check($miss->cachable === null && $miss->store->other_calls === array() && $miss->store->reads === array($entry_id($plain)), 'tracking: the page that a tracking link creates is not stored');
    $check($miss->app->registeredurlparams === null, 'tracking: without a stored copy no names stay registered, as in a request without the cache');
    $plugin_names = (object) array('plugin_var' => 'STRING');
    $miss = $request($category + $tracking, array(), array(), $on + array('registered' => $plugin_names));
    $check($miss->app->registeredurlparams === $plugin_names && array_keys((array) $plugin_names) === array('plugin_var'), 'tracking: names that a plugin registered are left as they were');
    $again = $request($category + $tracking, array(), array(), $on);
    $check($again->output === 'CREATED PAGE' && $again->store->entries === array(), 'tracking: the same tracking link asked again is created again');
    $failing = $request($category + $tracking, array(), array(), $on + array('cache_fails' => true));
    $check($failing->output === 'CREATED PAGE' && $failing->view->displayed === 1 && $failing->app->registeredurlparams === null, 'tracking: a cache that can not be read is a miss');
    $check(count($failing->log) === 1 && strpos($failing->log[0][0], 'Cache storage is not available') !== false && $failing->log[0][1] === \Joomla\CMS\Log\Log::WARNING && $failing->log[0][2] === 'com_flexicontent',
        'tracking: a cache that can not be read writes one warning to the log of the component');
    $renamed = $request($category + $tracking, array(), array(), $on + array('cache_renamed' => true, 'entries' => $stored($plain)));
    $check($renamed->output === 'CREATED PAGE' && $renamed->view->displayed === 1 && $renamed->store->reads === array() && $renamed->store->other_calls === array() && $renamed->app->registeredurlparams === null,
        'tracking: if Joomla no longer has its id method the page is created and not stored');
    $check(count($renamed->log) === 1 && strpos($renamed->log[0][0], '_makeId') !== false && $renamed->log[0][1] === \Joomla\CMS\Log\Log::WARNING, 'tracking: and the log says so, the option does not stop working without a sign');
    $check($hit->log === array() && $miss->log === array() && $again->log === array() && $off->log === array(), 'tracking: a hit, a miss and a request with the option off write nothing to the log');

    // The stored copy is displayed as it was stored, the same copy that the link without the tracking names displays
    $gone = array('view_error' => 404);
    $stale = $request($category + $tracking, array(), array(), $on + $gone + array('entries' => $stored($plain)));
    $check($stale->output === 'STORED PAGE' && $stale->error === 0 && $stale->view->displayed === 0 && $stale->store->reads === array($entry_id($plain)),
        'tracking: a page that can not be displayed any more (e.g. an expired item) is still displayed from its stored copy, as for the link without tracking names');
    $fresh = $request($category + $tracking, array(), array(), $on + $gone);
    $check($fresh->error === 404 && $fresh->output === '' && $fresh->view->displayed === 1 && $fresh->store->other_calls === array() && $fresh->log === array(),
        'tracking: without a stored copy the error of the page reaches the visitor, it is not taken for a cache failure and nothing is stored');
    $check($not_cached($request($category + $tracking + array('anything' => '1'), array(), array(), $on + $gone + array('entries' => $stored($plain)))),
        'tracking: next to an unknown variable the stored copy is not used, the page shows its present state');
    $check($not_cached($request($category + $tracking, array(), array(), $gone + array('entries' => $stored($plain)))), 'tracking: with the option off the stored copy is not used either');
    $links = array('own_links' => true);
    $plain_copy = 'CREATED PAGE <a href="?start=20">2</a>';
    $own_miss = $request($category + $tracking, array(), array(), $on + $links);
    $check($own_miss->output === 'CREATED PAGE <a href="?utm_source=news&gclid=Cj0KCQiA&start=20">2</a>' && $own_miss->store->other_calls === array() && $own_miss->cachable === null,
        'tracking: the page that a tracking link creates has the tracking values in its own links (print link, page numbers), and is not stored');
    $own_hit = $request($category + $tracking, array(), array(), $on + $links + array('entries' => $stored($plain, $plain_copy)));
    $check($own_hit->output === $plain_copy && strpos($own_hit->output, 'utm_source') === false && strpos($own_hit->output, 'gclid') === false,
        'tracking: the stored copy is displayed byte for byte, its own links are the ones of the link without tracking names');

    // Other values and other tracking names read the same copy, every other page its own
    foreach (array('utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id', 'gclid', 'gclsrc', 'dclid', 'gbraid', 'wbraid', 'gad_source', 'gad_campaignid',
        'srsltid', 'fbclid', 'msclkid', 'li_fat_id', 'ttclid', 'twclid', 'yclid', 'mc_cid', 'mc_eid') as $name) {
        $other = $request($category + array($name => 'v' . $name), array(), array(), $on + array('entries' => $stored($plain)));
        $check($other->output === 'STORED PAGE' && $other->store->reads === array($entry_id($plain)), 'tracking: "' . $name . '" is a tracking name');
    }
    foreach (array('utm', 'UTM_SOURCE', 'Gclid', 'gclidx', 'xgclid', 'ref', 'source', 'fbclid2', 'x_utm_source', 'q') as $name) {
        $check($not_cached($request($category + array($name => 'v'), array(), array(), $on + array('entries' => $stored($plain)))), 'tracking: "' . $name . '" is not a tracking name');
    }
    $page_2 = $request($category + array('limitstart' => '20'));
    $tracked_2 = $request($category + array('limitstart' => '20') + $tracking, array(), array(), $on + array('entries' => $stored($plain) + $stored($page_2, 'STORED PAGE 2')));
    $check($tracked_2->output === 'STORED PAGE 2' && $tracked_2->store->reads === array($entry_id($page_2)), 'tracking: another page of the list reads its own copy');
    $member_tracked = $request($category + $tracking, array(), array(), $on + array('user' => 31, 'entries' => $stored($plain) + $stored($member, 'STORED PAGE OF MEMBER 31')));
    $check($member_tracked->output === 'STORED PAGE OF MEMBER 31' && $member_tracked->store->reads === array($entry_id($member)), 'tracking: a member reads the copy of that member');
    $check($request($category + $tracking, array(), array(), $on + array('user' => 32, 'entries' => $stored($plain) + $stored($member)))->output === 'CREATED PAGE', 'tracking: nobody reads the copy of another member or of a guest');
    $forged = $request($category + $tracking + array('__fc_user_id__' => '31'), array(), array(), $on + array('entries' => $stored($plain) + $stored($member, 'STORED PAGE OF MEMBER 31')));
    $check($forged->output === 'STORED PAGE' && $forged->store->reads === array($entry_id($plain)), 'tracking: a guest with a tracking link can not select the copy of a member');
    $mobile_tracked = $request($category + $tracking, array(), array(), $on + array('mobile' => true, 'entries' => $stored($plain) + $stored($mobile, 'STORED MOBILE PAGE')));
    $check($mobile_tracked->output === 'STORED MOBILE PAGE', 'tracking: a mobile device reads the mobile copy');

    // Everything that stops caching still stops it, with the option on
    $entries = $on + array('entries' => $stored($plain));
    $check($not_cached($request($category + $tracking + array('anything' => '1'), array(), array(), $entries)), 'tracking: a tracking name next to an unknown variable is displayed without the cache');
    $check($not_cached($request($category + array('anything' => '1') + $tracking, array(), array(), $entries)), 'tracking: the same with the unknown variable first');
    $check($not_cached($request($category, array('gclid' => 'x'), array(), $entries)), 'tracking: a tracking name of a form (POST) is an unknown variable');
    $check($not_cached($request($category + array('gclid' => 'x'), array('gclid' => 'x'), array(), $entries)), 'tracking: a tracking name in the URL and in a form is an unknown variable');
    $check($not_cached($request($category, array(), array('utm_source' => 'x'), $entries)), 'tracking: a tracking name added during routing is an unknown variable');
    $check($not_cached($request($category + $tracking + array('filter_12' => 'a'), array(), array(), $entries)), 'tracking: a field filter is not read from the cache');
    $check($not_cached($request($category + $tracking + array('filter' => 'word'), array(), array(), $entries)), 'tracking: a text search is not read from the cache');
    $check($not_cached($request($category + $tracking + array('cc' => 'unknown'), array(), array(), $entries)), 'tracking: an unknown cc is not read from the cache');
    $check($not_cached($request($category + $tracking, array(), array(), $entries + array('cookies' => array('fcfavs' => '{"item":[5]}')))), 'tracking: a guest with favourites is not served from the cache');
    $check($not_cached($request($category + $tracking, array(), array(), $entries + array('session' => array('rendered_uneditable' => array(31 => 1))))), 'tracking: a session with an edit grant is not served from the cache');
    foreach (array(array('view' => 'search'), array('view' => 'favourites'), array('view' => 'review'), array('view' => 'category', 'layout' => 'favs')) as $vars) {
        $check($not_cached($request($vars + $category + $tracking, array(), array(), $entries)), 'tracking: view is never read from the cache: ' . json_encode($vars));
    }
    $check($not_cached($request($category + $tracking, array(), array(), $entries + array('caching' => 0))), 'tracking: with Joomla caching off the request goes the old road');
    $check($not_cached($request($category + $tracking, array(), array(), $entries + array('document_type' => 'feed'))), 'tracking: a feed goes the old road');
    $check($request($category, array(), array(), $entries)->cachable === true && $request($category, array(), array(), $entries)->store->reads === array(), 'tracking: a link without tracking names is cached by the parent as before, with the option on');
    $check(strpos(methodSource($controller, 'display'), 'if ($cachable && !$landingCategory && $this->_displayWithoutStoring($safeurlparams))') !== false, 'tracking: a category landing page is not read from the cache');

    $display = methodSource($controller, 'display');
    $check(strpos($display, 'foreach($_GET as $_varname => $_ignore)') === false && strpos($display, "\$safeurlparams[\$_varname] = 'STRING';\n\t\t\t}\n\t\t}\n\n\n\t\t// If component") === false,
        'cache: the names of the request are no longer registered as they come');


    /**
     * 2. Author layout: who is named in the heading
     */

    $model = source('site/models/category.php');
    eval('final class AuthorFixture { public $_layout = "author", $_authorid = 0, $_db, $total = 0; public function getTotal() { return $this->total; } public ' . methodSource($model, 'getAuthorName') . ' }');

    final class ListDbDouble {
        public $log = array(), $result = null, $field_visible = true;
        private $field_query;
        public function setQuery($sql, $offset = 0, $limit = 0) { $this->field_query = strpos($sql, '#__flexicontent_fields') !== false; if (!$this->field_query) $this->log[] = array((string) $sql, $offset, $limit); return $this; }
        public function loadResult() { return $this->field_query ? $this->field_visible : $this->result; }
    }
    final class UserFactoryDouble {
        public $loaded = array();
        public function loadUserById($id) { $this->loaded[] = $id; $names = array(42 => 'Ann Author', 43 => 'Sam Staff'); return (object) array('id' => isset($names[$id]) ? $id : 0, 'name' => isset($names[$id]) ? $names[$id] : null); }
    }
    $author_name = function ($authorid, $visitor, $total, $list_without_filters = null, $layout = 'author', $field_visible = true) use (&$users, &$list_db) {
        global $fc_catview;
        $fc_catview = array('join_clauses' => ' JOIN #__categories AS c ON c.id = i.catid', 'where_conf_only' => ' WHERE 1 AND i.created_by = \'' . (int) $authorid . '\' AND i.state IN (1, -5)');
        \Joomla\CMS\Factory::$app = new AppDouble;
        \Joomla\CMS\Factory::$app->user_id = $visitor;
        \Joomla\CMS\Factory::$services['Joomla\CMS\User\UserFactoryInterface'] = $users = new UserFactoryDouble;
        $fixture = new AuthorFixture;
        $fixture->_layout = $layout; $fixture->_authorid = $authorid; $fixture->total = $total;
        $fixture->_db = $list_db = new ListDbDouble;
        $list_db->result = $list_without_filters;
        $list_db->field_visible = $field_visible;
        return $fixture->getAuthorName();
    };
    $check($author_name(42, 0, 3, null, 'author', false) === '' && !$users->loaded, 'a hidden author field suppresses the heading and the user lookup');
    $check($author_name(42, 0, 3) === 'Ann Author' && $list_db->log === array(), 'author: an author with listed items is named');
    $check($author_name(43, 0, 0) === '' && $users->loaded === array(), 'author: a user without an item in the list of the visitor is not named, the name is not even loaded');
    $check($list_db->log === array(array('SELECT 1 FROM #__flexicontent_items_tmp AS i  JOIN #__categories AS c ON c.id = i.catid WHERE 1 AND i.created_by = \'43\' AND i.state IN (1, -5)', 0, 1)),
        'author: an empty list is checked again without the filters of the request');
    $check($author_name(999, 0, 0) === '' && $author_name(999, 0, 0) === $author_name(43, 0, 0), 'author: a user id that does not exist looks like a user without items');
    $check($author_name(42, 0, 0, 1) === 'Ann Author', 'author: filters of the request that empty the list do not remove the name of a real author');
    $check($author_name(43, 43, 0) === 'Sam Staff' && $list_db->log === array(), 'author: the own page names its user');
    $check($author_name(43, 31, 0) === '', 'author: another member learns no more than a guest');
    $check($author_name(42, 0, null) === '' && $author_name(42, 0, '0') === '', 'author: no total, no name');
    $check($author_name(0, 0, 5) === '' && $author_name(-4, 0, 5) === '' && $author_name(42, 0, 5, null, 'tags') === '', 'author: only the author layout with an author id names a user');
    $fc_catview = array();
    \Joomla\CMS\Factory::$app = new AppDouble;
    \Joomla\CMS\Factory::$services['Joomla\CMS\User\UserFactoryInterface'] = $users = new UserFactoryDouble;
    $fixture = new AuthorFixture; $fixture->_authorid = 43; $fixture->_db = new ListDbDouble; $fixture->_db->result = 1;
    $check($fixture->getAuthorName() === '' && $fixture->_db->log === array(), 'author: without the clauses of the list there is no second look and no name');

    $view = source('site/views/category/view.html.php');
    $check(strpos($view, "loadUserById((int) \$authorid)") === false, 'author: the view no longer loads the name of the requested user id');
    $check(strpos($view, "(\$author_name = \$model->getAuthorName()) !== '' ? Text::sprintf('FLEXI_ITEMS_OF_USER', \$author_name) : Text::_('FLEXI_AUTHOR')") !== false, 'author: the heading uses the name that the model gives');
    $check(strpos(source('site/language/en-GB/en-GB.com_flexicontent.ini'), "\nFLEXI_AUTHOR=\"") !== false, 'author: the heading without name has a language string');


    /**
     * 3. Author segment of a SEF URL
     */

    final class QueryDouble {
        private $select = array(), $from = '', $join = '', $where = array();
        public function select($columns) { $this->select[] = $columns; return $this; }
        public function from($table) { $this->from = $table; return $this; }
        public function join($type, $condition) { $this->join .= ' ' . $type . ' JOIN ' . $condition; return $this; }
        public function where($condition) { $this->where[] = $condition; return $this; }
        public function __toString() { return 'SELECT ' . implode(',', $this->select) . ' FROM ' . $this->from . $this->join . ' WHERE ' . implode(' AND ', $this->where); }
    }
    // Answers the queries of the two router methods from arrays, the way the database would
    final class RouterDbDouble {
        public $log = array();
        public $users = array(42 => 'Editor', 43 => 'ghost', 44 => 'drafter');
        public $content = array(array('id' => 5, 'alias' => 'my-item', 'created_by' => 42, 'state' => 1), array('id' => 6, 'alias' => 'a-draft', 'created_by' => 44, 'state' => 0));
        private $sql;
        public function getQuery($new = false) { return new QueryDouble; }
        public function quoteName($name) { return '`' . $name . '`'; }
        public function quote($value) { return "'" . addslashes((string) $value) . "'"; }
        public function setQuery($sql) { $this->sql = (string) $sql; $this->log[] = $this->sql; return $this; }
        public function loadResult() {
            if (preg_match('/^SELECT `(alias|username)` FROM `(#__content|#__users)` WHERE `id` = (\d+)$/', $this->sql, $m)) {
                if ($m[2] === '#__users') return isset($this->users[$m[3]]) ? $this->users[$m[3]] : null;
                foreach ($this->content as $row) if ($row['id'] == $m[3]) return $row['alias'];
                return null;
            }
            throw new \RuntimeException('Unexpected query: ' . $this->sql);
        }
        public function loadObjectList() {
            if (preg_match("/^SELECT i\.id FROM `#__users` AS i WHERE i\.`username` = '([^']*)'(.*)$/", $this->sql, $m)) {
                $published_only = $m[2] === ' AND EXISTS (SELECT 1 FROM `#__content` AS a WHERE a.created_by = i.id AND a.state IN (1, -5))';
                if ($m[2] !== '' && !$published_only) throw new \RuntimeException('Unexpected query: ' . $this->sql);
                $rows = array();
                foreach ($this->users as $id => $username) {
                    if (strcasecmp($username, $m[1]) !== 0) continue;
                    $published = false;
                    foreach ($this->content as $row) if ($row['created_by'] == $id && in_array($row['state'], array(1, -5))) $published = true;
                    if (!$published_only || $published) $rows[] = (object) array('id' => $id);
                }
                return $rows;
            }
            if (preg_match("/^SELECT i\.id,i\.language FROM `#__content` AS i WHERE i\.`alias` = '([^']*)' AND \(i\.language = 'en-GB' OR i\.language = '\*'\)$/", $this->sql, $m)) {
                $rows = array();
                foreach ($this->content as $row) if ($row['alias'] === $m[1]) $rows[] = (object) array('id' => $row['id'], 'language' => '*');
                return $rows;
            }
            throw new \RuntimeException('Unexpected query: ' . $this->sql);
        }
    }
    $router = source('site/router.php');
    eval('use Joomla\CMS\Component\ComponentHelper; use Joomla\CMS\Factory; use Joomla\CMS\Language\Text;
        final class RouterFixture { public ' . methodSource($router, '_fc_route_addRecordIdPrefix') . ' public ' . methodSource($router, '_fc_route_getRecordIdByAlias') . ' }');

    \Joomla\CMS\Factory::$app = new AppDouble;
    $segment = function ($value, $table, array $params = array(), $alias_col = 'alias') use (&$route_db) {
        \Joomla\CMS\Factory::$services['Joomla\Database\DatabaseInterface'] = $route_db = new RouterDbDouble;
        \Joomla\CMS\Component\ComponentHelper::$params = $params;
        $tbl = null; $parent_id = null;
        try {
            return (new RouterFixture)->_fc_route_addRecordIdPrefix(array('authored', $value), 1, $table, $tbl, $parent_id, null, $alias_col);
        } catch (\Exception $e) {
            return 'error ' . $e->getCode();
        }
    };

    // Default configuration: the id selects the author, the name behind it is not compared
    foreach (array('42-editor', '42-Editor', '42-wrong', '42-', '43-ghost', '43-admin', '999-nobody', '42:editor') as $value) {
        $check($segment($value, '#__users', array(), 'username') === $value && $route_db->log === array(), 'route: author segment is accepted without a look at the login name: ' . $value);
    }
    $check($segment('42-wrong', '#__users', array('add_item_sef_segment' => 0), 'username') === '42-wrong' && $route_db->log === array(), 'route: the same without the item segment option');
    $check($segment('5-my-item', '#__content') === '5-my-item' && count($route_db->log) === 1, 'route: the alias of an item is still compared');
    $check($segment('5-wrong', '#__content') === 'error 404', 'route: a wrong item alias is still a 404');

    // Item segment option 2: the lookup of the name can not be told apart either
    $loose = array('add_item_sef_segment' => 2);
    $check($segment('42-editor', '#__users', $loose, 'username') === '42-editor' && $segment('42-wrong', '#__users', $loose, 'username') === '42-wrong'
        && $segment('43-ghost', '#__users', $loose, 'username') === '43-ghost', 'route: with option 2 every author segment is returned as it came');

    // URLs without ids: a login name becomes an id only for an author of published content
    $no_ids = array('sef_ids' => 1);
    $check($segment('editor', '#__users', $no_ids, 'username') === '42-editor', 'route: without ids, the login name of an author with published content is resolved');
    $check(strpos($route_db->log[0], ' AND EXISTS (SELECT 1 FROM `#__content` AS a WHERE a.created_by = i.id AND a.state IN (1, -5))') !== false, 'route: the lookup of a login name asks for published content');
    $check($segment('ghost', '#__users', $no_ids, 'username') === 'ghost', 'route: the login name of an account without content is not resolved');
    $check($segment('drafter', '#__users', $no_ids, 'username') === 'drafter', 'route: the login name of an account with unpublished content only is not resolved');
    $check($segment('nobody', '#__users', $no_ids, 'username') === 'nobody', 'route: a name that is not a login name gives the same answer');
    $check($segment('42-editor', '#__users', $no_ids, 'username') === '42-editor' && $segment('42-wrong', '#__users', $no_ids, 'username') === '42-wrong', 'route: without ids, old URLs with an id are returned as they came');
    $check($segment('my-item', '#__content', $no_ids) === '5-my-item' && strpos(implode(' ', $route_db->log), 'EXISTS') === false, 'route: the lookup of an item alias is unchanged');

    restore_error_handler();
    if ($failures) { fwrite(STDERR, implode("\n", $failures) . "\n" . count($failures) . ' of ' . $checks . " checks failed\n"); exit(1); }
    echo $checks . " checks passed\n";
}
