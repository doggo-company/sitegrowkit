# AI をつなぐ（デスクトップアプリ・1期）

SiteGrowKit の Mac アプリ（デスクトップ）から、利用者が**自分の AI の契約**をつなぐ仕組みの決めごとです。
このファイルが正本です。管理画面の「AI でカスタマイズする」と `docs/AI_AGENTS.md` は、ここに合わせます。

- 決めた日: 2026-11-29（Issue #12）
- 方針: **各社が公式に認めている形だけ**を使う。ほかのアプリがやっていても、規約で確かめられない形は入れない

## できること

| つなぎ方 | 中身 | 料金 |
|---|---|---|
| **Continue with ChatGPT** | OpenAI 公式の Sign in with ChatGPT（オープンソース・手元で動くアプリ向けの口）。ChatGPT のプランの使用量で動く | 利用者の ChatGPT のプラン |
| **API キー**（OpenAI・Claude・Gemini） | 利用者が各社の開発者向け画面で発行したキーを貼る | 利用者と各社の間で完結 |
| **ターミナルで開く（上級者向け）** | サイトのフォルダでターミナルを開くだけ。公式のままの `claude` / `codex` を利用者が自分で起動し、自分の契約でログインする | 利用者の契約 |

使い道は1つだけ: **見出しと説明文の案を出す**（ページの説明を書くと、見出し3案と説明文1案が返る。サイトには入らない）。

## できないこと（入れない）

- **Claude の月額プラン（Pro・Max）を SiteGrowKit の機能として使う**: 第三者のアプリが claude.ai のログインを提供すること、資格情報を集める・保存する・仲介することは認められていない（code.claude.com/docs/en/legal-and-compliance）。Agent SDK で作った製品も事前承認なしでは不可（code.claude.com/docs/en/agent-sdk/overview）。→ API キーか、「ターミナルで開く」から公式の Claude Code に本人がログインする形だけ
- **Gemini の月額プラン（Google AI Pro）**: Gemini CLI の OAuth を第三者のソフトから使うのは規約違反（google-gemini/gemini-cli docs/resources/tos-privacy.md）。→ API キーだけ
- **Cursor**: 2期。規約と課金の本文を確かめてから
- **SiteGrowKit を有料で配る・有料ホスティングで ChatGPT のプランを使う**: オープンソース向けの口は「paid or remotely hosted」を外している。出すなら OpenAI の interest form を出して待つ（まだ出していない）

## 置き場所（いちばん大事な線）

- 鍵とトークンは**ランチャー（利用者のパソコン）の中だけ**。`template/` の管理画面は本番サーバーにも配られるので、そちらには置かない
- サイトのフォルダ（`.agentcms/local/` を含む）には書かない。AI のエージェントが読める場所の近くに鍵を置かない
- DOGGO のサーバーにも送らない
- **Mac**: キーチェーン（サービス名 `SiteGrowKit AI`、項目名 `chatgpt` / `chatgpt-host` / `openai-api` / `claude-api` / `gemini-api`）
  - 値はコマンドの引数に乗せない。`/usr/bin/security -i` の**標準入力**で `add-generic-password` を渡す。`ps` には `security -i` しか出ない
  - 値は JSON を base64url にしてから入れる（`security -i` の引用の中で壊れる文字を持たせない）。書いたあと読み直して一致を確かめる
  - `security -i` は1行がおよそ 4096 バイトで切れる（2026-11-30 実測: 5334 字の値が 4037 字で保存された）。ChatGPT の記録は数 KB あるので、3000 字ずつ `<名前>-part-<n>` に分けて入れ、元の項目には `parts:<数>` だけを書く
- **それ以外（Windows の WSL 側を含む）**: `~/.config/sitegrowkit/ai/<項目名>.json`（0600・一時ファイルから rename で原子的に書く）。SIWC の文書が認めている置き方
  - **Windows の資格情報マネージャーは未対応**（WSL から呼ぶ形を実機で確かめていないため）
  - このときは暗号化しないファイルなので、「AI をつなぐ」の冒頭にそう書く
- 画面へ返すのは「つながっているか」「キーの末尾4文字」「使うモデルの名前」だけ。キーの入力は 127.0.0.1・トークン付きの画面の中を1回だけ通る
- 相手の返したエラーの本文は画面にもログにも出さない（キーの一部が入ることがある）。状態コードで言い分ける

## ChatGPT（Sign in with ChatGPT）の手順

出典: developers.openai.com/siwc/token-sharing-open-source（overview・sign-in・profiles-and-sessions・token-reference・models-and-inference・errors-and-recovery・preview-limitations）、/siwc/ui-ux-guidelines

1. 初回の前に `ext_agent_host_id` を `urn:uuid:<UUIDv4>` で作り、キーチェーンの `chatgpt-host` に保存して使い回す
2. 受け口を `127.0.0.1` で先に立てる。経路は `/auth/callback` で固定。ポートは 1455 を試し、ふさがっていれば空きポート（変えてよいのはポートだけ）
3. 毎回 state・nonce・PKCE(S256) を作り、`https://auth.openai.com/api/accounts/authorize` を既定のブラウザで開く
   - 初回: `client_id=dynamic_agent_client`、`agent_name_hint=SiteGrowKit`
   - 2回目以降: 保存した `client_id`（`oaiapp_…`）。`agent_name_hint` は付けない。`login_hint` に保存したメール
   - scope は `openid profile email offline_access resource.invoke chatgpt.tokens.use.direct`、resource は `https://api.openai.com/v1`
   - `id_token_hint` は付けない（URL にトークンを載せない。アカウントの選び直しが1画面増えるだけ）
4. 戻ってきたら state を確かめる。`error=access_denied` なら止めて「つなぎませんでした」
5. code を `https://auth.openai.com/api/accounts/oauth/token` で交換（client secret は無い）
6. ID トークンを JWKS で署名確認し、iss・aud（発行された client_id）・exp・nonce を確かめる。2回目以降は `sub` が前と同じかも見る
7. トークン応答の scope に `chatgpt.tokens.use.direct` が無ければ「サインインはできたが、プランを使う許可が出ていない」と出し、API キーを案内する
8. 呼び出しは `POST /v1/responses` に `store:false`・`stream:true`・`instructions`。`response.completed` を受けて初めて成功。モデルは `GET /v1/models` の `visibility:"list"` から、名前に Luna を含む物（無ければ先頭）
9. アクセストークンの期限の1分前に更新。更新トークンは入れ替わるので、3つをまとめて差し替える。同時に2本更新しない。`invalid_grant` などで使えなくなったらトークンを消して「つなぎ直しが必要」
10. 切るとき: `revocation_endpoint` に更新トークンを送って取り消してから手元のトークンを消す。`client_id` と人の対応、ホスト ID は残す。取り消しを確かめられなければ、ChatGPT の設定から外すよう案内する
11. 初回サインインのあとに1回だけ「ChatGPT のプランを使っています」を出す。出したかどうかはランチャー側（`chatgpt-host`）に持つ（画面のポートは起動のたびに変わり、ブラウザの保存は使えないため）
12. 使用量の上限（`subscription_sharing_usage_limit_exceeded`）は「使用量を管理」（https://chatgpt.com/settings/usage）へ案内する

ボタンの文字は公式の推奨どおり **Continue with ChatGPT**（日本語の公式表記は未確認なので訳さない）。`data-oai-siwc-button` を付ける。**ChatGPT のロゴは、公式の配布物を入手できていないので付けていない**（未完）。

## API キー

| 相手 | 確かめ方（文章は作らない） | 使うモデル | 案を出す呼び出し |
|---|---|---|---|
| OpenAI | `GET /v1/models`（`Authorization: Bearer`） | `gpt-6-luna`（無ければ `gpt-5.6-luna`） | `POST /v1/responses`（`store:false`） |
| Claude | `GET /v1/models`（`x-api-key`・`anthropic-version: 2026-10-21`） | `claude-haiku-5-5`（無ければ `claude-haiku-4-5`） | `POST /v1/messages`（`effort: low`） |
| Gemini | `GET /v1beta/models`（`x-goog-api-key` ヘッダー。URL にキーを載せない） | `gemini-3.5-flash-lite`（無ければ `gemini-4-hydrogen`） | `POST /v1beta/models/<model>:generateContent` |

- モデルは各社が「安い・速い」と案内している物を選ぶ（利用者の請求になるため、最新・最上位を選ばない）
- 確かめは一覧を読むだけなので、**支払いの登録が済んでいるかまでは分からない**。最初の「案を出す」が 402/429 で落ちたら、各社の管理画面を見るよう案内する
- 料金の文（「月額プランとは別に請求されます」など）は、各社の料金ページの本文をまだ確かめていないので**画面に出していない**

## ターミナルで開く（上級者向け）

- サイトのカードの「ターミナルで開く（上級者向け）」→ 説明の画面 →「ターミナルを開く」
- Mac は `open -a Terminal <サイトのフォルダ>`、Windows（WSL）は `wt.exe wsl.exe --cd <フォルダ>`、無ければ PowerShell から WSL を開く。**Windows は実機で未確認**
- 受け取るのはサイトの ID だけ。サーバーが `validProject` で確かめた絶対パスだけを、shell を通さず引数の配列で渡す。コマンドは打たない・流さない
- CLI を勝手に入れない。よくある置き場所（`~/.local/bin`・`/opt/homebrew/bin` など）に `claude` / `codex` があるかだけを見て、無ければ公式の入れ方のページを案内する。利用者のシェルの設定は走らせない
  - Claude Code: https://code.claude.com/docs/en/setup
  - Codex: https://learn.chatgpt.com/docs/codex/cli
- 環境変数は足しも消しもしない（Mac の Terminal は新しいシェルを起こすので、ランチャーの環境は渡らない）

## 試験

```bash
node packages/launcher/tests/ai-connect.mjs [スクショの保存先]
SGK_TEST_KEYCHAIN=1 node packages/launcher/tests/ai-connect.mjs   # Mac のキーチェーンの往復も見る（試験用の項目名を作って消す）
```

偽の鍵とモックの相手（OpenAI の認可・API、Anthropic、Google）だけで通す。本物の鍵・通信は使わない。
`template/node_modules`（playwright・axe-core）と `packages/cli/dist`（`pnpm -C packages/cli build`）が要る。

## 2期以降

- Claude の月額プラン: 「ターミナルで開く」から公式の Claude Code を使う形を、アプリから入れて起こすところまで（設計図の B 案）。DOGGO が Commercial Terms に同意する・本体を改変しない・認証の選択肢を消さない・資格情報を読まない、が条件
- Cursor（`agent acp`）
- Windows の資格情報マネージャー
- 「AI にページを直させる」画面（いまは案を出すだけ）
