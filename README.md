IO_FLV
======

English version: [README.en.md](README.en.md)

FLV (Flash Video) ファイルを解釈してダンプする為のライブラリです。
ヘッダとタグ (音声・動画・スクリプトデータ) の列を読み、onMetaData などのスクリプトデータ (AMF0) を値に直します。
IO_Bit が必要です。利用に制限はかけません。コピーも改変もご自由にどうぞ。MIT ライセンスにしました。
自分の環境だと動かないとか、機能が欲しいとかいった要望があれば連絡下さい。

# License

MIT License

# Install

```
% composer require yoya/io_flv
```

# Usage

- flvdump.php (構造のダンプ)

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

音声・動画タグは、中身の先頭 16 バイトを 16 進ダンプで表示します。
`-h` を付けると、ヘッダ (DataOffset まで)、各タグ (PreviousTagSize、11 バイトのタグヘッダ、中身)、最後の PreviousTagSize のバイト列も 16 進ダンプで表示します。

- flvrebuild.php (解釈した内容から FLV を組み立て直す)

```
% php vendor/yoya/io_flv/sample/flvrebuild.php -f input.flv > output.flv
```

- PHP から使う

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

# 設計概要

| クラス | 役割 |
|---|---|
| `IO_FLV` | 入口。ヘッダ (`Signature`, `Version`, `TypeFlagsAudio`, `TypeFlagsVideo`, `DataOffset`) とタグの列 (`TagList`) を読む。`parse()`, `build()`, `dump()` |
| `IO_FLV_Tag_Audio` | 音声タグ。`SoundFormat`, `SoundRate`, `SoundSize`, `SoundType`、AAC なら `AACPacketType`。残りは `SoundData` |
| `IO_FLV_Tag_Video` | 動画タグ。`FrameType`, `CodecID`、AVC なら `AVCPacketType` と `CompositionTime` (符号付き 24 ビット)。残りは `Data` |
| `IO_FLV_Tag_Script` | スクリプトデータタグ。`Name` (onMetaData など) と `Value` を AMF0 の値として読む |
| `IO_Bit` (別パッケージ) | ビット単位の読み込み |

- `TagList` の各要素は配列で、`PreviousTagSize`, `Filter`, `TagType`, `DataSize`, `Timestamp`, `TimestampExtended`, `StreamID` と、
  種類に応じて `AudioTag` / `VideoTag` / `ScriptTag` のオブジェクトを持つ。それ以外の TagType は中身をバイト列のまま `Data` に持つ。
  タグヘッダの予約ビット (先頭 2 ビット) は `Reserved` に持つ。
- AMF0 の値は `["Type" => 型番号, "Value" => 値]` の配列。ECMA array と Object の値は `["Name" => 名前, "Value" => AMF0 の値]` の列、Strict array の値は AMF0 の値の列、Date の値は `["DateTime" => 1970 年からのミリ秒, "LocalDateTimeOffset" => 分]`。
  対応する型は Number, Boolean, String, Object, Null, Undefined, Reference, ECMA array, Strict array, Date, Long string。
- 各タグは読み終えたあと `DataSize` の分だけ進めるので、中身の解釈が短くても次のタグの位置はずれない。
- 音声・動画の中身 (MP3, AAC, H.263, AVC など) は解釈せず、バイト列のまま持つ。
- タグの途中で例外が起きると、標準エラーに出してそこで読むのをやめ、それまでのタグを `TagList` に残す。
  `parse()` が例外を投げるのは、シグネチャが `FLV` でないときだけ。
- `build()` は解釈した内容から FLV を組み立てて、バイト列を返す。DataOffset、DataSize、PreviousTagSize は書き出す内容から計算し直す。
  TypeFlags は `TypeFlagsAudio` / `TypeFlagsVideo` から作り、他のビットは読んだ値のまま。
  音声・動画タグは各フィールドと `SoundData` / `Data` から、スクリプトデータタグは AMF0 に符号化し直して書く (Value の後ろ、DataSize の内側にあるバイト列はそのまま)。
  ヘッダと DataOffset の間、最後のタグの後ろのバイト列もそのまま書く。
  変更しなければ、読んだファイルと同じバイト列になる (PreviousTagSize が 11 + 直前のタグの DataSize になっていないファイルは除く)。
- `parse()` が途中で読むのをやめたとき、タグの中身が DataSize を越えて読まれたとき、DataSize がデータの終わりを越えるときは、`build()` は例外を投げる。

# 既知の制限

- AMF0 の MovieClip, Unsupported, XML document, Typed object, AVM+ (AMF3) には対応していない。これを含むスクリプトデータタグがあると、そのタグ以降は読まれない。
- Filter が 1 (暗号化) のタグがあると、そのタグ以降は読まれない。
- ECMA array は、先頭の要素数どおりに読んだあと終端 (`00 00 09`) を要求する。要素数が実際と違うと例外になる。
- Enhanced FLV (Enhanced RTMP による拡張。H.265、AV1、VP9 など) の拡張ヘッダは解釈しない。拡張ヘッダのある動画タグも先頭バイトを `FrameType` と `CodecID` として読むので、`FrameType:9 CodecID:0` のような誤った値になる (PacketType が 4 なら On2 VP6、7 なら AVC と表示され、7 のときは `AVCPacketType` と `CompositionTime` まで読むので `Data` が 4 バイト短くなる)。音声の拡張ヘッダ (SoundFormat 9) も、続くビットを `SoundRate` などとして読む。タグの区切りは `DataSize` で決まるので、タグの列は最後まで読める。
- 途中で読むのをやめても flvdump.php の終了コードは 0。
- flvdump.php は標準入力 (`-f -`) には対応していない (flvrebuild.php は対応している)。
- ダンプの `Audio:` `Video:` はフラグが立っていないと空になる (0 とは表示しない)。
- PHP 8.2 以降では動的プロパティの Deprecated メッセージが出る。`php -d error_reporting='E_ALL & ~E_DEPRECATED' ...` で消せる。

# Test

```
% php tests/run.php
```

# Reference

- Adobe Flash Video File Format Specification
  - https://www.adobe.com/devnet/f4v.html

# More detail

- https://github.com/yoya/IO_FLV/wiki
- FLV の形式の図解: https://github.com/yoya/IO_FLV/wiki/FLV

## IO_Bit の利用箇所

ヘッダのデータ開始位置や PreviousTagSize は `getUI32BE()` で読み、音声・動画タグのフラグにはビット単位の読み込みを使います。

[IO_Bit Wiki](https://github.com/yoya/IO_Bit/wiki)
