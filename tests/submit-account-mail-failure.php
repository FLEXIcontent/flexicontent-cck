<?php
/** Account via submit: a failed mail leaves no account behind that blocks a second try, and the names in the mails are filled in. */
namespace Joomla\CMS {
    class Factory { public static $app; public static function getApplication() { return self::$app; } public static function getContainer() { return self::$app; } }
}
namespace Joomla\CMS\Component { class ComponentHelper { public static function getParams($c) { return new \Params([]); } } }
namespace Joomla\CMS\Application { class ApplicationHelper { public static function getHash($v) { return 'hash'; } } }
namespace Joomla\CMS\Plugin { class PluginHelper { public static function importPlugin($g) {} } }
namespace Joomla\CMS\Uri { class Uri { public static function root($x = false) { return 'https://example.com/'; } } }
namespace Joomla\CMS\Mail { class MailHelper { public static function isEmailAddress($m) { return strpos($m, '@') > 0; } } }
namespace Joomla\CMS\Language {
    class Text {
        const T = ['COM_USERS_EMAIL_ACCOUNT_DETAILS' => 'Account Details for {NAME} at {SITENAME}', 'COM_USERS_EMAIL_REGISTERED_BODY' => 'Hello {NAME}, {SITENAME} {SITEURL} {USERNAME} {PASSWORD_CLEAR} old: {SITE_NAME}', 'COM_USERS_EMAIL_REGISTERED_NOTIFICATION_TO_ADMIN_BODY' => "New user '{NAME}', username '{USERNAME}' at {SITEURL}"];
        public static function _($k) { return self::T[$k] ?? $k; }
        public static function sprintf($k, ...$x) { return self::T[$k] ?? $k; }
    }
}
namespace Joomla\CMS\Log {
    class Log { const ERROR = 1; public static $errors = []; public static function add($text, ...$rest) { self::$errors[] = $text; } }
}
namespace Joomla\CMS\User {
    class UserHelper { public static function genRandomPassword($n = 8) { return 'secret'; } public static function hashPassword($p) { return 'hashed'; } }
    class User {
        public static $table = [], $deleteMode = 'allow'; public $id = 0; private $data = [];
        public static function getInstance() { return new self; }
        public function set($k, $v) { $this->data[$k] = $v; if ($k === 'id') { $this->id = $v; } }
        public function getProperties() { return $this->data; }
        public function save() { $this->id = 40 + count(self::$table); self::$table[$this->id] = $this;
            \Joomla\CMS\Factory::$app->db->exec('INSERT INTO users VALUES (' . (int) $this->id . ')'); return true; }
        public function delete() {
            if (self::$deleteMode === 'throw') throw new \RuntimeException('Plugin refused');
            if (self::$deleteMode === 'deny') return false;
            if (self::$deleteMode === 'unchanged') return true;
            \Joomla\CMS\Factory::$app->db->exec('DELETE FROM users WHERE id = ' . (int) $this->id);
            unset(self::$table[$this->id]); return true;
        }
    }
}
namespace {
use Joomla\CMS\Factory;
use Joomla\CMS\User\User;
error_reporting(E_ALL & ~E_DEPRECATED);

function source_method($file, $signature)
{
    $source = file_get_contents(__DIR__ . '/../' . $file);
    $start = strpos($source, $signature);
    if ($start === false) { throw new RuntimeException($signature . ' is missing in ' . $file); }
    $method = ''; $depth = 0;
    foreach (token_get_all('<?php ' . substr($source, $start)) as $token) {
        if (is_array($token) && $token[0] === T_OPEN_TAG) { continue; }
        $method .= is_array($token) ? $token[1] : $token;
        if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) { $depth++; }
        if ($token === '}' && --$depth === 0) { return $method; }
    }
}
$checks = 0;
function same($name, $got, $want)
{
    global $checks;
    if ($got !== $want) { throw new RuntimeException($name . ': ' . var_export($got, true) . ' instead of ' . var_export($want, true)); }
    $checks++;
}

class Params { public function __construct(private $v) {} public function get($k, $d = null) { return $this->v[$k] ?? $d; } }
define('JPATH_SITE', __DIR__);
class flexicontent_html { public static function dataFilter($v, ...$x) { return trim((string) $v); } }
// Application, container, database, user factory and mailer in one
Factory::$app = new class {
    public $db, $implicitCommit = false, $rollbackCount = 0;
    public function __construct() {
        $this->db = new PDO('sqlite::memory:');
        $this->db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY)');
    }
    public function transactionStart($nested) { $this->db->exec('SAVEPOINT registration'); }
    public function transactionCommit($nested) { $this->db->exec('RELEASE SAVEPOINT registration'); }
    public function transactionRollback($nested) {
        if (!$this->implicitCommit) $this->db->exec('ROLLBACK TO SAVEPOINT registration');
        $this->transactionCommit($nested);
        User::$table = array_intersect_key(User::$table, array_flip($this->db->query('SELECT id FROM users')->fetchAll(PDO::FETCH_COLUMN)));
        $this->rollbackCount++;
    }
    public $fail = 0, $mails = [], $messages = []; private $query = '';
    public function get($id) { $v = ['fromname' => 'Site', 'mailfrom' => 'site@example.com', 'sitename' => 'My site']; return $v[$id] ?? $this; }
    public function getLanguage() { return $this; } public function load(...$x) { return true; }
    public function enqueueMessage($text, $type) { $this->messages[] = $text; }
    public function loadUserById($id) { return User::$table[$id] ?? new User; }
    public function createMailer() { return $this; }
    public function sendMail($from, $name, $to, $subject, $body, ...$x) { $this->mails[] = $subject . ' | ' . $body; return count($this->mails) !== $this->fail; }
    public function Quote($v) { return $v; } public function quoteName($v) { return $v; }
    public function getQuery($new) { return $this; } public function select($x) { return $this; } public function from($x) { return $this; } public function where($x) { return $this; }
    public function setQuery($query) { $this->query = $query; return $this; } public function execute() { return true; }
    public function loadResult() {
        if (preg_match('/FROM #__users WHERE id = ([0-9]+)/', $this->query, $match)) {
            return $this->db->query('SELECT id FROM users WHERE id = ' . (int) $match[1])->fetchColumn();
        }
        return User::$table ? array_key_last(User::$table) : null;
    }
    public function loadObjectList() { return [(object) ['name' => 'Admin', 'email' => 'admin@example.com', 'sendEmail' => 1]]; }
};
$file = 'plugins/flexicontent_fields/account_via_submit/account_via_submit.php';
eval('class AccountFixture { public static $field_types = ["account_via_submit"]; public static $link = true;
    function initialize(&$field) {} static function consumeSubmitMailAllowance($n) { return true; } function sendEditCoupon(...$x) { return self::$link; }
    ' . source_method($file, 'public static function registerUser(')
      . source_method($file, 'private static function createSubmitAccount(')
      . source_method($file, 'private static function checkAccountRollback(') . '}');
// The part of the save handler that follows the checks of the posted address
$method = source_method($file, 'public function onBeforeSaveField(');
$start  = strpos($method, "\$db = \\Joomla\\CMS\\Factory::getContainer()", strpos($method, 'FLEXI_ACCOUNT_V_SUBMIT_TOO_MANY_SUBMISSIONS'));
if ($start === false) { throw new RuntimeException('The code that creates the account is missing'); }
eval('class HandlerFixture extends AccountFixture { public function run(&$field, &$item, $email) { $name = "Anna"; $password = "secret"; $gender = "M"; ' . substr($method, $start) . '}');
function submit($fail, $link = true)
{
    Factory::$app->fail = $fail; Factory::$app->mails = []; HandlerFixture::$link = $link;
    $field = (object) ['id' => 1, 'parameters' => new Params(['create_accounts' => 1, 'create_coupons' => 1, 'useractivation' => 0, 'mail_to_admin' => 1, 'adm_email_bcc' => 1])];
    $item  = (object) ['id' => 9, 'catid' => 2, 'created_by' => 0];
    return (new HandlerFixture)->run($field, $item, 'anna@example.org') === false ? 'refused' : 'accepted';
}
same('the mail to the visitor fails', submit(1), 'refused'); same('no account', count(User::$table), 0);
same('the mail with the edit link fails', submit(0, false), 'refused'); same('no account after a failed edit link', count(User::$table), 0);
$app = Factory::$app;
$app->db->beginTransaction();
foreach ([[1, true], [0, false]] as [$fail, $link]) {
    User::$deleteMode = 'deny';
    same('deletion veto cannot prevent rollback', submit($fail, $link), 'refused');
    same('no provisional account', $app->db->query('SELECT COUNT(*) FROM users')->fetchColumn(), 0);
    same('outer transaction survives', $app->db->inTransaction(), true);
}
same('both paths reached rollback twice', $app->rollbackCount, 4);
$app->db->rollBack();
$app->implicitCommit = true;
foreach ([[1, true], [0, false]] as [$fail, $link]) {
    foreach (['allow', 'deny', 'throw', 'unchanged'] as $mode) {
        User::$deleteMode = $mode;
        $app->messages = []; \Joomla\CMS\Log\Log::$errors = [];
        same('failed mail after implicit commit', submit($fail, $link), 'refused');
        same('account cleanup', count(User::$table), $mode === 'allow' ? 0 : 1);
        same('recovery message', in_array('FLEXI_ACCOUNT_V_SUBMIT_RECOVERY', $app->messages, true), $mode !== 'allow');
        same('administrator has account ID only', \Joomla\CMS\Log\Log::$errors, $mode === 'allow' ? [] : ['Failed submission. Check incomplete Joomla user ID 40']);
        User::$table = []; $app->db->exec('DELETE FROM users');
    }
}
$app->implicitCommit = false; User::$deleteMode = 'allow';
same('the notice to the administrators fails', submit(2), 'accepted'); same('the account stays', count(User::$table), 1);
same('the address is used', submit(0), 'refused'); same('the other account is not touched', count(User::$table), 1);
User::$table = []; $app->db->exec('DELETE FROM users');
same('all mails are sent', submit(0), 'accepted');
same('mails', array_slice(Factory::$app->mails, 0, 2), [
    'Account Details for Anna at My site | Hello Anna, My site https://example.com/ anna@example.org secret old: My site',
    "Account Details for Anna at My site | New user 'Anna', username 'anna@example.org' at https://example.com/",
]);
echo "$checks submit account checks passed\n";
}
