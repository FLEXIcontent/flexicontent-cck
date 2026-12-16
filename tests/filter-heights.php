<?php
class Factory {
    public static $app;
    public static function getApplication() { return self::$app; }
}
$root = dirname(__DIR__);
$src = file_get_contents($root . '/plugins/system/flexisystem/flexisystem.php');
$start = strpos($src, 'public function onBeforeCompileHead()');
$end = strpos($src, "\n\t}", $start);
eval('class Plugin { public $cparams; ' . substr($src, $start, $end + 3 - $start) . '}');
$app = Factory::$app = new class {
    public $input, $css, $component = 'com_flexicontent';
    public function get($name, $default = null, ...$args) {
        return ['form-inp-height' => '30', 'ctrls-inp-height' => 44, 'filts-inp-height' => 60, 'fcman-inp-height' => 26][$name] ?? $default;
    }
    public function getCmd($name) { return $this->component; }
    public function getDocument() { return $this; }
    public function getWebAssetManager() { return $this; }
    public function isClient($name) { return $name === 'site'; }
    public function addInlineStyle($css) { $this->css = $css; }
};
$plugin = new Plugin;
$plugin->cparams = $app->input = $app;
foreach (['com_flexicontent' => 'html:root', 'com_content' => '.fcfilter_form_outer'] as $component => $selector) {
    $app->component = $component;
    $plugin->onBeforeCompileHead();
    if (!str_contains((string) $app->css, $selector)
        || !str_contains($app->css, '--form-inp-height:30px;--ctrls-inp-height:44px;--filts-inp-height:60px;--fcman-inp-height:26px')) {
        throw new RuntimeException('Saved heights were not applied on ' . $component);
    }
}
$config = simplexml_load_file($root . '/admin/config.xml');
foreach (['form', 'ctrls', 'filts', 'fcman'] as $prefix) {
    $fields = $config->xpath("//field[@name='$prefix-inp-height']");
    if ((int) $fields[0]['default'] !== 42) throw new RuntimeException("Wrong $prefix default");
}
