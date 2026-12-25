<?php
// The contact form and "send this file" work on archived items, whose page can be read; relation lists do not list them.
namespace Joomla\CMS {
    class Factory {
        public static $user, $item;
        static function getApplication() { return new self; }
        function getIdentity() { return self::$user; }
        static function getContainer() { return new self; }
        function get($name) { return $this; }
        public $sql;
        function setQuery($sql) { $this->sql = $sql; return $this; }
        function quote($text) { return "'$text'"; }
        function loadObject() {
            return strpos($this->sql, 'SELECT i.*') === 0 ? self::$item : (object) ['id' => 4, 'attribs' => '{}'];
        }
    }
}
namespace Joomla\Registry { class Registry { function __construct($data) {} } }
namespace {
    use Joomla\CMS\Factory;

    define('_JEXEC', 1);
    require dirname(__DIR__) . '/site/classes/helpers/security.php';
    class Visitor {
        function __construct(public $id, public $rights = []) { $this->guest = !$id; }
        public $guest;
        function getAuthorisedViewLevels() { return [1]; }
        function authorise($action, $asset) { return in_array($action, $this->rights); }
    }
    $guest = new Visitor(0);
    $editor = new Visitor(9, ['core.edit']);
    $past = '2020-01-01 00:00:00';
    $future = '2090-01-01 00:00:00';
    // state, publish_up, publish_down, visitor, request allowed, shown in relation lists
    foreach ([
        'published' => [1, $past, null, $guest, true, true],
        'in progress' => [-5, $past, null, $guest, true, true],
        'archived' => [2, $past, null, $guest, true, false],
        'archived and expired' => [2, $past, $past, $guest, false, false],
        'archived and not started' => [2, $future, null, $guest, false, false],
        'unpublished' => [0, $past, null, $guest, false, false],
        'trashed' => [-2, $past, null, $guest, false, false],
        'draft' => [-4, $past, null, $guest, false, false],
        'unpublished, for an editor' => [0, $past, null, $editor, true, true],
    ] as $name => [$state, $up, $down, $user, $request, $list]) {
        Factory::$user = $user;
        Factory::$item = (object) ['id' => 3, 'type_id' => 1, 'state' => $state, 'publish_up' => $up, 'publish_down' => $down, 'created_by' => 5];
        try {
            flexicontent_security::loadItemField(3, 4, 'email');
            $allowed = true;
        } catch (RuntimeException $e) {
            if ($e->getCode() !== 403) throw $e;
            $allowed = false;
        }
        if ($allowed !== $request) throw new RuntimeException("$name: request " . ($allowed ? 'allowed' : 'refused'));
        if (flexicontent_security::canViewItemState(Factory::$item, $user) !== $list) throw new RuntimeException("$name: wrong in lists");
    }
    echo "Requests on archived items passed\n";
}
