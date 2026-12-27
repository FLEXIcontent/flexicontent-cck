<?php
// The mail of the e-mail field has one full link to the item, also on a site in a folder.
namespace Joomla\CMS\Uri {
    class Uri { static function root() { return 'https://example.org/sub/'; } }
}
namespace Joomla\CMS\Router {
    class Route {
        const TLS_IGNORE = 0;
        // As Joomla: the address has the folder of the site already
        static function _($url, $xhtml = true, $tls = self::TLS_IGNORE, $absolute = false) {
            $url = ($absolute ? 'https://example.org' : '') . '/sub/' . $url;
            return $xhtml ? htmlspecialchars($url, ENT_COMPAT, 'UTF-8') : $url;
        }
    }
}
namespace {
    class FlexicontentHelperRoute {
        static function getItemRoute($id, $catid) { return "index.php?id=$id&cid=$catid"; }
    }
    $source = file_get_contents(dirname(__DIR__) . '/plugins/flexicontent_fields/email/email.php');
    $start = strpos($source, '$url = \\Joomla\\CMS\\Router\\Route::_(');
    $end = strpos($source, "\$body = '';", (int) $start);
    if (!$start || !$end) throw new RuntimeException('Item link of the e-mail field missing');
    $item = (object) ['id' => 3, 'alias' => 'text', 'catid' => 7];
    eval(substr($source, $start, $end - $start));
    if ($url !== 'https://example.org/sub/index.php?id=3:text&cid=7') throw new RuntimeException("Wrong link: $url");
    echo "Item link of the e-mail field passed\n";
}
