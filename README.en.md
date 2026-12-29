IO_FLV
======

This is a library for interpreting and dumping FLV (Flash Video) files.
It reads the header and the sequence of tags (audio, video, script data), and decodes script data (AMF0) such as onMetaData into values.
IO_Bit is required. Not limited in use, free to copy and modify by MIT license.
Please contact me if it doesn't work in your environment or you want new features.

# License

MIT License

# Install

```
% composer require yoya/io_flv
```

# Usage

- flvdump.php (structure dump)

```
% php vendor/yoya/io_flv/sample/flvdump.php -f input.flv
Signature:FLV Version:1 Audio:1 Video:1 DataOffset:9
[0] PreviousTagSize:0 Filter:0 TagType:18(ScriptTag)
  DataSize:135 Timestamp:0 StreamID:0
  Type:2(String) Value:onMetaData
  Type:8(ECMA array) Length:6
  Name:duration: Value:
    Type:0(Number) Value:2.5
  Name:width: Value:
    Type:0(Number) Value:320
(omit)
[1] PreviousTagSize:146 Filter:0 TagType:9(VideoTag)
  DataSize:16 Timestamp:0 StreamID:0
FrameType:1(key frame (AVC, seekable)) CodecID:7(AVC)
AVCPacketType:0 CompositionTime:0
             0  1  2  3  4  5  6  7   8  9  a  b  c  d  e  f  0123456789abcdef
0x00000000  01 64 00 1e ff e1 00 00  01 00 00                  d              
[2] PreviousTagSize:27 Filter:0 TagType:8(AudioTag)
  DataSize:4 Timestamp:0 StreamID:0
SoundFormat:10(AAC) SoundRate:3(44 kHz)
SoundSize:1(16-bit samples) SoundType:1(Stereo sound)
AACPacketType:0
             0  1  2  3  4  5  6  7   8  9  a  b  c  d  e  f  0123456789abcdef
0x00000000  12 10                                                             
(omit)
```

For audio and video tags, the first 16 bytes of the body are shown as a hex dump.
With `-h`, the bytes of the header (up to DataOffset), of each tag (PreviousTagSize, 11-byte tag header and body) and of the final PreviousTagSize are also shown as hex dumps.

- flvrebuild.php (rebuild an FLV from the parsed structure)

```
% php vendor/yoya/io_flv/sample/flvrebuild.php -f input.flv > output.flv
```

- From PHP

```php
require_once 'IO/FLV.php';

$flv = new IO_FLV();
$flv->parse(file_get_contents('input.flv'));
foreach ($flv->TagList as $tag) {
    echo IO_FLV::getTagName($tag["TagType"]), " time:", $tag["Timestamp"];
    if (isset($tag["VideoTag"])) {
        $video = $tag["VideoTag"];
        echo " codec:", IO_FLV_Tag_Video::getVideoCodecIDName($video->CodecID);
        echo " bytes:", strlen($video->Data);
    } elseif (isset($tag["AudioTag"])) {
        $audio = $tag["AudioTag"];
        echo " format:", IO_FLV_Tag_Audio::getAudioFormatName($audio->SoundFormat);
        echo " bytes:", strlen($audio->SoundData);
    } elseif (isset($tag["ScriptTag"])) {
        $script = $tag["ScriptTag"];
        echo " ", $script->Name["Value"];             // onMetaData
        foreach ($script->Value["Value"] as $prop) {  // ECMA array
            echo " ", $prop["Name"], "=", $prop["Value"]["Value"];
        }
    }
    echo "\n";
}
```

```
ScriptTag time:0 onMetaData duration=2.5 width=320 height=240 videocodecid=7 audiocodecid=10 encoder=test
VideoTag time:0 codec:AVC bytes:11
AudioTag time:0 format:AAC bytes:2
VideoTag time:40 codec:AVC bytes:9
AudioTag time:23 format:AAC bytes:6
```

# Design overview

| Class | Role |
|---|---|
| `IO_FLV` | Entry point. Reads the header (`Signature`, `Version`, `TypeFlagsAudio`, `TypeFlagsVideo`, `DataOffset`) and the list of tags (`TagList`). `parse()`, `build()`, `dump()` |
| `IO_FLV_Tag_Audio` | Audio tag. `SoundFormat`, `SoundRate`, `SoundSize`, `SoundType`, and `AACPacketType` for AAC. The rest is `SoundData` |
| `IO_FLV_Tag_Video` | Video tag. `FrameType`, `CodecID`, and `AVCPacketType` and `CompositionTime` (signed 24-bit) for AVC. The rest is `Data` |
| `IO_FLV_Tag_Script` | Script data tag. Reads `Name` (onMetaData etc.) and `Value` as AMF0 values |
| `IO_Bit` (separate package) | Bit-level reading |

- Each element of `TagList` is an array with `PreviousTagSize`, `Filter`, `TagType`, `DataSize`, `Timestamp`, `TimestampExtended`, `StreamID`,
  and an `AudioTag` / `VideoTag` / `ScriptTag` object depending on the type. Other TagTypes keep the body as bytes in `Data`.
  The reserved bits of the tag header (first 2 bits) are kept in `Reserved`.
- An AMF0 value is an array `["Type" => type number, "Value" => value]`. The value of an ECMA array or an Object is a list of `["Name" => name, "Value" => AMF0 value]`, the value of a Strict array is a list of AMF0 values, and the value of a Date is `["DateTime" => milliseconds since 1970, "LocalDateTimeOffset" => minutes]`.
  Supported types: Number, Boolean, String, Object, Null, Undefined, Reference, ECMA array, Strict array, Date, Long string.
- After each tag, the position moves by `DataSize`, so the next tag is found even if the body is not fully parsed.
- Audio and video bodies (MP3, AAC, H.263, AVC, etc.) are not decoded; they are kept as bytes.
- If an exception occurs inside a tag, it is printed to standard error and reading stops there; the tags read so far stay in `TagList`.
  `parse()` throws only when the signature is not `FLV`.
- `build()` builds an FLV from the parsed structure and returns the bytes. DataOffset, DataSize and PreviousTagSize are recomputed from what is written.
  TypeFlags is made from `TypeFlagsAudio` / `TypeFlagsVideo`, keeping the other bits as read.
  Audio and video tags are written from their fields and `SoundData` / `Data`; script data tags are re-encoded as AMF0 (bytes after Value within DataSize are kept).
  The bytes between the header and DataOffset and after the last tag are written as they are.
  Without changes, the output is the same bytes as the input (except files whose PreviousTagSize is not 11 + DataSize of the previous tag).
- `build()` throws when `parse()` stopped midway, when a tag body was read beyond its DataSize, or when DataSize goes beyond the end of data.

# Known limitations

- AMF0 MovieClip, Unsupported, XML document, Typed object and AVM+ (AMF3) are not supported. A script data tag containing them stops reading at that tag.
- A tag with Filter 1 (encrypted) stops reading at that tag.
- An ECMA array is read with exactly the leading element count and then requires the end marker (`00 00 09`). A wrong count throws an exception.
- The Enhanced FLV (Enhanced RTMP) extended header (H.265, AV1, VP9, etc.) is not interpreted. A video tag with the extended header is still read as `FrameType` and `CodecID`, giving wrong values such as `FrameType:9 CodecID:0` (a PacketType of 4 is shown as On2 VP6, and 7 as AVC, in which case `AVCPacketType` and `CompositionTime` are read and `Data` is 4 bytes short). The audio extended header (SoundFormat 9) is likewise read as `SoundRate` and the other fields. Tags are delimited by `DataSize`, so the tag list is still read to the end.
- flvdump.php exits with 0 even when reading stopped midway.
- flvdump.php does not support standard input (`-f -`) (flvrebuild.php does).
- `Audio:` and `Video:` in the dump are empty when the flag is not set (not shown as 0).
- PHP 8.2 or later prints Deprecated messages for dynamic properties. `php -d error_reporting='E_ALL & ~E_DEPRECATED' ...` hides them.

# Test

```
% php tests/run.php
```

# Reference

- Adobe Flash Video File Format Specification
  - https://www.adobe.com/devnet/f4v.html

# More detail

- https://github.com/yoya/IO_FLV/wiki
- Illustrated FLV format: https://github.com/yoya/IO_FLV/wiki/FLV

## Where IO_Bit is used

The data offset in the header and PreviousTagSize are read with `getUI32BE()`, and the flags of audio and video tags are read bit by bit.

[IO_Bit Wiki](https://github.com/yoya/IO_Bit/wiki)
