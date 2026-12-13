<?php
/*
 * regression tests (no dependency)
 * usage: php tests/run.php
 *   IO_ISOBMFF, IO_Bit and IO_ICC are loaded from vendor/ (composer install) or include_path.
 */

$root = dirname(dirname(__FILE__));
if (is_readable($root.'/vendor/autoload.php')) {
    require_once $root.'/vendor/autoload.php';
}
set_include_path($root.PATH_SEPARATOR.get_include_path());
require_once 'IO/AVIF.php';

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

function box($type, $payload) {
    return pack('N', 8 + strlen($payload)).$type.$payload;
}

function fullbox($type, $version, $flags, $payload) {
    return box($type, chr($version).substr(pack('N', $flags), 1).$payload);
}

// exit code of a sample tool run with $data on stdin
function runSample($script, $args, $data) {
    global $root;
    $cmd = escapeshellarg(PHP_BINARY).' -d include_path='.escapeshellarg(get_include_path()).
         ' '.escapeshellarg("$root/sample/$script").' -f - '.$args;
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    fwrite($pipes[0], $data);
    fclose($pipes[0]);
    stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return proc_close($proc);
}

/*
 * avifdump: -r (restrict) is accepted
 */
// hvcC whose first reserved nibble is 0 instead of 0xF
$hvcC = box('hvcC', "\x01\x01".pack('N', 0x60000000).str_repeat("\0", 6)."\x5a"."\x00\x00".
            "\xfc\xfd\xf8\xf8\x00\x00\x0f\x00");
$data = box('ftyp', 'avif'.pack('N', 0).'mif1avif').fullbox('meta', 0, 0, box('iprp', box('ipco', $hvcC)));
check('avifdump.php without -r', 0, runSample('avifdump.php', '', $data));
check('avifdump.php -r', 1, runSample('avifdump.php', '-r', $data));

function parseAVIF($data, $opts = array()) {
    $avif = new IO_AVIF();
    $avif->parse($data, $opts);
    return $avif;
}

// build() result, or the exception class and message
function rebuild($data) {
    try {
        return parseAVIF($data)->build();
    } catch (Throwable $e) {
        return get_class($e).": ".$e->getMessage();
    }
}

// [return value of $func, messages of the warnings raised in it]
function withWarnings($func) {
    $warnings = [];
    set_error_handler(function($errno, $errstr) use (&$warnings) {
        $warnings []= $errstr;
        return true;
    });
    try {
        $ret = $func();
    } finally {
        restore_error_handler();
    }
    return [$ret, $warnings];
}

function firstBox($avif, $type) {
    $boxes = $avif->getBoxesByTypes([$type]);
    return count($boxes) ? $boxes[0] : null;
}

/*
 * test data in tests/data (made by tests/data/make.php)
 */
$dataDir = "$root/tests/data";

// run php with $args in the repo root (include_path inherited, every error shown on stderr)
// [exit code (null on timeout), stdout, stderr]
function runPHP($args, $stdin = '', $timeout = 30) {
    global $root;
    $cmd = array_merge([PHP_BINARY, '-d', 'include_path='.get_include_path(),
                        '-d', 'error_reporting='.E_ALL, '-d', 'display_errors=stderr'], $args);
    $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    fwrite($pipes[0], $stdin);
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);
    $out = $err = '';
    $code = null;
    $deadline = microtime(true) + $timeout;
    while (true) {
        $read = [$pipes[1], $pipes[2]];
        $write = $except = null;
        stream_select($read, $write, $except, 0, 100000);
        $out .= stream_get_contents($pipes[1]);
        $err .= stream_get_contents($pipes[2]);
        $status = proc_get_status($proc);
        if (! $status['running']) {
            $code = $status['exitcode'];
            break;
        }
        if (microtime(true) > $deadline) {
            proc_terminate($proc, 9);
            break;
        }
    }
    $out .= stream_get_contents($pipes[1]);
    $err .= stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    return [$code, $out, $err];
}

// PHP errors (warning, notice, deprecated, fatal) in the output of runPHP
function phpErrors($text) {
    preg_match_all('/(?:Warning|Notice|Deprecated|Fatal error|Parse error): .* on line \d+/', $text, $m);
    return $m[0];
}

// $func() output, and the messages of the PHP errors raised in it
function outputOf($func) {
    return withWarnings(function() use ($func) {
        ob_start();
        try {
            $func();
        } finally {
            $out = ob_get_clean();
        }
        return $out;
    });
}

// exception class and message of $func(), or 'no exception'
function exceptionOf($func) {
    ob_start(); // parse in restrict mode var_dumps the box
    try {
        $func();
        $result = 'no exception';
    } catch (Exception $e) {
        $result = get_class($e).': '.$e->getMessage();
    }
    ob_end_clean();
    return $result;
}

function boxTypes($boxList) {
    return array_column($boxList, 'type');
}

// item data of every item: [itemID => bytes] (base_offset + extents, construction_method 0 and 1)
function itemData($data) {
    $isobmff = parseAVIF($data);
    $idat = firstBox($isobmff, 'idat');
    $items = [];
    foreach (firstBox($isobmff, 'iloc')['itemArray'] as $item) {
        $method = isset($item['constructionMethod']) ? $item['constructionMethod'] : 0;
        $base = ($method === 1) ? $idat['_offset'] + 8 : 0;
        $bytes = '';
        foreach ($item['extentArray'] as $extent) {
            $bytes .= substr($data, $base + $item['baseOffset'] + $extent['extentOffset'], $extent['extentLength']);
        }
        $items[$item['itemID']] = $bytes;
    }
    return $items;
}

// [itemID => [baseOffset, [[extentOffset, extentLength], ...]]]
function ilocItems($iloc) {
    $items = [];
    foreach ($iloc['itemArray'] as $item) {
        $extents = [];
        foreach ($item['extentArray'] as $extent) {
            $extents []= [$extent['extentOffset'], $extent['extentLength']];
        }
        $items[$item['itemID']] = [$item['baseOffset'], $extents];
    }
    return $items;
}

// [itemID => [[essential, propertyIndex], ...]]
function ipmaEntries($ipma) {
    $entries = [];
    foreach ($ipma['entryArray'] as $entry) {
        $entries[$entry['itemID']] = [];
        foreach ($entry['associationArray'] as $assoc) {
            $entries[$entry['itemID']] []= [$assoc['essential'], $assoc['propertyIndex']];
        }
    }
    return $entries;
}

// [type, fromItemID, [itemID, ...]] of the iref children
function irefRefs($iref) {
    $refs = [];
    foreach ($iref['boxList'] as $box) {
        $refs []= [$box['type'], $box['fromItemID'], array_column($box['itemArray'], 'itemID')];
    }
    return $refs;
}

// build with $box inserted at $index of the top-level boxes
function insertAndBuild($data, $index, $box) {
    $isobmff = parseAVIF($data);
    array_splice($isobmff->boxTree, $index, 0, [$box]);
    return $isobmff->build();
}
$pasp = ["type" => "pasp", "hspace" => 1, "vspace" => 1]; // 16 bytes

// av1C fields in the order of the AV1CodecConfigurationRecord
function av1CFields($av1C) {
    $fields = [];
    foreach (['marker', 'version', 'seq_profile', 'seq_level_idx_0', 'seq_tier_0', 'high_bitdepth',
              'twelve_bit', 'monochrome', 'chroma_subsampling_x', 'chroma_subsampling_y',
              'chroma_sample_position', 'initial_presentation_delay_present'] as $key) {
        $fields []= $av1C[$key];
    }
    $fields []= isset($av1C['initial_presentation_delay_minus_one']) ? $av1C['initial_presentation_delay_minus_one'] : null;
    $fields []= $av1C['configOBUs'];
    return $fields;
}
$obus = "\x0a\x0b\x00\x00\x00\x24\xc4\xff\xdf\x00\x68\x02";

$dataNames = [];
foreach (glob("$dataDir/*") as $path) {
    if (basename($path) !== 'make.php') {
        $dataNames []= basename($path);
    }
}
check('data files', ['alpha.avif', 'profile2.avif', 'single.avif', 'tiny.icc', 'truncated.avif'], $dataNames);

/*
 * make.php reproduces the test data
 */
$tmpDir = sys_get_temp_dir().'/io_avif_make_'.getmypid();
mkdir($tmpDir);
list($code, $out, $err) = runPHP(["$dataDir/make.php", $tmpDir]);
check('make.php exit', [0, []], [$code, phpErrors($err)]);
foreach ($dataNames as $name) {
    $made = is_file("$tmpDir/$name") ? file_get_contents("$tmpDir/$name") : null;
    check("make.php $name", file_get_contents("$dataDir/$name"), $made);
    if (is_file("$tmpDir/$name")) {
        unlink("$tmpDir/$name");
    }
}
rmdir($tmpDir);

/*
 * single.avif: av01 item (8-bit 4:2:0) and Exif (cdsc)
 */
$data = file_get_contents("$dataDir/single.avif");
$p = strpos($data, 'AV1-IMAGE');
list($avif, $warnings) = withWarnings(function() use ($data) {
    return parseAVIF($data);
});
check('single parse no warning', [], $warnings);
check('single class', 'IO_AVIF', get_class($avif));
check('single top boxes', ['ftyp', 'meta', 'mdat'], boxTypes($avif->boxTree));
$ftyp = firstBox($avif, 'ftyp');
check('single ftyp', ['avif', 0, ['mif1', 'avif', 'miaf', 'MA1A']], [$ftyp['major'], $ftyp['minor'], $ftyp['alt']]);
check('single meta boxes', ['hdlr', 'pitm', 'iloc', 'iinf', 'iref', 'iprp'], boxTypes(firstBox($avif, 'meta')['boxList']));
check('single hdlr', 'pict', firstBox($avif, 'hdlr')['componentSubType']);
check('single pitm', 1, firstBox($avif, 'pitm')['itemID']);
check('single iloc', [1 => [0, [[$p, 9]]], 2 => [0, [[$p + 9, 4]]]], ilocItems(firstBox($avif, 'iloc')));
check('single item data', [1 => 'AV1-IMAGE', 2 => 'EXIF'], itemData($data));
check('single infe', [['av01', 'Color'], ['Exif', '']],
      array_map(null, array_column(firstBox($avif, 'iinf')['boxList'], 'itemType'),
                array_column(firstBox($avif, 'iinf')['boxList'], 'itemName')));
check('single iref', [['cdsc', 2, [1]]], irefRefs(firstBox($avif, 'iref')));
check('single ipco', ['ispe', 'colr', 'av1C', 'pixi'], boxTypes(firstBox($avif, 'ipco')['boxList']));
check('single ispe', [16, 8], [firstBox($avif, 'ispe')['width'], firstBox($avif, 'ispe')['height']]);
check('single colr', ['nclx', pack('nnn', 1, 13, 6)."\x00"], [firstBox($avif, 'colr')['subtype'], firstBox($avif, 'colr')['data']]);
check('single av1C', [1, 1, 0, 0, 0, 0, 0, 0, 1, 1, 0, 0, null, $obus], av1CFields(firstBox($avif, 'av1C')));
check('single pixi', [8, 8, 8], array_column(firstBox($avif, 'pixi')['channelArray'], 'bitsPerChannel'));
check('single ipma', [1 => [[0, 1], [0, 2], [1, 3], [0, 4]]], ipmaEntries(firstBox($avif, 'ipma')));
check('single props of item 1', ['ispe', 'colr', 'av1C', 'pixi'], boxTypes($avif->getPropBoxesByItemID(1)));
check('single item boxes 2', ['infe', 'cdsc'], boxTypes($avif->getItemBoxesByItemID(2)));
$avif->analyze();
check('single itemTree', [['type' => 'av01'], [], ['from' => 1], ['reference' => 0, 'offset' => $p, 'length' => 9]],
      [$avif->itemTree[1]['infe'], $avif->itemTree[1]['pitm'], $avif->itemTree[2]['cdsc'], $avif->itemTree[1]['iloc']]);
list($out, $warnings) = outputOf(function() use ($data) {
    parseAVIF($data)->dump();
});
check('single dump no warning', [], $warnings);
foreach (["major:avif minor:0  alt:mif1, avif, miaf, MA1A\n",
          "marker:1 version:1 seq_profile:0 seq_level_idx_0:0\n",
          "seq_tier_0:0 high_bitdepth:0 twelve_bit:0 monochrome:0\n",
          "chroma_subsampling_x:1 chroma_subsampling_y:1\n",
          "chroma_sample_position:0 initial_presentation_delay_present:0\n",
          "configOBUs: 0a 0b 00 00 00 24 c4 ff df 00 68 02\n", "width:16 height:8\n", "subtype:nclx  data(len:7)\n"] as $line) {
    check("single dump $line", true, strpos($out, $line) !== false);
}
check('single dump no initial_presentation_delay_minus_one', false, strpos($out, 'initial_presentation_delay_minus_one'));
list($out, $warnings) = outputOf(function() use ($data) {
    parseAVIF($data)->dump(['typeonly' => true]);
});
$head = "type:ftyp\ntype:meta version:0 flags:0\n    type:hdlr version:0 flags:0\n    type:pitm version:0 flags:0\n";
check('single dump typeonly', [[], $head], [$warnings, substr($out, 0, strlen($head))]);
list($out, $warnings) = outputOf(function() use ($data) {
    parseAVIF($data)->tree();
});
check('single tree no warning', [], $warnings);
foreach (["[1]: ispe width:16 height:8\n[2]: colr subtype:nclx\n[3]: av1C\n[4]: pixi channels:8,8,8\n",
          "[1]: pitm type:av01 ref:0 offset:$p length:9\n", "    [1?]ispe:16,8 [2?]colr:nclx [3]av1C [4?]pixi:8,8,8 \n",
          "[2]: cdsc:1 type:Exif ref:0 offset:".($p + 9)." length:4\n"] as $line) {
    check("single tree $line", true, strpos($out, $line) !== false);
}
check('single rebuild', bin2hex($data), bin2hex(rebuild($data)));
$out = insertAndBuild($data, 2, $pasp);
check('single moved mdat', [itemData($data), $p + 16], [itemData($out), ilocItems(firstBox(parseAVIF($out), 'iloc'))[1][1][0][0]]);
$avif = parseAVIF($data);
$avif->removeBoxByType(['colr']);
$out = parseAVIF($avif->build());
check('single remove colr', [['ispe', 'av1C', 'pixi'], [1 => [[0, 1], [1, 2], [0, 3]]], itemData($data)],
      [boxTypes(firstBox($out, 'ipco')['boxList']), ipmaEntries(firstBox($out, 'ipma')), itemData($out->build())]);
$avif = parseAVIF($data);
$avif->appendICCProfile(file_get_contents("$dataDir/tiny.icc"));
$out = $avif->build();
$avif = parseAVIF($out);
check('single add icc', [['ispe', 'colr', 'av1C', 'pixi', 'colr'], [1 => [[0, 1], [0, 2], [1, 3], [0, 4], [1, 5]]], itemData($data)],
      [boxTypes(firstBox($avif, 'ipco')['boxList']), ipmaEntries(firstBox($avif, 'ipma')), itemData($out)]);

/*
 * alpha.avif: alpha auxiliary item, monochrome 10-bit av1C with initial_presentation_delay,
 * unparsed AVIF properties, iloc version 1 with base_offset
 */
$data = file_get_contents("$dataDir/alpha.avif");
$p = strpos($data, 'COLOR-OBU');
list($avif, $warnings) = withWarnings(function() use ($data) {
    return parseAVIF($data);
});
check('alpha parse no warning', [], $warnings);
$iloc = firstBox($avif, 'iloc');
check('alpha iloc', [1, 4, 4, 4, [1 => [$p, [[0, 9]]], 2 => [$p + 9, [[0, 2], [2, 3]]]]],
      [$iloc['version'], $iloc['offsetSize'], $iloc['lengthSize'], $iloc['baseOffsetSize'], ilocItems($iloc)]);
check('alpha item data', [1 => 'COLOR-OBU', 2 => 'ALPHA'], itemData($data));
check('alpha hdlr name', "libavif\0", firstBox($avif, 'hdlr')['componentName']);
check('alpha iref', [['auxl', 2, [1]]], irefRefs(firstBox($avif, 'iref')));
$props = firstBox($avif, 'ipco')['boxList'];
check('alpha ipco', ['ispe', 'av1C', 'pixi', 'av1C', 'pixi', 'auxC', 'a1lx', 'a1op', 'clli'], boxTypes($props));
check('alpha color av1C', [1, 1, 0, 1, 0, 0, 0, 0, 1, 1, 0, 0, null, $obus], av1CFields($props[1]));
check('alpha alpha av1C', [1, 1, 0, 1, 0, 1, 0, 1, 1, 1, 0, 1, 3, $obus], av1CFields($props[3]));
check('alpha pixi', [10], array_column($props[4]['channelArray'], 'bitsPerChannel'));
check('alpha auxC', ['urn:mpeg:mpegB:cicp:systems:auxiliary:alpha', null], [$props[5]['auxType'], $props[5]['auxSubType']]);
check('alpha unparsed props', [[true, 15], [true, 9], [true, 12]],
      [[isset($props[6]['_offset']), $props[6]['_length']], [isset($props[7]['_offset']), $props[7]['_length']],
       [isset($props[8]['_offset']), $props[8]['_length']]]);
check('alpha ipma', [1 => [[0, 1], [1, 2], [0, 3], [0, 7], [1, 8], [0, 9]], 2 => [[0, 1], [1, 4], [0, 5], [1, 6]]],
      ipmaEntries(firstBox($avif, 'ipma')));
check('alpha props of item 2', ['ispe', 'av1C', 'pixi', 'auxC'], boxTypes($avif->getPropBoxesByItemID(2)));
$avif->analyze();
check('alpha itemTree auxl', ['from' => 1], $avif->itemTree[2]['auxl']);
check('alpha propTree auxC', ['auxType' => 'urn:mpeg:mpegB:cicp:systems:auxiliary:alpha', 'auxSubType' => null],
      $avif->propTree[6]['auxC']);
list($out, $warnings) = outputOf(function() use ($data) {
    parseAVIF($data)->dump();
});
check('alpha dump no warning', [], $warnings);
foreach (["seq_tier_0:0 high_bitdepth:1 twelve_bit:0 monochrome:1\n", "initial_presentation_delay_present:1\n",
          "initial_presentation_delay_minus_one:3\n", "auxType:urn:mpeg:mpegB:cicp:systems:auxiliary:alpha\n",
          "type:a1lx(", "type:a1op(", "type:clli(", "itemID:2 constructionMethod:0 dataReferenceIndex:0 baseOffset:".($p + 9)."\n"] as $line) {
    check("alpha dump $line", true, strpos($out, $line) !== false);
}
list($out, $warnings) = outputOf(function() use ($data) {
    parseAVIF($data)->tree();
});
check('alpha tree', [[], true, true],
      [$warnings, strpos($out, "[6]: auxC auxtype:urn:mpeg:mpegB:cicp:systems:auxiliary:alpha\n") !== false,
       strpos($out, "[2]: auxl:1 type:av01 method:0 ref:0 offset:".($p + 9)." length:5\n") !== false]);
check('alpha rebuild', bin2hex($data), bin2hex(rebuild($data)));
$out = insertAndBuild($data, 2, $pasp);
check('alpha moved mdat', [itemData($data), [1 => [$p + 16, [[0, 9]]], 2 => [$p + 25, [[0, 2], [2, 3]]]]],
      [itemData($out), ilocItems(firstBox(parseAVIF($out), 'iloc'))]);
$avif = parseAVIF($data);
$avif->removeBoxByType(['a1lx', 'a1op', 'clli']);
$out = parseAVIF($avif->build());
check('alpha remove unparsed props', [['ispe', 'av1C', 'pixi', 'av1C', 'pixi', 'auxC'],
                                      [1 => [[0, 1], [1, 2], [0, 3]], 2 => [[0, 1], [1, 4], [0, 5], [1, 6]]]],
      [boxTypes(firstBox($out, 'ipco')['boxList']), ipmaEntries(firstBox($out, 'ipma'))]);

/*
 * profile2.avif: 12-bit 4:4:4 av1C, colr prof and nclx, iloc version 2, mdat size 0
 */
$data = file_get_contents("$dataDir/profile2.avif");
$p = strpos($data, 'AV1-444-12BIT');
list($avif, $warnings) = withWarnings(function() use ($data) {
    return parseAVIF($data);
});
check('profile2 parse no warning', [], $warnings);
$iloc = firstBox($avif, 'iloc');
check('profile2 iloc', [2, 8, 8, 0, [1 => [0, [[$p, 13]]]]],
      [$iloc['version'], $iloc['offsetSize'], $iloc['lengthSize'], $iloc['baseOffsetSize'], ilocItems($iloc)]);
check('profile2 item data', [1 => 'AV1-444-12BIT'], itemData($data));
$props = firstBox($avif, 'ipco')['boxList'];
check('profile2 av1C', [1, 1, 2, 31, 1, 1, 1, 0, 0, 0, 0, 1, 15, $obus], av1CFields($props[1]));
check('profile2 colr', [['prof', file_get_contents("$dataDir/tiny.icc")], ['nclx', pack('nnn', 9, 16, 9)."\x80"]],
      [[$props[2]['subtype'], $props[2]['data']], [$props[3]['subtype'], $props[3]['data']]]);
check('profile2 pixi', [12, 12, 12], array_column($props[4]['channelArray'], 'bitsPerChannel'));
$mdat = firstBox($avif, 'mdat');
check('profile2 mdat size 0', [true, 8 + 13], [$mdat['_sizeZero'], $mdat['_length']]);
$avif->analyze();
check('profile2 propTree colr', [['subtype' => 'prof', 'prof' => 'Tiny Test'], ['subtype' => 'nclx']],
      [$avif->propTree[3]['colr'], $avif->propTree[4]['colr']]);
list($out, $warnings) = outputOf(function() use ($data) {
    parseAVIF($data)->dump();
});
check('profile2 dump', [[], true, true, true],
      [$warnings, strpos($out, "marker:1 version:1 seq_profile:2 seq_level_idx_0:31\n") !== false,
       strpos($out, "seq_tier_0:1 high_bitdepth:1 twelve_bit:1 monochrome:0\n") !== false,
       strpos($out, "chroma_subsampling_x:0 chroma_subsampling_y:0\n") !== false]);
list($out, $warnings) = outputOf(function() use ($data) {
    parseAVIF($data)->tree();
});
check('profile2 tree', [[], true, true], [$warnings, strpos($out, "[3]: colr subtype:prof prof:Tiny Test\n") !== false,
                                         strpos($out, "    [1?]ispe:4,4 [2]av1C [3?]colr:prof [4?]colr:nclx [5?]pixi:12,12,12 \n") !== false]);
check('profile2 rebuild', bin2hex($data), bin2hex(rebuild($data)));
$out = insertAndBuild($data, 2, $pasp);
check('profile2 moved mdat', [itemData($data), $p + 16, pack('N', 0).'mdat'],
      [itemData($out), ilocItems(firstBox(parseAVIF($out), 'iloc'))[1][1][0][0], substr($out, -21, 8)]);

/*
 * avif-samples/bbb_4k.avif (tracked sample image, values from README)
 */
$data = file_get_contents("$root/avif-samples/bbb_4k.avif");
$avif = parseAVIF($data);
$ftyp = firstBox($avif, 'ftyp');
check('bbb_4k ftyp', ['avif', 0, ['mif1', 'avif', 'miaf', 'MA1B']], [$ftyp['major'], $ftyp['minor'], $ftyp['alt']]);
check('bbb_4k ispe', [3840, 2160], [firstBox($avif, 'ispe')['width'], firstBox($avif, 'ispe')['height']]);
check('bbb_4k av1C', [1, 1, 0, 13, 0, 0, 0, 0, 1, 1, 0, 0, null, "\x0a\x0c\x00\x00\x00\x6a\xef\xbf\xe1\xbd\xff\xf9\x80\x40"],
      av1CFields(firstBox($avif, 'av1C')));
check('bbb_4k ipco', ['ispe', 'colr', 'av1C', 'pixi'], boxTypes(firstBox($avif, 'ipco')['boxList']));
check('bbb_4k iloc', [409, 30980], ilocItems(firstBox($avif, 'iloc'))[1][1][0]);
check('bbb_4k rebuild', md5($data), md5(rebuild($data)));
$out = insertAndBuild($data, 2, $pasp);
check('bbb_4k moved mdat', array_map('md5', itemData($data)), array_map('md5', itemData($out)));

/*
 * broken input
 */
$data = file_get_contents("$dataDir/truncated.avif");
check('truncated parse', 'Exception: parseBox: hasNext(', substr(exceptionOf(function() use ($data) {
    parseAVIF($data);
}), 0, 29));
// av1C shorter than its 4-byte header
check('av1C short', 'IO_Bit_Exception: ', substr(exceptionOf(function() {
    parseAVIF(box('av1C', "\x81\x00"));
}), 0, 18));
// truncated at every length, in a child process with a timeout
$code = <<<'CODE'
require_once 'IO/AVIF.php';
$results = [];
foreach (array_slice($argv, 1) as $path) {
    $data = file_get_contents($path);
    for ($n = 0; $n < strlen($data); $n++) {
        $avif = new IO_AVIF();
        try {
            $avif->parse(substr($data, 0, $n));
            $results[basename($path)][$n] = count($avif->boxTree);
        } catch (Exception $e) {
            $results[basename($path)][$n] = 'exception';
        }
    }
}
echo json_encode($results);
CODE;
$names = ['single.avif', 'alpha.avif'];
list($status, $out, $err) = runPHP(array_merge(['-r', $code], array_map(function($name) use ($dataDir) {
    return "$dataDir/$name";
}, $names)), '', 120);
check('truncated sweep exit', [0, []], [$status, phpErrors($err)]);
$results = json_decode($out, true);
foreach ($names as $name) {
    $data = file_get_contents("$dataDir/$name");
    $ends = [0];
    for ($offset = 0; $offset < strlen($data); $offset += unpack('N', substr($data, $offset, 4))[1]) {
        $ends []= $offset + unpack('N', substr($data, $offset, 4))[1];
    }
    $expect = [];
    $actual = [];
    for ($n = 0; $n < strlen($data); $n++) {
        $boxes = 0;
        while ($ends[$boxes + 1] <= $n) {
            $boxes++;
        }
        if ($n === $ends[$boxes]) {
            $expect[$n] = $boxes;          // cut at a box boundary: the boxes before it
        } else if ($n - $ends[$boxes] >= 8) {
            $expect[$n] = 'exception';     // cut inside a box
        } else {
            continue;                      // less than a box header left (not checked)
        }
        $actual[$n] = isset($results[$name][$n]) ? $results[$name][$n] : null;
    }
    check("truncated sweep $name", $expect, $actual);
}

/*
 * sample tools on the test data: exit status 0, no PHP warnings
 */
// [exit code, stdout, PHP errors]
function sampleRun($script, $args) {
    global $root;
    list($code, $out, $err) = runPHP(array_merge(["$root/sample/$script"], $args));
    return [$code, $out, phpErrors($err.$out)];
}
foreach (['single.avif', 'alpha.avif', 'profile2.avif'] as $name) {
    $path = "$dataDir/$name";
    $data = file_get_contents($path);
    foreach ([['avifdump.php', []], ['avifdump.php', ['-t']], ['avifdump.php', ['-h']], ['aviftree.php', []]] as $run) {
        list($script, $args) = $run;
        list($code, $out, $errors) = sampleRun($script, array_merge(['-f', $path], $args));
        check("$script ".implode(' ', $args)." $name", [0, [], true], [$code, $errors, strlen($out) > 0]);
    }
    list($code, $out, $errors) = sampleRun('avifrebuild.php', ['-f', $path]);
    check("avifrebuild.php $name", [0, [], bin2hex($data)], [$code, $errors, bin2hex($out)]);
    list($code, $out, $errors) = sampleRun('avifdelbox.php', ['-f', $path, '-t', 'pixi']);
    check("avifdelbox.php $name", [0, [], false, itemData($data)], [$code, $errors, strpos($out, 'pixi'), itemData($out)]);
    list($code, $out, $errors) = sampleRun('avifaddiccp.php', ['-f', $path, '-p', "$dataDir/tiny.icc"]);
    $props = firstBox(parseAVIF($out), 'ipco')['boxList'];
    check("avifaddiccp.php $name", [0, [], 'prof', itemData($data)],
          [$code, $errors, $props[count($props) - 1]['subtype'], itemData($out)]);
}
list($code, $out, $errors) = sampleRun('avifdump.php', ['-f', '-'] );
check('avifdump.php stdin (empty)', [0, [], ''], [$code, $errors, $out]);
$path = "$root/avif-samples/bbb_4k.avif";
list($code, $out, $errors) = sampleRun('avifrebuild.php', ['-f', $path]);
check('avifrebuild.php bbb_4k.avif', [0, [], md5_file($path)], [$code, $errors, md5($out)]);
list($code, $out, $errors) = sampleRun('aviftree.php', ['-f', $path]);
check('aviftree.php bbb_4k.avif', [0, [], true], [$code, $errors, strpos($out, "[1]: pitm type:av01 ref:0 offset:409 length:30980\n") !== false]);
foreach (['avifdump.php', 'aviftree.php', 'avifrebuild.php'] as $script) {
    list($code, $out, $errors) = sampleRun($script, ['-f', "$dataDir/truncated.avif"]);
    check("$script truncated.avif", [1, [], 0], [$code, $errors, strpos($out, 'ERROR: ')]);
}

foreach (['single.avif' => 'bitdepth:8 monochrome:0', 'alpha.avif' => 'bitdepth:10 monochrome:1',
          'profile2.avif' => 'bitdepth:12 monochrome:0'] as $name => $fields) {
    list($code, $out, $errors) = sampleRun('aviftree.php', ['-f', "$dataDir/$name", '-v']);
    check("aviftree -v $name", [0, [], true], [$code, $errors, strpos($out, $fields) !== false]);
}

echo "passed: $passed, failed: $failed".PHP_EOL;
exit($failed ? 1 : 0);
