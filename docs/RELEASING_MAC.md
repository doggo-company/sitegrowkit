# Mac アプリの DMG を作る（署名・公証）

配る側の Mac で行う手順です。利用者はこの手順を使いません（DMG を開いてアプリをドラッグするだけです）。

## 要るもの

- Apple シリコンの Mac・Xcode の Command Line Tools（`xcrun swiftc`・`codesign`・`notarytool`・`stapler`）
- キーチェーンに入った「Developer ID Application」の証明書
- `xcrun notarytool store-credentials` で保存した notarytool の profile（パスワードや API キーは、リポにも環境変数にも置きません）
- 同梱する PHP（`packages/launcher/runtime/runtime-manifest.json` の `php.command` で static-php-cli から作ったもの。sha256 は manifest に固定しています）
- Node.js 20 以上・pnpm・composer（配る側で見本サイトのもとを作るため）

## 1. アプリの zip を作る

commit した状態の作業ツリーで流します。

```bash
pnpm -C packages/cli install --frozen-lockfile
pnpm -C packages/cli build
node scripts/package-release.mjs
SGK_PHP_BINARY=<作った php> SGK_PHP_LICENSE_DIR=<spc の license フォルダ> \
  node scripts/package-gui.mjs --platform macos
```

見本サイトのもとを作るときの composer は、PATH の先頭の `php` で動きます。PHP 8.3 より古いと止まるので、Homebrew なら `export PATH=/opt/homebrew/opt/php@8.5/bin:$PATH` を先に打ちます。

`release/sitegrowkit-desktop-2.1-<本体の版>-macos-arm64.zip` ができます（この時点では署名していません）。

## 2. 署名・公証・DMG

```bash
export SGK_SIGN_IDENTITY="Developer ID Application: <名前> (<Team ID>)"
export SGK_NOTARY_PROFILE=<profile の名前>
export SGK_DESKTOP_VERSION=<アプリの版。例 2.7>
node scripts/sign-macos-desktop.mjs prepare release/sitegrowkit-desktop-2.1-<本体の版>-macos-arm64.zip
node scripts/sign-macos-desktop.mjs submit-app   # 公証に出して、結果を待つ
node scripts/sign-macos-desktop.mjs staple-app
node scripts/sign-macos-desktop.mjs package      # DMG を作って署名する
node scripts/sign-macos-desktop.mjs submit-dmg
node scripts/sign-macos-desktop.mjs finish
```

- `prepare` は中の実行ファイル（同梱の Node と PHP）を hardened runtime で署名し、JIT を使う2つにだけ `allow-jit` を付けます。署名で変わったファイルの値を `integrity.json` に取り直してから、外側の `.app` を署名します
- `submit-*` は申請 ID を `release/<名前>-notary/` に先に保存してから待ちます。途中で切れたら同じ phase をもう一度流すと、二重に申請せずに続きから待ちます
- 公証のログに指摘が1件でもあれば止まります
- 既にある配布物は上書きしません。作り直すときは版を変えるか、`release/` の前の物を片づけてから流します

## 3. 配る前に確かめる

ダウンロードした状態に近づけるため、DMG に quarantine の印を付けてから、新しい場所で開きます。

```bash
xattr -w com.apple.quarantine "0081;$(printf %x $(date +%s));Safari;" <DMG>
spctl -a -vv -t open --context context:primary-signature <DMG>   # accepted / Notarized Developer ID
hdiutil attach -nobrowse <DMG>
ditto /Volumes/SiteGrowKit/SiteGrowKit.app <新しいフォルダ>/SiteGrowKit.app
spctl -a -vv <新しいフォルダ>/SiteGrowKit.app                     # accepted / Notarized Developer ID
xcrun stapler validate <新しいフォルダ>/SiteGrowKit.app
```

そのあとアプリを開き、ブラウザに「はじめる」の画面が出るところまで見ます。
