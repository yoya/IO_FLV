<?php
/*
 * regression tests (no dependency)
 * usage: php tests/run.php
 *   IO_Bit is loaded from vendor/ (composer install) or include_path.
 */

// dynamic property deprecations (PHP 8.2+) are not tested here
error_reporting(E_ALL & ~E_DEPRECATED);

$root = dirname(dirname(__FILE__));
if (is_readable($root.'/vendor/autoload.php')) {
    require_once $root.'/vendor/autoload.php';
}
set_include_path($root.PATH_SEPARATOR.get_include_path());
require_once 'IO/FLV.php';

$failed = 0;
$passed = 0;

function check($name, $expect, $actual) {
    global $failed, $passed;
    if ($expect === $actual) {
        $passed++;
        return;
    }
    $failed++;
    echo "FAIL: $name".PHP_EOL;
    echo "  expect: ".var_export($expect, true).PHP_EOL;
    echo "  actual: ".var_export($actual, true).PHP_EOL;
}

function tag($type, $body) {
    return pack('N', 0).chr($type).substr(pack('N', strlen($body)), 1).
        "\0\0\0\0"."\0\0\0".$body;
}

function flv($tags) {
    return "FLV\x01\x05".pack('N', 9).$tags.pack('N', 0);
}

function parseFLV($data) {
    $flv = new IO_FLV();
    $flv->parse($data);
    return $flv;
}

function dumpOf($flv) {
    ob_start();
    $flv->dump();
    return ob_get_clean();
}

/*
 * Video tag dump: CompositionTime (AVC)
 */
$flv = parseFLV(flv(tag(9, "\x17\x01\x00\x01\x02"."\xAA\xBB")));
check('video dump CompositionTime', true,
      strpos(dumpOf($flv), "AVCPacketType:1 CompositionTime:258".PHP_EOL) !== false);

/*
 * Video tag: CompositionTime is SI24
 */
$flv = parseFLV(flv(tag(9, "\x17\x01\xff\xff\xff"."\xAA\xBB")));
check("video CompositionTime negative", -1, $flv->TagList[0]["VideoTag"]->CompositionTime);
check("video CompositionTime negative Data", "\xAA\xBB", $flv->TagList[0]["VideoTag"]->Data);

/*
 * sample/flvdump.php: stop on a parse error
 */
$tmpfile = tempnam(sys_get_temp_dir(), "flvtest");
file_put_contents($tmpfile, "NOTFLV....");
$cmd = escapeshellarg(PHP_BINARY)." -d log_errors=0 -d error_reporting=".(E_ALL & ~E_DEPRECATED)." -d include_path=".escapeshellarg(get_include_path()).
    " ".escapeshellarg($root."/sample/flvdump.php")." -f ".escapeshellarg($tmpfile)." 2>&1";
$output = array();
exec($cmd, $output, $status);
unlink($tmpfile);
check("flvdump bad signature exit code", 1, $status);
check("flvdump bad signature output", array("Not FLV FILE (bad signature)"), $output);

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
