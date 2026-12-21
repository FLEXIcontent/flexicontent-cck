<?php
/** Concurrent visitors asking for the same missing thumbnail should share a completed file. */
if (PHP_SAPI !== 'cli') exit;
$source = file_get_contents(dirname(__DIR__) . '/plugins/flexicontent_fields/image/image.php');
$start = strpos($source, 'private static function thumbnailFits(');
$end = strpos($source, "\n\t}", strpos($source, 'private static function generateThumbnailOnce(', $start));
eval('class ThumbnailLockTest {' . str_replace('private static function', 'public static function', substr($source, $start, $end - $start + 3)) . '}');
$geometry = [1,100,100,32,32];
function expectThumb($ok, $what) { if (!$ok) throw new RuntimeException($what); }
if (isset($argv[1])) {
    if (!preg_match('/^fc-thumb-test-[a-f0-9]{16}$/D', $argv[1])) exit(2);
    $dir = sys_get_temp_dir().'/'.$argv[1];
    $path = $dir.'/result.png';
    $write = static function () use ($dir, $path) {
        file_put_contents($dir.'/renders', "render\n", FILE_APPEND | LOCK_EX);
        usleep(180000);
        $tmp = $dir.'/output-'.getmypid().'.png';
        return imagepng(imagecreatetruecolor(32,32),$tmp) && @rename($tmp,$path);
    };
    $ok = $argv[2] === 'plain' ? $write() : ThumbnailLockTest::generateThumbnailOnce($path,$dir,$geometry,$write);
    exit($ok && getimagesize($path)[0] === 32 ? 0 : 1);
}
$name = 'fc-thumb-test-'.bin2hex(random_bytes(8));
$dir = sys_get_temp_dir().'/'.$name;
if (!mkdir($dir,0700)) throw new RuntimeException('Temporary directory unavailable');
try {
    $target = $dir.'/result.png';
    foreach (['plain','shared'] as $mode) {
        $workers = [];
        for ($i=0; $i<5; $i++) {
            $workers[] = proc_open([PHP_BINARY,__FILE__,$name,$mode], [], $pipes);
        }
        $results = array_map('proc_close',$workers);
        // Two simultaneous renames may collide on Windows in the unsynchronised control.
        $failed = count(array_filter($results));
        expectThumb($mode==='plain' ? $failed < 5 : $failed === 0, 'A shared thumbnail failed');
        $calls = count(file($dir.'/renders'));
        expectThumb($calls === ($mode==='plain' ? 5 : 1), 'Unexpected number of renders');
        echo $mode.' five workers, '.$calls." renders, ".$failed." failed\n";
        unlink($dir.'/renders');
        if ($mode==='plain') unlink($target);
    }
    $calls=0;
    $failure=static function () use (&$calls) { $calls++; return false; };
    expectThumb(!ThumbnailLockTest::generateThumbnailOnce($target,$dir,[1,100,100,20,20],$failure) && $calls===1,'Mismatched size retried');
    expectThumb(ThumbnailLockTest::generateThumbnailOnce($target,$dir,$geometry,$failure) && $calls===1,'Matching output retained');
    expectThumb(!ThumbnailLockTest::generateThumbnailOnce($target,null,$geometry,$failure) && $calls===2,'Missing lock storage falls back');
    expectThumb(ThumbnailLockTest::thumbnailFits([32,24],[0,100,80,32,32]),'Scale to one dimension');
    expectThumb(!ThumbnailLockTest::thumbnailFits([32,24],$geometry),'Crop needs both dimensions');
    echo "Thumbnail lock and dimensions passed\n";
} finally {
    foreach (array_diff(scandir($dir),['.','..']) as $file) unlink($dir.'/'.$file);
    rmdir($dir);
}
