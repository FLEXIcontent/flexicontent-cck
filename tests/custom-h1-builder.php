<?php
/** The H1 builder: language string keys and {field_name} values, without Joomla or a database. */
namespace Joomla\CMS\Language {
    class Text { public static function _($key) { return ['COM_DOWNLOAD' => 'Download', 'COM_FOR_FREE' => 'for free'][$key] ?? $key; } }
}
namespace Joomla\CMS {
    class Factory {
        public static function getApplication() {
            return new class {
                public function getLanguage() {
                    return new class { public function hasKey($key) { return in_array($key, ['COM_DOWNLOAD', 'COM_FOR_FREE'], true); } };
                }
            };
        }
    }
}
namespace {
    define('_JEXEC', 1);
    define('FLEXI_ITEMVIEW', 'item');
    class Params {
        public array $values = ['separatorf' => 1, 'opentag' => '[', 'closetag' => ']'];
        public function set($key, $value) { $this->values[$key] = $value; }
    }
    class FlexicontentFields {
        public static function loadFieldConfig($field, $item) {}
        public static function renderField(&$item, &$field, &$values, $method) {
            $p = $field->parameters->values;
            $field->display = $p['opentag'] . implode($p['separatorf'] === 3 ? ',&nbsp;' : '<br />', $field->html) . $p['closetag'];
        }
    }
    require __DIR__ . '/../site/classes/flexicontent.h1.php';

    $item = (object) ['title' => 'CPU-Z', 'fields' => []];
    foreach ([
        'version' => ['<span class="value">2.<b>15</b></span><script>var x = 1;</script>'],
        'os'      => ['<ul><li>Windows</li><li>Mac&amp;Linux</li></ul>'],
        'color'   => ['Red', 'Green', 'Blue'],
        'lines'   => ['Red<hr class="fcclear" />Green'],
        'raw_key' => ['COM_DOWNLOAD {title}'],
    ] as $name => $html) {
        $item->fields[$name] = (object) ['name' => $name, 'html' => $html, 'parameters' => new Params()];
    }
    $cases = [
        'COM_DOWNLOAD {title} {version} COM_FOR_FREE' => 'Download CPU-Z 2.15 for free',
        'Real text NOT_A_STRING real text {os}'       => 'Real text NOT_A_STRING real text Windows Mac&amp;Linux',
        '{title} {no_such_field} x'                   => 'CPU-Z x',
        '{color}'                                     => 'Red, Green, Blue',
        '{lines}'                                     => 'Red Green',
        '{raw_key}'                                   => 'COM_DOWNLOAD {title}',
        '{title} <span class="ver big">{version}</span> — APK' => 'CPU-Z <span class="ver big">2.15</span> — APK',
        "A <span class='x'>{no_such_field}</span> B"  => 'A B',
        '<span class="x">open'                        => '<span class="x">open</span>',
        'a</span> b'                                  => 'a b',
        '<span onclick="x()">a</span> <b>b</b>'       => '&lt;span onclick=&quot;x()&quot;&gt;a &lt;b&gt;b&lt;/b&gt;',
        '<script>x</script>'                          => '&lt;script&gt;x&lt;/script&gt;',
        '<span class="x"></span>'                     => '',
        '{no_such_field}'                             => '',
        'Текст {title}'                               => 'Текст CPU-Z',
    ];
    foreach ($cases as $text => $expected) {
        $result = FlexicontentCustomH1::build($text, $item);
        if ($result !== $expected) { fwrite(STDERR, "FAIL: $text => $result\n"); exit(1); }
    }
    if ($item->fields['color']->parameters->values['separatorf'] !== 1) { fwrite(STDERR, "FAIL: the field of the page was changed\n"); exit(1); }
    if (FlexicontentCustomH1::build('New <span class="y">LABEL_X</span> {x}') !== 'New <span class="y">LABEL_X</span> {x}') { fwrite(STDERR, "FAIL: category text\n"); exit(1); }
    if (FlexicontentCustomH1::build('COM_DOWNLOAD {title}') !== 'Download {title}') { fwrite(STDERR, "FAIL: category language string\n"); exit(1); }
    echo count($cases) + 3 . " checks passed\n";
}
