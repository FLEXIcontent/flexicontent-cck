<?php
/** Exercise the inline save methods against real rows without a Joomla installation. */
namespace Joomla\CMS {
    class Factory {
        public static function getApplication() {
            return new class { public function get($name) { return $name === 'dbtype' ? 'sqlite' : ''; } };
        }
    }
}
namespace {
    error_reporting(E_ALL);
    function check($ok, $message) {
        if (!$ok) throw new RuntimeException($message);
    }
    class FLEXIUtilities {
        public static $languages;
        public static function getlanguageslist() { return self::$languages; }
        public static function getLanguages($key) {
            return (object) array_column(self::$languages, null, $key);
        }
    }
    class StringHelper {
        public static function trim($s) { return trim($s); }
        public static function strlen($s) { return strlen($s); }
    }
    class TestDatabase {
        public $pdo;
        private $sql;
        public function __construct() {
            $this->pdo = new PDO('sqlite::memory:');
            $this->pdo->exec('CREATE TABLE falang_content (language_id, reference_id, reference_table, reference_field, value, original_value, original_text, modified, modified_by, published)');
        }
        public function quote($value) {
            return is_array($value) ? array_map([$this, 'quote'], $value) : $this->pdo->quote($value);
        }
        public function getQuery($new) { return $this; }
        public function select($col) { $this->sql = 'SELECT ' . $col; return $this; }
        public function from($table) { $this->sql .= ' FROM ' . $table; return $this; }
        public function where($clause) {
            $this->sql .= (str_contains($this->sql, ' WHERE ') ? ' AND ' : ' WHERE ') . $clause;
            return $this;
        }
        public function setQuery($sql) {
            $this->sql = str_replace('#__', '', $sql === $this ? $this->sql : $sql);
            return $this;
        }
        public function execute() { $this->pdo->exec($this->sql); }
        public function loadColumn() { return $this->pdo->query($this->sql)->fetchAll(PDO::FETCH_COLUMN); }
        public function fields($lang) {
            return $this->pdo->query('SELECT reference_field,value FROM falang_content WHERE reference_id=9 AND language_id=' . (int) $lang)->fetchAll(PDO::FETCH_KEY_PAIR);
        }
    }

    $src = file_get_contents(__DIR__ . '/../admin/models/parentclassitem.php');
    $methods = '';
    foreach (['_saveJFdata', 'splitText', 'getFalangLanguages'] as $name) {
        if (preg_match('/^\t(?:private )?function ' . $name . '\(.*?^\t\}/ms', $src, $match)) {
            $methods .= $match[0] . "\n";
        }
    }
    class FormDouble {
        public $_db, $records_dbtbl = 'content';
        public function getSafeUniqueAlias($item, $data) {
            return ($data['alias'] ?? '') ?: strtolower(str_replace(' ', '-', $data['title']));
        }
    }
    eval('class InlineForm extends FormDouble {' . $methods . '}');
    $form = new InlineForm;
    $db = $form->_db = new TestDatabase;
    foreach (['en-GB', 'fr-FR', 'en-US', 'de-DE'] as $i => $code) {
        FLEXIUtilities::$languages[$i + 1] = (object) ['id' => $i + 1, 'name' => $code, 'code' => $code, 'shortcode' => substr($code, 0, 2)];
    }
    $original = serialize(FLEXIUtilities::$languages);
    $item = (object) ['id' => 9, 'title' => 'Source', 'alias' => 'source', 'introtext' => 'Intro', 'fulltext' => 'More',
        'modified' => '2026-01-01 00:00:00', 'modified_by' => 1, 'publish_down' => null];
    $db->pdo->exec("INSERT INTO falang_content (reference_table,reference_id,language_id,reference_field,value) VALUES
        ('content',9,2,'alias','custom'), ('content',9,2,'images','image'), ('content',9,2,'metadesc','hidden'),
        ('content',10,4,'alias','another-item'), ('content',9,99,'title','orphan')");
    $data = ['fr' => ['title' => 'Nouveau titre', 'text' => 'Bonjour'], 'de' => ['title' => 'Neuer Titel']];
    $form->_saveJFdata($data, $item);
    $fr = $db->fields(2);
    check(($fr['alias'] ?? null) === 'custom', 'Saving with the alias hidden replaced a custom alias');
    check($fr['images'] === 'image' && $fr['metadesc'] === 'hidden', 'Lost unsubmitted fields');
    check($fr['introtext'] === 'Bonjour' && $fr['fulltext'] === '', 'The translated intro must suppress fallback to the source remainder');
    check(($db->fields(4)['alias'] ?? null) === 'neuer-titel', 'New hidden alias was not derived from the translated title');
    $data = ['fr' => ['text' => ''], 'en-GB' => ['title' => 'Colour'], 'en-US' => ['title' => 'Color'], 'en' => ['title' => 'Ambiguous']];
    $form->_saveJFdata($data, $item);
    $fr = $db->fields(2);
    check(!isset($fr['introtext']) && !isset($fr['fulltext']) && $fr['title'] === 'Nouveau titre', 'Explicit body clearing must not clear the title');
    check($db->fields(1)['title'] === 'Colour' && $db->fields(3)['title'] === 'Color', 'Regional variants collided');
    check($db->fields(99)['title'] === 'orphan' && serialize(FLEXIUtilities::$languages) === $original, 'Changed orphan data or cached languages');

    // Run the source update from store() with a driver modelling FaLang Frontend edition.
    $table = file_get_contents(__DIR__ . '/../admin/tables/flexicontent_items.php');
    check(preg_match('/^\t\tif \(\$this->\$k\)\R\t\t\{(.*?\$ret = \$this->_db->updateObject\(\$this->_tbl, \$record, \$k, \$updateNulls\);)/ms', $table, $part), 'Source update not found');
    eval('class TableFixture { public $_db, $_tbl = "#__content"; function write($record, $sourceFields) { $k = "id"; $updateNulls = true; ' . $part[1] . ' } }');
    $table = new TableFixture;
    $table->_db = new class {
        public $source;
        public function updateObject($table, &$row, $key, $nulls) {
            if (!method_exists($row, 'getKeyName')) $this->source = get_object_vars($row);
            return true;
        }
    };
    $row = new class { public $id = 9, $title = 'Edited', $publish_down = null, $images = 'translated', $urls = 'translated'; public function getKeyName() { return 'id'; } };
    $table->write($row, ['title', 'publish_down']);
    check($table->_db->source === ['id' => 9, 'title' => 'Edited', 'publish_down' => null], 'Source edit diverted or hidden translated media copied to source');
    $table->write($row, ['title', 'images', 'urls']);
    check($table->_db->source === get_object_vars($row), 'Explicitly submitted media lost');
    echo "Inline FaLang save checks passed\n";
}
