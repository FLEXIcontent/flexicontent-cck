<?php
/** Run the A-Z index setup with unset custom parameters, and check three other places that logged PHP warnings. */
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

echo "PASS: A-Z index, item access message, item parameters and file grid handle missing values without PHP warnings\n";
