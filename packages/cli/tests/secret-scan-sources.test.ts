import { execFileSync } from "node:child_process";
import {
  mkdirSync,
  mkdtempSync,
  readFileSync,
  rmSync,
  writeFileSync,
} from "node:fs";
import { tmpdir } from "node:os";
import { dirname, join, resolve } from "node:path";
import { fileURLToPath } from "node:url";
import { afterAll, beforeAll, describe, expect, it } from "vitest";

import {
  CONTENT_PATTERNS,
  findSecrets,
  isScannedFile,
} from "../src/scan-patterns.js";
import {
  EXCLUDED_DIRS,
  collectScanSources,
  isExpectedLocalFile,
} from "../src/scan-sources.js";

const here = dirname(fileURLToPath(import.meta.url));
const scanScript = resolve(here, "../dist/secret-scan.js");

/* ---------------------------------------------------------------- *
 * Phase 8.5-C.1 / O-12 — secret scan を Git 非依存にする
 * ---------------------------------------------------------------- */

/** git 無しを模した PATH で secret-scan を実行する */
function runScan(cwd: string, withGit: boolean): { code: number; out: string } {
  try {
    const out = execFileSync(process.execPath, [scanScript], {
      cwd,
      encoding: "utf8",
      env: {
        ...process.env,
        PATH: withGit ? process.env.PATH : "/nonexistent",
      },
    });
    return { code: 0, out };
  } catch (error) {
    const e = error as { status?: number; stdout?: string; stderr?: string };
    return { code: e.status ?? 1, out: `${e.stdout ?? ""}${e.stderr ?? ""}` };
  }
}

function makeProject(): string {
  const dir = mkdtempSync(join(tmpdir(), "agentcms-scan-"));
  writeFileSync(join(dir, "artisan"), "#!/usr/bin/env php\n");
  writeFileSync(join(dir, "composer.json"), "{}\n");
  writeFileSync(join(dir, ".env"), "APP_KEY=base64:aaaaaaaaaaaaaaaaaaaaaaaa\n");
  writeFileSync(join(dir, ".env.example"), "APP_KEY=\n");
  // 実プロジェクト同様、ローカル秘密は Git 管理外にする
  writeFileSync(join(dir, ".gitignore"), ".env\n");
  mkdirSync(join(dir, "app"), { recursive: true });
  writeFileSync(join(dir, "app/Clean.php"), "<?php\n// no secrets here\n");
  return dir;
}

describe("走査対象の列挙（git mode / filesystem mode）", () => {
  let project: string;

  beforeAll(() => {
    project = makeProject();
  });

  afterAll(() => {
    rmSync(project, { recursive: true, force: true });
  });

  it("git が使えなければ filesystem を走査する", () => {
    const saved = process.env.PATH;
    process.env.PATH = "/nonexistent";
    try {
      const sources = collectScanSources(project);
      expect(sources.mode).toBe("filesystem");
      expect(sources.files).toContain("app/Clean.php");
    } finally {
      process.env.PATH = saved;
    }
  });

  it("存在して当然のローカルファイルは走査対象にしない（git mode と同じ範囲）", () => {
    expect(isExpectedLocalFile(".env")).toBe(true);
    expect(isExpectedLocalFile(".env.production")).toBe(true);
    expect(isExpectedLocalFile(".env.example")).toBe(false);
    expect(isExpectedLocalFile("auth.json")).toBe(true);
    expect(isExpectedLocalFile("app/Clean.php")).toBe(false);
  });

  it("依存・生成物・ローカル秘密のディレクトリを明示的に除外する", () => {
    for (const required of [
      "node_modules",
      "vendor",
      "storage",
      "public/build",
      ".agentcms/local",
      ".agentcms/cache",
      ".git",
    ]) {
      expect(EXCLUDED_DIRS).toContain(required);
    }
  });

  it("除外ディレクトリの中身は走査しない", () => {
    const dir = makeProject();
    try {
      mkdirSync(join(dir, "vendor/some/pkg"), { recursive: true });
      writeFileSync(
        join(dir, "vendor/some/pkg/fixture.php"),
        "<?php $k = 'AKIAIOSFODNN7EXAMPLE';\n",
      );
      const saved = process.env.PATH;
      process.env.PATH = "/nonexistent";
      try {
        const files = collectScanSources(dir).files;
        expect(files.some((f) => f.startsWith("vendor/"))).toBe(false);
      } finally {
        process.env.PATH = saved;
      }
    } finally {
      rmSync(dir, { recursive: true, force: true });
    }
  });
});

describe("secret scan は Git が無くても実行できる", () => {
  it("Git 不在でも PASS する（従来は FAIL していた）", () => {
    const dir = makeProject();
    try {
      const result = runScan(dir, false);
      expect(result.code).toBe(0);
      expect(result.out).toContain("Git 不使用");
    } finally {
      rmSync(dir, { recursive: true, force: true });
    }
  });

  it("Git 不在でも秘密情報を検出する（検出力を落とさない）", () => {
    const dir = makeProject();
    try {
      writeFileSync(
        join(dir, "app/Leak.php"),
        "<?php\n$key = 'AKIAIOSFODNN7EXAMPLE';\n",
      );
      const result = runScan(dir, false);
      expect(result.code).toBe(1);
      expect(result.out).toContain("AWS Access Key");
    } finally {
      rmSync(dir, { recursive: true, force: true });
    }
  });

  it("git 未追加のファイルは filesystem mode でのみ検出できる（coverage equal or better）", () => {
    const dir = makeProject();
    try {
      execFileSync("git", ["init", "-q"], { cwd: dir });
      execFileSync("git", ["add", "-A"], { cwd: dir });
      // git add のあとに作られた（= untracked な）ファイルへ秘密を置く
      writeFileSync(
        join(dir, "app/Untracked.php"),
        "<?php\n$key = 'AKIAIOSFODNN7EXAMPLE';\n",
      );

      // git mode: tracked しか見ないため検出できない
      expect(runScan(dir, true).code).toBe(0);
      // filesystem mode: 実在するファイルを見るので検出する
      const withoutGit = runScan(dir, false);
      expect(withoutGit.code).toBe(1);
      expect(withoutGit.out).toContain("AWS Access Key");
    } finally {
      rmSync(dir, { recursive: true, force: true });
    }
  });

  it("プロジェクト内の秘密ファイル（.pem）は Git 無しでも違反になる", () => {
    const dir = makeProject();
    try {
      writeFileSync(join(dir, "deploy.pem"), "-----BEGIN PRIVATE KEY-----\n");
      const result = runScan(dir, false);
      expect(result.code).toBe(1);
      expect(result.out).toContain("deploy.pem");
    } finally {
      rmSync(dir, { recursive: true, force: true });
    }
  });
});

/* ---------------------------------------------------------------- *
 * 1 ファイルの中の一致を**すべて**許可リストと照合する
 *
 * 値はどれも試験のための作り物。鍵の形の文字列を source に置かないよう、組み立てて作る。
 * ---------------------------------------------------------------- */
const SAMPLE_ASSIGNMENT = `TURNSTILE_SECRET="1x${"0".repeat(31)}AA"`;
const FAKE_ASSIGNMENT = `API_KEY="${"Zq7".repeat(8)}"`;
const SAMPLE_FIGMA = "figd_test12345678";
const FAKE_FIGMA = `figd_${"X".repeat(16)}`;

describe("findSecrets は 1 ファイルの全一致を見る", () => {
  it.each([
    ["見本 → 違反", `${SAMPLE_ASSIGNMENT}\n${FAKE_ASSIGNMENT}`],
    ["違反 → 見本", `${FAKE_ASSIGNMENT}\n${SAMPLE_ASSIGNMENT}`],
    [
      "見本 → 見本 → 違反",
      `${SAMPLE_ASSIGNMENT}\n${SAMPLE_ASSIGNMENT}\n${FAKE_ASSIGNMENT}`,
    ],
    ["同じ行に並ぶ", `${SAMPLE_ASSIGNMENT};${FAKE_ASSIGNMENT}`],
  ])("代入の形: %s", (_label, content) => {
    expect(findSecrets(content)).toEqual(["Generic secret assignment"]);
  });

  it("Figma token も同じ。何件あっても種類ごとに 1 回だけ報告する", () => {
    expect(
      findSecrets(`${SAMPLE_FIGMA}\n${FAKE_FIGMA}\n${FAKE_FIGMA}`),
    ).toEqual(["Figma access token"]);
  });

  it("別の種類は、それぞれ報告する", () => {
    expect(
      findSecrets(
        [SAMPLE_FIGMA, SAMPLE_ASSIGNMENT, FAKE_FIGMA, FAKE_ASSIGNMENT].join(
          "\n",
        ),
      ),
    ).toEqual(["Figma access token", "Generic secret assignment"]);
  });

  it("見本の値だけなら、いくつ並んでも断らない", () => {
    expect(
      findSecrets(
        [
          SAMPLE_ASSIGNMENT,
          SAMPLE_ASSIGNMENT,
          `APP_SECRET="base64:${"a".repeat(24)}"`,
          SAMPLE_FIGMA,
          "figd_UNSAFE_value",
          "figd_***",
          'API_KEY=""',
          "PASSWORD=${DB_PASSWORD}",
        ].join("\n"),
      ),
    ).toEqual([]);
  });

  it("続けて呼んでも結果が変わらない（正規表現に状態を残さない）", () => {
    for (let i = 0; i < 3; i += 1) {
      expect(findSecrets(FAKE_FIGMA)).toEqual(["Figma access token"]);
    }
    expect(CONTENT_PATTERNS.every((p) => !p.re.global)).toBe(true);
  });

  it.each([true, false])(
    "secret-scan の実行でも、見本の後ろの違反で止まる（git: %s）",
    (withGit) => {
      const dir = makeProject();
      try {
        writeFileSync(
          join(dir, "app/Mixed.php"),
          `<?php\n// ${SAMPLE_ASSIGNMENT}\n// ${FAKE_ASSIGNMENT}\n`,
        );
        writeFileSync(
          join(dir, "app/Sample.php"),
          `<?php\n// ${SAMPLE_ASSIGNMENT}\n// ${SAMPLE_FIGMA}\n`,
        );
        if (withGit) {
          execFileSync("git", ["init", "-q"], { cwd: dir });
          execFileSync("git", ["add", "-A"], { cwd: dir });
        }
        const result = runScan(dir, withGit);
        expect(result.code).toBe(1);
        expect(result.out).toContain(
          "app/Mixed.php: Generic secret assignment",
        );
        expect(result.out).not.toContain("app/Sample.php");
      } finally {
        rmSync(dir, { recursive: true, force: true });
      }
    },
  );

  /*
   * 梱包の本体は走らせると build も pack もするので、ここでは「同じ判断を使っている」ことを見る。
   * 照合を各自で書くと、片方だけ最初の 1 件しか見ない形に戻り得る。
   */
  it("配布物の梱包検査も findSecrets で判断し、結果を違反に足す", () => {
    const source = readFileSync(
      resolve(here, "../../../scripts/package-release.mjs"),
      "utf8",
    );
    expect(source).toMatch(
      /for \(const name of findSecrets\(content\)\) \{\s*found\.push\(/,
    );
    expect(source).not.toMatch(/\b(CONTENT_PATTERNS|ALLOWLIST)\b/);
    expect(source).toMatch(/if \(!isScannedFile\(f\)\) continue;/);
  });
});

/* 見本の値は、値の全体が見本のときだけ許す */
const SAMPLE_TURNSTILE = `1x${"0".repeat(31)}AA`;
const FAKE_VALUE = "Zq7".repeat(8);

describe("許可リストは値の全体と照合する", () => {
  it.each([
    ["見本の後ろに - でつなぐ", `API_KEY="${SAMPLE_TURNSTILE}-${FAKE_VALUE}"`],
    ["見本の後ろに _ でつなぐ", `API_KEY="${SAMPLE_TURNSTILE}_${FAKE_VALUE}"`],
    ["見本の前につなぐ", `API_KEY="${FAKE_VALUE}${SAMPLE_TURNSTILE}"`],
    ["値の途中に base64:", `API_KEY="${FAKE_VALUE}base64:${FAKE_VALUE}"`],
    ["base64: の後ろに別の文字", `API_KEY="base64:${FAKE_VALUE}-${FAKE_VALUE}"`],
    ["本物の鍵と同じ形の base64:", `API_KEY="base64:${FAKE_VALUE}=="`],
    ["値の途中に Figma の見本", `API_KEY="${FAKE_VALUE}figd_test1"`],
    ["既定値の付いた変数", `API_KEY="\${KEY:-${FAKE_VALUE}}"`],
  ])("代入: %s", (_label, content) => {
    expect(findSecrets(content)).toContain("Generic secret assignment");
  });

  it.each([`${SAMPLE_FIGMA}-${FAKE_VALUE}`, `figd_test${FAKE_VALUE}`])(
    "Figma: 見本に似ているだけの値は断る（%s）",
    (content) => {
      expect(findSecrets(content)).toEqual(["Figma access token"]);
    },
  );
});

describe("引用符なしの代入・JSON の形・暗号化した秘密鍵", () => {
  it.each([
    ["env", `DB_PASSWORD=${FAKE_VALUE}`],
    ["行の途中の行", `A=1\nAPI_KEY=${FAKE_VALUE}\nB=2`],
    ["CRLF", `API_KEY=${FAKE_VALUE}\r\nB=2`],
    ["後ろに注釈", `API_KEY=${FAKE_VALUE} # note`],
    ["export", `export AWS_SECRET_ACCESS_KEY=${FAKE_VALUE}`],
    ["Dockerfile", `ENV APP_SECRET=${FAKE_VALUE}`],
    ["compose の一覧", `    - DB_PASSWORD=${FAKE_VALUE}`],
    ["注釈にした行", `# API_KEY=${FAKE_VALUE}`],
    ["JSON", `{"password": "${FAKE_VALUE}"}`],
    ["JSON（名前の一部）", `{"stripe_secret_key":"${FAKE_VALUE}"}`],
    ["記入例の後ろの本物", `API_KEY=your-api-key-here\nAPI_KEY=${FAKE_VALUE}`],
    ["記入例につないだ値", `API_KEY=your-api-key-${FAKE_VALUE}`],
  ])("%s を見つける", (_label, content) => {
    expect(findSecrets(content)).toEqual(["Generic secret assignment"]);
  });

  it.each(["ENCRYPTED ", "DSA ", ""])("%s秘密鍵を見つける", (kind) => {
    expect(findSecrets(`-----BEGIN ${kind}PRIVATE KEY-----`)).toEqual([
      "Private key block",
    ]);
  });

  it.each([
    ["空の値", "API_KEY=\nDB_PASSWORD="],
    ["短い値", "DB_PASSWORD=password"],
    ["見本の値", `TURNSTILE_SECRET_KEY=${SAMPLE_TURNSTILE}`],
    ["記入例", "API_KEY=your-api-key-here\nSECRET_KEY=sk_test_your_secret_key"],
    ["変数", 'API_KEY="${SOME_LONG_API_KEY}"\nDB_PASSWORD=${SOME_LONG_PASSWORD}'],
    ["空の既定値の変数", 'API_KEY="${SOME_LONG_API_KEY:-}"'],
    ["コマンドの結果", "DB_PASSWORD=$(openssl rand -hex 32)"],
    ["TOML の env()", 'secret = "env(SUPABASE_AUTH_SECRET)"'],
    ["コードの式", "password=form.password.value.trim"],
    ["JSON の翻訳文", '{"password": "パスワードは十六文字以上で入れてください。"}'],
    ["JSON の短い値", '{"password": "string"}'],
    ["公開鍵", "-----BEGIN PUBLIC KEY-----"],
  ])("%s は断らない", (_label, content) => {
    expect(findSecrets(content)).toEqual([]);
  });
});

/*
 * 記入例と、秘密ではない値（ファイルの場所・翻訳の鍵・入力の決まり）。
 * どの書き方（引用符なし・引用符つき・JSON）でも同じに扱う。
 */
const forms = (value: string): string[] => [
  `API_KEY=${value}`,
  `API_KEY="${value}"`,
  `{"password": "${value}"}`,
];

describe("記入例と、秘密ではない値は断らない", () => {
  it.each([
    "your-api-key-here",
    "YOUR_API_KEY_HERE",
    "your_api_key_here",
    "Your-Api-Key-Here",
    "yourSecretKeyHere",
    "yourpasswordhere",
    "your-api-key-123",
    "your-api-key-xxxx",
    "your-cloudflare-api-token",
    "YOUR_CLOUDFLARE_API_TOKEN",
    "my-secret-api-key-here",
    "MY_SECRET_API_KEY_HERE",
    "insert-your-key-here",
    "ENTER_YOUR_PASSWORD_HERE",
    "stripe-secret-key-here",
    "replace-with-your-key",
    "REPLACE_WITH_YOUR_KEY",
    "change-this-password",
    "changeme-changeme",
    "CHANGEMECHANGEME",
    "example-password-1234",
    "test-secret-key-example",
    "sk-ant-your-key-here",
    "sk_test_your_secret_key",
    "sk-proj-xxxxxxxxxxxxxxxx",
    "x".repeat(20),
    "X".repeat(32),
    "XXXX-XXXX-XXXX-XXXX",
    "*".repeat(16),
    "0".repeat(32),
    "/run/secrets/db_password",
    "/var/run/secrets/app/db-password.txt",
    "./secrets/db_password.txt",
    "../config/secrets/app.key",
  ])("%s", (value) => {
    for (const content of forms(value)) expect(findSecrets(content)).toEqual([]);
  });

  it.each([
    "MYSQL_ROOT_PASSWORD=/run/secrets/db_password",
    "SECRET_KEY=file:/run/secrets/app_key",
    '{"password": "auth.password.placeholder"}',
    '{"password": "settings.security.passwordLabel"}',
    '{"api_key": "form.fields.api_key.help"}',
    '{"password": "required|string|min:12"}',
    '{"password": "nullable|string|min:12|confirmed"}',
    '{"password": "required_without:token"}',
    '{"password": "current_password:web"}',
    '{"password": "<your-password-here>"}',
    '{"api_key": "[YOUR_API_KEY_HERE]"}',
    '{"secret": "STRIPE_SECRET_KEY"}',
    '{"password": "\\u30d1\\u30b9\\u30ef\\u30fc\\u30c9"}',
    '{"password": "\\u30d1\\u30b9\\u306f12\\u6587\\u5b57"}',
  ])("%s", (content) => {
    expect(findSecrets(content)).toEqual([]);
  });

  it("長い値を渡しても、すぐに返る", () => {
    const started = performance.now();
    for (const unit of ["your-", "change", "/run", "auth.", "x-", "required|", "\\u30d1"]) {
      findSecrets(forms(`${unit.repeat(100_000)}!`).join("\n"));
    }
    expect(performance.now() - started).toBeLessThan(2_000);
  });
});

/* 値はどれも作り物。記入例に似せた物・よくある鍵の形・人が付けた合言葉 */
describe("本物に近い値は、これまでどおり止める", () => {
  it.each([
    "f3a91c07be5d42689a0b7e1d3c58f624", // 16 進 32 桁
    "9f1c2b7e-4a3d-4c8e-b1f0-6d2a7c9e5b34", // UUID
    "KRSXG5CTMVRXEZLUKN2XAZLS", // 英大文字と数字
    "qhzvkwtrbnxmpdlgsyjc", // 英小文字だけ
    "QHZVKWTRBNXMPDLGSYJC", // 英大文字だけ
    "8305172946180357", // 数字だけ
    "wJ4rXq/T9bNe7KfMpEnG/hPxRfiCYzQ1sVkLmDo8", // AWS の秘密の鍵の形
    "/Zq7bNe7KfMpEnG/hPxRfiCYzQ1sVkLmDo8=", // `/` で始まる base64
    "/qhzvkwtr8bn3xm/pdlg5syjc", // `/` で始まる英小文字と数字
    "re_Qh7ZvK2w_TrB9nXmPdLgSyJc4", // サービスの鍵の形
    "sk-proj-Qh7ZvK2wTrB9nXmPdLgS",
    "sk_test_Qh7ZvK2wTrB9nXmPdLgS",
    "whsec_Qh7ZvK2wTrB9nXmPdLgS",
    "xs_Qh7ZvK2wTrB9nXmPdLgS",
    "SG.Qh7ZvK2wTrB9.nXmPdLgSyJc4",
    "eyJhbGciOiJub25lIn0.eyJhIjoxfQ.Qh7ZvK2wTrB9",
    "correct-horse-battery-staple", // 語を並べた合言葉
    "correct.horse.battery.staple",
    "Summer2026!Sunshine",
    "Tokyo-Shibuya-2026",
    "my-dog-pochi-2019",
    "super-secret-password",
    "my-secret-password", // 記入例の語が無い
    "correct-horse-battery-here", // 記入例の語が混ざった合言葉
    "changeme-2026-prod",
    "your-api-key-Qh7ZvK2wTrB9nXmP", // 記入例につないだ値
    "YOUR_API_KEY_QH7ZVK2WTRB9NXMP",
    "your-f3a91c07be5d42689a0b7e1d",
    "your-qhzvkwtrbnxmpdlgsyjc",
    "yourQhZvKwTrBnXmPdLg",
    "my-secret-Qh7ZvK2wTrB9nXmP",
    "Qh7ZvK2wTrB9nXmP-here",
    "xxxxxxxxQh7ZvK2wTrB9",
    "XXXX-XXXX-QH7Z-VK2W",
    "/run/secrets/Qh7ZvK2wTrB9nXmP",
    "auth.password.Qh7ZvK2wTrB9",
    "required|Qh7ZvK2wTrB9nXmP",
    "required|string|min:Qh7ZvK2wTrB9nXmP",
    "QH7ZVK2WTRB9_SECRET_KEY",
    "\\u0051\\u0068\\u0037\\u005a\\u0076",
  ])("%s", (value) => {
    for (const content of forms(value)) {
      // 引用符なしの形は `;` や `|` などを含む値の途中で切れないことも、この照合で分かる
      expect(findSecrets(content)).toEqual(["Generic secret assignment"]);
    }
  });

  it("記入例が先に在っても、後ろの本物を見つける", () => {
    const examples = forms("YOUR_API_KEY_HERE").join("\n");
    for (const content of forms("Qh7ZvK2wTrB9nXmPdLgS")) {
      expect(findSecrets(`${examples}\n${content}`)).toEqual([
        "Generic secret assignment",
      ]);
    }
  });
});

describe("中身を見るファイル", () => {
  it.each([
    "a.php",
    "a.blade.php",
    "scripts/a.mjs",
    "a.cjs",
    "a.tsx",
    "deploy.sh",
    "notes.txt",
    ".env.example",
    "stubs/.gitignore.dist",
    "docker/php/Dockerfile",
    ".npmrc",
    "config.toml",
    "setup.ps1",
  ])("%s は見る", (path) => {
    expect(isScannedFile(path)).toBe(true);
  });

  it.each(["a.png", "a.woff2", "pnpm-lock.lock", "a.sqlite.gz", "LICENSE"])(
    "%s は見ない",
    (path) => {
      expect(isScannedFile(path)).toBe(false);
    },
  );

  it.each(["a.mjs", "deploy.sh", "notes.txt", ".env.example"])(
    "secret-scan の実行で %s の値を見つける",
    (name) => {
      const dir = makeProject();
      try {
        writeFileSync(join(dir, name), `API_KEY=${FAKE_VALUE}\n`);
        const result = runScan(dir, false);
        expect(result.code).toBe(1);
        expect(result.out).toContain(`${name}: Generic secret assignment`);
      } finally {
        rmSync(dir, { recursive: true, force: true });
      }
    },
  );
});
