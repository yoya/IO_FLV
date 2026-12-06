<?php

if (is_readable('vendor/autoload.php')) {
    require 'vendor/autoload.php';
} else {
    require_once 'IO/FLV.php';
}

$options = getopt("f:");

function usage() {
    echo "Usage: php flvrebuild.php -f <flvfile>".PHP_EOL;
    echo "Usage: php flvrebuild.php -f test.flv > out.flv".PHP_EOL;
}

if (isset($options['f']) === false) {
    usage();
    exit(1);
}
$flvfile = $options['f'];

if ($flvfile === "-") {
    $flvfile = "php://stdin";
} else if (is_readable($flvfile) === false) {
    usage();
    exit(1);
}

$flvdata = file_get_contents($flvfile);

$flv = new IO_FLV();
try {
    $flv->parse($flvdata);
    $output = $flv->build();
} catch (Exception $e) {
    fprintf(STDERR, "%s".PHP_EOL, $e->getMessage());
    exit(1);
}
echo $output;

exit(0);
