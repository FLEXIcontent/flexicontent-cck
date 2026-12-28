<?php
/** Run the A-Z index setup with unset custom parameters, and check six other places that logged PHP warnings. */
set_error_handler(static function ($severity, $message, $file, $line) {
	throw new ErrorException($message, 0, $severity, $file, $line);
});

$root = dirname(__DIR__);

// 1. Custom A-Z index (show_alpha = 2) without "group CSS classes" and "aliases": explode(null) is deprecated
$source = file_get_contents($root . '/site/tmpl_common/category_alpha.php');
if (!preg_match('/\$show_alpha = .*?(?=\n\$selected_letter)/s', $source, $match)) throw new RuntimeException('Missing A-Z index setup block');
$setup = str_replace(
	['\Joomla\CMS\Language\Text::_', 'flexicontent_html::getUserCurrentLang()'],
	['strval', "'en'"],
	$match[0]
);
$runner = new class {
	public $params;
	public function run($setup, array $values)
	{
		$this->params = new class($values) {
			private $values;
			public function __construct($values) { $this->values = $values; }
			public function get($name, $default = null) { return $this->values[$name] ?? $default; }
		};
		eval($setup);
		return [$groups, $groupcssclasses, $alphaaliases, $alphaalias_arr ?? []];
	}
};
[$groups, $classes, , $aliases] = $runner->run($setup, ['show_alpha' => 2]);
if (count($groups) !== 2 || $classes !== ['letters', 'letters'] || $aliases !== []) throw new RuntimeException('Unset custom A-Z parameters do not give the default groups');
[, $classes, , $aliases] = $runner->run($setup, ['show_alpha' => 2, 'alphacharacters' => '[default]=a,b!!c', 'alphagrpcssclasses' => 'one !! two', 'alphaaliases' => 'a~1!!b~2']);
if ($classes !== ['one', 'two'] || $aliases !== ['a' => '1', 'b' => '2']) throw new RuntimeException('Custom A-Z classes or aliases lost');

// 2. Item access message: the method has no $item variable, the record is $this->_record
$source = file_get_contents($root . '/site/models/item.php');
if (!preg_match('/\$msg\s*=\s*[^\n]+FLEXI_ALERTNOTAUTH_VIEW\'\);.*?FLEXI_ALERTNOTAUTH_VIEW_MCAT[^\n]+\n[^\n]+\n/s', $source, $match)) throw new RuntimeException('Missing item access message block');
if (preg_match('/\$item\b/', $match[0])) throw new RuntimeException('The item access message reads an undefined $item');

// 3. Item parameters: the URL's cid may not be a category, so the category row can be null
$source = file_get_contents($root . '/admin/models/parentclassitem.php');
if (!preg_match('/\$catData = \$this->_db->loadObject\(\);(.*?)\$catParams = \$this->_new_JRegistry\(\$catParams\);/s', $source, $match)) throw new RuntimeException('Missing category parameters block');
if (!preg_match('/if \(\$catData\)\s*\{[^}]*\$catData->params[^}]*\$catData->title[^}]*\}\s*\}\s*$/s', $match[1])) throw new RuntimeException('A missing category row is read as an object');

// 4. Grid view of the file manager: title_cut exists only when the list printed an edit link
$source = file_get_contents($root . '/admin/views/filemanager/tmpl/default.php');
if (!preg_match('/class="fc-fileman-filename-box">(<\?php echo [^\n]+\?>)<\/span>/', $source, $match)) throw new RuntimeException('Missing grid file name');
$print = static function ($row) use ($match) {
	ob_start();
	eval('use Joomla\String\StringHelper; ?>' . $match[1]);
	return ob_get_clean();
};
eval('namespace Joomla\String; class StringHelper { public static function substr($text, $start, $length) { return mb_substr($text, $start, $length); } }');
if ($print((object) ['title_cut' => 'Cut &amp; shown', 'filename' => 'x.pdf']) !== 'Cut &amp; shown') throw new RuntimeException('The prepared file title is not used');
if ($print((object) ['filename' => 'stored.pdf', 'filename_original' => 'A "b" <c>.pdf']) !== 'A &quot;b&quot; &lt;c&gt;.pdf') throw new RuntimeException('Fallback file name missing or not escaped');
if ($print((object) ['filename' => str_repeat('é', 150), 'filename_original' => '']) !== str_repeat('é', 100)) throw new RuntimeException('Fallback file name not limited to 100 characters');

// 5. Layout parameters of a category or item without a layout: PHP 8.5 deprecates null as an array key
$source = str_replace("\r\n", "\n", file_get_contents($root . '/site/classes/helpers/tmpl.php'));
$start = strpos($source, 'static function getLayoutparams(');
if ($start === false) throw new RuntimeException('Missing layout parameters method');
$method = substr($source, $start, strpos($source, "\n\t}", $start) - $start + 3);
eval('namespace Joomla\Database { interface DatabaseInterface {} }
namespace Joomla\CMS { class Factory { public static $rows = array(); public static $reads = 0; public static function getContainer() { return new class { public function get($name) { return new class {
	public function setQuery($query) {} public function loadObjectList() { Factory::$reads++; return Factory::$rows; } }; } }; } } }');
eval('use Joomla\CMS\Factory; use Joomla\Database\DatabaseInterface; class LayoutParametersFixture { ' . $method . ' }');
\Joomla\CMS\Factory::$rows = [(object) ['type' => 'category', 'folder' => 'grid', 'cfgname' => '', 'attribs' => '{"columns":"3"}']];
if (LayoutParametersFixture::getLayoutparams('category', null, '') !== '') throw new RuntimeException('A category without a layout has layout parameters');
if (LayoutParametersFixture::getLayoutparams('items', null, null) !== '') throw new RuntimeException('An item without a layout has layout parameters');
if (LayoutParametersFixture::getLayoutparams('category', 'grid', '') !== '{"columns":"3"}') throw new RuntimeException('Stored layout parameters are not returned');
if (LayoutParametersFixture::getLayoutparams('category', 'grid', null) !== '{"columns":"3"}') throw new RuntimeException('A missing configuration name is not read as the empty name');
if (\Joomla\CMS\Factory::$reads !== 1) throw new RuntimeException('The layout table is read ' . \Joomla\CMS\Factory::$reads . ' times');

// 6. Upload check without the two lists of MIME types (a new site has none): explode(null) is deprecated
$source = file_get_contents($root . '/site/classes/helpers/upload.php');
if (!preg_match('/\$allowed_mime = explode\([^\n]+\n\s*\$illegal_mime = explode\([^\n]+/', $source, $match)) throw new RuntimeException('Missing MIME type lists');
$lists = static function (array $values) use ($match) {
	$params = new class($values) {
		private $values;
		public function __construct($values) { $this->values = $values; }
		public function get($name, $default = null) { return $this->values[$name] ?? $default; }
	};
	eval($match[0]);
	return [$allowed_mime, $illegal_mime];
};
if ($lists([]) !== [[''], ['']]) throw new RuntimeException('Unset MIME type lists are not empty');
if ($lists(['upload_mime' => 'image/png,application/pdf', 'upload_mime_illegal' => 'text/html']) !== [['image/png', 'application/pdf'], ['text/html']]) throw new RuntimeException('MIME type lists lost');

// 7. Fields list: a text field without an input mask
$source = file_get_contents($root . '/admin/views/fields/tmpl/default.php');
if (!preg_match('/\$inputmask = [^\n]+\n\s*\$ctype_desc = [^\n]+/', $source, $match)) throw new RuntimeException('Missing input mask description');
$describe = static function ($mask) use ($match) {
	$inputmask_txts = ['email' => 'Email address'];
	$row = (object) ['parameters' => new class($mask) {
		private $mask;
		public function __construct($mask) { $this->mask = $mask; }
		public function get($name, $default = null) { return $this->mask ?? $default; }
	}];
	eval($match[0]);
	return $ctype_desc;
};
if ($describe(null) !== '' || $describe('') !== '' || $describe('unknown') !== '') throw new RuntimeException('A field without a known input mask has a description');
if ($describe('email') !== 'Email address') throw new RuntimeException('Input mask description lost');

echo "PASS: A-Z index, item access message, item parameters, file grid, layout parameters, MIME lists and input masks handle missing values without PHP warnings\n";
