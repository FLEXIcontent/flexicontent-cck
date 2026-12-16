<?php
define('_JEXEC', true);
class flexicontent_html {
    public static function encodeHTML($value, $mode) { return $value; }
}
require dirname(__DIR__) . '/admin/helpers/dashboard.php';
$method = new ReflectionMethod(FlexicontentDashboard::class, 'modalOnclick');
$click = html_entity_decode($method->invoke(null, 'New Item', 780), ENT_QUOTES, 'UTF-8');
if (str_contains($click, 'jQuery') || !str_contains($click, "this.getAttribute('href')")
    || !str_contains($click, "fc_showDialog(url, 'fc_modal_popup_container', 0, 780,")
    || !str_contains($click, 'return false;')) {
    throw new RuntimeException('New Item needs a standalone click handler with the link URL and dialog width');
}
