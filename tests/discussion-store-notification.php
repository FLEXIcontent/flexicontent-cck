<?php
/**
 * Saving a comment in the administrator: its subscribers are told once, when the comment becomes public.
 * Run: php tests/discussion-store-notification.php
 */
define('_JEXEC', 1);

$dir = sys_get_temp_dir() . '/fc-discussion-store-' . getmypid();
mkdir($dir . '/components/com_flexicontent/helpers/discussion', 0777, true);
$helpers = array('/components/com_flexicontent/helpers/discussion/discussion.php', '/components/com_flexicontent/helpers/discussion/bbcode.php');
foreach ($helpers as $file) file_put_contents($dir . $file, "<?php\n");
define('JPATH_ADMINISTRATOR', $dir);
register_shutdown_function(static function () use ($dir, $helpers) {
    foreach ($helpers as $file) unlink($dir . $file);
    foreach (array('/components/com_flexicontent/helpers/discussion', '/components/com_flexicontent/helpers', '/components/com_flexicontent', '/components', '') as $d) rmdir($dir . $d);
});

final class FlexicontentDiscussion
{
    public static $told = array();
    public static function notifyApproved($ids) { self::$told[] = $ids; }
}

// The comments table: id => state, approved, parent_id
final class DbDouble
{
    public $rows = array();
    private $query;
    public function setQuery($query) { $this->query = $query; return $this; }
    private function row() { return preg_match('/ id = (\d+)/', $this->query, $m) ? ($this->rows[(int) $m[1]] ?? null) : null; }
    public function loadResult()
    {
        $row = $this->row();
        return strpos($this->query, 'COUNT(*)') !== false ? (int) ($row && $row->state === 1 && $row->approved === 1) : ($row->parent_id ?? 0);
    }
    public function loadObject() { return $this->row(); }
    public function execute()
    {
        preg_match('/IN \(([\d,]+)\)/', $this->query, $m);
        foreach (explode(',', $m[1]) as $id) $this->rows[(int) $id]->approved = 1;
    }
}

class FCModelAdmin
{
    public $_db, $_record, $fail = false;
    public function store($data)
    {
        if ($this->fail) return false;
        $id = (int) ($data['id'] ?? 0) ?: max(array_keys($this->_db->rows)) + 1;
        $this->_db->rows[$id] = (object) array('id' => $id, 'parent_id' => (int) ($data['parent_id'] ?? 0), 'state' => $data['state'], 'approved' => $data['approved']);
        $this->_record = $this->_db->rows[$id];
        return true;
    }
}

final class ApplicationDouble { public function enqueueMessage($text, $type = '') {} }
eval('namespace Joomla\CMS; final class Factory { public static function getApplication() { return new \ApplicationDouble; } }');
eval('namespace Joomla\CMS\Language; final class Text { public static function _($k) { return $k; } public static function plural($k, $n) { return $k; } public static function sprintf($k, ...$a) { return $k; } }');

$source = file_get_contents(dirname(__DIR__) . '/admin/models/discussion.php');
$source = preg_replace('/^<\?php/', '', str_replace("require_once('base/base.php');", '', $source));
eval($source);

final class ModelDouble extends FlexicontentModelDiscussion { public static function autoTranslate(array $cid, array $skip = array()) {} }

$checks = 0;
$saves  = static function ($label, array $rows, array $data, array $expected, $fail = false) use (&$checks) {
    $model = (new ReflectionClass('ModelDouble'))->newInstanceWithoutConstructor();
    $model->_db = new DbDouble;
    $model->fail = $fail;
    foreach ($rows as $id => $row) $model->_db->rows[$id] = (object) (array_combine(array('state', 'approved', 'parent_id'), $row) + array('id' => $id));
    FlexicontentDiscussion::$told = array();
    $model->store($data);
    if (FlexicontentDiscussion::$told !== $expected)
    {
        fwrite(STDERR, "FAIL: $label: " . json_encode(FlexicontentDiscussion::$told) . ' instead of ' . json_encode($expected) . "\n");
        exit(1);
    }
    $checks++;
};

$saves('a published reply', array(1 => array(1, 1, 0)), array('parent_id' => 1, 'state' => 1, 'approved' => 1), array(array(2)));
$saves('a reply that also approves the comments that it answers, these first', array(1 => array(1, 0, 0), 2 => array(1, 0, 1)),
    array('parent_id' => 2, 'state' => 1, 'approved' => 1), array(array(1, 2, 3)));
$saves('an unpublished reply', array(1 => array(1, 0, 0)), array('parent_id' => 1, 'state' => 0, 'approved' => 1), array());
$saves('a reply that waits for approval', array(1 => array(1, 1, 0)), array('parent_id' => 1, 'state' => 1, 'approved' => 0), array());
$saves('a comment approved in its form', array(5 => array(1, 0, 0)), array('id' => 5, 'state' => 1, 'approved' => 1), array(array(5)));
$saves('a public comment that is edited', array(5 => array(1, 1, 0)), array('id' => 5, 'state' => 1, 'approved' => 1), array());
$saves('a waiting comment that is edited', array(5 => array(1, 0, 0)), array('id' => 5, 'state' => 1, 'approved' => 0), array());
$saves('a comment that could not be saved', array(5 => array(1, 0, 0)), array('id' => 5, 'state' => 1, 'approved' => 1), array(), true);

echo "$checks checks passed\n";
