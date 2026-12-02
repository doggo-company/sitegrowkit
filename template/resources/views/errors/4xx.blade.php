{{-- 404 以外の 4xx の画面。英語の既定画面（403 | Forbidden など）を出さない。
     DB や設定が読めないときにも出るので、レイアウトも部品も使わない。
     文言は呼び出し側（413・419・429 など）が $heading と $lead で渡す。管理画面の CSP に合わせて style には nonce を付ける --}}
<!doctype html>
<html lang="ja">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex">
<title>{{ $heading ?? 'このページは開けません' }}</title>
<style nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">body{margin:0;font-family:system-ui,-apple-system,"Hiragino Sans",sans-serif;background:#fafaf7;color:#222}main{max-width:36rem;margin:0 auto;padding:4rem 1rem;line-height:1.8}h1{font-size:1.4rem}</style>
</head>
<body>
<main>
<h1>{{ $heading ?? 'このページは開けません' }}</h1>
<p>{{ $lead ?? 'ページが無いか、見る権限がありません。リンクを開き直すか、トップから探してください。' }}</p>
<p><a href="{{ $back ?? '/' }}">{{ $backLabel ?? 'トップへ戻る' }}</a></p>
</main>
</body>
</html>
