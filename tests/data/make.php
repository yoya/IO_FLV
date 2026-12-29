<?php
/*
 * generator of the synthetic test data (FLV)
 * usage: php tests/data/make.php
 *   writes every file in tests/data/ (byte-identical on each run)
 * ref) Adobe Flash Video File Format Specification Version 10.1, Annex E
 */

$dir = dirname(__FILE__);

// FLV header: Signature, Version, TypeFlags (audio:bit2, video:bit0), DataOffset
function flvHeader($flags, $extra = '') {
    return "FLV\x01".chr($flags).pack('N', 9 + strlen($extra)).$extra;
}

// FLVTAG, preceded by PreviousTagSize of the previous tag
function tag($prevSize, $type, $body, $timestamp = 0, $timestampExtended = 0, $filter = 0) {
    return pack('N', $prevSize).
        chr(($filter << 5) | $type).
        substr(pack('N', strlen($body)), 1).
        substr(pack('N', $timestamp), 1).
        chr($timestampExtended).
        "\0\0\0".  // StreamID
        $body;
}

// tags: list of [type, body, timestamp, timestampExtended, filter]
function flv($flags, $tags, $extra = '') {
    $data = flvHeader($flags, $extra);
    $prevSize = 0;
    foreach ($tags as $t) {
        $t += [2 => 0, 3 => 0, 4 => 0];
        $data .= tag($prevSize, $t[0], $t[1], $t[2], $t[3], $t[4]);
        $prevSize = 11 + strlen($t[1]);
    }
    return $data.pack('N', $prevSize);
}

// SCRIPTDATAVALUE (AMF0)
function amfNumber($v) { return "\x00".strrev(pack('d', $v)) ; }  // pack('d') is LE on this generator
function amfBool($v)   { return "\x01".chr($v ? 1 : 0); }
function amfString($s) { return "\x02".pack('n', strlen($s)).$s; }
function amfNull()     { return "\x05"; }
function amfUndef()    { return "\x06"; }
function amfRef($n)    { return "\x07".pack('n', $n); }
function amfLongString($s) { return "\x0c".pack('N', strlen($s)).$s; }
function amfEcma($props, $end = "\0\0\x09") {
    $data = "\x08".pack('N', count($props));
    foreach ($props as $name => $value) {
        $data .= pack('n', strlen($name)).$name.$value;
    }
    return $data.$end;
}

function amfObject($props) {
    $data = "\x03";
    foreach ($props as $name => $value) {
        $data .= pack('n', strlen($name)).$name.$value;
    }
    return $data."\0\0\x09";
}
function amfStrict($values) { return "\x0a".pack('N', count($values)).implode('', $values); }
function amfDate($ms, $offset) { return "\x0b".substr(amfNumber($ms), 1).pack('n', $offset & 0xffff); }

if (pack('S', 1) !== "\x01\x00") {
    fprintf(STDERR, "this generator assumes a little-endian host".PHP_EOL);
    exit(1);
}

$files = [];

/*
 * av.flv: audio + video, onMetaData, AVC / AAC / MP3 / VP6, an unknown tag
 */
$meta = amfString("onMetaData").amfEcma([
    "duration" => amfNumber(2.5),
    "width" => amfNumber(320),
    "height" => amfNumber(240),
    "framerate" => amfNumber(29.97),
    "stereo" => amfBool(true),
    "encoder" => amfString("make.php"),
]);
$avcSeq = "\x17\x00\x00\x00\x00"."\x01\x64\x00\x1e\xff\xe1\x00\x00\x01\x00\x00";
$avcNalu = "\x27\x01\xff\xff\xd8"."\x00\x00\x00\x02\x09\x10"; // inter frame, CompositionTime -40
$aacSeq = "\xaf\x00"."\x12\x10";        // AAC, 44kHz, 16bit, stereo, AudioSpecificConfig
$aacRaw = "\xaf\x01"."\x21\x00\x49\x90";
$mp3 = "\x2e"."\xff\xfb\x90\x00";        // MP3, 44kHz, 16bit, mono
$vp6 = "\x14"."\x00\x80\x00\x10\x0e";    // key frame, VP6
$unknown = "\x01\x02\x03";
$files['av.flv'] = flv(5, [
    [18, $meta],
    [9, $avcSeq],
    [8, $aacSeq],
    [9, $avcNalu, 40],
    [8, $aacRaw, 23],
    [8, $mp3, 0x123456, 0x01],
    [9, $vp6, 0xabcdef, 0x7f],
    [15, $unknown, 100],
]);

/*
 * audio.flv: audio only, DataOffset 13 (4 bytes after the header), PCM / Nellymoser / Speex
 */
$files['audio.flv'] = flv(4, [
    [8, "\x30"."\x00\x01\x02\x03"],       // LinearPCM LE, 5.5kHz, 8bit, mono
    [8, "\x67"."\x10\x20"],               // Nellymoser, 11kHz, 16bit, stereo
    [8, "\xb2"],                          // Speex, rate 0, 16bit, mono, no SoundData
], "\xde\xad\xbe\xef");

/*
 * script.flv: video flag only, every supported SCRIPTDATAVALUE type, nested ECMA array
 */
$script = amfString("onCuePoint").amfEcma([
    "num" => amfNumber(-1.25),
    "zero" => amfNumber(0),
    "t" => amfBool(true),
    "f" => amfBool(false),
    "str" => amfString("abc"),
    "empty" => amfString(""),
    "null" => amfNull(),
    "undef" => amfUndef(),
    "ref" => amfRef(0x0102),
    "long" => amfLongString("long string"),
    "nest" => amfEcma(["a" => amfNumber(1), "b" => amfEcma([])]),
]);
$files['script.flv'] = flv(1, [
    [18, $script],
    [18, amfString("second").amfNumber(65536)],
]);

/*
 * object.flv: Object (with an empty property name), Strict array and Date
 */
$files['object.flv'] = flv(5, [
    [18, amfString("onMetaData").amfEcma([
        "keyframes" => amfObject([
            "times" => amfStrict([amfNumber(0), amfNumber(2)]),
            "filepositions" => amfStrict([]),
        ]),
        "date" => amfDate(1000, -540),
        "obj" => amfObject(["" => amfNull()]),
    ])],
]);

/*
 * broken files: parse() stops at the broken tag and keeps the tags before it
 */
// the 4th tag (AVC NALU) is cut in the middle of its body
$files['truncated.flv'] = substr($files['av.flv'], 0, 9 + 4 + (11 + strlen($meta)) + 4 + (11 + strlen($avcSeq)) + 4 + (11 + strlen($aacSeq)) + 4 + 11 + 3);
// Unsupported (type 13) is not supported
$files['unsupported.flv'] = flv(5, [
    [9, $vp6],
    [18, amfString("onMetaData")."\x0d"],
    [9, $vp6],
]);
// ECMA array with a wrong end marker
$files['badend.flv'] = flv(5, [
    [9, $vp6],
    [18, amfString("onMetaData").amfEcma(["a" => amfNumber(1)], "\0\0\x08")],
    [9, $vp6],
]);
// Filter bit (encrypted) is set on the 2nd tag
$files['filter.flv'] = flv(5, [
    [9, $vp6],
    [8, $mp3, 0, 0, 1],
    [9, $vp6],
]);
// bad signature
$files['badsig.flv'] = "FLX".substr($files['audio.flv'], 3);

foreach ($files as $name => $data) {
    file_put_contents("$dir/$name", $data);
}
