# IO_AVIF

AVIF のバイナリを解釈・編集する PHP ライブラリ (IO_ISOBMFF を継承、IO_Bit・IO_ICC にも間接的に依存)。本体は [IO/AVIF.php](IO/AVIF.php) だが中身は空で、処理はすべて IO_ISOBMFF にある。AVIF 向けのサンプルは [sample/](sample/)。

# 互換性

IO_AVIF に依存するライブラリは無い (`../IO_*/composer.json` と require を grep して確認)。
一方、IO_AVIF の挙動はほぼ IO_ISOBMFF で決まる。AVIF の不具合の多くは IO_ISOBMFF 側で直すことになるので、その場合は IO_ISOBMFF の CLAUDE.md に従う。

- 既存の挙動を変える修正は、依存側 (`../IO_*`) での使われ方を grep で確かめてから行う。
- 明らかなバグ修正以外で挙動が変わるもの (サンプルの出力形式、オプションなど) は、メジャーバージョンを上げて扱う。

# テスト

`php tests/run.php` で回帰テストを実行する (失敗すると終了コード 1)。
IO_ISOBMFF・IO_Bit・IO_ICC は vendor/ (composer install) か include_path から読む。例: `php -d include_path=.:../IO_Bit:../IO_ICC:../IO_ISOBMFF tests/run.php`。
追跡しているサンプル画像は `avif-samples/bbb_4k.avif` だけ。avifrebuild.php にかけると入力と同じバイト列になる。
バグを直したら、ここにテストを足す。

# リリース作業

バージョン番号は指示されたものを使う。進め方は過去のリリースの形に倣い、迷う点や手順に無い気づきがあれば報告する。

1. 変更の把握
   - 手元が公開済みの状態と揃っていて、リリースに含めない変更が混じっていないことを確かめる。
   - 前回のタグから何が変わったかを、コミットの本文まで読んで把握する。
2. 動作の確認
   - `php tests/run.php` が通ることと、`avif-samples/bbb_4k.avif` を avifrebuild.php にかけて入力と同じになることを確かめる。
3. README の更新
   - README.md と README.en.md が、今回の変更を含めた現状を表しているか見直し、必要なら直す。両者の内容は揃える。
   - 直す必要が無ければ、そう判断したことを報告する。
   - 直したものは、バージョン番号の変更とは別のコミットにする。
4. バージョン番号の更新
   - [IO/AVIF.php](IO/AVIF.php) 冒頭の `IO_AVIF class - vX.Y` を新しい番号にし、それだけのコミットにする。
   - メッセージは `vX.Y => vA.B` の形にする (例: `v2.2 => v3.0`。2.0 と 2.1 のタグは版のコミットでなく fork のコミットに付いている)。
5. タグ
   - 前回と同じ形式 (`2.2` のように v なし、2 桁) でタグを打ち、ブランチと一緒に公開する。
6. GitHub リリース
   - これまで GitHub リリースは作っていない。作るよう指示されたら、タイトルは変更の要約にし、利用者が読んで分かる言葉で書く。
7. Wiki
   - Wiki は別リポジトリ (`git@github.com:yoya/IO_AVIF.wiki.git`)。Home (紹介・インストール・ページ一覧)、Design (設計・実装詳細・既知の制限)、Usage (コード例)、Samples (sample/ のスクリプトの使い方) のページがある。
   - Format (ファイル形式の解説。入門から実務までの 4 段階、図は Wiki の images/ の SVG) のページもある。形式の扱いを変えたら (読めるようになった版や拡張、直した制限など)、その記述も直す。
   - API のページは無く、IO_ISOBMFF の Wiki の API を指している。
   - 今回の変更で古くなった記述が無いか見て、あれば直す (既知の制限に書いた不具合を直したら、その行も消す)。README と食い違わないようにする。
8. 反映の確認
   - Packagist (`yoya/io_avif`) に新しい版が反映されていることを確かめる (リリースを作ったなら、最新版として見えていることも)。

## 依存の順序

- Packagist には io_icc → io_isobmff → io_avif の順に出す。io_avif は io_isobmff の新しい版が Packagist に出てから出す。
- io_isobmff のメジャーバージョンが上がったら、composer.json の `yoya/io_isobmff` の制約がそれを許すように直す。
  今は `"yoya/io_isobmff": "~2.0 || ^4.0"`。IO_ISOBMFF 3.x は選ばない (3.0 は Packagist 上の IO_ICC と両立せずインストールできない)。

公開する文書 (コミットメッセージ、リリースノート、README、Wiki) には、`./tmp/` 由来のファイル名や中身を入れない。
