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

function checkThrows($name, $func) {
    global $failed, $passed;
    try {
        $func();
    } catch (Exception $e) {
        $passed++;
        return $e;
    }
    $failed++;
    echo "FAIL: $name (no exception)".PHP_EOL;
    return null;
}

// warnings and notices (except deprecations) are failures
$warnings = array();
set_error_handler(function ($errno, $errstr, $errfile, $errline) {
    global $warnings;
    if ($errno & (E_DEPRECATED | E_USER_DEPRECATED)) {
        return true;
    }
    $warnings []= "$errstr at $errfile:$errline";
    return true;
});

// run php in a child process with a time limit, returns [status, stdout, stderr]
function runPHP($args) {
    $cmd = array('timeout', '20', PHP_BINARY, '-d', 'display_errors=stderr', '-d', 'log_errors=0',
                 '-d', 'error_reporting='.(E_ALL & ~E_DEPRECATED),
                 '-d', 'include_path='.get_include_path());
    $cmd = implode(' ', array_map('escapeshellarg', array_merge($cmd, $args)));
    $proc = proc_open($cmd, array(1 => array('pipe', 'w'), 2 => array('pipe', 'w')), $pipes);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return array(proc_close($proc), $stdout, $stderr);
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

/*
 * test data (tests/data/make.php)
 */
$datadir = $root.'/tests/data';

// tag header fields (Filter, TagType, DataSize, Timestamp, TimestampExtended, StreamID) of every tag
function tagHeaders($flv) {
    $list = array();
    foreach ($flv->TagList as $tag) {
        $list []= array($tag['PreviousTagSize'], $tag['Filter'], $tag['TagType'], $tag['DataSize'],
                        $tag['Timestamp'], $tag['TimestampExtended'], $tag['StreamID']);
    }
    return $list;
}

/*
 * av.flv: onMetaData, AVC, AAC, MP3, VP6 and an unknown tag
 */
$flv = parseFLV(file_get_contents("$datadir/av.flv"));
check("av Signature", "FLV", $flv->Signature);
check("av Version", 1, $flv->Version);
check("av TypeFlags", 5, $flv->TypeFlags);
check("av TypeFlagsAudio", true, $flv->TypeFlagsAudio);
check("av TypeFlagsVideo", true, $flv->TypeFlagsVideo);
check("av DataOffset", 9, $flv->DataOffset);
// PreviousTagSize = 11 + DataSize of the previous tag
check("av tag headers", array(
    array(0,   0, 18, 123, 0, 0, 0),
    array(134, 0,  9,  16, 0, 0, 0),
    array(27,  0,  8,   4, 0, 0, 0),
    array(15,  0,  9,  11, 40, 0, 0),
    array(22,  0,  8,   6, 23, 0, 0),
    array(17,  0,  8,   5, 0x123456, 1, 0),
    array(16,  0,  9,   6, 0xabcdef, 0x7f, 0),
    array(17,  0, 15,   3, 100, 0, 0),
), tagHeaders($flv));
$s = $flv->TagList[0]['ScriptTag'];
check("av script Name", array("Type" => 2, "Value" => "onMetaData"), $s->Name);
check("av script Value", array("Type" => 8, "Value" => array(
    array("Name" => "duration", "Value" => array("Type" => 0, "Value" => 2.5)),
    array("Name" => "width", "Value" => array("Type" => 0, "Value" => 320.0)),
    array("Name" => "height", "Value" => array("Type" => 0, "Value" => 240.0)),
    array("Name" => "framerate", "Value" => array("Type" => 0, "Value" => 29.97)),
    array("Name" => "stereo", "Value" => array("Type" => 1, "Value" => 1)),
    array("Name" => "encoder", "Value" => array("Type" => 2, "Value" => "make.php")),
)), $s->Value);
$v = $flv->TagList[1]['VideoTag'];
check("av AVC seq FrameType", 1, $v->FrameType);
check("av AVC seq CodecID", 7, $v->CodecID);
check("av AVC seq AVCPacketType", 0, $v->AVCPacketType);
check("av AVC seq CompositionTime", 0, $v->CompositionTime);
check("av AVC seq Data", "\x01\x64\x00\x1e\xff\xe1\x00\x00\x01\x00\x00", $v->Data);
$a = $flv->TagList[2]['AudioTag'];
check("av AAC seq fields", array(10, 3, 1, 1, 0),
      array($a->SoundFormat, $a->SoundRate, $a->SoundSize, $a->SoundType, $a->AACPacketType));
check("av AAC seq SoundData", "\x12\x10", $a->SoundData);
$v = $flv->TagList[3]['VideoTag'];
check("av AVC NALU FrameType", 2, $v->FrameType);
check("av AVC NALU AVCPacketType", 1, $v->AVCPacketType);
check("av AVC NALU CompositionTime", -40, $v->CompositionTime);
check("av AVC NALU Data", "\x00\x00\x00\x02\x09\x10", $v->Data);
$a = $flv->TagList[4]['AudioTag'];
check("av AAC raw AACPacketType", 1, $a->AACPacketType);
check("av AAC raw SoundData", "\x21\x00\x49\x90", $a->SoundData);
$a = $flv->TagList[5]['AudioTag'];
check("av MP3 fields", array(2, 3, 1, 0), array($a->SoundFormat, $a->SoundRate, $a->SoundSize, $a->SoundType));
check("av MP3 no AACPacketType", false, isset($a->AACPacketType));
check("av MP3 SoundData", "\xff\xfb\x90\x00", $a->SoundData);
$v = $flv->TagList[6]['VideoTag'];
check("av VP6 FrameType", 1, $v->FrameType);
check("av VP6 CodecID", 4, $v->CodecID);
check("av VP6 no AVC fields", false, isset($v->AVCPacketType) || isset($v->CompositionTime));
check("av VP6 Data", "\x00\x80\x00\x10\x0e", $v->Data);
check("av unknown tag has no body object", array(), array_intersect(array_keys($flv->TagList[7]), array('AudioTag', 'VideoTag', 'ScriptTag')));

$out = dumpOf($flv);
check("av dump header", 0, strpos($out, "Signature:FLV Version:1 Audio:1 Video:1 DataOffset:9".PHP_EOL));
foreach (array("[0] PreviousTagSize:0 Filter:0 TagType:18(ScriptTag)",
               "  Type:2(String) Value:onMetaData",
               "  Type:8(ECMA array) Length:6",
               "    Type:0(Number) Value:29.97",
               "FrameType:2(inter frame (AVC, non-seekable)) CodecID:7(AVC)",
               "AVCPacketType:1 CompositionTime:-40",
               "SoundFormat:10(AAC) SoundRate:3(44 kHz)",
               "SoundFormat:2(MP3) SoundRate:3(44 kHz)",
               "Timestamp:1193046 TimestampExtended:1 StreamID:0",
               "CodecID:4(On2 VP6)",
               "[7] PreviousTagSize:17 Filter:0 TagType:15(UnknownTag)") as $line) {
    check("av dump: $line", true, strpos($out, $line) !== false);
}
check("av dump TimestampExtended only when > 0", 2, substr_count($out, "TimestampExtended:"));

/*
 * audio.flv: audio flag only, DataOffset 13, PCM / Nellymoser / Speex (empty SoundData)
 */
$flv = parseFLV(file_get_contents("$datadir/audio.flv"));
check("audio TypeFlags", array(4, true, false), array($flv->TypeFlags, $flv->TypeFlagsAudio, $flv->TypeFlagsVideo));
check("audio DataOffset", 13, $flv->DataOffset);
check("audio tag headers", array(
    array(0,  0, 8, 5, 0, 0, 0),
    array(16, 0, 8, 3, 0, 0, 0),
    array(14, 0, 8, 1, 0, 0, 0),
), tagHeaders($flv));
$fields = array();
foreach ($flv->TagList as $tag) {
    $a = $tag['AudioTag'];
    $fields []= array($a->SoundFormat, $a->SoundRate, $a->SoundSize, $a->SoundType, $a->SoundData);
}
check("audio fields", array(
    array(3, 0, 0, 0, "\x00\x01\x02\x03"),
    array(6, 1, 1, 1, "\x10\x20"),
    array(11, 0, 1, 0, ""),
), $fields);
$out = dumpOf($flv);
check("audio dump header", 0, strpos($out, "Signature:FLV Version:1 Audio:1 Video: DataOffset:13".PHP_EOL));
check("audio dump Speex", true, strpos($out, "SoundFormat:11(Speex)") !== false);
check("audio dump mono / 8-bit", true, strpos($out, "SoundSize:0(8-bit samples) SoundType:0(Mono sound)") !== false);

/*
 * audio format names (spec: 4 = Nellymoser 16 kHz mono, 5 = Nellymoser 8 kHz mono)
 */
check("audio format name 4", "Nellymoser 16 kHz mono", IO_FLV_Tag_Audio::getAudioFormatName(4));
check("audio format name 5", "Nellymoser 8 kHz mono", IO_FLV_Tag_Audio::getAudioFormatName(5));
check("audio format name 15", "Device-specific sound", IO_FLV_Tag_Audio::getAudioFormatName(15));
check("audio format name unknown", "UnknownFormat", IO_FLV_Tag_Audio::getAudioFormatName(12));

/*
 * script.flv: every supported SCRIPTDATAVALUE type, nested and empty ECMA arrays
 */
$flv = parseFLV(file_get_contents("$datadir/script.flv"));
check("script TypeFlags", array(1, false, true), array($flv->TypeFlags, $flv->TypeFlagsAudio, $flv->TypeFlagsVideo));
check("script tag headers", array(
    array(0,   0, 18, 163, 0, 0, 0),
    array(174, 0, 18, 18, 0, 0, 0),
), tagHeaders($flv));
$s = $flv->TagList[0]['ScriptTag'];
check("script Name", array("Type" => 2, "Value" => "onCuePoint"), $s->Name);
check("script Value", array("Type" => 8, "Value" => array(
    array("Name" => "num", "Value" => array("Type" => 0, "Value" => -1.25)),
    array("Name" => "zero", "Value" => array("Type" => 0, "Value" => 0.0)),
    array("Name" => "t", "Value" => array("Type" => 1, "Value" => 1)),
    array("Name" => "f", "Value" => array("Type" => 1, "Value" => 0)),
    array("Name" => "str", "Value" => array("Type" => 2, "Value" => "abc")),
    array("Name" => "empty", "Value" => array("Type" => 2, "Value" => "")),
    array("Name" => "null", "Value" => array("Type" => 5, "Value" => null)),
    array("Name" => "undef", "Value" => array("Type" => 6, "Value" => null)),
    array("Name" => "ref", "Value" => array("Type" => 7, "Value" => 0x0102)),
    array("Name" => "long", "Value" => array("Type" => 12, "Value" => "long string")),
    array("Name" => "nest", "Value" => array("Type" => 8, "Value" => array(
        array("Name" => "a", "Value" => array("Type" => 0, "Value" => 1.0)),
        array("Name" => "b", "Value" => array("Type" => 8, "Value" => array())),
    ))),
)), $s->Value);
$s = $flv->TagList[1]['ScriptTag'];
check("script 2nd", array(array("Type" => 2, "Value" => "second"), array("Type" => 0, "Value" => 65536.0)),
      array($s->Name, $s->Value));
$out = dumpOf($flv);
foreach (array("  Type:8(ECMA array) Length:11",
               "    Type:5(Null) ".PHP_EOL,
               "    Type:6(Undefined) ".PHP_EOL,
               "    Type:7(Reference) Value:258",
               "    Type:12(Long string) Value:long string",
               "  Name:nest: Value:".PHP_EOL."    Type:8(ECMA array) Length:2",
               "    Name:b: Value:".PHP_EOL."      Type:8(ECMA array) Length:0",
               "  Type:0(Number) Value:65536") as $line) {
    check("script dump: ".trim($line), true, strpos($out, $line) !== false);
}

/*
 * object.flv: Object, Strict array, Date
 */
$data = file_get_contents("$datadir/object.flv");
$flv = parseFLV($data);
$n = function ($v) { return array("Type" => 0, "Value" => $v); };
check("object Value", array("Type" => 8, "Value" => array(
    array("Name" => "keyframes", "Value" => array("Type" => 3, "Value" => array(
        array("Name" => "times", "Value" => array("Type" => 10, "Value" => array($n(0.0), $n(2.0)))),
        array("Name" => "filepositions", "Value" => array("Type" => 10, "Value" => array())),
    ))),
    array("Name" => "date", "Value" => array("Type" => 11, "Value" => array("DateTime" => 1000.0, "LocalDateTimeOffset" => -540))),
    array("Name" => "obj", "Value" => array("Type" => 3, "Value" => array(
        array("Name" => "", "Value" => array("Type" => 5, "Value" => null)),
    ))),
)), $flv->TagList[0]['ScriptTag']->Value);
$out = dumpOf($flv);
foreach (array("    Type:3(Object) ".PHP_EOL,
               "      Type:10(Strict array) Length:2",
               "        Type:0(Number) Value:2".PHP_EOL,
               "    Type:11(Date) DateTime:1000 LocalDateTimeOffset:-540") as $line) {
    check("object dump: ".trim($line), true, strpos($out, $line) !== false);
}
check("build round trip object.flv", bin2hex($data), bin2hex($flv->build()));
foreach (array("Object without end marker" => "\x03\x00\x01a\x05",
               "Strict array count beyond the end" => "\x0a\xff\xff\xff\xff\x05",
               "short Date" => "\x0b\x00\x00") as $name => $value) {
    checkThrows("script throws: $name", function () use ($value) {
        $bit = new IO_Bit();
        $bit->input($value);
        $s = new IO_FLV_Tag_Script();
        $s->parseScriptDataValue($bit);
    });
}

/*
 * unknown AMF0 type name
 */
check("script type name unknown", "UnknownType", IO_FLV_Tag_Script::getScriptTypeName(13));
$e = checkThrows("script unknown type throws", function () {
    $bit = new IO_Bit();
    $bit->input("\x0d");
    $s = new IO_FLV_Tag_Script();
    $s->parseScriptDataValue($bit);
});
check("script unknown type message", "Unknown Type:13(UnknownType)", $e ? $e->getMessage() : null);

/*
 * broken files: parse() stops at the broken tag, keeps the tags before it
 * and reports the error on STDERR (checked in a child process)
 */
$code = 'require "IO/FLV.php"; $f = new IO_FLV(); $f->parse(file_get_contents($argv[1])); '.
    'foreach ($f->TagList as $t) { echo $t["TagType"], ","; } echo PHP_EOL; ob_start(); $f->dump(); ob_end_clean(); echo "done\n";';
foreach (array('truncated.flv' => array("18,9,8,", "IO_Bit_Exception: getUIBit"),
               'unsupported.flv' => array("9,", "Unknown Type:13(UnknownType)"),
               'badend.flv' => array("9,", "Illegal DataObjectEnd:0,0,8"),
               'filter.flv' => array("9,", "Filter:1 not implemented yet.")) as $file => $expect) {
    list($status, $stdout, $stderr) = runPHP(array('-r', $code, "$datadir/$file"));
    check("$file exit status", 0, $status);
    check("$file tags before the error", $expect[0].PHP_EOL."done".PHP_EOL, $stdout);
    check("$file error on STDERR", true, strpos($stderr, $expect[1]) !== false);
    check("$file no warnings", false, (bool)preg_match('/(Warning|Notice|Fatal)/', $stderr));
}
$e = checkThrows("badsig.flv throws", function () use ($datadir) {
    parseFLV(file_get_contents("$datadir/badsig.flv"));
});
check("badsig.flv message", "Not FLV FILE (bad signature)", $e ? $e->getMessage() : null);
checkThrows("empty input throws", function () { parseFLV(""); });
checkThrows("header only (5 bytes) throws", function () { parseFLV("FLV\x01\x05"); });
$flv = parseFLV("FLV\x01\x05".pack('N', 9));
check("header without body has no tags", array(), $flv->TagList);

/*
 * sample/flvdump.php on the test data
 */
foreach (array('av.flv', 'audio.flv', 'script.flv') as $file) {
    list($status, $stdout, $stderr) = runPHP(array($root.'/sample/flvdump.php', '-f', "$datadir/$file"));
    check("flvdump $file exit status", 0, $status);
    check("flvdump $file no STDERR", "", $stderr);
    check("flvdump $file output", true, strpos($stdout, "Signature:FLV Version:1") === 0);
}
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/flvdump.php', '-h', '-f', "$datadir/av.flv"));
check("flvdump -h exit status", 0, $status);
check("flvdump -h no STDERR", "", $stderr);
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/flvdump.php'));
check("flvdump without -f exit status", 1, $status);
check("flvdump without -f usage", true, strpos($stdout, "Usage:") === 0);

// FLV with consistent PreviousTagSize (tag() above writes 0)
function flvTags($bodies) {
    $data = "FLV\x01\x05".pack('N', 9);
    $prev = 0;
    foreach ($bodies as $tb) {
        $data .= pack('N', $prev).chr($tb[0]).substr(pack('N', strlen($tb[1])), 1)."\0\0\0\0\0\0\0".$tb[1];
        $prev = 11 + strlen($tb[1]);
    }
    return $data.pack('N', $prev);
}

/*
 * build(): round trip of every valid file
 */
foreach (array('av.flv', 'audio.flv', 'script.flv') as $file) {
    $data = file_get_contents("$datadir/$file");
    check("build round trip $file", bin2hex($data), bin2hex(parseFLV($data)->build()));
}
foreach (array("header only" => "FLV\x01\x05".pack('N', 9),
               "no final PreviousTagSize" => substr(flvTags(array(array(9, "\x14\x00"))), 0, -4),
               "bytes after the final PreviousTagSize" => flvTags(array(array(9, "\x14\x00")))."\xaa\xbb\xcc",
               "reserved bits" => "FLV\x01\xfd".pack('N', 9).pack('N', 0)."\xc9\0\0\x01\0\0\0\0\0\0\0\x14".pack('N', 12),
               "AMF0 NaN payload, -0, bytes after Value" =>
                   flvTags(array(array(18, "\x02\x00\x01a"."\x08\0\0\0\x02"."\0\x01n\x00\x7f\xf0\0\0\0\0\0\x01"."\0\x01z\x00\x80\0\0\0\0\0\0\0"."\0\0\x09"."\xde\xad"))),
               "two tags" => flvTags(array(array(9, "\x14\x00"), array(8, "\x2e\xff"))),
         ) as $name => $data) {
    check("build round trip: $name", bin2hex($data), bin2hex(parseFLV($data)->build()));
}
$flv = parseFLV(flv(tag(18, "\x02\x00\x01a"."\x00\x80\0\0\0\0\0\0\0"."\xde\xad")));
check("script trailing bytes kept", "\xde\xad", $flv->TagList[0]['ScriptTag']->_trailingData);
check("unknown tag Data", "\x01\x02\x03", parseFLV(file_get_contents("$datadir/av.flv"))->TagList[7]['Data']);

/*
 * build(): edit, then build recomputes DataOffset, DataSize and PreviousTagSize
 */
$flv = parseFLV(file_get_contents("$datadir/audio.flv"));
$flv->_headerExtra = "";                       // drop the 4 bytes after the header
$flv->TagList[0]['AudioTag']->SoundData = "0123456789";  // 4 -> 10 bytes
$flv->TypeFlags = 0xf4;                        // reserved bits are kept
$flv->TypeFlagsAudio = false;
$flv->TypeFlagsVideo = true;
$flv2 = parseFLV($flv->build());
check("edit: DataOffset", 9, $flv2->DataOffset);
check("edit: TypeFlags", 0xf1, $flv2->TypeFlags);
check("edit: tag headers", array(
    array(0,  0, 8, 11, 0, 0, 0),
    array(22, 0, 8, 3, 0, 0, 0),
    array(14, 0, 8, 1, 0, 0, 0),
), tagHeaders($flv2));
check("edit: SoundData", "0123456789", $flv2->TagList[0]['AudioTag']->SoundData);
check("edit: final PreviousTagSize", pack('N', 12), substr($flv->build(), -4));
$flv = parseFLV(file_get_contents("$datadir/av.flv"));
$flv->TagList[0]['ScriptTag']->Value['Value'][5]['Value']['Value'] = "a longer encoder name";
$flv->TagList[3]['VideoTag']->CompositionTime = -1;
$flv2 = parseFLV($flv->build());
check("edit script: DataSize", 123 + 13, $flv2->TagList[0]['DataSize']);
check("edit script: next PreviousTagSize", 134 + 13, $flv2->TagList[1]['PreviousTagSize']);
check("edit script: Value", $flv->TagList[0]['ScriptTag']->Value, $flv2->TagList[0]['ScriptTag']->Value);
check("edit video: CompositionTime", -1, $flv2->TagList[3]['VideoTag']->CompositionTime);

/*
 * build(): throws what it cannot carry over
 */
foreach (array('truncated.flv', 'unsupported.flv', 'badend.flv', 'filter.flv') as $file) {
    list($status, $stdout, $stderr) = runPHP(array('-r', 'require "IO/FLV.php"; $f = new IO_FLV(); $f->parse(file_get_contents($argv[1])); '.
        'try { $f->build(); echo "built"; } catch (Exception $e) { echo $e->getMessage(); }', "$datadir/$file"));
    check("build throws after a parse error: $file", true, strpos($stdout, "build: parse stopped at tag ") === 0);
}
foreach (array("DataSize shorter than the AAC header" => flv(tag(8, "\xaf")),
               "DataSize beyond the end" => substr(flv(tag(15, "\x01\x02\x03")), 0, -5),
               "DataOffset less than 9" => "FLV\x01\x05".pack('N', 5),
         ) as $name => $data) {
    $flv = parseFLV($data);
    $e = checkThrows("build throws: $name", function () use ($flv) { $flv->build(); });
}
$flv = parseFLV(flv(tag(18, "\x02\x00\x01a\x05")));
$flv->TagList[0]['ScriptTag']->Name['Value'] = str_repeat("x", 0x10000);
checkThrows("build throws: AMF0 String longer than 65535", function () use ($flv) { $flv->build(); });

/*
 * dump -h: hexdump of the header, of each tag (PreviousTagSize + header + body)
 * and of the final PreviousTagSize, in addition to the 16-byte payload dumps
 */
$hexHeader = "             0  1  2  3  4  5  6  7   8  9  a  b  c  d  e  f  0123456789abcdef".PHP_EOL;
$flv = parseFLV(file_get_contents("$datadir/audio.flv"));
$plain = dumpOf($flv);
ob_start();
$flv->dump(array('hexdump' => true));
$hex = ob_get_clean();
check("dump without -h: payload hexdumps only", 3, substr_count($plain, $hexHeader));
check("dump -h: header + 3 tags + end + 3 payloads", 8, substr_count($hex, $hexHeader));
check("dump -h header bytes", true,
      strpos($hex, "DataOffset:13".PHP_EOL.$hexHeader."0x00000000  46 4c 56 01 04 00 00 00  0d de ad be ef") !== false);
check("dump -h first tag from its PreviousTagSize", true,
      strpos($hex, "0x00000010  00 08 00 00 05 00 00 00  00 00 00 00 30 00 01 02") !== false);
check("dump -h final PreviousTagSize", true,
      strpos($hex, "PreviousTagSize:12".PHP_EOL.$hexHeader."0x00000040           00 00 00 0c") !== false);
// without the hexdump blocks and the final PreviousTagSize line, both dumps are the same
function stripHexdump($out) {
    return preg_replace('/^( {13}0  1  2 .*|0x[0-9a-f]{8} .*|PreviousTagSize:\d+)\n/m', '', $out);
}
check("dump -h = dump + hexdump blocks", stripHexdump($plain), stripHexdump($hex));
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/flvdump.php', '-h', '-f', "$datadir/av.flv"));
check("flvdump -h hexdump of the header", true,
      strpos($stdout, "DataOffset:9".PHP_EOL.$hexHeader."0x00000000  46 4c 56 01 05 00 00 00  09") === 0 + strlen("Signature:FLV Version:1 Audio:1 Video:1 "));
check("flvdump -h a hexdump per tag", 1 + 8 + 1 + 6, substr_count($stdout, $hexHeader));
list($status, $stdout2, $stderr) = runPHP(array($root.'/sample/flvdump.php', '-f', "$datadir/av.flv"));
check("flvdump without -h: payload hexdumps only", 6, substr_count($stdout2, $hexHeader));

/*
 * sample/flvrebuild.php
 */
$data = file_get_contents("$datadir/av.flv");
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/flvrebuild.php', '-f', "$datadir/av.flv"));
check("flvrebuild exit status", 0, $status);
check("flvrebuild output", bin2hex($data), bin2hex($stdout));
check("flvrebuild no STDERR", "", $stderr);
$cmd = escapeshellarg(PHP_BINARY)." -d error_reporting=".(E_ALL & ~E_DEPRECATED)." -d include_path=".escapeshellarg(get_include_path()).
    " ".escapeshellarg($root."/sample/flvrebuild.php")." -f - < ".escapeshellarg("$datadir/script.flv");
check("flvrebuild -f - (stdin)", bin2hex(file_get_contents("$datadir/script.flv")), bin2hex(shell_exec($cmd)));
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/flvrebuild.php', '-f', "$datadir/unsupported.flv"));
check("flvrebuild error exit status", 1, $status);
check("flvrebuild error no output", "", $stdout);
check("flvrebuild error message", true, strpos($stderr, "build: parse stopped at tag 1: Unknown Type:13(UnknownType)") !== false);
list($status, $stdout, $stderr) = runPHP(array($root.'/sample/flvrebuild.php'));
check("flvrebuild without -f exit status", 1, $status);
check("flvrebuild without -f usage", true, strpos($stdout, "Usage:") === 0);

check("video FrameType 4 name", "generated key frame (reserved for server use only)", IO_FLV_Tag_Video::getVideoFrameTypeName(4));
check("no warnings in this process", array(), $warnings);

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
