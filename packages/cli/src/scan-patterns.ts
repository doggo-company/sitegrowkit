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
  /** 秘密ではないと形で分かる値（記入例・ファイルの場所など）を除く */
  skipHarmless?: boolean;
}

/** 記入例にだけ出てくる語。これが 1 つも無い値は記入例とみなさない */
const EXAMPLE_WORDS =
  "your|here|change|replace|placeholder|dummy|example|sample|insert|enter|fake";
/** 記入例の中で、上の語と一緒に使われる語（語の組み合わせで 2 通りに読める物は足さない） */
const COMPANION_WORDS =
  "my|me|this|with|the|api|key|secret|token|password|access|private|client|app|test|value|stripe|openai|anthropic|github|google|aws|database|db|user|admin|root|mail";
const KNOWN_WORDS = new RegExp(`^(?:${EXAMPLE_WORDS}|${COMPANION_WORDS})+$`, "i");
const HAS_EXAMPLE_WORD = new RegExp(EXAMPLE_WORDS, "i");
const STARTS_AS_EXAMPLE = /^(?:your|change|replace|placeholder|dummy|example)$/i;

/**
 * 記入例（your-api-key-here・YOUR_API_KEY_HERE・your-api-key-123・XXXX… など）か。
 *
 * 値を語に分け、**全部の語**が記入例の語であることを見る。1 語でも外れれば記入例ではない
 * （記入例に本物をつないだ値や、語を並べた合言葉を通さないため）。
 */
function isExampleValue(raw: string): boolean {
  const value = raw
    .replace(/^(?:<([^<>]*)>|\[([^[\]]*)\]|\{\{?([^{}]*)\}?\})$/, "$1$2$3")
    .replace(/^(?:sk-(?:ant-|proj-)?|sk_(?:test|live)_|whsec_)/, "");
  if (/^(.)\1{3,}$/.test(value) || /^x{3,}(?:[-_]x{3,})+$/i.test(value)) return true;

  const words = value.split(/[-_]/);
  // `your-cloudflare-api-token` のように、サービスの名前など一覧に無い語も入る形。大小の混ざる語は入れない
  const freeWord =
    words.length > 1 && STARTS_AS_EXAMPLE.test(words[0] ?? "")
      ? /^(?:[a-z]{1,14}|[A-Z]{1,14}|[A-Z][a-z]{1,13})$/
      : null;
  return (
    HAS_EXAMPLE_WORD.test(value) &&
    words.every(
      (w) =>
        KNOWN_WORDS.test(w) ||
        /^(?:x{3,}|[0-9]|123|1234|12345|123456)$/i.test(w) ||
        freeWord?.test(w),
    )
  );
}

/** 値ではなく、値の在りかや画面の文・決まりを指す形 */
const REFERENCE_VALUES: RegExp[] = [
  // ファイルの場所（/run/secrets/db_password）。base64 と見分けるため、英小文字の名前だけ
  /^(?:file:(?:\/\/)?)?(?:~|\.{1,2})?(?:\/[a-z]{1,14}(?:[-_.][a-z]{1,14}){0,5}){2,8}$/,
  // 翻訳の鍵（auth.password.placeholder）。語を点でつないだ合言葉と見分けるため、画面の語が要る
  /^(?=.*(?:password|secret|api_?key|auth|label|placeholder|validation|message|error))[a-z]{1,20}(?:(?:[._]|(?=[A-Z]))[A-Za-z][a-z]{0,20}){0,10}\.[a-z]{1,20}(?:(?:_|(?=[A-Z]))[A-Za-z][a-z]{0,20}){0,5}$/,
  // Laravel の入力の決まり（required|string|min:12）
  /^(?:required(?:_[a-z]{2,10}){0,3}|nullable|sometimes|bail|present|filled|string|confirmed|current_password)(?::[a-z_,]{1,40})?(?:\|[a-z_]{2,24}(?::[a-z_,]{1,40}|:[0-9]{1,4}(?:,[0-9]{1,4})?)?){0,12}$/,
  // 環境変数の名前（STRIPE_SECRET_KEY）
  /^(?:[A-Z]{2,14}_){1,5}(?:KEY|SECRET|PASSWORD|TOKEN)$/,
  // JSON で文字番号に直した日本語などの文（\u30d1\u30b9…）。英数字を番号で書いた値（\u00..）は含めない
  /^(?:\\u(?!00)[0-9a-f]{4}[0-9A-Za-z.,!?()/:-]{0,4})+$/i,
];

function isHarmlessValue(value: string): boolean {
  // 長い値は見ない（記入例にも在りかにもならず、照合の時間だけが延びる）
  if (/^\\u/.test(value) ? value.length > 4_000 : value.length > 100) {
    return /^(.)\1+$/.test(value);
  }
  return isExampleValue(value) || REFERENCE_VALUES.some((re) => re.test(value));
}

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
    skipHarmless: true,
  },
  // JSON の形（"password": "…"）。翻訳ファイルの文を拾わないよう、値は ASCII だけを見る
  {
    name: "Generic secret assignment",
    re: /(?:SECRET(?:_ACCESS)?(?:_KEY)?|PASSWORD|API_KEY)["']\s*:\s*["'](?<value>(?:(?!["'])[!-~]){16,})["']/i,
    skipHarmless: true,
  },
  /*
   * 引用符なしの代入（.env・shell・Dockerfile の形）。
   * 式の代入（password = form.password…）と見分けるため、行の頭にある大文字の名前だけを見る。
   * `$` `<` `{` `(` などを含む値は、変数・差し込み・式なので秘密の値そのものではない。
   */
  {
    name: "Generic secret assignment",
    re: /^[ \t]*(?:[-#][ \t]*)?(?:(?:export|ENV|ARG)[ \t]+)?[A-Z0-9_]*(?:SECRET(?:_ACCESS)?(?:_KEY)?|PASSWORD|API_KEY)=(?<value>(?:(?!['"`$<>(){}[\];,])[!-~]){16,})(?=\s|$)/m,
    skipHarmless: true,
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
  const names = CONTENT_PATTERNS.filter(({ re, skipHarmless }) =>
    // 共有の RegExp に `g` は付けない（lastIndex が残り、次の呼び出しの結果が変わる）
    [...content.matchAll(new RegExp(re.source, `${re.flags}g`))].some((m) => {
      const value = m.groups?.value ?? m[0];
      return !(
        (skipHarmless && isHarmlessValue(value)) ||
        ALLOWLIST.some((a) => a.test(value))
      );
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
