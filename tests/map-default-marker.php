<?php
/**
 * The map module reads the size of the default marker image for the OpenStreetMap layer. A module that uses
 * "specific image" without an image (the state of a module that was never saved), or with an image that was
 * deleted later, must fall back to the default marker of the map instead of using the site folder as the image.
 * Runs the real getDefaultMarkerURL().
 */
namespace Joomla\CMS\Uri {
    class Uri { public static function root($pathonly = false) { return '/sub'; } }
}
namespace {
    $failures = 0;
    $check = static function ($ok, $label) use (&$failures) {
        if (!$ok) ++$failures;
        echo ($ok ? 'PASS ' : 'FAIL ') . $label . "\n";
    };

    $site = sys_get_temp_dir() . '/fc-map-marker-' . getmypid();
    mkdir($site . '/images', 0777, true);
    file_put_contents($site . '/images/pin.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='));
    define('JPATH_SITE', $site);
    define('FLEXI_CACHE', false);

    $source = file_get_contents(__DIR__ . '/../modules/mod_flexigooglemap/helper.php');
    $start  = strpos($source, 'public static function getDefaultMarkerURL(');
    $method = ''; $depth = 0; $opened = false;
    foreach (token_get_all('<?php ' . substr($source, $start)) as $token) {
        if (is_array($token) && $token[0] === T_OPEN_TAG) continue;
        $method .= is_array($token) ? $token[1] : $token;
        if ($token === '{') { ++$depth; $opened = true; }
        if ($token === '}' && --$depth === 0 && $opened) break;
    }
    eval('use Joomla\CMS\Uri\Uri; final class MapMarkerFixture { ' . $method . ' }');

    $params = static function (array $data) {
        return new class($data) {
            private $data;
            public function __construct(array $data) { $this->data = $data; }
            public function get($key, $default = null) { return array_key_exists($key, $this->data) ? $this->data[$key] : $default; }
        };
    };

    $warnings = array();
    set_error_handler(static function ($no, $message) use (&$warnings) { $warnings[] = $message; return true; });

    // [label, parameters, expected URL, expected width]
    $cases = array(
        array('module never saved, OpenStreetMap', array('mapapi' => 'openstreetmap'), null, 0),
        array('specific image without an image, OpenStreetMap', array('mapapi' => 'openstreetmap', 'markermode' => '0', 'markerimage' => ''), null, 0),
        array('specific image without an image, Google', array('mapapi' => 'googlemap', 'markermode' => '0', 'markerimage' => ''), null, 0),
        array('specific image that was deleted, OpenStreetMap', array('mapapi' => 'openstreetmap', 'markermode' => '0', 'markerimage' => 'images/gone.png'), null, 0),
        array('specific image, OpenStreetMap', array('mapapi' => 'openstreetmap', 'markermode' => '0', 'markerimage' => 'images/pin.png'), '/sub/images/pin.png', 1),
        array('specific image chosen with the image picker of Joomla, OpenStreetMap', array('mapapi' => 'openstreetmap', 'markermode' => '0', 'markerimage' => 'images/pin.png#joomlaImage://local-images/pin.png?width=1&height=1'), '/sub/images/pin.png#joomlaImage://local-images/pin.png?width=1&height=1', 1),
        array('specific image, Google', array('mapapi' => 'googlemap', 'markermode' => '0', 'markerimage' => 'images/pin.png'), '/sub/images/pin.png', 0),
        array('default marker of the map', array('mapapi' => 'openstreetmap', 'markermode' => '-1', 'markerimage' => 'images/pin.png'), null, 0),
        array('letter marker without an image', array('mapapi' => 'googlemap', 'markermode' => '1'), null, 0),
    );

    foreach ($cases as list($label, $data, $url, $width)) {
        $warnings = array();
        $w = $h = $ax = $ay = 0;
        $got = MapMarkerFixture::getDefaultMarkerURL($params($data), $w, $h, $ax, $ay);
        $check($got === $url && (int) $w === $width && !$warnings, $label . ': ' . var_export($got, true) . ', width ' . (int) $w . ($warnings ? ', warning: ' . $warnings[0] : ''));
    }

    restore_error_handler();
    unlink($site . '/images/pin.png'); rmdir($site . '/images'); rmdir($site);

    echo $failures ? "\n$failures FAILED\n" : "\nAll passed\n";
    exit($failures ? 1 : 0);
}
