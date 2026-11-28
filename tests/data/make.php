<?php
/*
 * generator of the synthetic test data (no dependency)
 * usage: php tests/data/make.php
 *   writes the files next to this script (or into the directory given as the argument).
 *   The output is the same on every run.
 * ref) ISO/IEC 14496-12 (ISOBMFF), ISO/IEC 23008-12 (HEIF), AVIF (AV1 Image File Format),
 *      AV1 Codec ISO Media File Format Binding (av1C), ICC.1 (ICC profile)
 * The image payloads are dummy bytes.
 */

$dir = isset($argv[1]) ? $argv[1] : dirname(__FILE__);

function box($type, $payload) {
    return pack('N', 8 + strlen($payload)).$type.$payload;
}

function fullbox($type, $version, $flags, $payload) {
    return box($type, chr($version).substr(pack('N', $flags), 1).$payload);
}

// box with the 64-bit largesize
function largebox($type, $payload) {
    return pack('N', 1).$type.pack('J', 16 + strlen($payload)).$payload;
}

function beN($value, $size) {
    $s = '';
    for ($i = $size - 1; $i >= 0; $i--) {
        $s .= chr(($value >> (8 * $i)) & 0xff);
    }
    return $s;
}

// $sizes: [offset_size, length_size, base_offset_size, index_size]
// $items: [[item_ID, construction_method, data_reference_index, base_offset,
//           [[extent_offset, extent_index, extent_length], ...]], ...]
function ilocBox($version, $sizes, $items) {
    list($offsetSize, $lengthSize, $baseOffsetSize, $indexSize) = $sizes;
    $idSize = ($version < 2) ? 2 : 4;
    $p = chr(($offsetSize << 4) | $lengthSize).
       chr(($baseOffsetSize << 4) | ($version ? $indexSize : 0)).beN(count($items), $idSize);
    foreach ($items as $item) {
        list($itemID, $method, $dataRef, $baseOffset, $extents) = $item;
        $p .= beN($itemID, $idSize);
        if ($version >= 1) {
            $p .= pack('n', $method);
        }
        $p .= pack('n', $dataRef).beN($baseOffset, $baseOffsetSize).pack('n', count($extents));
        foreach ($extents as $extent) {
            $p .= beN($extent[0], $offsetSize);
            if ($version >= 1) {
                $p .= beN($extent[1], $indexSize);
            }
            $p .= beN($extent[2], $lengthSize);
        }
    }
    return fullbox('iloc', $version, 0, $p);
}

// infe version 2 (16-bit item_ID) or 3 (32-bit item_ID)
function infeBox($version, $itemID, $itemType, $name, $contentType = null) {
    $p = beN($itemID, ($version < 3) ? 2 : 4).pack('n', 0).$itemType.$name."\0";
    if (! is_null($contentType)) {
        $p .= $contentType."\0";
    }
    return fullbox('infe', $version, 0, $p);
}

function iinfBox($version, $infes) {
    return fullbox('iinf', $version, 0, beN(count($infes), $version ? 4 : 2).implode('', $infes));
}

// reference box in iref: $idSize 2 (iref version 0) or 4 (version 1)
function refBox($type, $idSize, $from, $tos) {
    $p = beN($from, $idSize).pack('n', count($tos));
    foreach ($tos as $to) {
        $p .= beN($to, $idSize);
    }
    return box($type, $p);
}

// $entries: [item_ID => [[essential, property_index], ...]]
function ipmaBox($version, $flags, $entries) {
    $p = pack('N', count($entries));
    foreach ($entries as $itemID => $assocs) {
        $p .= beN($itemID, $version ? 4 : 2).chr(count($assocs));
        foreach ($assocs as $assoc) {
            if ($flags & 1) {
                $p .= pack('n', ($assoc[0] << 15) | $assoc[1]);
            } else {
                $p .= chr(($assoc[0] << 7) | $assoc[1]);
            }
        }
    }
    return fullbox('ipma', $version, $flags, $p);
}

function hdlrBox($handler, $name) {
    return fullbox('hdlr', 0, 0, pack('N', 0).$handler.str_repeat("\0", 12).$name."\0");
}

// av1C: marker 1, version 1
function av1CBox($profile, $level, $tier, $highBitdepth, $twelveBit, $mono, $ssx, $ssy, $csp, $ipd, $obus) {
    $p = "\x81".chr(($profile << 5) | $level).
       chr(($tier << 7) | ($highBitdepth << 6) | ($twelveBit << 5) | ($mono << 4) |
           ($ssx << 3) | ($ssy << 2) | $csp).
       chr(is_null($ipd) ? 0 : (0x10 | $ipd)).$obus;
    return box('av1C', $p);
}

function ispeBox($width, $height) {
    return fullbox('ispe', 0, 0, pack('NN', $width, $height));
}

function pixiBox($bits) {
    return fullbox('pixi', 0, 0, chr(count($bits)).implode('', array_map('chr', $bits)));
}

function nclxBox($primaries, $transfer, $matrix, $fullRange) {
    return box('colr', 'nclx'.pack('nnn', $primaries, $transfer, $matrix).chr($fullRange << 7));
}

// ICC v2.1 display profile with only a desc tag
function iccProfile($desc) {
    $descTag = 'desc'.pack('N', 0).pack('N', strlen($desc) + 1).$desc."\0".
             pack('NN', 0, 0).pack('n', 0).chr(0).str_repeat("\0", 67);
    $tagOffset = 128 + 4 + 12;
    $header = pack('N', $tagOffset + strlen($descTag))."\0\0\0\0".pack('N', 0x02100000).
            'mntr'.'RGB '.'XYZ '.str_repeat("\0", 12).'acsp'.str_repeat("\0", 4).
            pack('N', 0).pack('NN', 0, 0).pack('NN', 0, 0).pack('N', 0).
            pack('NNN', 0xf6d6, 0x10000, 0xd32d).pack('N', 0).str_repeat("\0", 16 + 28);
    return $header.pack('N', 1).'desc'.pack('NN', $tagOffset, strlen($descTag)).$descTag;
}


// $before . meta . $between . $mdat . $after, where $metaFunc(file offset of $payload in $mdat)
// returns the meta box (its size does not depend on the offset)
function layout($before, $metaFunc, $between, $mdat, $payload, $after = '') {
    $offset = strlen($before) + strlen($metaFunc(0)) + strlen($between) + strpos($mdat, $payload);
    return $before.$metaFunc($offset).$between.$mdat.$after;
}

$files = [];
$ftypAvif = box('ftyp', 'avif'.pack('N', 0).'mif1avifmiafMA1A');
// dummy OBUs (a sequence header OBU type with dummy content)
$obus = "\x0a\x0b\x00\x00\x00\x24\xc4\xff\xdf\x00\x68\x02";

/*
 * single.avif: one av01 image (8-bit 4:2:0) with an Exif item (cdsc), iloc version 0
 */
$payload = "AV1-IMAGE"."EXIF";
$files['single.avif'] = layout($ftypAvif, function($p) use ($obus) {
    $iloc = ilocBox(0, [4, 4, 0, 0], [[1, 0, 0, 0, [[$p, 0, 9]]], [2, 0, 0, 0, [[$p + 9, 0, 4]]]]);
    $iinf = iinfBox(0, [infeBox(2, 1, 'av01', 'Color'), infeBox(2, 2, 'Exif', '')]);
    $iref = fullbox('iref', 0, 0, refBox('cdsc', 2, 2, [1]));
    $ipco = box('ipco', ispeBox(16, 8).                                   // 1
                nclxBox(1, 13, 6, 0).                                     // 2
                av1CBox(0, 0, 0, 0, 0, 0, 1, 1, 0, null, $obus).          // 3
                pixiBox([8, 8, 8]));                                      // 4
    $ipma = ipmaBox(0, 0, [1 => [[0, 1], [0, 2], [1, 3], [0, 4]]]);
    return fullbox('meta', 0, 0, hdlrBox('pict', '').fullbox('pitm', 0, 0, pack('n', 1)).
                   $iloc.$iinf.$iref.box('iprp', $ipco.$ipma));
}, '', box('mdat', $payload), $payload);

/*
 * alpha.avif: color and alpha (auxl, auxC) items, 10-bit monochrome av1C with
 * initial_presentation_delay, AVIF properties that are not parsed (a1lx, a1op, clli),
 * iloc version 1 with base_offset and several extents
 */
$payload = "COLOR-OBU"."AL"."PHA";
$files['alpha.avif'] = layout($ftypAvif, function($p) use ($obus) {
    $iloc = ilocBox(1, [4, 4, 4, 0], [[1, 0, 0, $p, [[0, 0, 9]]], [2, 0, 0, $p + 9, [[0, 0, 2], [2, 0, 3]]]]);
    $iinf = iinfBox(0, [infeBox(2, 1, 'av01', 'Color'), infeBox(2, 2, 'av01', 'Alpha')]);
    $iref = fullbox('iref', 0, 0, refBox('auxl', 2, 2, [1]));
    $ipco = box('ipco', ispeBox(16, 8).                                               // 1
                av1CBox(0, 1, 0, 0, 0, 0, 1, 1, 0, null, $obus).                      // 2
                pixiBox([8, 8, 8]).                                                   // 3
                av1CBox(0, 1, 0, 1, 0, 1, 1, 1, 0, 3, $obus).                         // 4
                pixiBox([10]).                                                        // 5
                fullbox('auxC', 0, 0, "urn:mpeg:mpegB:cicp:systems:auxiliary:alpha\0"). // 6
                box('a1lx', "\x00".pack('nnn', 1, 2, 3)).                             // 7
                box('a1op', "\x00").                                                  // 8
                box('clli', pack('nn', 1000, 400)));                                  // 9
    $ipma = ipmaBox(0, 0, [1 => [[0, 1], [1, 2], [0, 3], [0, 7], [1, 8], [0, 9]], 2 => [[0, 1], [1, 4], [0, 5], [1, 6]]]);
    return fullbox('meta', 0, 0, hdlrBox('pict', 'libavif').fullbox('pitm', 0, 0, pack('n', 1)).
                   $iloc.$iinf.$iref.box('iprp', $ipco.$ipma));
}, '', box('mdat', $payload), $payload);

/*
 * profile2.avif: 12-bit 4:4:4 (seq_profile 2) av1C, colr prof (ICC) and nclx,
 * iloc version 2 with 8-byte offset and length, mdat with size 0 (to the end of the file)
 */
$icc = iccProfile('Tiny Test');
$payload = "AV1-444-12BIT";
$files['profile2.avif'] = layout($ftypAvif, function($p) use ($obus, $icc) {
    $iloc = ilocBox(2, [8, 8, 0, 0], [[1, 0, 0, 0, [[$p, 0, 13]]]]);
    $iinf = iinfBox(0, [infeBox(2, 1, 'av01', '')]);
    $ipco = box('ipco', ispeBox(4, 4).                                     // 1
                av1CBox(2, 31, 1, 1, 1, 0, 0, 0, 0, 15, $obus).            // 2
                box('colr', 'prof'.$icc).                                  // 3
                nclxBox(9, 16, 9, 1).                                      // 4
                pixiBox([12, 12, 12]));                                    // 5
    $ipma = ipmaBox(0, 0, [1 => [[0, 1], [1, 2], [0, 3], [0, 4], [0, 5]]]);
    return fullbox('meta', 0, 0, hdlrBox('pict', '').fullbox('pitm', 0, 0, pack('n', 1)).
                   $iloc.$iinf.box('iprp', $ipco.$ipma));
}, '', pack('N', 0).'mdat'.$payload, $payload);

/*
 * truncated.avif: single.avif cut in the middle of the mdat
 */
$files['truncated.avif'] = substr($files['single.avif'], 0, strlen($files['single.avif']) - 5);

/*
 * tiny.icc: ICC profile (version 2.1) with the description "Tiny Test"
 */
$files['tiny.icc'] = $icc;

foreach ($files as $name => $data) {
    file_put_contents("$dir/$name", $data);
    echo "$name: ".strlen($data).PHP_EOL;
}
