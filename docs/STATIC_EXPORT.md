# 静的書き出しと SFTP 公開（試作）

公開中の固定ページを HTML・CSS・画像のファイルにして、SFTP で公開先へ置く。設定しなければ何も動かず、今までの公開（サーバーで描画）は変わらない。

```
php artisan agentcms:static-export --page=price --public-url=https://example.com
php artisan agentcms:static-publish <表示されたフォルダ> --mode=switch
```

設定は `.env.example` の `AGENTCMS_STATIC_*`。鍵は中身ではなく、サイトのフォルダの外に置いたファイルの場所を書く。鍵ファイルの代わりに ssh-agent を使うなら、`AGENTCMS_STATIC_SFTP_AGENT_SOCKET` に `$SSH_AUTH_SOCK` の値を書く（両方は書けない）。ホスト鍵の `SHA256:…` が違う相手には送らない。

## 書き出し部品の約束

CMS → **入力フォルダ** → 書き出し → **出力フォルダ** → 送信。書き出し（`core/src/StaticExport/StaticExporter.php`）は Laravel も DB も使わない。この節の約束を守れば、別の言語で作り直せる。

### 入力：`input.json` と HTML

| 項目 | 中身 |
| --- | --- |
| `format` | `sitegrowkit.static-input/1` |
| `publicUrl` | 公開先の住所。`https://example.com` か、サブフォルダなら `https://example.com/school` |
| `server` | 省略可。`xserver` なら公開先向けの `.htaccess` を足す（下の「XServer」） |
| `renderedAt` | 描画した日時（ISO 8601） |
| `internalOrigins` | 親機の住所の一覧。書き出しで `publicUrl` に置き換える。サブフォルダのときは、ルート起点の参照（`/price`）も `/school/price` にする |
| `assetRoots` | `urlPrefix`（例 `/storage/`）と実フォルダ `dir` の組。長い prefix を先に見る |
| `pages` | `path`（例 `/price`）と、HTML の場所 `source`（入力フォルダからの相対） |

入力を作る側が、公開済みの内容だけを入れる。CMS は訪問者と同じ入口（HTTP kernel）で描いた HTML を渡す。

### 出力：`files/` と `manifest.json`

| 項目 | 中身 |
| --- | --- |
| `format` | `sitegrowkit.static-export/2` |
| `version` | 版。各行 `<sha256>␣␣<path>` を並べ替えて改行でつないだものの sha256、先頭 16 桁。**中身が同じなら同じ版** |
| `publicUrl` / `renderedAt` | 入力と同じ |
| `files[]` | `path`・`kind`（`page` / `asset`、`server` を選んだときだけ `config`）・`size`・`sha256` |
| `linksOutsideExport` | 書き出しに含まれないページへのリンク |

- `/price` は `files/price/index.html` になる
- 画像・CSS・JS・フォントは `files/_assets/<中身の sha256 の先頭 32 桁>.<拡張子>`。中身が変われば名前も変わる。CMS のページの名前に `_` は使えないので、`assets` という名前のページともぶつからない
- 入れるのは HTML と CSS が指すファイルだけ。`assetRoots` の外は、symlink の先でも入れない
- 参照の値以外は HTML を書き換えない（CMS は渡す前に、応答ごとに変わる CSP の `nonce` を外す。残すと、同じ内容でも毎回別の版になる）
- `server` を選んだときだけ、ページのいちばん上のフォルダと `_assets/` に `.htaccess` が入る。公開フォルダの直下には置かない（管理画面が書いた物とぶつかるため）
- `manifest.json` は最後に書く。無ければ途中で止まったもの。公開先の公開フォルダには置かない

**止める条件**：参照先のファイルが無い、フォームがある、`import` を使う JS がある、内部の住所・手元のパス・秘密鍵・CSRF の印が残っている。CMS 側はさらに、下書き・予約前の文字と設定の秘密を DB と設定から集め、1 件でも当たれば止める。見つけた文字は表示しない。

## 送信

どちらも「仮の名前へ書く → 読み戻して照合 → 名前を置き換える」で 1 ファイルずつ置く。切れたら同じコマンドをもう一度流す。済んだファイルは送らない。公開先には `posix-rename@openssh.com`（OpenSSH の SFTP）が要る。

| | `switch` | `in-place` |
| --- | --- | --- |
| 公開フォルダ | `<root>/current`（symlink）を指すように設定できるサーバー | 変えられないサーバー |
| 手順 | 画像・CSS を `<root>/_assets` へ、HTML を `releases/<版>` へ全部送り、照合してから `current` を 1 回で付け替える | `.htaccess` → 画像・CSS → HTML → 削除 |
| 途中で切れたとき | 全ページが前の版のまま | 全ページ開く。**HTML を置き換えている間に切れると、ページ同士で新旧が混ざる**。送りかけの物は公開フォルダの外（`<root>/.sitegrowkit-static/incoming/`）に残る（下の「送りかけの物」） |
| 残すもの | 今の版と 1 つ前（HTML・画像・CSS）、`<root>/.sitegrowkit-static/releases/`（版ごとの、置いた物の記録） | 1 つ前の版の画像・CSS、`<root>/.sitegrowkit-static/inventory.json`（置いた物の一覧と、その中身の sha256） |

- どちらの方式も、**消す・上書きするのは自分の記録にある物だけ**。中身が違う同名のファイルがあれば、何も送らずに止まる（`in-place` は `--overwrite` で上書きできる）。中身が同じなら使うが、自分の物にはせず、後で消さない（`--overwrite` を付けても同じ）
- `in-place` は、置いた物の中身も見る。置いた後に人が直したファイル（途中で切れた所へ、人が置いた物も）は、上書きせずに止まる。新しい版に無くなったページなら、消さずに残して知らせる
- `switch` は、`current` が自分の置いた版でない場所を指していても止まる。`current` は先に作らず、CMS 本体の配置先とは別の `root` を使う
- `in-place` は `public_dir` も記録し、変わっていたら止まる（`--overwrite` を付けても）。`public_dir` の記録が無い前の形の一覧なら、前の公開も同じ公開フォルダだったと確かめてから、1 回だけ `--confirm-public-dir` を付ける
- 前の形の一覧（`sitegrowkit.static-inventory/1`）には中身の記録が無い。画像・CSS（名前が中身の hash）と、新しい版と同じ中身の物は見分けられる。**ほかのページは人が直したか分からないので、上書き・削除になるなら、名前を挙げて何も変えずに止まる**。確かめてから、1 回だけ `--overwrite` を付ける。その後は中身を記録するので要らない
- `switch` で、版のフォルダの中身を書いていなかった頃の記録しか無い古い版は、消さずに残して知らせる。中身を確かめてフォルダごと手で消せば、次の公開で記録と画像も片付く
- **`root` は URL で開けない場所にする**。`.sitegrowkit-static/` に、一覧と、送りかけの本文が入る。よい例は `root` が `/srv/site`、公開フォルダが `/srv/site/public_html`（switch は `/srv/site/current`）。`root` が公開フォルダの中にあると、切れた後に、まだ公開していない本文が URL で読める
- **送りかけの物**（`in-place` の `incoming/`）：断られた・照合が合わないなど、つながったまま止まったときは、送りかけた 1 つをその場で消す。接続が切れた・相手が黙った・コマンドが落ちたときは消しに行けず、**次の公開が最後まで終わるまで残る**（次の公開も途中で止まれば、残ったまま）
- 相手が 30 秒黙ったら、失敗として終わる
- 1 回の書き出しが公開物の**全部**になる。前回あって今回ないページは消える
- 1 つ前の版の画像・CSS は、次の公開まで残す。切り替えの直前に HTML を受け取った訪問者が、後から取りに来ても開く。続けて 2 回公開すると、2 つ前の版の画像は 404 になり得る
- 前の版へ戻すときは、前の版の書き出しフォルダを指定して `agentcms:static-publish` を流す。`switch` なら公開先に残っている版へ付け替えるだけで済む。**書き出しフォルダは消さずに取っておく**

## XServer

XServer は、公開先の前にある中継サーバーが URL ごとに応答をためる。`current` を 1 回で付け替えても、ためた時刻がページごとに違うので、訪問者には新旧の料金が混ざって見える。`--server=xserver`（`AGENTCMS_STATIC_SERVER=xserver`）で書き出すと、次の `.htaccess` を足す。

| 対象 | `Cache-Control` |
| --- | --- |
| HTML | `no-cache`（毎回、公開先に確かめる） |
| `_assets/`（中身が変わると名前も変わる） | `public, max-age=31536000, immutable` |

選ばなければ何も足さない。Apache の `mod_headers` が無いサーバーでは、足しても効かない。公開した後に `curl -I <ページの URL>` で `cache-control: no-cache` が出ることを確かめる。

2026-12-25 に共有レンタルサーバーで測った値：指定が無いとき、HTML は取得から約 60 秒、CSS は約 120 秒ためられる。3 ページを時刻をずらして開いてから `switch` で公開すると、`.htaccess` なしでは約 30 秒、新旧の料金が混ざった。ありでは、公開の直後から全ページが新しい版だった。


## 試作でやっていないこと

トップページ・投稿・検索・ページ送り・PDF（`/media/file/…`）の書き出し、応答ヘッダー（XServer 向けの `Cache-Control` を除く。CSP を含む）、画面、予約時刻の自動実行、1 つ前へ戻す専用のコマンド。

## 依存

`phpseclib/phpseclib` 3（MIT）を足した。一緒に `paragonie/random_compat`（MIT）が入る。MIT は GPLv3 と両立する（GNU のライセンス一覧の Expat License）。Laravel の公式 SFTP アダプタ（`league/flysystem-sftp-v3`・中身は phpseclib）は、symlink の付け替えと上書きの置き換えを持たないので使わない。

## 試験

- `template/tests/{Unit,Feature}/StaticExport/`：Docker なし。全部の操作の位置で切る
- `scripts/static-publish-drill/run.sh`：試験用の SFTP＋Web サーバーのコンテナを 1 つ立て、本物の TCP を切って HTTP で確かめる。最初に、他人の物に触らないことと、黙った相手を時間切れで諦めることも見る（`DRILL_ONLY=guard` でそこだけ）
- `scripts/static-publish-drill/remote.php`：実在のサーバーで、公開コマンドの通信を途中で切り、ふつうの URL で確かめる。接続先は環境変数で渡し、リポには書かない。1 本ずつ順に流す。`REMOTE_ROOT` は URL で開けない場所にし、公開側の `<名前>/` には、`REMOTE_ROOT/<名前>/current`（in-place は `public_html`）への symlink だけを置く
