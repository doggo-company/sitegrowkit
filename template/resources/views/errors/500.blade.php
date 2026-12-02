{{-- サーバー側で失敗したときの画面。DB や設定が読めないときにも出るので、レイアウトも部品も使わない。
     英語の例外やファイルの場所は出さない（APP_DEBUG=false のときにこの画面になる） --}}
<!doctype html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">
<title>表示できませんでした</title>
<style nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">body{margin:0;font-family:system-ui,-apple-system,"Hiragino Sans",sans-serif;background:#fafaf7;color:#222}main{max-width:36rem;margin:0 auto;padding:4rem 1rem;line-height:1.8}h1{font-size:1.4rem}</style>
</head>
<body>
<main>
<h1>ページを表示できませんでした</h1>
<p>少し待ってから、もう一度開いてください。続くときは、サイトを一度止めてから起動し直してください。</p>
<p><a href="/">トップへ戻る</a></p>
</main>
</body>
</html>
