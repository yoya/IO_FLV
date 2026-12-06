<?php

/*
  IO_FLV class - v3.0.0
  (c) 2019/08/08 yoya@awm.jp
  ref) https://www.adobe.com/devnet/f4v.html
 */

if (is_readable('vendor/autoload.php')) {
    require 'vendor/autoload.php';
} else {
    require_once 'IO/Bit.php';
    require_once 'IO/FLV/Tag/Audio.php';
    require_once 'IO/FLV/Tag/Video.php';
    require_once 'IO/FLV/Tag/Script.php';
}

class IO_FLV {
    static function getTagName($tagType) {
        static $tagNameTable = [
            8 => "AudioTag",
            9 => "VideoTag",
            18 => "ScriptTag",
        ];
        if (isset($tagNameTable[$tagType])) {
            return $tagNameTable[$tagType];
        }
        return "UnknownTag";
    }
    var $_flvdata = null;
    var $_headerExtra = null;   // bytes between the 9-byte header and DataOffset
    var $_tagRanges = [];       // [offset, length] of each parsed tag (from its PreviousTagSize)
    var $_tail = null;          // bytes after the last tag (final PreviousTagSize, ...)
    var $_tailOffset = null;
    var $_buildError = null;    // why build() cannot reproduce the parsed input
    function parse($flvdata) {
        $this->_flvdata = $flvdata;
        $this->_headerExtra = null;
        $this->_tagRanges = [];
        $this->_tail = null;
        $this->_tailOffset = null;
        $this->_buildError = null;
        $bitin = new IO_Bit();
        $bitin->input($flvdata);
        $this->Signature = $bitin->getData(3);
        if ($this->Signature !== "FLV") {
            throw new Exception ("Not FLV FILE (bad signature)");
        }
        $this->Version = $bitin->getUI8();
        $this->TypeFlags = $bitin->getUI8();
        $this->TypeFlagsAudio = ($this->TypeFlags & 4)?true:false;
        $this->TypeFlagsVideo = ($this->TypeFlags & 1)?true:false;
        $this->DataOffset = $bitin->getUI32BE();
        if ($this->DataOffset < 9) {
            $this->_buildError = "DataOffset:{$this->DataOffset} is less than the header size 9";
        } elseif ($this->DataOffset > strlen($flvdata)) {
            $this->_buildError = "DataOffset:{$this->DataOffset} is beyond the end of data";
        } else {
            $this->_headerExtra = substr($flvdata, 9, $this->DataOffset - 9);
        }
        $bitin->setOffset($this->DataOffset, 0);
        $tagList = [];
        while ($bitin->hasNextData(8)) {
            list($tagOffset, $dummy) = $bitin->getOffset();
            try {
                $tag = $this->parseTag($bitin);
            } catch (Exception $e) {
                fprintf(STDERR, $e);
                if (is_null($this->_buildError)) {
                    $this->_buildError = "parse stopped at tag ".count($tagList).": ".$e->getMessage();
                }
                break;
            }
            $this->_tagRanges []= [$tagOffset, 4 + 11 + $tag["DataSize"]];
            $tagList []= $tag;
        }
        if (is_null($this->_buildError)) {
            list($this->_tailOffset, $dummy) = $bitin->getOffset();
            $this->_tail = (string) substr($flvdata, $this->_tailOffset);
        }
        $this->TagList =  $tagList;
    }
    function parseTag($bitin) {
        $PreviousTagSize = $bitin->getUI32BE();
        $Reserved = $bitin->getUIBits(2);  // xx......
        $Filter = $bitin->getUIBit();      // ..x.....
        $TagType = $bitin->getUIBits(5);   // ...xxxxx
        $DataSize = $bitin->getUIBits(24);
        $Timestamp = $bitin->getUIBits(24);
        $TimestampExtended = $bitin->getUI8();
        $StreamID = $bitin->getUIBits(24);
        $tag = ['PreviousTagSize' => $PreviousTagSize,
                'Reserved' => $Reserved,
                'Filter' => $Filter, 'TagType' => $TagType,
                'DataSize' => $DataSize,
                'Timestamp' => $Timestamp,
                'TimestampExtended' => $TimestampExtended,
                'StreamID' => $StreamID];
        list($dataStartOffset, $dummy) = $bitin->getOffset();
        switch ($TagType) {
        case 8: // Audio Tag
            $audioTag = new IO_FLV_Tag_Audio();
            $audioTag->parse($bitin, $DataSize);
            $tag['AudioTag'] = $audioTag;
            break;
        case 9: // Video Tag
            $videoTag = new IO_FLV_Tag_Video();
            $videoTag->parse($bitin, $DataSize);
            $tag['VideoTag'] = $videoTag;
            break;
        case 18: // Script Tag
            $scriptTag = new IO_FLV_Tag_Script();
            $scriptTag->parse($bitin, $DataSize);
            $tag['ScriptTag'] = $scriptTag;
            break;
        default:
            $tag['Data'] = (string) substr($this->_flvdata, $dataStartOffset, $DataSize);
            break;
        }
        if ($Filter > 0) {
            throw new Exception("Filter:$Filter not implemented yet.");
        }
        list($bodyEndOffset, $dummy) = $bitin->getOffset();
        if (is_null($this->_buildError)) {
            if ($bodyEndOffset > $dataStartOffset + $DataSize) {
                $this->_buildError = "tag body is read beyond DataSize:$DataSize";
            } elseif ($dataStartOffset + $DataSize > strlen($this->_flvdata)) {
                $this->_buildError = "tag body DataSize:$DataSize is beyond the end of data";
            }
        }
        $bitin->setOffset($dataStartOffset + $DataSize, 0);
        return $tag;
    }
    function build($opts = []) {
        if (! is_null($this->_buildError)) {
            throw new Exception("build: ".$this->_buildError);
        }
        $writer = new IO_Bit();
        $writer->putData($this->Signature);
        $writer->putUI8($this->Version);
        $typeFlags = isset($this->TypeFlags) ? ($this->TypeFlags & ~5) : 0;
        if (! empty($this->TypeFlagsAudio)) {
            $typeFlags |= 4;
        }
        if (! empty($this->TypeFlagsVideo)) {
            $typeFlags |= 1;
        }
        $writer->putUI8($typeFlags);
        $headerExtra = is_null($this->_headerExtra) ? "" : $this->_headerExtra;
        $writer->putUI32BE(9 + strlen($headerExtra));
        $writer->putData($headerExtra);
        $previousTagSize = 0;
        foreach ($this->TagList as $idx => $tag) {
            switch ($tag["TagType"]) {
            case 8: // Audio Tag
                $body = $tag['AudioTag']->build();
                break;
            case 9: // Video Tag
                $body = $tag['VideoTag']->build();
                break;
            case 18: // Script Tag
                $body = $tag['ScriptTag']->build();
                break;
            default:
                if (! isset($tag['Data'])) {
                    throw new Exception("build: tag $idx: TagType:{$tag['TagType']} has no Data");
                }
                $body = $tag['Data'];
                break;
            }
            $dataSize = strlen($body);
            if ($dataSize > 0xffffff) {
                throw new Exception("build: tag $idx: DataSize:$dataSize is too large");
            }
            $writer->putUI32BE($previousTagSize);
            $writer->putUIBits(isset($tag['Reserved']) ? $tag['Reserved'] : 0, 2);
            $writer->putUIBit($tag['Filter']);
            $writer->putUIBits($tag['TagType'], 5);
            $writer->putUIBits($dataSize, 24);
            $writer->putUIBits($tag['Timestamp'], 24);
            $writer->putUI8($tag['TimestampExtended']);
            $writer->putUIBits($tag['StreamID'], 24);
            $writer->putData($body);
            $previousTagSize = 11 + $dataSize;
        }
        if (is_null($this->_tail) || (strlen($this->_tail) >= 4)) {
            $writer->putUI32BE($previousTagSize);
            if (! is_null($this->_tail)) {
                $writer->putData(substr($this->_tail, 4));
            }
        } else { // no complete final PreviousTagSize in the input
            $writer->putData($this->_tail);
        }
        return $writer->output();
    }
    function dump($opts = []) {
        $hexdump = ! empty($opts['hexdump']);
        if ($hexdump) {
            $bitio = new IO_Bit();
            $bitio->input($this->_flvdata);
        }
        echo "Signature:".$this->Signature." ";
        echo "Version:".$this->Version." ";
        echo "Audio:".$this->TypeFlagsAudio." ";
        echo "Video:".$this->TypeFlagsVideo." ";
        echo "DataOffset:".$this->DataOffset.PHP_EOL;
        if ($hexdump) {
            $bitio->hexdump(0, min(max(9, $this->DataOffset), strlen($this->_flvdata)));
        }
        foreach ($this->TagList as $idx => $tag) {
            echo "[$idx] ";
            echo "PreviousTagSize:".$tag["PreviousTagSize"]." ";
            echo "Filter:".$tag["Filter"]." ";
            echo "TagType:".$tag["TagType"];
            echo "(".self::getTagName($tag["TagType"]).")".PHP_EOL;
            echo "  DataSize:".$tag["DataSize"]." ";
            echo "Timestamp:".$tag["Timestamp"]." ";
            if ($tag["TimestampExtended"] > 0) {
                echo "TimestampExtended:".$tag["TimestampExtended"]." ";
            }
            echo "StreamID:".$tag["StreamID"];
            echo PHP_EOL;
            switch ($tag["TagType"]) {
            case 8: // Audio Tag
                $tag['AudioTag']->dump();
                break;
            case 9: // Video Tag
                $tag['VideoTag']->dump();
                break;
            case 18: // Script Tag
                $tag['ScriptTag']->dump();
                break;
            default:
                break;
            }
            if ($hexdump && isset($this->_tagRanges[$idx])) {
                list($offset, $length) = $this->_tagRanges[$idx];
                $bitio->hexdump($offset, min($length, strlen($this->_flvdata) - $offset));
            }
        }
        if ($hexdump && ! is_null($this->_tail) && (strlen($this->_tail) > 0)) {
            if (strlen($this->_tail) >= 4) {
                $v = unpack('N', $this->_tail)[1];
                echo "PreviousTagSize:$v".PHP_EOL;
            }
            $bitio->hexdump($this->_tailOffset, strlen($this->_tail));
        }
    }
}
