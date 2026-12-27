<?php
/** Batch request scalars and omitted fields must preserve valid language/state data. */
error_reporting(E_ALL);
set_error_handler(static function($s,$m,$f,$l){throw new ErrorException($m,0,$s,$f,$l);});
$source=file_get_contents(__DIR__.'/../admin/models/items.php');
$start=strpos($source,'protected function normaliseBatchLanguages(');
if($start===false)throw new RuntimeException('Batch language normalizer missing');
$method='';$depth=0;$opened=false;
foreach(token_get_all('<?php '.substr($source,$start))as $token){
    if(is_array($token)&&$token[0]===T_OPEN_TAG)continue;
    $method.=is_array($token)?$token[1]:$token;
    if($token==='{'){$depth++;$opened=true;}
    if($token==='}'&&--$depth===0&&$opened)break;
}
eval('class BatchValueFixture {public function languages($v){return $this->normaliseBatchLanguages($v);}'.$method.'}');
$fixture=new BatchValueFixture;$count=0;
foreach([[null,[]],['',[]],['_not_posted_',[]],['*',['*']],['fr-FR',['fr-FR']],[['en-GB','fr-FR'],['en-GB','fr-FR']],[[],[]]]as[$value,$expected]){
    if($fixture->languages($value)!==$expected)throw new RuntimeException('Batch language targets changed');$count++;
}
$move=substr($source,strpos($source,'function moveitem('));
foreach(['language','state']as $property){
    if(!preg_match('/\$item->'.$property.'\s*=\s*[^;]+;/',$move,$match))throw new RuntimeException('Batch assignment missing');
    $assignment=$match[0];
    $cases=$property==='language'?[[null,'en-GB'],['','en-GB'],['_not_posted_','en-GB'],['*','*'],['fr-FR','fr-FR']]:[[null,1],['',1],[false,1],[0,0],['0','0'],[-2,-2],[1,1]];
    foreach($cases as[$value,$expected]){
        $item=(object)['language'=>'en-GB','state'=>1];$lang=$state=$value;eval($assignment);
        if($item->$property!==$expected)throw new RuntimeException('Omitted batch '.$property.' changed stored data');$count++;
    }
}
$copy=substr($source,strpos($source,'function copyitems('),strpos($source,'function moveitem(')-strpos($source,'function copyitems('));
// A copy takes the state that was resolved and authorised beforehand: the task turns an omitted state into null,
// getBatchTargets() then keeps the state of the original item.
if(!preg_match('/\$row->state\s*=\s*\$target->state;/',$copy))throw new RuntimeException('Batch copy state assignment missing');
$task=file_get_contents(__DIR__.'/../admin/controllers/items.php');
$task=substr($task,strpos($task,'function batchprocess('));
if(!preg_match('/\$state\s*=\s*\$state\s*===\s*\'\'\s*\?[^;]+;/',$task,$posted))throw new RuntimeException('Batch state request handling missing');
$targets=substr($source,strpos($source,'function getBatchTargets('));
if(!preg_match('/\$target_state\s*=\s*[^;]+;/',$targets,$resolved))throw new RuntimeException('Batch copy target state missing');
foreach([['',1],['0',0],['-2',-2],['1',1],['2',2]]as[$state,$expected]){
    $item=(object)['state'=>1];eval($posted[0]);eval($resolved[0]);
    if($target_state!==$expected)throw new RuntimeException('Omitted copy state changed stored data');$count++;
}
restore_error_handler();echo $count." batch value checks passed\n";

// Exercise the controller's preflight with a store callback that records whether writes were reached.
define('_JEXEC', 1);
class FlexicontentControllerBaseAdmin {}
class BatchFixtureLanguage
{
    public static function _($key) { return $key; }
    public static function sprintf($key, ...$values) { return $key . ' ' . implode(' ', $values); }
}
class_alias(BatchFixtureLanguage::class, 'Joomla\\CMS\\Language\\Text');

class BatchFixtureFactory
{
    public static $db;
    public static function getContainer() { return new self; }
    public function get($interface) { return self::$db; }
}
class_alias(BatchFixtureFactory::class, 'Joomla\\CMS\\Factory');

// The quota helper of the real class, with the stand-in for the author settings below
$quotaSource = str_replace("\r\n", "\n", file_get_contents(__DIR__ . '/../site/classes/helpers/db.php'));
if (!preg_match('/\tstatic function storeWithinAuthorQuotas\(.*?\n\t\}\n/s', $quotaSource, $quotaMethod)) throw new RuntimeException('storeWithinAuthorQuotas() not found');
eval('class flexicontent_db { public static $authorLimits = []; public ' . $quotaMethod[0] . '
    public static function getUserConfig($id)
    {
        return new class($id) {
            public function __construct(private int $id) {}
            public function get($key, $default) { return flexicontent_db::$authorLimits[$this->id] ?? $default; }
        };
    }
}');

require __DIR__ . '/../admin/controllers/items.php';
class BatchCopyControllerFixture extends FlexicontentControllerItems
{
    public function __construct() {}
    public function copyBatch($targets, $copies, $user, $store)
    {
        return $this->storeBatchCopies($targets, $copies, $user, $store);
    }
}

// The limits are checked before a text is sent to the translation service, which may cost money
$prepare = substr($task = file_get_contents(__DIR__ . '/../admin/controllers/items.php'), strpos($task, 'function _prepareItemTranslation('));
$limitAt = strpos($prepare, '$this->_checkBatchCopies(');
if (!$limitAt || $limitAt > strpos($prepare, 'FlexicontentItemTranslator::translate(')) throw new RuntimeException('A batch is translated before its limits are checked');

$db = BatchFixtureFactory::$db = new class {
    public array $counts = [], $events = [];
    private string $sql;
    public function setQuery($sql) { $this->sql = $sql; return $this; }
    public function getPrefix() { return 'fixture_'; }
    public function quote($value) { return "'" . $value . "'"; }
    public function loadResult()
    {
        if ($this->sql === 'SELECT DATABASE()') return 'fixture';
        if (preg_match('/^SELECT (GET_LOCK|RELEASE_LOCK)\(/', $this->sql, $match)) {
            $this->events[] = $match[1];
            return 1;
        }
        if (preg_match('/WHERE created_by = (\d+)$/', $this->sql, $match)) {
            $this->events[] = 'count ' . $match[1];
            return $this->counts[(int) $match[1]] ?? 0;
        }
        throw new RuntimeException('Unexpected query');
    }
};
$check = static function ($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
};
$role = static function ($super, $administrator) {
    return new class($super, $administrator) {
        public function __construct(private bool $super, private bool $administrator) {}
        public function authorise($action, $asset = null) {
            return $action === 'core.admin' && ($asset ? $this->administrator : $this->super);
        }
    };
};
$editor = $role(false, false);
$admin = $role(false, true);
$super = $role(true, true);
$owner = (object) ['created_by' => 41];
$targets = array_fill(1, 10, ['en-GB' => $owner, 'fr-FR' => $owner]);
$controller = new BatchCopyControllerFixture;
$writes = 0;
$store = static function () use (&$writes, $db) { $db->events[] = 'store'; return ++$writes; };
$rejects = static function ($expectedCode, $targets, $copies, $user) use ($controller, $store, &$writes, $check) {
    $before = $writes;
    try {
        $controller->copyBatch($targets, $copies, $user, $store);
        throw new RuntimeException('Batch was accepted');
    } catch (DomainException $error) {
        $check($error->getCode() === $expectedCode && $writes === $before, 'Expected refusal before writes');
    }
};

$check($controller->copyBatch($targets, 1, $editor, $store) === 1, 'Twenty translations fit the editor cap');
$over = $targets + [11 => ['en-GB' => $owner]];
$rejects(400, $over, 1, $editor);
$rejects(400, $over, 1, $admin);
$rejects(400, $targets, 2, $editor);
$rejects(400, $targets, 0, $super);
$check($controller->copyBatch($over, 1, $super, $store) === 2, 'Only the Super User exceeds the cap');

flexicontent_db::$authorLimits = [41 => 25, 42 => 4];
$db->counts = [41 => 5, 42 => 4];
$db->events = [];
$check($controller->copyBatch($targets, 1, $editor, $store) === 3, 'A batch can use all remaining quota');
$check($db->events === ['GET_LOCK', 'count 41', 'store', 'RELEASE_LOCK'], 'The author lock spans the copy');
$db->events = [];
$mixedTargets = [2 => ['en-GB' => (object) ['created_by' => 42]], 1 => ['en-GB' => $owner]];
$rejects(403, $mixedTargets, 1, $editor);
$check($db->events === ['GET_LOCK', 'count 41', 'GET_LOCK', 'count 42', 'RELEASE_LOCK', 'RELEASE_LOCK'],
    'A refused multi-author batch releases all acquired author locks before any write');
echo "10 batch copy limit and quota checks passed\n";
