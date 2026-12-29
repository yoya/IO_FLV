<?php

/*
  IO_FLV_Tag_Script class
  (c) 2019/08/11 yoya@awm.jp
 */

if (is_readable('vendor/autoload.php')) {
    require 'vendor/autoload.php';
} else {
    require_once 'IO/Bit.php';
}

class IO_FLV_Tag_Script {
    static function getScriptTypeName($type) {
        static $scriptTypeNameTable = [
            0 => "Number",
            1 => "Boolean",
            2 => "String",
            3 => "Object",
            4 => "MovieClip",  // reserved, not supported
            5 => "Null",
            6 => "Undefined",
            7 => "Reference",
            8 => "ECMA array",
            9 => "Object end marker",
            10 => "Strict array",
            11 => "Date",
            12 => "Long string",

        ];
        if (isset($scriptTypeNameTable[$type])) {
            return $scriptTypeNameTable[$type];
        }
        return "UnknownType";
    }

    var $_trailingData = "";  // bytes after Value within DataSize

    function parse($bitin, $dataSize) {
        list($startOffset, $dummy) = $bitin->getOffset();
        $this->Name = $this->parseScriptDataValue($bitin);
        $this->Value = $this->parseScriptDataValue($bitin);
        list($endOffset, $dummy) = $bitin->getOffset();
        $rest = $dataSize - ($endOffset - $startOffset);
        $this->_trailingData = "";
        if (($rest > 0) && $bitin->hasNextData($rest)) {
            $this->_trailingData = $bitin->getData($rest);
        }
    }

    function parseScriptDataValue($bitin) {
        $Type = $bitin->getUI8();
        switch ($Type) {
        case 0: // Double
            $Value = $this->parseDouble($bitin);
            break;
        case 1: // Boolean
            $Value = $bitin->getUI8();
            break;
        case 2: // String
            $length = $bitin->getUI16BE();
            $Value = $bitin->getData($length);
            break;
        case 3: // Object: properties up to the end marker (0, 0, 9)
            $Value = [];
            while (true) {
                $length = $bitin->getUI16BE();
                if ($length === 0) {
                    if ($bitin->getUI8() === 9) {
                        break;
                    }
                    $bitin->incrementOffset(-1, 0); // a property with an empty name
                }
                $PropertyName = $bitin->getData($length);
                $Value []= ["Name" => $PropertyName,
                            "Value" => $this->parseScriptDataValue($bitin)];
            }
            break;
        case 5: // Null
            $Value = null;
            break;
        case 6: // Undefined
            $Value = null;
            break;
        case 7: // Reference
            $Value = $bitin->getUI16BE();
            break;
        case 8: // ECMA array
            $length = $bitin->getUI32BE();
            $Variables = [];
            for ($i = 0 ; $i < $length ; $i++) {
                $Variables []= $this->parseScriptDataObjectProperty($bitin);
            }
            $dataObjectEnd = $bitin->getData(3);
            if ($dataObjectEnd !== "\0\0\t") { // 0, 0, 9
                $arr = str_split($dataObjectEnd);
                $arr = array_map("ord", $arr);
                throw new Exception("Illegal DataObjectEnd:".join(",",$arr));
            }
            $Value = $Variables;
            break;
        case 10: // Strict array
            $length = $bitin->getUI32BE();
            $Value = [];
            for ($i = 0 ; $i < $length ; $i++) {
                $Value []= $this->parseScriptDataValue($bitin);
            }
            break;
        case 11: // Date: milliseconds since 1970 and local time offset in minutes
            $DateTime = $this->parseDouble($bitin);
            $Value = ["DateTime" => $DateTime,
                      "LocalDateTimeOffset" => $bitin->getSIBits(16)];
            break;
        case 12: // Long string
            $length = $bitin->getUI32BE();
            $Value = $bitin->getData($length);
            break;
        default:
            throw new Exception("Unknown Type:$Type(".self::getScriptTypeName($Type).")");
            break;
        }
        return ["Type" => $Type, "Value" => $Value];
    }
    // DOUBLE is big endian (pack format "E" needs PHP 7.0.15 or later)
    function parseDouble($bitin) {
        $data = $bitin->getData(8);
        if (unpack('S',"\x01\x00")[1] === 1) { // little endian
            $data = strrev($data);
        }
        return unpack("d", $data)[1];
    }
    function buildDouble($value) {
        $data = pack("d", $value);
        if (unpack('S',"\x01\x00")[1] === 1) { // little endian
            $data = strrev($data);
        }
        return $data;
    }
    function parseScriptDataObjectProperty($bitin) {
            $length = $bitin->getUI16BE();
            $PropertyName = $bitin->getData($length);
            $PropertyValue = $this->parseScriptDataValue($bitin);
            return ["Name" =>$PropertyName , "Value" => $PropertyValue];
    }
    function build() {
        return $this->buildScriptDataValue($this->Name).
            $this->buildScriptDataValue($this->Value).$this->_trailingData;
    }
    function buildScriptDataValue($data) {
        $Type = $data["Type"];
        $Value = $data["Value"];
        switch ($Type) {
        case 0: // Double
            return chr($Type).$this->buildDouble($Value);
        case 1: // Boolean
            return chr($Type).chr($Value);
        case 2: // String
            return chr($Type).$this->buildString16($Value);
        case 3: // Object
            $data = chr($Type);
            foreach ($Value as $nv) {
                $data .= $this->buildString16($nv["Name"]);
                $data .= $this->buildScriptDataValue($nv["Value"]);
            }
            return $data."\0\0\t"; // 0, 0, 9
        case 5: // Null
        case 6: // Undefined
            return chr($Type);
        case 7: // Reference
            return chr($Type).pack('n', $Value);
        case 8: // ECMA array
            $data = chr($Type).pack('N', count($Value));
            foreach ($Value as $nv) {
                $data .= $this->buildString16($nv["Name"]);
                $data .= $this->buildScriptDataValue($nv["Value"]);
            }
            return $data."\0\0\t"; // 0, 0, 9
        case 10: // Strict array
            $data = chr($Type).pack('N', count($Value));
            foreach ($Value as $v) {
                $data .= $this->buildScriptDataValue($v);
            }
            return $data;
        case 11: // Date
            return chr($Type).$this->buildDouble($Value["DateTime"]).
                pack('n', $Value["LocalDateTimeOffset"] & 0xffff);
        case 12: // Long string
            return chr($Type).pack('N', strlen($Value)).$Value;
        default:
            throw new Exception("Unknown Type:$Type(".self::getScriptTypeName($Type).")");
        }
    }
    function buildString16($str) {
        if (strlen($str) > 0xffff) {
            throw new Exception("build: string length ".strlen($str)." is too long for UI16");
        }
        return pack('n', strlen($str)).$str;
    }
    function dump() {
        $this->dumpDataValue($this->Name);
        $this->dumpDataValue($this->Value);
    }
    function dumpDataValue($data, $level = 0) {
        if (! isset($data["Type"])) {
            throw new Exception("Internal error: Type undefined");
            return ;
        }
        $Type = $data["Type"];
        $Value = $data["Value"];
        echo str_repeat("  ", $level);
        echo "  Type:$Type(".self::getScriptTypeName($Type). ") ";
        switch ($Type) {
        case 0: // Double
        case 1: // Boolean
        case 2: // String
        case 7: // Reference
        case 12: // Long string
            echo "Value:$Value".PHP_EOL;
            break;
        case 5: // Null
        case 6: // Undefined
            echo PHP_EOL;
            break;
        case 3: // Object
            echo PHP_EOL;
            foreach ($Value as $nv) {
                $n = $nv["Name"];
                $v = $nv["Value"];
                echo str_repeat("  ", $level);
                echo "  Name:$n: Value:".PHP_EOL;
                $this->dumpDataValue($v, $level+1);
            }
            break;
        case 10: // Strict array
            echo "Length:".count($Value).PHP_EOL;
            foreach ($Value as $v) {
                $this->dumpDataValue($v, $level+1);
            }
            break;
        case 11: // Date
            echo "DateTime:".$Value["DateTime"]." LocalDateTimeOffset:".$Value["LocalDateTimeOffset"].PHP_EOL;
            break;
        case 8: // ECMA array
            $arrayLength = count($Value);
            echo "Length:$arrayLength".PHP_EOL;
            foreach ($Value as $nv) {
                $n = $nv["Name"];
                $v = $nv["Value"];
                echo str_repeat("  ", $level);
                echo "  Name:$n: Value:".PHP_EOL;
                $this->dumpDataValue($v, $level+1);
            }
            break;
        default:
            throw new Exception("Unknown Type:$Type(".self::getScriptTypeName($Type).")");
            break;
        }
    }
}
