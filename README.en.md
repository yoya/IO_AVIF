IO_AVIF
=======

This is a library for interpreting/editing AVIF (AV1 Image File Format) binaries.
`IO_AVIF` is a plain subclass of `IO_ISOBMFF` from IO_ISOBMFF; IO_ISOBMFF does the box parsing and writing (it also handles AVIF boxes such as av1C).
This package contains AVIF sample tools and a sample image, `avif-samples/bbb_4k.avif`.
It requires IO_Bit and IO_ISOBMFF (and IO_ICC, which IO_ISOBMFF depends on).
Not limited in use, free to copy and modify by MIT license.
Please contact me if it doesn't work in your environment or you want new features.

# License

MIT License

The copyright notice of `avif-samples/bbb_4k.avif` is in [avif-samples/copyright.md](avif-samples/copyright.md) (Creative Commons Attribution 3.0).

# Install

```
% composer require yoya/io_avif
```

# Usage

- avifdump.php (box tree dump. `-t` for types only, `-h` with a hex dump)

```
% php vendor/yoya/io_avif/sample/avifdump.php -f input.avif
|
type:ftyp(offset:0 len:32):File Type and compatibility
  major:avif minor:0  alt:mif1, avif, miaf, MA1B
|
type:meta(offset:32 len:305):Information about items
  version:0 flags:0
|-  type:hdlr(offset:44 len:33):Handler reference
      version:0 flags:0
(omit)
|-|-|-      type:av1C(offset:246 len:26):
              marker:1 version:1 seq_profile:0 seq_level_idx_0:13
              seq_tier_0:0 high_bitdepth:0 twelve_bit:0 monochrome:0
              chroma_subsampling_x:1 chroma_subsampling_y:1
              chroma_sample_position:0 initial_presentation_delay_present:0
              configOBUs: 0a 0c 00 00 00 6a ef bf e1 bd ff f9 80 40
(omit)
```

- aviftree.php (list of properties and items)

```
% php vendor/yoya/io_avif/sample/aviftree.php -f input.avif
Props:
[1]: ispe width:3840 height:2160
[2]: colr subtype:nclx
[3]: av1C
[4]: pixi channels:8,8,8
Items:
[1]: pitm type:av01 ref:0 offset:409 length:30980
    (mdat:0x199,0x7904) 0A 0C 00 00 00 6A EF BF E1 BD FF F9 80 40 32 F2 ...
    [1?]ispe:3840,2160 [2?]colr:nclx [3]av1C [4?]pixi:8,8,8 
[2]: cdsc:1 type:Exif ref:0 offset:31389 length:216
    (mdat:0x7a9d,0xd8) 00 00 00 00 49 49 2A 00 08 00 00 00 02 00 98 82 ...
Warning:
```

- avifrebuild.php / avifdelbox.php / avifaddiccp.php (rebuild / delete boxes / add an ICC profile)

```
% php vendor/yoya/io_avif/sample/avifrebuild.php -f input.avif > output.avif
% php vendor/yoya/io_avif/sample/avifdelbox.php -f input.avif -t iref > output.avif
% php vendor/yoya/io_avif/sample/avifaddiccp.php -f input.avif -p sRGB.icc > output.avif
```

The output above is for `avif-samples/bbb_4k.avif`. Running avifrebuild.php on it gives the same bytes as the input.

For use from PHP (`parse`, `build`, `getBoxesByTypes`, ...), see the IO_ISOBMFF README. Replace `new IO_ISOBMFF()` with `new IO_AVIF()` and it works the same way.

# Design

| Class | Role |
|---|---|
| `IO_AVIF` | Plain subclass of `IO_ISOBMFF` (no added methods) |
| `IO_ISOBMFF` (separate package) | Box tree parse / build / dump / tree, rewriting of iloc offsets |
| `IO_Bit`, `IO_ICC` (separate packages) | Bit-level reading and writing / printing ICC profiles |

# Features

| Feature | Sample (`sample/`) |
|---|---|
| Box tree dump | `avifdump.php` |
| Property and item list | `aviftree.php` |
| Rebuild | `avifrebuild.php` |
| Delete boxes | `avifdelbox.php` |
| Add an ICC profile | `avifaddiccp.php` |

# Known limitations

- The limitations of IO_ISOBMFF apply as they are (see "Known limitations" in the IO_ISOBMFF README).
- aviftree.php does not print the content of av1C (profile, bit depth, ...). Use avifdump.php to see it.
- AVIF properties such as a1op, a1lx, lsel, clli and mdcv are not parsed (build writes their original bytes).

# Test

```
% php tests/run.php
```

# Reference

- https://aomediacodec.github.io/av1-avif/
- https://github.com/AOMediaCodec/av1-avif/wiki
- https://github.com/yoya/IO_ISOBMFF
