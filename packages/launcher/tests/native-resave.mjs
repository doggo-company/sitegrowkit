// 続けて 2 回保存しても「ほかの操作と重なった」（409）で断られないことを、本物のブラウザで通す（Issue #52）。
// 実行: node packages/launcher/tests/native-resave.mjs <desktop のフォルダ> <見本サイトのもと> <PHP の実行ファイル> [PHP の引数 …]
// 1. フォームの設定と入力項目を同時に直して保存 → 続けてもう一度保存
// 2. 共有の入力項目を切り離す → 続けて設定を保存（切り離しも残る）
// 3. ほかの人が先に保存していたら、いままでどおり断る（黙って上書きしない）。自分の保存の途中に割り込まれたときも
// 4. ニュース・実績・ページ設定・ブロック編集でも、続けて保存できる
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { mkdtemp, rm } from 'node:fs/promises';
import { createRequire } from 'node:module';
import { tmpdir } from 'node:os';
import { join, resolve } from 'node:path';
import { pathToFileURL } from 'node:url';
const require = createRequire(new URL('../../../template/package.json', import.meta.url));
const { chromium } = require('@playwright/test');
const [desktopDir, template, php, ...args] = process.argv.slice(2).map((v, i) => (i < 3 ? resolve(v) : v));
assert(desktopDir && template && php, '引数: <desktop> <site-template> <php> [args…]');
const { createNativeSite, startNativeSite, stopNativeSite, nativeLoginLink } = await import(pathToFileURL(join(desktopDir, 'native.mjs')));
const home = await mkdtemp(join(tmpdir(), 'sgk-native-resave-'));
const runtime = { php, template, args };
const browser = await chromium.launch();
let root;
const failures = [];
const step = async (name, run) => { try { await run(); console.log(`✔ ${name}`); } catch (error) { failures.push(name); console.log(`✘ ${name}\n  ${String(error.message).split('\n').slice(0, 6).join('\n  ')}\n  ${String(error.stack).match(/native-resave\.mjs:\d+/g)?.join(' ') ?? ''}`); } };
const sql = (code) => execFileSync(php, [...args, '-r', `$db = new PDO('sqlite:' . $argv[1]); ${code}`, join(root, 'database/database.sqlite')], { encoding: 'utf8' }).trim();
const contact = (column) => sql(`echo $db->query("select ${column} from forms where key = 'contact'")->fetchColumn();`);
try {
  ({ root } = await createNativeSite({ runtime, home }));
  const { url } = await startNativeSite({ runtime, root, home });
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 850 } });
  const page = await ctx.newPage();
  page.setDefaultTimeout(10000);
  const open = (path) => page.goto(new URL(path, url).href, { waitUntil: 'networkidle' });
  // 押して、その保存の応答を見る（Inertia は POST に _method を載せることがあるので、GET 以外の全部を見る）。
  const send = async (path, press) => {
    const [response] = await Promise.all([page.waitForResponse((r) => r.request().method() !== 'GET' && path.test(new URL(r.url()).pathname)), press()]);
    assert(response.status() < 400, `保存が ${response.status()} になった`);
    // 保存のあとに読み直す画面が届くまで待つ（302・303 の先）。
    if (response.status() >= 300) await (await response.request().redirectedTo()?.response())?.finished();
    // 同じ場所を 500ms 以内にもう一度押すと、二度押しとして捨てられる（lib/ghost-click.ts）。
    await page.waitForTimeout(700);
  };
  const saveForm = () => send(/^\/admin\/forms\/contact$/, () => page.getByTestId('form-save').click());
  await page.goto(await nativeLoginLink({ runtime, root, home }), { waitUntil: 'networkidle' });

  await step('フォームの設定と入力項目を一緒に保存したあと、続けて保存できる', async () => {
    await open('/admin/forms/contact');
    await page.getByTestId('form-name').fill('お問い合わせ 1');
    await page.getByTestId('field-group-field-label').first().fill('お名前（1回目）');
    await send(/^\/admin\/field-groups\//, () => page.getByTestId('form-save').click());
    const dialog = page.getByTestId('operation-confirmation');
    if (await dialog.isVisible()) await send(/^\/admin\/field-groups\//, () => dialog.getByRole('button', { name: 'この内容で保存する' }).click());
    assert.equal(contact('name'), 'お問い合わせ 1');
    assert.equal(await page.getByTestId('form-unsaved-notice').count(), 0, '保存したのに「まだ保存していない変更」と出ている');
    for (const name of ['お問い合わせ 2', 'お問い合わせ 3']) {
      await page.getByTestId('form-name').fill(name);
      await saveForm();
      assert.equal(contact('name'), name);
    }
    await open('/admin/forms/contact');
    assert.equal(await page.getByTestId('field-group-field-label').first().inputValue(), 'お名前（1回目）');
  });

  await step('共有の入力項目を切り離したあと、続けて設定を保存できる', async () => {
    const shared = contact('field_group_id');
    sql(`$db->exec("insert into field_group_locations (field_group_id, kind, value) values ('${shared}', 'form', 'another')");`);
    await open('/admin/forms/contact');
    // 切り離しの前から打ちかけていた分も残り、次の保存で入る。
    await page.getByTestId('form-name').fill('切り離しのあと');
    const detach = () => page.getByTestId('form-fields-detach').click();
    await send(/\/fields\/detach$/, detach);
    await send(/\/fields\/detach$/, () => page.getByTestId('operation-confirmation').getByRole('button', { name: '複製する' }).click());
    const own = contact('field_group_id');
    assert.notEqual(own, shared, '切り離されていない');
    assert.equal(await page.getByTestId('form-name').inputValue(), '切り離しのあと', '打ちかけが消えた');
    await saveForm();
    assert.equal(contact('name'), '切り離しのあと');
    assert.equal(contact('field_group_id'), own, '切り離しが巻き戻った');
  });

  await step('ほかの人が先に保存していたら断る', async () => {
    await open('/admin/forms/contact');
    sql(`$db->exec("update forms set name = 'ほかの人', lock_version = lock_version + 1 where key = 'contact'");`);
    await page.getByTestId('form-name').fill('上書き');
    await assert.rejects(saveForm(), /409/);
    assert.equal(contact('name'), 'ほかの人');
  });

  // 自分の操作とほかの人の保存が重なって版が 2 つ進んだとき。手元の版を合わせてしまうと、次の保存で黙って上書きする。
  const cutIn = () => sql(`$db->exec("update forms set name = '割り込み', lock_version = lock_version + 1 where key = 'contact'");`);
  const refused = async () => {
    assert.equal(contact('name'), '割り込み');
    await page.getByTestId('form-name').fill('上書き');
    await assert.rejects(saveForm(), /409/);
    assert.equal(contact('name'), '割り込み');
  };
  await step('設定の保存の直後にほかの人の保存が割り込んだら、次の保存を断る', async () => {
    await open('/admin/forms/contact');
    let cut = false;
    await page.route((u) => u.pathname === '/admin/forms/contact', async (route) => {
      if (route.request().method() === 'GET' || cut) return route.continue();
      cut = true;
      const response = await route.fetch({ maxRedirects: 0 });
      cutIn();
      return route.fulfill({ response });
    });
    await page.getByTestId('form-name').fill('割り込まれる保存');
    await page.getByTestId('field-group-field-label').first().fill('お名前（割り込み）');
    await send(/^\/admin\/field-groups\//, () => page.getByTestId('form-save').click());
    const dialog = page.getByTestId('operation-confirmation');
    if (await dialog.isVisible()) await send(/^\/admin\/field-groups\//, () => dialog.getByRole('button', { name: 'この内容で保存する' }).click());
    await page.unrouteAll();
    assert(cut, '割り込めていない');
    await refused();
  });

  await step('切り離しの確認中にほかの人の保存が割り込んだら、次の保存を断る', async () => {
    const shared = contact('field_group_id');
    sql(`$db->exec("insert into field_group_locations (field_group_id, kind, value) values ('${shared}', 'form', 'another2')");`);
    await open('/admin/forms/contact');
    await send(/\/fields\/detach$/, () => page.getByTestId('form-fields-detach').click());
    cutIn();
    // 切り離しそのものが断られても通っても、このあとの設定の保存は断る。
    await send(/\/fields\/detach$/, () => page.getByTestId('operation-confirmation').getByRole('button', { name: '複製する' }).click()).catch(() => {});
    await refused();
  });

  for (const [type, label] of [['news', 'ニュース'], ['works', '実績']]) {
    await step(`${label}を続けて直して保存できる`, async () => {
      await open(`/admin/${type}/create`);
      await page.locator('#title').fill(`${label} 0`);
      await page.locator('#slug').fill('resave');
      await page.locator('.ProseMirror').first().click();
      await page.keyboard.type('本文です。');
      if (type === 'works') { await page.locator('#category').click(); await page.getByRole('option').first().click(); }
      const save = () => page.locator('form button[type=submit]').first().click();
      await send(new RegExp(`^/admin/${type}$`), save);
      const id = sql(`echo $db->query("select id from ${type} where slug = 'resave'")->fetchColumn();`);
      for (const n of [1, 2]) {
        // 保存すると一覧へ戻る。読み込み直さず、一覧から開き直す。
        await page.locator(`a[href$="/admin/${type}/${id}/edit"]`).first().click();
        await page.locator('#title').fill(`${label} ${n}`);
        await send(new RegExp(`^/admin/${type}/${id}$`), save);
        assert.equal(sql(`echo $db->query("select title from ${type} where id = ${id}")->fetchColumn();`), `${label} ${n}`);
      }
    });
  }

  await step('ページの設定とブロック編集を続けて保存・公開できる', async () => {
    await open('/admin/pages/create');
    await page.getByTestId('page-title-input').fill('続けて保存');
    await page.getByTestId('page-slug-input').fill('resave');
    await page.getByRole('button', { name: '作成する' }).click();
    await page.waitForURL(/\/admin\/pages\/\d+\/editor$/);
    const id = page.url().match(/pages\/(\d+)/)[1];
    await send(/\/document$/, () => page.getByTestId('canvas-empty-start').click());
    for (const n of [1, 2]) {
      await send(/\/document$/, () => page.locator('#prop-text').fill(`見出し ${n}`));
      await page.waitForTimeout(500);
      const publish = page.getByTestId('editor-publish-button');
      if (await publish.isVisible()) await send(/\/publish$/, () => publish.click());
    }
    await open(`/admin/pages/${id}/edit`);
    for (const n of [1, 2]) {
      await page.getByTestId('page-title-input').fill(`続けて保存 ${n}`);
      await send(new RegExp(`^/admin/pages/${id}$`), () => page.locator('form button[type=submit]').first().click());
      assert.equal(sql(`echo $db->query("select title from pages where id = ${id}")->fetchColumn();`), `続けて保存 ${n}`);
    }
  });
} finally {
  if (root) await stopNativeSite(root).catch(() => {});
  await browser.close();
  await rm(home, { recursive: true, force: true });
}
if (failures.length) { console.log(`失敗 ${failures.length} 件`); process.exitCode = 1; }
