<?php
class Factory {
    public static $app;
    public static function getApplication() { return self::$app; }
}
class Uri { public static function base($path = false) { return '/site'; } }
$root = dirname(__DIR__);
$src = file_get_contents($root . '/plugins/system/flexisystem/flexisystem.php');
$start = strpos($src, 'public function onBeforeCompileHead()');
$end = strpos($src, "\n\t}", $start);
eval('class Plugin { public $cparams; ' . substr($src, $start, $end + 3 - $start) . '}');
$app = Factory::$app = new class {
    public $input, $css, $component = 'com_flexicontent';
    public $disabled = 0, $moduleCss = false, $client = 'site', $id = 0;
    public function get($name, $default = null, ...$args) {
        if ($name === 'disablecss') return $this->disabled;
        return ['form-inp-height' => '30', 'ctrls-inp-height' => 44, 'filts-inp-height' => 60, 'fcman-inp-height' => 26][$name] ?? $default;
    }
    public function getCmd($name) { return $this->component; }
    public function getDocument() { return $this; }
    public function getWebAssetManager() { return $this; }
    public function isClient($name) { return $name === $this->client; }
    public function getIdentity() { return $this; }
    public function assetExists($type, $name) { return $this->moduleCss && $type === 'style' && $name === 'flexicontent.core'; }
    public function isAssetActive($type, $name) {
        if (!$this->assetExists($type, $name)) throw new RuntimeException('Unknown asset ' . $name);
        return $this->moduleCss === 'head';
    }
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
$app->disabled = 1;
// A plain page need not load any FLEXIcontent helper classes.
$app->css = null;
$plugin->onBeforeCompileHead();
if ($app->css !== null) throw new RuntimeException('Added field styles to a plain page with CSS disabled');
if (!class_exists('flexicontent_html', false)) {
    class flexicontent_html { public static $inline_links = []; }
}
foreach (['disabled', 'inactive', 'head', 'inline', 'administrator'] as $case) {
    $app->css = null;
    $app->client = $case === 'administrator' ? 'administrator' : 'site';
    $app->moduleCss = in_array($case, ['head', 'inactive'], true) ? $case : false;
    flexicontent_html::$inline_links = $case === 'inline' ? ['/site/components/com_flexicontent/assets/css/flexicontent.css' => []] : [];
    $plugin->onBeforeCompileHead();
    if (str_contains((string) $app->css, '--filts-inp-height') !== !in_array($case, ['disabled', 'inactive'], true)) {
        throw new RuntimeException('Unexpected control height CSS for ' . $case);
    }
}
$config = simplexml_load_file($root . '/admin/config.xml');
foreach (['form', 'ctrls', 'filts', 'fcman'] as $prefix) {
    $fields = $config->xpath("//field[@name='$prefix-inp-height']");
    if ((int) $fields[0]['default'] !== 42) throw new RuntimeException("Wrong $prefix default");
}
