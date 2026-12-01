<?php
/** Run the module layouts' real spacing normalization: a bare number must become a CSS length that calc() accepts. */
foreach (['news' => ['margin_left_right_feat', 'margin_left_right'], 'carousel' => ['margin_left_right_feat'], 'swiper' => ['margin_left_right_feat']] as $layout => $names) {
    $source = file_get_contents(__DIR__ . '/../modules/mod_flexicontent/tmpl/' . $layout . '.php');
    if (!preg_match('/foreach \(array\(\s*\'padding_top_bottom_feat\'.*?\) as \$_css_length\)\s*\{.*?\R\}\R/s', $source, $match)) throw new RuntimeException('Missing spacing normalization: ' . $layout);
    // Every spacing value that the layout puts inside calc() must be normalized
    preg_match_all('/calc\(\'\.\$\w+\.\' - \'\.\$(\w+)\.\'/', $source, $inCalc);
    if (!$inCalc[1]) throw new RuntimeException('No calc() width found: ' . $layout);
    foreach (array_unique($inCalc[1]) as $name) {
        if (!str_contains($match[0], "'" . $name . "'")) throw new RuntimeException($layout . ': $' . $name . ' reaches calc() without normalization');
    }
    foreach (['4' => '4px', ' 12 ' => '12px', '0' => '0px', '1.5' => '1.5px', '2rem' => '2rem', '10px' => '10px', '5%' => '5%', '' => '', 'auto' => 'auto'] as $stored => $expected) {
        $stored = (string) $stored;
        $padding_top_bottom_feat = $padding_left_right_feat = $margin_top_bottom_feat = $margin_left_right_feat = $border_width_feat = $item_width_feat = $stored;
        $padding_top_bottom = $padding_left_right = $margin_top_bottom = $margin_left_right = $border_width = $item_width_std = $stored;
        eval($match[0]);
        foreach ($names as $name) {
            if ($$name !== $expected) throw new RuntimeException($layout . ': ' . var_export($stored, true) . ' became ' . var_export($$name, true));
        }
    }
}
echo "PASS: module layouts turn bare-number spacing into pixel lengths and keep values that have a unit\n";
