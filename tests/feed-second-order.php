<?php
// The second order of category feeds is read from its own setting.
class FeedParams {
    function __construct(public $values) {}
    function get($name, $default = null) { return ($this->values[$name] ?? '') !== '' ? $this->values[$name] : $default; }
    function set($name, $value) { $this->values[$name] = $value; }
}
$source = file_get_contents(dirname(__DIR__) . '/site/views/category/view.feed.php');
$start = strpos($source, "\$params->set('orderby',");
$end = strpos($source, "\$model->setState('limit'", (int) $start);
if (!$start || !$end) throw new RuntimeException('Feed order missing');
foreach ([
    [['feed_orderby' => 'date', 'feed_orderby_2nd' => 'ralpha'], 'date', 'ralpha'],
    [['feed_orderby' => 'hits'], 'hits', 'alpha'],
    [['feed_orderby_2nd' => 'default'], 'rdate', 'default'],
    [['orderby' => 'alpha', 'orderby_2nd' => 'hits'], 'rdate', 'alpha'],
] as [$settings, $first, $second]) {
    $params = new FeedParams($settings);
    eval(substr($source, $start, $end - $start));
    if ($params->get('orderby') !== $first || $params->get('orderby_2nd') !== $second) {
        throw new RuntimeException(json_encode($settings) . ' gave ' . $params->get('orderby') . ', ' . $params->get('orderby_2nd'));
    }
}
echo "Feed orders passed\n";
