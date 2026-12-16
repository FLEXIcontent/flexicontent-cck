<?php
$site = dirname(__DIR__) . '/site/';
$form = file_get_contents($site . 'views/search/tmpl/default_form.php');
foreach (['fc_textsearch_tbl', 'fc_contenttypes_tbl'] as $id) {
    if (substr_count($form, 'id="' . $id . '"') !== 1) {
        throw new RuntimeException("Expected exactly one $id wrapper");
    }
    foreach (['less', 'css'] as $ext) {
        $styles = file_get_contents($site . "assets/$ext/flexi_filters.$ext");
        if (!preg_match('/div#' . $id . '[^{]*\{[^}]*width:\s*100%/', $styles)) {
            throw new RuntimeException("Missing full width for $id in $ext");
        }
    }
}
