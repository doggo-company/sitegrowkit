// Docker なしの道を、新しい空のホームで最初から最後まで通す。
// 実行: node packages/launcher/tests/native.mjs <desktop のフォルダ> <app のフォルダ> <見本サイトのもと> <PHP の実行ファイル> [PHP の引数 …]
// 1. はじめ方 → 環境の確認（Docker の文言が出ない）→ 新しいサイト → 別タブが編集画面になる
// 2. 公開側のトップが 200・画面のエラー 0・秘密のファイルは 600
// 3. 停止 → 停止中、起動 → 稼働中、管理画面を開く → ログイン無しで入れる
import assert from 'node:assert/strict';
import { chmod, mkdtemp, stat, readFile, mkdir, readdir, realpath, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
import { createRequire } from 'node:module';
const require = createRequire(new URL('../../../template/package.json', import.meta.url));
const { chromium } = require('@playwright/test');
const [desktopDir, appDir, template, php, ...phpArgs] = process.argv.slice(2).map((v, i) => (i < 4 ? resolve(v) : v));
assert(desktopDir && appDir && template && php, '引数: <desktop> <app> <site-template> <php> [args…]');
const { startDesktop } = await import(pathToFileURL(join(desktopDir, 'server.mjs')));
const home = await mkdtemp(join(tmpdir(), 'sgk-native-home-'));
const shots = process.env.SGK_SHOTS ? resolve(process.env.SGK_SHOTS) : await mkdtemp(join(tmpdir(), 'sgk-native-shots-'));
await mkdir(shots, { recursive: true }); console.log('home=' + home); console.log('screenshots=' + shots);
const native = { php, template, args: phpArgs };
const app = await startDesktop({ appDir, home, native, openExternal: async () => ({ opened: true }) });
const browser = await chromium.launch();
const errors = [];
let siteRoot;
try {
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 850 } });
  ctx.on('page', p => { p.on('pageerror', e => errors.push(`${p.url()} ${e.message}`)); p.on('console', m => { if (m.type() === 'error') errors.push(`${p.url()} ${m.text()} ${m.location()?.url ?? ''}`); }); });
  const page = await ctx.newPage();
  await page.goto(app.url);
  await page.locator('#welcome-start').click();
  await page.locator('#welcome-next:not([disabled])').waitFor({ timeout: 20000 });
  const checks = await page.locator('#welcome-checks').innerText();
  assert(!/Docker|WSL/.test(checks), `環境の確認に Docker の文言が出ている: ${checks}`);
  assert(await page.locator('.welcome__help[data-docker-only]').isHidden());
  const settle = (p) => p.evaluate(async () => { await document.fonts.ready; await Promise.all(document.getAnimations().map(a => a.finished.catch(() => {}))); });
  await settle(page); await page.screenshot({ path: join(shots, '1-environment.png') });
  await page.locator('#welcome-next').click();
  await settle(page); await page.screenshot({ path: join(shots, '2-choose.png') });
  const started = Date.now();
  const [admin] = await Promise.all([ctx.waitForEvent('page'), page.locator('#welcome-create').click()]);
  await admin.waitForURL(u => /\/(dashboard|admin)/.test(u.pathname), { timeout: 180000 });
  await admin.waitForLoadState('networkidle');
  const seconds = ((Date.now() - started) / 1000).toFixed(1);
  console.log(`編集画面まで ${seconds} 秒: ${admin.url()}`);
  await admin.screenshot({ path: join(shots, '3-dashboard.png') });
  await admin.goto(new URL('/admin/pages', admin.url()).href); await admin.waitForLoadState('networkidle');
  assert.match(await admin.locator('body').innerText(), /同梱の見本ページ/);
  await admin.screenshot({ path: join(shots, '4-pages.png') });
  const top = await admin.goto(new URL('/', admin.url()).href); assert.equal(top.status(), 200);
  assert(!/Fatal error|Warning|\/private\/|\/Users\//.test(await top.text()), '公開側に PHP のエラーか場所が出ている');
  await admin.waitForLoadState('networkidle'); await admin.screenshot({ path: join(shots, '5-public.png') });

  const state = () => page.evaluate(async () => (await fetch('/api/state')).json());
  let s = await state(); assert.equal(s.projects.length, 1); assert.equal(s.native, true);
  siteRoot = s.projects[0].root; const id = s.projects[0].id;
  assert.equal(siteRoot, await realpath(join(home, 'SiteGrowKit Projects', 'my-site')));
  for (const rel of ['.env', '.agentcms/local/admin-credentials.json']) assert.equal((await stat(join(siteRoot, rel))).mode & 0o777, 0o600, rel);
  assert.match(await readFile(join(siteRoot, '.env'), 'utf8'), /^DB_CONNECTION=sqlite$/m);
  await page.bringToFront(); await page.waitForTimeout(2500);
  assert(await page.locator('aside[data-docker-only]').isHidden());
  const listText = await page.locator('#workspace').innerText();
  assert(!/Docker/.test(listText), '一覧に Docker の文言が出ている');
  assert(!/\/private\/|\/Users\/|\/var\//.test(listText), '一覧にフォルダの場所が出ている');
  await page.screenshot({ path: join(shots, '6-workspace.png') });

  const api = (action, data) => page.evaluate(async ({ action, data }) => { const r = await fetch('/api/' + action, { method: 'POST', headers: { 'Content-Type': 'application/json', 'x-sitegrowkit-desktop': '1' }, body: JSON.stringify(data) }); return { status: r.status, data: await r.json() }; }, { action, data });
  const statusOf = (pid) => s.projects.find(p => p.id === pid)?.status;
  const until = async (want, pid = id) => { for (let i = 0; i < 60; i++) { await app.refresh(); s = await state(); if (statusOf(pid) === want && !s.busy) return; await page.waitForTimeout(500); } assert.fail(`${want} にならない: ${statusOf(pid)}`); };
  assert.equal((await api('stop', { id })).status, 202); await until('stopped');
  assert.equal((await fetch(new URL('/', admin.url())).catch(() => null))?.status ?? 0, 0, '停止後も応答している');
  assert.equal((await api('start', { id })).status, 202); await until('running');
  const [again] = await Promise.all([ctx.waitForEvent('page'), page.locator('#projects [data-link=admin]').first().click()]);
  await again.waitForURL(u => /\/(dashboard|admin)/.test(u.pathname), { timeout: 30000 });
  await again.screenshot({ path: join(shots, '7-admin-again.png') });

  // 2つ目: 1つ目を止めてから作っても、止めたサイトの番号を取らない。1つ目のログインも切れない。
  assert.equal((await api('stop', { id })).status, 202); await until('stopped');
  const [second] = await Promise.all([ctx.waitForEvent('page'), page.locator('#new').click()]);
  await second.waitForURL(u => /\/(dashboard|admin)/.test(u.pathname), { timeout: 180000 });
  s = await state(); const id2 = s.projects.find(p => p.id !== id).id;
  const port1 = JSON.parse(await readFile(join(siteRoot, '.agentcms/local/native.json'), 'utf8')).port;
  const port2 = Number(new URL(second.url()).port);
  assert.notEqual(port2, port1, '止めたサイトと同じ番号になった');
  await until('stopped', id); await until('running', id2);
  assert.equal((await api('start', { id })).status, 202); await until('running', id);
  await again.goto(new URL('/dashboard', again.url()).href);
  assert.match(new URL(again.url()).pathname, /dashboard/, '2つ目に入ると1つ目のログインが切れた');
  await page.bringToFront(); await page.waitForTimeout(2500);
  await page.screenshot({ path: join(shots, '8-two-sites.png') });

  // 失敗したとき: 英語の例外やファイルの場所を出さない（DB をわざと読めなくする）。
  const db = join(siteRoot, 'database/database.sqlite');
  assert.equal((await stat(db)).mode & 0o777, 0o600, 'database.sqlite');
  await chmod(db, 0o000);
  try {
    const broken = await again.goto(new URL('/', again.url()).href);
    const html = await broken.text();
    assert.equal(broken.status(), 500);
    assert(!/Exception|SQLSTATE|\/Users\/|\/private\/|\/var\//.test(html), '500 の画面に英語の例外か場所が出ている');
    assert.match(html, /表示できませんでした/);
    await again.screenshot({ path: join(shots, '9-error.png') });
  } finally { await chmod(db, 0o600); }
  errors.splice(0, errors.length, ...errors.filter(e => !e.includes('status of 500')));
  assert.deepEqual(errors, [], '画面のエラー');
  // 知らないサイトには1回きりのリンクを出さない（この 404 はわざと起こすので、上で数え終えてから）。
  assert.equal((await api('admin', { id: 'nope' })).status, 404);
  console.log('✔ Docker なしの道: 作成・起動・停止・再起動・管理画面への出入りを確認しました');
} finally {
  // 失敗しても、立てたサーバーを残さない。
  const { stopNativeSite } = await import(pathToFileURL(join(desktopDir, 'native.mjs')));
  const base = join(home, 'SiteGrowKit Projects');
  for (const name of await readdir(base).catch(() => [])) await stopNativeSite(join(base, name)).catch(() => {});
  await browser.close(); await app.close();
  // 仮のホーム（見本サイト1つで約 90MB）を残さない。
  await rm(home, { recursive: true, force: true });
}

// 作っている途中でアプリが落ちた跡は、次に開いたときに片付けて一覧に出さない。
{
  const crashed = await mkdtemp(join(tmpdir(), 'sgk-native-crash-'));
  const base = join(crashed, 'SiteGrowKit Projects');
  await mkdir(join(base, '.my-site.creating-99999/app'), { recursive: true });
  await mkdir(join(base, 'my-site/.agentcms/local'), { recursive: true });
  for (const f of ['artisan', 'docker-compose.yml', '.agentcms/architecture.md']) await writeFile(join(base, 'my-site', f), '');
  await writeFile(join(base, 'my-site/.agentcms/local/native.json'), JSON.stringify({ version: 1, port: 8180, state: 'creating' }));
  await mkdir(join(base, 'keep-me')); await writeFile(join(base, 'keep-me/note.txt'), 'x');
  const again = await startDesktop({ appDir, home: crashed, native, openExternal: async () => ({ opened: true }) });
  try {
    assert.deepEqual((await readdir(base)).sort(), ['keep-me'], '作りかけが残っている');
    assert.equal(await readFile(join(base, 'keep-me/note.txt'), 'utf8'), 'x', '印の無いフォルダを消した');
  } finally { await again.close(); await rm(crashed, { recursive: true, force: true }); }
  console.log('✔ 作りかけの片付け: 印のある作りかけだけを消しました');
}
