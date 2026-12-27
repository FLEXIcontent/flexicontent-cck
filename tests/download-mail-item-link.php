<?php
// The mail about a downloaded file is plain text: its item link has the address of the site and no &amp;.
namespace Joomla\CMS\Router {
    class Route {
        const TLS_IGNORE = 0;
        static function _($url, $xhtml = true, $tls = self::TLS_IGNORE, $absolute = false) {
            $url = ($absolute ? 'https://example.org' : '') . '/' . $url;
            return $xhtml ? htmlspecialchars($url, ENT_COMPAT, 'UTF-8') : $url;
        }
    }
}
namespace {
    class FlexicontentHelperRoute {
        static function getItemRoute($id, $catid, $Itemid, $item) { return "index.php?id=$id&cid=$catid&type=$item->type_id"; }
    }
    $source = file_get_contents(dirname(__DIR__) . '/site/controller.php');
    $start = strpos($source, "\$file->__item_url__ = ");
    $start = strrpos(substr($source, 0, (int) $start), '$item = new stdClass();');
    $end = strpos($source, '// Parse and identify language strings', (int) $start);
    $replace = strpos($source, "\$_mssg_file = str_ireplace('__item_url__'");
    if (!$start || !$end || !$replace) throw new RuntimeException('Item link of the download mail missing');
    $file = (object) ['itemslug' => '3:text', 'catslug' => '7:news', 'item_access' => 1, 'item_type_id' => 2, 'item_language' => '*'];
    eval(substr($source, $start, $end - $start));
    $filedata = $file;
    $_mssg_file = '__ITEM_URL__';
    eval(substr($source, $replace, strpos($source, "\n", $replace) - $replace));
    if ($_mssg_file !== 'https://example.org/index.php?id=3:text&cid=7:news&type=2') throw new RuntimeException("Wrong link: $_mssg_file");
    echo "Item link of the download mail passed\n";
}
