# sitegrowkit.pages.dev の元

Cloudflare Pages の `sitegrowkit` に直接アップロードしているページの元です。

2026-11-30 から、紹介とダウンロードは会社サイトの https://doggo-company.com/sitegrowkit/ だけに置きます（元は doggo-company/site の `public/sitegrowkit/index.html`）。
ここは `_redirects` で全部のパスをそこへ 301 で送るだけです。`index.html` は `_redirects` が効かなかったときの控えです。
文言や版を直すときは会社サイトの方だけを直してください（ここに書き足すと、また二重になります）。

- プレビュー: `wrangler pages deploy website/lp --project-name sitegrowkit --branch <枝の名前>`（本番は変わりません）
- 本番に出すのは、確認を取ってから `--branch main` で
