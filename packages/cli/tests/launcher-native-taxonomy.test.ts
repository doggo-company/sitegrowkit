import { execFileSync } from "node:child_process";
import {
  chmodSync,
  existsSync,
  mkdirSync,
  mkdtempSync,
  readFileSync,
  realpathSync,
  rmSync,
  writeFileSync,
} from "node:fs";
import { tmpdir } from "node:os";
import { join } from "node:path";

import { afterEach, beforeEach, describe, expect, it } from "vitest";

// @ts-expect-error — アプリ側のスクリプト（型定義は持たない）
import * as native from "../../launcher/desktop/native.mjs";

/**
 * Mac アプリの新規作成と起動が、分類の同期（`agentcms:taxonomy-sync`）を流すか（Issue #48）。
 *
 * 流さないと、ニュースの最初の記事の保存が 409 で止まる。CLI 版（`agentcms dev`）は最初から流している。
 * PHP の代わりに、呼ばれた artisan の命令を書き残すだけの小さなスクリプトを使う。
 * 本物の PHP とブラウザでの通しは `packages/launcher/tests/native-news.mjs`。
 */
const FAKE_PHP = `#!${process.execPath}
const { appendFileSync, existsSync, readFileSync } = require("node:fs");
const { join } = require("node:path");
const args = process.argv.slice(2);
const artisan = args.indexOf("artisan");
if (artisan >= 0) {
  appendFileSync(join(process.env.HOME, "calls.log"), args[artisan + 1] + "\\n");
  if (args[artisan + 1] === "agentcms:taxonomy-sync") {
    if (existsSync(join(process.env.HOME, "sync-hangs"))) return void setInterval(() => {}, 1000);
    if (existsSync(join(process.env.HOME, "sync-fails"))) {
      console.error("SQLSTATE raw-output " + process.cwd());
      process.exit(1);
    }
  }
  if (args[artisan + 1] === "agentcms:login-link") {
    const port = readFileSync(".env", "utf8").match(/^APP_PORT=(\\d+)$/m)[1];
    console.log("http://127.0.0.1:" + port + "/login/once/" + "a".repeat(64));
  }
  process.exit(0);
}
const [host, port] = args[args.indexOf("-S") + 1].split(":");
require("node:http").createServer((_, res) => res.end("ok")).listen(Number(port), host);
`;

describe.skipIf(process.platform === "win32")("Mac アプリの分類の同期", () => {
  let home: string;
  let runtime: { php: string; template: string; args: string[] };
  let root: string | null;

  beforeEach(() => {
    home = realpathSync(mkdtempSync(join(tmpdir(), "sgk-taxonomy-")));
    root = null;
    const template = join(home, "template");
    mkdirSync(join(template, "database"), { recursive: true });
    mkdirSync(join(template, "public"), { recursive: true });
    mkdirSync(join(template, "storage/app/public"), { recursive: true });
    writeFileSync(join(template, ".env.example"), "APP_KEY=\nAPP_URL=\n");
    writeFileSync(join(template, "artisan"), "");
    const php = join(home, "php");
    writeFileSync(php, FAKE_PHP);
    chmodSync(php, 0o755);
    runtime = { php, template, args: [] };
  });

  afterEach(async () => {
    if (root) await native.stopNativeSite(root).catch(() => {});
    rmSync(home, { recursive: true, force: true });
  });

  const calls = () =>
    execFileSync("/bin/cat", [join(home, "calls.log")], { encoding: "utf8" })
      .trim()
      .split("\n");

  it("新規作成は、データを入れたあとに同期する", async () => {
    ({ root } = await native.createNativeSite({ runtime, home }));
    expect(calls()).toEqual(["migrate", "agentcms:taxonomy-sync"]);
  });

  it("新規作成で同期に失敗したら、作りかけを残さない", async () => {
    writeFileSync(join(home, "sync-fails"), "");
    await expect(native.createNativeSite({ runtime, home })).rejects.toThrow(
      "サイトを作れませんでした",
    );
    expect(
      execFileSync("/bin/ls", ["-A", join(home, "SiteGrowKit Projects")], {
        encoding: "utf8",
      }),
    ).toBe("");
  });

  it("前の版で作ったサイトも、起動のたびに同期してから動かす", async () => {
    ({ root } = await native.createNativeSite({ runtime, home }));
    writeFileSync(join(home, "calls.log"), "");
    await native.startNativeSite({ runtime, root, home });
    expect(calls()).toEqual(["agentcms:taxonomy-sync"]);
    await native.stopNativeSite(root);
    await native.startNativeSite({ runtime, root, home });
    expect(calls()).toEqual([
      "agentcms:taxonomy-sync",
      "agentcms:taxonomy-sync",
    ]);
  });

  it("起動の時に同期できなくても、サイトは起動する", async () => {
    ({ root } = await native.createNativeSite({ runtime, home }));
    writeFileSync(join(home, "sync-fails"), "");
    const { url } = await native.startNativeSite({ runtime, root, home });
    expect((await fetch(`${url}up`)).status).toBe(200);
    const mark = JSON.parse(
      readFileSync(join(root!, ".agentcms/local/native.json"), "utf8"),
    );
    expect(mark.pid).toBeGreaterThan(1);
  });

  it("動いたままのサイトも、管理画面を開く前に同期する", async () => {
    ({ root } = await native.createNativeSite({ runtime, home }));
    await native.startNativeSite({ runtime, root, home });
    writeFileSync(join(home, "calls.log"), "");
    expect(await native.nativeLoginLink({ runtime, root, home })).toMatch(
      /\/login\/once\/a{64}$/,
    );
    expect(calls()).toEqual(["agentcms:taxonomy-sync", "agentcms:login-link"]);
  });

  it("同期が固まっても、短く待って起動とログインへ進み、記録を残す", async () => {
    ({ root } = await native.createNativeSite({ runtime, home }));
    expect(native.REPAIR_TIMEOUT).toBeLessThanOrEqual(5000);
    writeFileSync(join(home, "sync-hangs"), "");
    const from = Date.now();
    const { url } = await native.startNativeSite({
      runtime,
      root,
      home,
      repairTimeout: 300,
    });
    expect((await fetch(`${url}up`)).status).toBe(200);
    await native.nativeLoginLink({ runtime, root, home, repairTimeout: 300 });
    expect(Date.now() - from).toBeLessThan(10000);
    const lines = readFileSync(join(root!, native.REPAIR_LOG), "utf8")
      .trim()
      .split("\n");
    expect(lines).toHaveLength(2);
    expect(lines[0]).toMatch(/^\d{4}-\d\d-\d\dT\S+ 分類の同期: 時間切れ/);
  });

  it("同期の失敗は、生の出力を入れずに記録し、増え続けない", async () => {
    ({ root } = await native.createNativeSite({ runtime, home }));
    writeFileSync(join(home, "sync-fails"), "");
    const log = join(root!, native.REPAIR_LOG);
    writeFileSync(log, "前の行\n".repeat(50));
    await native.startNativeSite({ runtime, root, home });
    const text = readFileSync(log, "utf8");
    expect(text).toMatch(/分類の同期: 失敗（終了コード 1）/);
    expect(text).not.toContain("raw-output");
    expect(text).not.toContain(home);
    expect(text.trim().split("\n")).toHaveLength(20);
  });

  it("同期できたときは、記録を作らない", async () => {
    ({ root } = await native.createNativeSite({ runtime, home }));
    await native.startNativeSite({ runtime, root, home });
    expect(existsSync(join(root!, native.REPAIR_LOG))).toBe(false);
  });
});
