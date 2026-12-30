// Docker なしの道を、新しい空のホームで最初から最後まで通す。
// 実行: node packages/launcher/tests/native.mjs <desktop のフォルダ> <app のフォルダ> <見本サイトのもと> <PHP の実行ファイル> [PHP の引数 …]
// 1. はじめ方 → 環境の確認（Docker の文言が出ない）→ 新しいサイト → 別タブが編集画面になる
// 2. 公開側のトップが 200・画面のエラー 0・秘密のファイルは 600
// 3. 停止 → 停止中、起動 → 稼働中、管理画面を開く → ログイン無しで入れる
import assert from 'node:assert/strict';
import { chmod, mkdtemp, stat, readFile, mkdir, readdir, realpath, rename, rm, writeFile } from 'node:fs/promises';
import { tmpdir } from 'node:os';
import { dirname, join, resolve } from 'node:path';
import { execFile, spawn } from 'node:child_process';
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
  assert.match(await admin.locator('body').innerText(), /見本のデザインで公開中/);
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

  // ログイン情報: アプリが用意したメールアドレスとパスワードが見え、Docker 向けの再設定は出ない。
  await page.bringToFront();
  const card1 = page.locator(`#projects [data-id="${id}"]`);
  await page.locator(`#site-nav button:has-text("my-site")`).first().click();
  await card1.locator('[data-action=login-info]').click();
  await page.locator('#login-content').waitFor({ state: 'visible', timeout: 10000 });
  const cred = JSON.parse(await readFile(join(siteRoot, '.agentcms/local/admin-credentials.json'), 'utf8'));
  assert.equal(await page.locator('#login-email').inputValue(), cred.email);
  assert.equal(await page.locator('#login-password').inputValue(), cred.password);
  await page.screenshot({ path: join(shots, '10-login-info.png') });

  // パスワードを忘れた: メールを送らずに、アプリから再設定画面を開いて新しいパスワードに変えられる。
  const siteUrl = `http://127.0.0.1:${JSON.parse(await readFile(join(siteRoot, '.agentcms/local/native.json'), 'utf8')).port}/`;
  assert(await page.locator('#login-dialog .login-reset').isVisible(), '再設定の欄が出ていない');
  assert(await page.locator('#login-reset').isDisabled(), '確認のチェック前に押せる');
  await page.locator('#login-confirm').check();
  const [popup] = await Promise.all([ctx.waitForEvent('page'), page.locator('#login-reset').click()]);
  await page.locator('#login-reset-link').waitFor({ state: 'visible', timeout: 15000 });
  const resetUrl = await page.locator('#login-reset-link').getAttribute('href');
  assert.match(resetUrl, /^http:\/\/127\.0\.0\.1:\d+\/reset-password\/[^/?]+\?email=/, '再設定のリンクの形が違う');
  assert.equal(new URL(resetUrl).origin, new URL(siteUrl).origin, '再設定画面が別のサイトを向いている');
  await popup.close(); // このブラウザはログイン済みなので、再設定画面ではなく管理画面に入る（ログインできている人は再設定が要らない）
  // パスワードを忘れてログインできない人の状態（ログインしていないブラウザ）で開く。
  const forgotCtx = await browser.newContext();
  const resetTab = await forgotCtx.newPage();
  await resetTab.goto(resetUrl);
  await resetTab.locator('input[name=password]').waitFor({ timeout: 15000 });
  const newPassword = `Sgk-${Date.now()}-reset!`;
  await resetTab.locator('input[name=password]').fill(newPassword);
  await resetTab.locator('input[name=password_confirmation]').fill(newPassword);
  await resetTab.locator('button[type=submit]').click();
  await resetTab.waitForURL((u) => !u.pathname.startsWith('/reset-password'), { timeout: 15000 });
  await resetTab.screenshot({ path: join(shots, '12-reset-done.png') });
  await forgotCtx.close();
  // 新しいパスワードで入れて、前のパスワードでは入れない（別の cookie で確かめる）。
  const loginCtx = await browser.newContext();
  try {
    const login = await loginCtx.newPage();
    const tryLogin = async (password) => {
      await login.goto(new URL('/login', siteUrl).href);
      await login.locator('input[name=email]').fill(cred.email);
      await login.locator('input[name=password]').fill(password);
      await login.locator('button[type=submit]').click();
      await login.waitForLoadState('networkidle');
      return new URL(login.url()).pathname;
    };
    assert.equal(await tryLogin(cred.password), '/login', '前のパスワードで入れてしまう');
    assert.notEqual(await tryLogin(newPassword), '/login', '新しいパスワードで入れない');
  } finally { await loginCtx.close(); }
  // ログイン画面の「パスワードを忘れた」は、送ったふりをせずアプリを案内する。
  const guestCtx = await browser.newContext();
  const forgot = await guestCtx.newPage();
  await forgot.goto(new URL('/forgot-password', siteUrl).href);
  await forgot.locator('[data-test=desktop-native-reset-guide]').waitFor({ timeout: 10000 });
  assert.equal(await forgot.locator('input[name=email]').count(), 0, 'メールの入力欄が出ている');
  await forgot.screenshot({ path: join(shots, '13-forgot.png') });
  await guestCtx.close();
  await page.bringToFront();
  await page.locator('#login-close').click();

  // 自分のサーバーでない pid は止めない・稼働中と言わない（Mac の再起動で pid は使い回される）。
  const decoy = spawn('/bin/sleep', ['60'], { stdio: 'ignore' });
  const markFile = join(siteRoot, '.agentcms/local/native.json');
  const realMark = await readFile(markFile, 'utf8');
  assert.equal((await api('stop', { id })).status, 202); await until('stopped');
  await writeFile(markFile, JSON.stringify({ ...JSON.parse(realMark), pid: decoy.pid }));
  await until('stopped');
  // 画面の「停止」と同じ口で止めても、身代わりのプロセスには触らない。
  assert.equal((await api('stop', { id })).status, 202); await until('stopped');
  assert.equal(decoy.exitCode, null, '別のプロセスを止めた'); assert.equal(decoy.signalCode, null, '別のプロセスを止めた');
  decoy.kill();
  assert.equal((await api('admin', { id })).status, 409, '停止中なのにログインリンクを出した');
  errors.splice(0, errors.length, ...errors.filter(e => !e.includes('status of 409'))); // わざと起こした 409

  // Finder で名前を変える: 前の名前のカードは消え、前の場所のサーバーは止まり、新しい名前で起動できる。
  assert.equal((await api('start', { id })).status, 202); await until('running');
  const runningPid = JSON.parse(await readFile(markFile, 'utf8')).pid;
  // 日本語と空白の名前（Finder の「複製」も「… のコピー」になる）。Finder から起動したときは LANG が無い。
  const renamed = join(dirname(siteRoot), 'カフェ サイト');
  await rename(siteRoot, renamed);
  for (let i = 0; i < 40; i++) { await app.refresh(); s = await state(); if (!s.projects.some(p => p.id === id)) break; await page.waitForTimeout(500); }
  assert(!s.projects.some(p => p.id === id), '前の名前のカードが残っている');
  let gone = false; for (let i = 0; i < 20 && !gone; i++) { try { process.kill(runningPid, 0); await page.waitForTimeout(250); } catch { gone = true; } }
  assert(gone, '前の場所のサーバーが残っている');
  const moved = s.projects.find(p => p.root.endsWith('/カフェ サイト'));
  assert(moved, '新しい名前のサイトが一覧に無い');
  assert.equal((await api('start', { id: moved.id })).status, 202); await until('running', moved.id);
  siteRoot = moved.root;
  await page.waitForTimeout(2500);
  assert.equal(await page.locator('#site-nav button', { hasText: /^my-site$/ }).count(), 0, '前の名前の見出しが画面に残っている');

  // Docker なしのサイトには、まだ無い公開の切り替えを出さない。
  assert(await page.locator('.environments').isHidden(), 'Docker なしのサイトにステージング・本番の切り替えが出ている');

  // Finder の「複製」: 複製のカードは元を操作しない（番号も cookie も分かれる）。
  const copyRoot = join(dirname(siteRoot), 'カフェ サイト のコピー');
  await new Promise((res, rej) => execFile('/bin/cp', ['-Rp', siteRoot, copyRoot], e => (e ? rej(e) : res())));
  let copy; for (let i = 0; i < 40 && !copy; i++) { await app.refresh(); s = await state(); copy = s.projects.find(p => p.root.endsWith('/カフェ サイト のコピー')); if (!copy) await page.waitForTimeout(500); }
  assert(copy, '複製が一覧に出ない');
  await until('stopped', copy.id); await until('running', moved.id);
  assert.equal((await api('stop', { id: copy.id })).status, 202); await until('stopped', copy.id);
  await until('running', moved.id);
  assert.equal((await api('start', { id: copy.id })).status, 202); await until('running', copy.id);
  const copyEnv = await readFile(join(copyRoot, '.env'), 'utf8'), origEnv = await readFile(join(siteRoot, '.env'), 'utf8');
  const pick = (t, k) => t.match(new RegExp(`^${k}=(.*)$`, 'm'))?.[1];
  assert.notEqual(pick(copyEnv, 'APP_PORT'), pick(origEnv, 'APP_PORT'), '複製と元が同じ番号');
  assert.notEqual(pick(copyEnv, 'SESSION_COOKIE'), pick(origEnv, 'SESSION_COOKIE'), '複製と元が同じ cookie 名');
  assert.equal((await api('stop', { id: copy.id })).status, 202); await until('stopped', copy.id);
  await until('running', moved.id);
  await rm(copyRoot, { recursive: true, force: true });

  // 複製と元の名前の変更が重なっても（アプリを閉じている間に Finder で両方した場合）、2つのサイトの cookie 名と番号は分かれる。
  assert.equal((await api('stop', { id: moved.id })).status, 202); await until('stopped', moved.id);
  const twinA = join(dirname(siteRoot), '本店'), twinB = join(dirname(siteRoot), 'カフェ サイト のコピー2');
  await new Promise((res, rej) => execFile('/bin/cp', ['-Rp', siteRoot, twinB], e => (e ? rej(e) : res())));
  await rename(siteRoot, twinA);
  for (let i = 0; i < 40; i++) { await app.refresh(); s = await state(); if (s.projects.some(p => p.root.endsWith('/本店')) && s.projects.some(p => p.root.endsWith('/カフェ サイト のコピー2'))) break; await page.waitForTimeout(500); }
  const envA = await readFile(join(twinA, '.env'), 'utf8'), envB = await readFile(join(twinB, '.env'), 'utf8');
  assert.notEqual(pick(envA, 'SESSION_COOKIE'), pick(envB, 'SESSION_COOKIE'), '複製と改名が重なると cookie 名が同じになる');
  assert.notEqual(pick(envA, 'APP_PORT'), pick(envB, 'APP_PORT'), '複製と改名が重なると番号が同じになる');
  await rm(twinB, { recursive: true, force: true });
  for (let i = 0; i < 40; i++) { await app.refresh(); s = await state(); if (s.projects.some(p => p.root.endsWith('/本店'))) break; await page.waitForTimeout(500); }
  const honten = s.projects.find(p => p.root.endsWith('/本店'));
  assert.equal((await api('start', { id: honten.id })).status, 202); await until('running', honten.id);
  siteRoot = honten.root; moved.id = honten.id;
  await again.goto(new URL('/', s.projects.find(p => p.id === honten.id).url).href);

  // 403 などの画面も日本語で、英語の「Forbidden」を出さない。
  const forbidden = await again.goto(new URL('/storage/nope.png', again.url()).href);
  assert(forbidden.status() >= 400 && forbidden.status() < 500);
  assert(!/Forbidden|Not Found/.test(await forbidden.text()), `英語の ${forbidden.status()} 画面`);
  // 画面の有効期限（419）は、その原因を日本語で言う。
  // ブラウザの外から（cookie も token も無しで）送ると、Laravel は 419 を返す。
  const expiredRes = await fetch(new URL('/login', again.url()), { method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded', Accept: 'text/html' }, body: 'email=a%40b.c&password=x', redirect: 'manual' });
  const expired = { status: expiredRes.status, text: await expiredRes.text() };
  console.log('有効期限の画面:', expired.status);
  assert.equal(expired.status, 419); assert.match(expired.text, /有効期限が切れました/); assert(!/Page Expired/.test(expired.text));
  errors.splice(0, errors.length, ...errors.filter(e => !/status of 4(03|04|19)/.test(e)));

  // 親の PHP だけ落ちて子が残っても、番号を握ったまま残さない。
  const tagMark = JSON.parse(await readFile(join(siteRoot, '.agentcms/local/native.json'), 'utf8'));
  process.kill(tagMark.pid, 'SIGKILL');
  await until('stopped', moved.id);
  const leftovers = async () => (await new Promise(res => execFile('/bin/ps', ['-A', '-o', 'command='], (e, out) => res(out ?? '')))).split('\n').filter(l => l.includes(`sgk.site=${tagMark.tag}`)).length;
  let left = await leftovers(); for (let i = 0; i < 10 && left; i++) { await page.waitForTimeout(300); left = await leftovers(); }
  assert.equal(left, 0, '親が落ちた後に子の PHP が残っている');
  assert.equal((await api('start', { id: moved.id })).status, 202); await until('running', moved.id);
  assert.equal(JSON.parse(await readFile(join(siteRoot, '.agentcms/local/native.json'), 'utf8')).port, tagMark.port, '番号がずれた');

  // 前からある Docker 型のサイトは、これまでどおり場所とログイン情報の口を出す。
  const dockerSite = join(home, 'SiteGrowKit Projects', 'old-docker-site');
  await mkdir(join(dockerSite, '.agentcms'), { recursive: true });
  for (const f of ['artisan', 'docker-compose.yml', '.agentcms/architecture.md']) await writeFile(join(dockerSite, f), '');
  await app.refresh(); await page.waitForTimeout(2500); s = await state();
  const docker = s.projects.find(p => p.name === 'old-docker-site');
  assert(docker && !docker.native, 'Docker 型のサイトを Docker なしと取り違えた');
  await page.locator('#site-nav button:has-text("old-docker-site")').click();
  const dockerCard = page.locator(`#projects [data-id="${docker.id}"]`);
  await dockerCard.waitFor({ state: 'visible', timeout: 10000 });
  await page.screenshot({ path: join(shots, '11-docker-card.png') });
  assert(await dockerCard.locator('.path').isVisible(), 'Docker 型のサイトの場所が消えた');
  assert(await dockerCard.locator('[data-action=login-info]').isVisible(), 'Docker 型のサイトのログイン情報が消えた');
  await rm(dockerSite, { recursive: true, force: true });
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

// 作成の途中（データを入れるところ）で失敗したら、作りかけを残さず、日本語で伝える。
{
  const failing = await mkdtemp(join(tmpdir(), 'sgk-native-fail-'));
  const wrapper = join(failing, 'php-fails-on-migrate.sh');
  await writeFile(wrapper, `#!/bin/sh\nfor a in "$@"; do [ "$a" = migrate ] && exit 1; done\nexec "${php}" "$@"\n`, { mode: 0o755 });
  const fhome = join(failing, 'home'); await mkdir(fhome);
  const failApp = await startDesktop({ appDir, home: fhome, native: { php: wrapper, template, args: phpArgs }, openExternal: async () => ({ opened: true }) });
  const fbrowser = await chromium.launch();
  try {
    const fpage = await fbrowser.newPage(); await fpage.goto(failApp.url);
    const result = await fpage.evaluate(async () => {
      const r = await fetch('/api/new', { method: 'POST', headers: { 'Content-Type': 'application/json', 'x-sitegrowkit-desktop': '1' }, body: '{}' });
      if (r.status !== 202) return { status: r.status };
      for (let i = 0; i < 120; i++) { await new Promise(res => setTimeout(res, 500)); const s = await (await fetch('/api/state')).json(); if (s.created) return s; }
      return { timeout: true };
    });
    assert.match(result.created?.error ?? '', /^サイトを作れませんでした/, JSON.stringify(result));
    assert.equal(result.projects.length, 0, '失敗したのに一覧に残った');
    assert.deepEqual(await readdir(join(fhome, 'SiteGrowKit Projects')), [], '作りかけが残った');
  } finally { await fbrowser.close(); await failApp.close(); await rm(failing, { recursive: true, force: true }); }
  console.log('✔ 作成の失敗: 作りかけを残さず、日本語で伝えました');
}
