<?php

if (is_readable('vendor/autoload.php')) {
    require 'vendor/autoload.php';
} else {
    require_once 'IO/AVIF.php';
}

$options = getopt("f:v");

if (! isset($options['f'])) {
    fprintf(STDERR, "Usage: php aviftree.php -f <avif_file> [-v]\n");
    fprintf(STDERR, "ex) php aviftree.php -f input.avif\n");
    exit(1);
}


$filename = $options['f'];
if ($filename === "-") {
    $filename = "php://stdin";
}
$avifdata = file_get_contents($filename);
$opts = array();

$avif = new IO_AVIF();

try {
    $avif->parse($avifdata, $opts);
} catch (Exception $e) {
    echo "ERROR: aviftree: $filename:".PHP_EOL;
    echo $e->getMessage()." file:".$e->getFile()." line:".$e->getLine().PHP_EOL;
    echo $e->getTraceAsString().PHP_EOL;
    exit (1);
}

$avif->tree();
if (isset($options['v'])) {
    foreach ($avif->getBoxesByTypes(['av1C']) as $i => $config) {
        $depth = $config['high_bitdepth'] ? ($config['twelve_bit'] ? 12 : 10) : 8;
        printf("av1C[%d] profile:%d level:%d tier:%d bitdepth:%d monochrome:%d\n",
               $i + 1, $config['seq_profile'], $config['seq_level_idx_0'],
               $config['seq_tier_0'], $depth, $config['monochrome']);
    }
}
