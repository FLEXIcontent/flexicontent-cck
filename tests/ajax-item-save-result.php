<?php
/** Exercise the message renderer without a Joomla installation. */
namespace Joomla\CMS {
    final class Factory {
        public static function getApplication() {
            return new class {
                public function getMessageQueue($clear) {
                    return [
                        ['type' => 'message', 'message' => 'Plugin finished'],
                        ['type' => 'error', 'message' => 'Cache purge failed'],
                    ];
                }
            };
        }
    }
}

namespace {
    define('_JEXEC', 1);
    define('JVERSION', '5.5.0');
    require dirname(__DIR__) . '/site/classes/helpers/html.php';

    foreach ([true, false, null] as $saved) {
        $html = $saved === null
            ? flexicontent_html::get_system_messages_html()
            : flexicontent_html::get_system_messages_html(false, $saved);
        $attr = $saved === null ? '' : ' data-fc-saved="' . (int) $saved . '"';
        if (strpos(trim($html), '<div id="fc_ajax_system_messages"' . $attr . '>') !== 0
            || strpos($html, 'Plugin finished') === false || strpos($html, 'Cache purge failed') === false) {
            throw new RuntimeException('Wrong AJAX result or missing plugin messages');
        }
    }
    echo "Item save results and legacy message rendering passed.\n";
}
