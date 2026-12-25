# 静的書き出しと SFTP 公開（試作）

公開中の固定ページを HTML・CSS・画像のファイルにして、SFTP で公開先へ置く。設定しなければ何も動かず、今までの公開（サーバーで描画）は変わらない。

```
php artisan agentcms:static-export --page=price --public-url=https://example.com
php artisan agentcms:static-publish <表示されたフォルダ> --mode=switch
```

設定は `.env.example` の `AGENTCMS_STATIC_*`。鍵は中身ではなく、サイトのフォルダの外に置いたファイルの場所を書く。ホスト鍵の `SHA256:…` が違う相手には送らない。

## 書き出し部品の約束

CMS → **入力フォルダ** → 書き出し → **出力フォルダ** → 送信。書き出し（`core/src/StaticExport/StaticExporter.php`）は Laravel も DB も使わない。この節の約束を守れば、別の言語で作り直せる。

### 入力：`input.json` と HTML

| 項目 | 中身 |
| --- | --- |
| `format` | `sitegrowkit.static-input/1` |
| `publicUrl` | 公開先の住所。`https://example.com` の形（パスは不可） |
| `renderedAt` | 描画した日時（ISO 8601） |
| `internalOrigins` | 親機の住所の一覧。書き出しで `publicUrl` に置き換える |
| `assetRoots` | `urlPrefix`（例 `/storage/`）と実フォルダ `dir` の組。長い prefix を先に見る |
| `pages` | `path`（例 `/price`）と、HTML の場所 `source`（入力フォルダからの相対） |

入力を作る側が、公開済みの内容だけを入れる。CMS は訪問者と同じ入口（HTTP kernel）で描いた HTML を渡す。

### 出力：`files/` と `manifest.json`

| 項目 | 中身 |
| --- | --- |
| `format` | `sitegrowkit.static-export/1` |
| `version` | 版。各行 `<sha256>␣␣<path>` を並べ替えて改行でつないだものの sha256、先頭 16 桁。**中身が同じなら同じ版** |
| `publicUrl` / `renderedAt` | 入力と同じ |
| `files[]` | `path`・`kind`（`page` / `asset`）・`size`・`sha256` |
| `linksOutsideExport` | 書き出しに含まれないページへのリンク |

- `/price` は `files/price/index.html` になる
- 画像・CSS・JS・フォントは `files/assets/<中身の sha256 の先頭 32 桁>.<拡張子>`。中身が変われば名前も変わる
- 入れるのは HTML と CSS が指すファイルだけ。`assetRoots` の外は、symlink の先でも入れない
- 参照の値以外は HTML を書き換えない
- `manifest.json` は最後に書く。無ければ途中で止まったもの。公開先の公開フォルダには置かない

**止める条件**：参照先のファイルが無い、フォームがある、`import` を使う JS がある、内部の住所・手元のパス・秘密鍵・CSRF の印が残っている。CMS 側はさらに、下書き・予約前の文字と設定の秘密を DB と設定から集め、1 件でも当たれば止める。見つけた文字は表示しない。

## 送信

どちらも「仮の名前へ書く → 読み戻して照合 → 名前を置き換える」で 1 ファイルずつ置く。切れたら同じコマンドをもう一度流す。済んだファイルは送らない。公開先には `posix-rename@openssh.com`（OpenSSH の SFTP）が要る。

| | `switch` | `in-place` |
| --- | --- | --- |
| 公開フォルダ | `<root>/current`（symlink）を指すように設定できるサーバー | 変えられないサーバー |
| 手順 | `releases/<版>` へ全部送り、照合してから `current` を 1 回で付け替える | 画像・CSS → HTML → 削除 |
| 途中で切れたとき | 全ページが前の版のまま | 全ページ開く。**HTML を置き換えている間に切れると、ページ同士で新旧が混ざる** |
| 残すもの | 今の版と 1 つ前 | `<root>/.sitegrowkit-static/inventory.json`（置いた物の一覧） |

- `in-place` が消すのは一覧にある物だけ。同名の別ファイルがあれば止まる（`--overwrite` で上書き）
- 1 回の書き出しが公開物の**全部**になる。前回あって今回ないページは消える
- どちらの方式でも、切り替えの前に HTML を受け取った訪問者が、後から古い画像を取りに来ると 404 になり得る

## 試作でやっていないこと

トップページ・投稿・検索・ページ送り・PDF（`/media/file/…`）の書き出し、`.htaccess` などの応答ヘッダー（CSP を含む）、画面、予約時刻の自動実行、1 つ前へ戻すコマンド。

## 依存

`phpseclib/phpseclib` 3（MIT）を足した。一緒に `paragonie/random_compat`（MIT）が入る。MIT は GPLv3 と両立する（GNU のライセンス一覧の Expat License）。Laravel の公式 SFTP アダプタ（`league/flysystem-sftp-v3`・中身は phpseclib）は、symlink の付け替えと上書きの置き換えを持たないので使わない。

## 試験

- `template/tests/{Unit,Feature}/StaticExport/`：Docker なし。全部の操作の位置で切る
- `scripts/static-publish-drill/run.sh`：試験用の SFTP＋Web サーバーのコンテナを 1 つ立て、本物の TCP を切って HTTP で確かめる
