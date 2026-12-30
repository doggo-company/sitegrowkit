// Mac アプリで作ったサイトで、ニュースの記事を書いて公開するところまでを本物のブラウザで通す（Issue #48）。
// 実行: node packages/launcher/tests/native-news.mjs <desktop のフォルダ> <見本サイトのもと> <PHP の実行ファイル> [PHP の引数 …]
// 1. 新規作成 → 起動 → ニュースを書いて公開 → 公開側に出る（「公開サイトに出さない設定です」は出ない）
// 2. 分類が入っていない、前の版で作ったサイト → 起動し直すと直る。何度起動しても分類は増えない
// 3. 動いたままアプリだけ新しくしたサイト → 「管理画面を開く」で直る
// 4. フォームの通知先に間違ったアドレス → 入力が残り、断りの文が出る。直せば保存できる
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdir, mkdtemp, rm } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
const require = createRequire(new URL('../../../template/package.json', import.meta.url));
const { chromium } = require('@playwright/test');
const [desktopDir, template, php, ...args] = process.argv.slice(2).map((v, i) => (i < 3 ? resolve(v) : v));
assert(desktopDir && template && php, '引数: <desktop> <site-template> <php> [args…]');
const { createNativeSite, startNativeSite, stopNativeSite, nativeLoginLink } = await import(pathToFileURL(join(desktopDir, 'native.mjs')));
const home = await mkdtemp(join(tmpdir(), 'sgk-native-news-'));
const shots = process.env.SGK_SHOTS ? resolve(process.env.SGK_SHOTS) : join(home, 'shots');
await mkdir(shots, { recursive: true });
const runtime = { php, template, args };
const browser = await chromium.launch();
let root;
const failures = [];
// 1つ落ちても残りを見る（直す前にどこが壊れているかを一度に知るため）。
const step = async (name, run) => { try { await run(); console.log(`✔ ${name}`); } catch (error) { failures.push(name); console.log(`✘ ${name}\n  ${String(error.message).split('\n').slice(0, 6).join('\n  ')}`); } };
const sql = (code) => execFileSync(php, [...args, '-r', `$db = new PDO('sqlite:' . $argv[1]); ${code}`, join(root, 'database/database.sqlite')], { encoding: 'utf8' }).trim();
const taxonomies = () => sql(`echo $db->query("select count(*) from taxonomies where key = 'news_category'")->fetchColumn();`);
// 前の版で作ったサイトと同じ状態（分類の行が無い）にする。
const forget = () => sql(`$db->exec("pragma foreign_keys = on; delete from taxonomies where key = 'news_category'");`);
try {
  ({ root } = await createNativeSite({ runtime, home }));
  const { url } = await startNativeSite({ runtime, root, home });
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 850 } });
  const page = await ctx.newPage();
  const open = (path) => page.goto(new URL(path, url).href, { waitUntil: 'networkidle' });
  await page.goto(await nativeLoginLink({ runtime, root, home }), { waitUntil: 'networkidle' });

  const publish = async (title, slug, shot) => {
    await open('/admin/news/create');
    await page.locator('#title').fill(title);
    await page.locator('#slug').fill(slug);
    await page.locator('.ProseMirror').first().click();
    await page.keyboard.type('年内は 12 月 30 日まで営業します。');
    await page.locator('#status').click();
    await page.getByRole('option', { name: '公開', exact: true }).click();
    if (shot) await page.screenshot({ path: join(shots, `${shot}.png`) });
    const [response] = await Promise.all([
      page.waitForResponse((r) => r.request().method() === 'POST' && new URL(r.url()).pathname === '/admin/news'),
      page.locator('form button[type=submit]').first().click(),
    ]);
    if (shot) { await page.waitForTimeout(1000); await page.screenshot({ path: join(shots, `${shot}-saved.png`) }); }
    assert(response.status() < 400, `記事の保存が ${response.status()} になった`);
    const visitor = await browser.newContext();
    try {
      const shown = await visitor.newPage();
      assert.equal((await shown.goto(new URL(`/news/${slug}`, url).href)).status(), 200, '公開した記事が開けない');
      assert.match(await shown.locator('body').innerText(), new RegExp(title));
      await shown.goto(new URL('/news', url).href);
      assert.match(await shown.locator('body').innerText(), new RegExp(title), '一覧に出ていない');
      if (shot) await shown.screenshot({ path: join(shots, `${shot}-public.png`) });
    } finally { await visitor.close(); }
  };

  await step('作ったばかりのサイトに、分類が入っている', async () => assert.equal(taxonomies(), '1'));
  await step('ニュースの作成画面で「公開サイトに出さない設定です」と言わない', async () => {
    await open('/admin/news/create');
    await page.screenshot({ path: join(shots, 'news-create.png') });
    const button = page.getByTestId('public-type-quick-start');
    if (await button.count()) {
      const [response] = await Promise.all([page.waitForResponse((r) => r.url().endsWith('/quick-start')), button.click()]);
      await page.waitForTimeout(800); await page.screenshot({ path: join(shots, 'news-quick-start.png') });
      assert.fail(`案内のボタンが出ていて、押すと ${response.status()} になる`);
    }
    assert.equal(await page.getByTestId('public-type-notice').count(), 0);
  });
  await step('作ったばかりのサイトで、ニュースを書いて公開できる', () => publish('年末年始のお知らせ', 'new-year', 'news-publish'));

  await step('前の版で作ったサイトも、起動し直すと記事を保存できる', async () => {
    await stopNativeSite(root); forget(); assert.equal(taxonomies(), '0');
    await startNativeSite({ runtime, root, home });
    assert.equal(taxonomies(), '1');
    await publish('前の版のサイト', 'old-site');
  });
  await step('何度起動しても、分類は増えない', async () => {
    for (let i = 0; i < 2; i++) { await stopNativeSite(root); await startNativeSite({ runtime, root, home }); }
    assert.equal(taxonomies(), '1');
  });
  await step('動いたままのサイトも、管理画面を開くと直る', async () => {
    forget(); await nativeLoginLink({ runtime, root, home });
    assert.equal(taxonomies(), '1');
  });

  await step('フォームの通知先が間違っていたら、入力を残して理由を出す', async () => {
    await open('/admin/forms/contact');
    const field = page.locator('#notify_to');
    await field.fill('info@example.test\nmise-example');
    await page.getByTestId('form-save').click();
    await page.waitForResponse((r) => new URL(r.url()).pathname === '/admin/forms/contact' && r.request().method() === 'GET').catch(() => {});
    await page.waitForTimeout(1000); await page.screenshot({ path: join(shots, 'form-notify-error.png') });
    assert.equal(await field.inputValue(), 'info@example.test\nmise-example', '入力が消えた');
    assert.match(await page.getByTestId('save-error-summary').innerText(), /通知先メールアドレス[\s\S]*mise-example/);
    await field.fill('info@example.test\nmise@example.test');
    await page.getByTestId('form-save').click();
    await page.getByTestId('save-error-summary').waitFor({ state: 'detached', timeout: 10000 });
    await open('/admin/forms/contact');
    assert.equal(await field.inputValue(), 'info@example.test\nmise@example.test', '直した宛先が保存されていない');
  });
} finally {
  if (root) await stopNativeSite(root).catch(() => {});
  await browser.close();
  await rm(home, { recursive: true, force: true });
}
if (failures.length) { console.log(`失敗 ${failures.length} 件`); process.exitCode = 1; }
