/**
 * Secret / placeholder スキャンのパターン定義（単一情報源）。
 * verify の secret scan（secret-scan.ts）と release packaging
 * （scripts/package-release.mjs）の両方がここを参照する。
 * 注: 作者・クライアント識別子のリストは配布物に含めないため、
 * packaging スクリプト側にのみ存在する（この module は dist として配布される）。
 */

export const FORBIDDEN_FILES: RegExp[] = [
  /^\.env$/,
  /^\.env\.(?!example$)/,
  /\.pem$/,
  /\.key$/,
  /^auth\.json$/,
];

/**
 * 中身を検査するファイル（verify の secret scan と release packaging で同じ一覧を使う）。
 * 拡張子の無いファイルは、値を書く習慣のあるものだけを名前で挙げる。
 */
const SCANNED_FILE =
  /(?:\.(?:php|[cm]?[jt]s|[jt]sx|vue|json|ya?ml|toml|md|env|css|html|xml|ini|conf|example|stub|dist|txt|sh|bash|ps1|bat|cmd|py)|(?:^|\/)(?:Dockerfile|artisan|\.npmrc|\.htaccess|\.gitignore))$/i;

export function isScannedFile(path: string): boolean {
  return SCANNED_FILE.test(path);
}

interface ContentPattern {
  name: string;
  /** `value` という名前の組があれば、それが秘密の値。無ければ一致の全体が値 */
  re: RegExp;
  /** 秘密の値ではない記入例の形（値の全体と照合する） */
  example?: RegExp;
}

/**
 * 記入例（your-api-key-here・sk-ant-your-key など）。英小文字の語を `-` `_` でつないだものだけ。
 * .env.example や手順書に書かれる形なので、そこを見る 2 つの形にだけ使う。
 */
const EXAMPLE_VALUE =
  /^(?:sk-(?:ant-)?|sk_(?:test|live)_|whsec_)?(?:x{4,}|(?:your|change|replace|placeholder|dummy|example)(?:[-_][a-z]+)+)$/;

export const CONTENT_PATTERNS: ContentPattern[] = [
  { name: "AWS Access Key", re: /AKIA[0-9A-Z]{16}/ },
  {
    name: "Private key block",
    re: /-----BEGIN (RSA |EC |DSA |OPENSSH |ENCRYPTED )?PRIVATE KEY-----/,
  },
  { name: "Stripe secret key", re: /sk_live_[0-9a-zA-Z]{16,}/ },
  { name: "GitHub token", re: /gh[pousr]_[0-9a-zA-Z]{30,}/ },
  { name: "Anthropic API key", re: /sk-ant-[0-9a-zA-Z-]{20,}/ },
  // Figma PAT（Phase 6 / ADR-0011）。redaction 済みの figd_*** は除外
  { name: "Figma access token", re: /figd_(?!\*\*\*)[0-9a-zA-Z_-]{8,}/ },
  {
    name: "Generic secret assignment",
    re: /(?:SECRET|PASSWORD|API_KEY)\s*=\s*['"](?<value>[^'"\s]{16,})['"]/i,
  },
  // JSON の形（"password": "…"）。翻訳ファイルの文を拾わないよう、値は ASCII だけを見る
  {
    name: "Generic secret assignment",
    re: /(?:SECRET(?:_ACCESS)?(?:_KEY)?|PASSWORD|API_KEY)["']\s*:\s*["'](?<value>(?:(?!["'])[!-~]){16,})["']/i,
    example: EXAMPLE_VALUE,
  },
  /*
   * 引用符なしの代入（.env・shell・Dockerfile の形）。
   * 式の代入（password = form.password…）と見分けるため、行の頭にある大文字の名前だけを見る。
   * `$` `<` `{` `(` などを含む値は、変数・差し込み・式なので秘密の値そのものではない。
   */
  {
    name: "Generic secret assignment",
    re: /^[ \t]*(?:[-#][ \t]*)?(?:(?:export|ENV|ARG)[ \t]+)?[A-Z0-9_]*(?:SECRET(?:_ACCESS)?(?:_KEY)?|PASSWORD|API_KEY)=(?<value>(?:(?!['"`$<>(){}[\];,])[!-~]){16,})(?=\s|$)/m,
    example: EXAMPLE_VALUE,
  },
];

/**
 * 公開して安全な見本の値。**値の全体**がこの形のときだけ許可する。
 * 一部が似ているだけの値（見本に別の文字をつないだ値）は許可しない。
 */
export const ALLOWLIST: RegExp[] = [
  /^1x0000000000000000000000000000000AA$/, // Turnstile official test secret
  /^1x00000000000000000000AA$/, // Turnstile official test sitekey
  /^base64:([A-Za-z0-9])\1*={0,2}$/, // 同じ文字を並べたダミー。本物の APP_KEY の形は許可しない
  // 変数の参照（既定値の付いた ${NAME:-値} は許可しない）
  /^(?:\$[A-Z][A-Z0-9_]*|\$\{[A-Za-z_][A-Za-z0-9_.]*(?::-)?\}|env\([A-Z][A-Z0-9_]*\)|%[A-Z][A-Z0-9_]*%)$/,
  // Figma テスト用ダミー token
  /^figd_(?:test(?:token)?[0-9]{1,10}|abc123456789|LEAKED[0-9]{1,10}|UNSAFE(?:[0-9]{1,10}(?:abcdef)?|_value)|SHOULD_NOT_BE_HERE_[0-9]{1,5})$/,
];

/**
 * テキストに許可していない秘密情報の形が含まれるか（違反名の配列を返す）。
 *
 * **一致はすべて許可リストと照合する。** 最初の 1 件だけを見ると、
 * 見本の値が先に在るファイルで、その後ろの本物を見逃す。
 */
export function findSecrets(content: string): string[] {
  const names = CONTENT_PATTERNS.filter(({ re, example }) =>
    // 共有の RegExp に `g` は付けない（lastIndex が残り、次の呼び出しの結果が変わる）
    [...content.matchAll(new RegExp(re.source, `${re.flags}g`))].some((m) => {
      const value = m.groups?.value ?? m[0];
      return !example?.test(value) && !ALLOWLIST.some((a) => a.test(value));
    }),
  ).map((p) => p.name);
  return [...new Set(names)];
}

/**
 * 未解決 placeholder の検出（Phase 7 RC2 Blocker 1 の一般化）。
 * ツールが書き込んだ「値を決めろ」系の文言や未置換トークンが
 * 配布物に残っていたら packaging を FAIL させる。
 */
export const PLACEHOLDER_PATTERNS: { name: string; re: RegExp }[] = [
  { name: "未解決の boolean placeholder", re: /set this to (true|false)/i },
  { name: "REPLACE_ME placeholder", re: /\bREPLACE_?ME\b/ },
  { name: "CHANGEME placeholder", re: /\bCHANGE_?ME\b/ },
  { name: "未解決トークン", re: /__(PLACEHOLDER|FIXME|TBD)__/i },
  {
    name: "未解決 mustache placeholder",
    re: /\{\{\s*(TODO|PLACEHOLDER|FIXME|REPLACE)[^}]*\}\}/i,
  },
];

/** テキストに未解決 placeholder が含まれるか（違反名の配列を返す） */
export function findPlaceholders(content: string): string[] {
  return PLACEHOLDER_PATTERNS.filter((p) => p.re.test(content)).map(
    (p) => p.name,
  );
}
