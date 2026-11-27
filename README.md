IO_AVIF
=======

English version: [README.en.md](README.en.md)

AVIF (AV1 Image File Format) のバイナリを解釈/編集する為のライブラリです。
`IO_AVIF` は IO_ISOBMFF の `IO_ISOBMFF` をそのまま継承したクラスで、box の解釈・書き出しは IO_ISOBMFF が行います (av1C などの AVIF の box も IO_ISOBMFF が扱います)。
このパッケージには AVIF 向けのサンプルツールと、サンプル画像 `avif-samples/bbb_4k.avif` が入っています。
IO_Bit と IO_ISOBMFF (と、その依存の IO_ICC) が必要です。
利用に制限はかけません。コピーも改変もご自由にどうぞ。MIT ライセンスにしました。
自分の環境だと動かないとか、機能が欲しいとかいった要望があれば連絡下さい。

# License

MIT License

`avif-samples/bbb_4k.avif` の著作権表示は [avif-samples/copyright.md](avif-samples/copyright.md) にあります (Creative Commons Attribution 3.0)。

# Install

```
% composer require yoya/io_avif
```

# Usage

- avifdump.php (box の木のダンプ。`-t` で type だけ、`-h` で 16 進ダンプ付き)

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

- aviftree.php (property と item の一覧)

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

- avifrebuild.php / avifdelbox.php / avifaddiccp.php (作り直し / box の削除 / ICC プロファイルの追加)

```
% php vendor/yoya/io_avif/sample/avifrebuild.php -f input.avif > output.avif
% php vendor/yoya/io_avif/sample/avifdelbox.php -f input.avif -t iref > output.avif
% php vendor/yoya/io_avif/sample/avifaddiccp.php -f input.avif -p sRGB.icc > output.avif
```

上の出力は `avif-samples/bbb_4k.avif` のものです。これを avifrebuild.php にかけると、入力と同じバイト列になります。

PHP から使う方法 (`parse`, `build`, `getBoxesByTypes` など) は IO_ISOBMFF の README を見て下さい。`new IO_ISOBMFF()` を `new IO_AVIF()` に替えれば同じように使えます。

# 設計概要

| クラス | 役割 |
|---|---|
| `IO_AVIF` | `IO_ISOBMFF` を継承しただけのクラス (追加のメソッドは無い) |
| `IO_ISOBMFF` (別パッケージ) | box の木の parse / build / dump / tree、iloc のオフセットの書き直し |
| `IO_Bit`, `IO_ICC` (別パッケージ) | ビット単位の読み書き / ICC プロファイルの表示 |

# 機能

| 機能 | サンプル (`sample/`) |
|---|---|
| box の木のダンプ | `avifdump.php` |
| property と item の一覧 | `aviftree.php` |
| 作り直し | `avifrebuild.php` |
| box の削除 | `avifdelbox.php` |
| ICC プロファイルの追加 | `avifaddiccp.php` |

# 既知の制限

- IO_ISOBMFF の制限をそのまま受け継ぐ (IO_ISOBMFF の README の「既知の制限」を参照)。
- aviftree.php は av1C の中身 (プロファイル、ビット深度など) を出さない。中身は avifdump.php で見る。
- a1op, a1lx, lsel, clli, mdcv などの AVIF 向けの property は解釈しない (build では元のバイト列のまま書く)。

# Test

```
% php tests/run.php
```

# Reference

- https://aomediacodec.github.io/av1-avif/
- https://github.com/AOMediaCodec/av1-avif/wiki
- https://github.com/yoya/IO_ISOBMFF

## IO_Bit の利用箇所

Composer では `yoya/io_bit` を直接要求します。box のバイナリ処理で `IO_Bit` を呼ぶのは、親クラスの `IO_ISOBMFF` です。

[IO_Bit Wiki](https://github.com/yoya/IO_Bit/wiki)
