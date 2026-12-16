<?php
class Text {
    public static function _($value) { return $value; }
}
class flexicontent_html {
    public static function getToolTip(...$args) { return ''; }
}
$src = file_get_contents(dirname(__DIR__) . '/site/views/search/tmpl/default_form.php');
$a = strpos($src, 'foreach($this->filters as $filt)');
$end = strpos($src, '<?php if ($disp_slide_filter) :', $a);
$view = new class {
    public $filters;
    public function escape($v) { return htmlspecialchars($v, ENT_QUOTES); }
    public function render($code, $html) {
        $this->filters = [(object) ['id' => 9, 'html' => $html, 'label' => 'Colour', 'description' => 'Pick']];
        $disp_slide_filter = false;
        $r = 0;
        $tooltip_class = '';
        ob_start();
        eval($code);
        return ob_get_clean();
    }
};
$code = substr($src, $a, $end - $a);
$single = $view->render($code, '<input type="hidden" id="empty"><select id="colour"></select>');
if (!str_contains($single, 'for="colour"')) throw new RuntimeException('Wrong single control');
foreach (['<input type="checkbox" id="clear">', '<input type="radio" id="none"><input type="radio" id="blue">',
    '<input id="from"><input id="to">'] as $input) {
    $html = $view->render($code, $input);
    if (str_contains($html, '<label for=') || !str_contains($html, 'role="group" aria-labelledby="fc_search_label_9"')
        || !str_contains($html, 'id="fc_search_label_9"')) throw new RuntimeException('Filter group lacks an independent heading');
}
