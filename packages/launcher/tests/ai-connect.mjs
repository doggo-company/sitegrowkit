// 「AI をつなぐ」と「ターミナルで開く」を、偽の鍵とモックの相手（OpenAI の認可・API、Anthropic、Google）で通す。
// 本物の鍵・トークン・通信は使わない。キーチェーンにも触らない（SGK_TEST_KEYCHAIN=1 のときだけ、試験用の項目名で往復を見る）。
// 実行: node packages/launcher/tests/ai-connect.mjs [スクショの保存先]
import assert from 'node:assert/strict';
import { createServer } from 'node:http';
import { generateKeyPairSync, createSign, randomUUID } from 'node:crypto';
import { mkdtemp, mkdir, writeFile, readdir, readFile, stat, chmod, realpath } from 'node:fs/promises';
import { execFile } from 'node:child_process';
import { tmpdir } from 'node:os';
import { join, resolve, dirname } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { createRequire } from 'node:module';

const here = dirname(fileURLToPath(import.meta.url));
const desktop = resolve(here, '../desktop');
const require = createRequire(new URL('../../../template/package.json', import.meta.url));
const { chromium } = require('@playwright/test');
const { startDesktop } = await import(pathToFileURL(join(desktop, 'server.mjs')));
const { memoryStore, fileStore, keychainStore } = await import(pathToFileURL(join(desktop, 'ai/store.mjs')));
const { verifyJwt, chatgptConnection } = await import(pathToFileURL(join(desktop, 'ai/chatgpt.mjs')));
const shots = resolve(process.argv[2] || await mkdtemp(join(tmpdir(), 'sgk-ai-shots-')));
await mkdir(shots, { recursive: true });
console.log('screenshots=' + shots);

// 偽の鍵（形だけ本物に似せる。どこにも送られない）
const FAKE = { openai: 'sk-test-FAKEopenai-0000000000wxyz', anthropic: 'sk-ant-test-FAKEclaude-00000abcd', google: 'AIzaFAKEgemini000000000000000qrst' };
const BAD = 'sk-test-REJECTED-111111111111bad1';

// ---- モックの相手 ----
const { privateKey, publicKey } = generateKeyPairSync('rsa', { modulusLength: 2048 });
const jwk = { ...publicKey.export({ format: 'jwk' }), kid: 'k1', alg: 'RS256', use: 'sig' };
const sign = (payload) => {
  const head = Buffer.from(JSON.stringify({ alg: 'RS256', kid: 'k1', typ: 'JWT' })).toString('base64url');
  const body = Buffer.from(JSON.stringify(payload)).toString('base64url');
  const s = createSign('RSA-SHA256'); s.update(`${head}.${body}`);
  return `${head}.${body}.${s.sign(privateKey).toString('base64url')}`;
};
const mock = { log: [], authorize: [], responses: [], revoked: [], refreshCount: 0, nextAuth: 'ok', nextResponse: 'ok', plan: true, nonces: new Map() };
let base;
const readBody = async (req) => { let b = ''; for await (const c of req) b += c; return b; };
const send = (res, status, data, type = 'application/json') => { res.writeHead(status, { 'Content-Type': type }); res.end(type === 'application/json' ? JSON.stringify(data) : data); };
const issuer = () => `${base}/auth`;
const mockServer = createServer(async (req, res) => {
  const url = new URL(req.url, base); const body = await readBody(req); const auth = req.headers.authorization ?? '';
  mock.log.push({ path: url.pathname, auth, xkey: req.headers['x-api-key'] ?? req.headers['x-goog-api-key'] ?? null, body, query: url.search });
  const p = url.pathname;
  if (p === '/auth/.well-known/openid-configuration') return send(res, 200, { issuer: issuer(), jwks_uri: `${base}/auth/jwks`, revocation_endpoint: `${base}/auth/revoke` });
  if (p === '/auth/jwks') return send(res, 200, { keys: [jwk] });
  if (p === '/auth/api/accounts/authorize') {
    const q = url.searchParams; mock.authorize.push(Object.fromEntries(q));
    const code = `code-${randomUUID()}`; mock.nonces.set(code, q.get('nonce'));
    const back = new URL(q.get('redirect_uri'));
    if (mock.nextAuth === 'deny') { back.searchParams.set('error', 'access_denied'); back.searchParams.set('state', q.get('state')); }
    else { back.searchParams.set('code', code); back.searchParams.set('state', q.get('state')); if (q.get('client_id') === 'dynamic_agent_client') back.searchParams.set('client_id', 'oaiapp_test123'); }
    res.writeHead(302, { Location: back.href }); return res.end();
  }
  if (p === '/auth/api/accounts/oauth/token') {
    const f = new URLSearchParams(body);
    const scope = mock.plan ? 'chatgpt.tokens.use.direct email offline_access openid profile resource.invoke' : 'email offline_access openid profile';
    if (f.get('grant_type') === 'refresh_token') {
      mock.refreshCount++;
      if (f.get('refresh_token') === 'rt-dead') return send(res, 400, { error: 'invalid_grant' });
      return send(res, 200, { access_token: `at-${mock.refreshCount}-r`, refresh_token: `rt-${mock.refreshCount}-r`, expires_in: 3600, scope, token_type: 'Bearer' });
    }
    const nonce = mock.nonces.get(f.get('code'));
    if (!nonce || f.get('client_id') !== 'oaiapp_test123' || !f.get('code_verifier')) return send(res, 400, { error: 'invalid_grant' });
    const now = Math.floor(Date.now() / 1000);
    return send(res, 200, { access_token: 'at-siwc-FAKE', refresh_token: 'rt-siwc-FAKE', expires_in: 3600, scope, token_type: 'Bearer',
      id_token: sign({ iss: issuer(), aud: 'oaiapp_test123', sub: 'user-sub-1', email: 'owner@example.com', nonce, iat: now, exp: now + 3600 }) });
  }
  if (p === '/auth/revoke') { mock.revoked.push(Object.fromEntries(new URLSearchParams(body))); res.writeHead(200); return res.end(); }
  // OpenAI API（SIWC のトークンと API キーで一覧の形が違う）
  if (p === '/openai/v1/models') {
    if (auth.startsWith('Bearer at-')) return send(res, 200, { models: [{ slug: 'gpt-6.2-sol', display_name: 'GPT-6.2 Sol', visibility: 'list' }, { slug: 'gpt-6-luna', display_name: 'GPT-6 Luna', visibility: 'list' }, { slug: 'hidden', visibility: 'hide' }] });
    if (auth === `Bearer ${FAKE.openai}`) return send(res, 200, { object: 'list', data: [{ id: 'gpt-6.2-astra' }, { id: 'gpt-6-luna' }] });
    return send(res, 401, { error: { message: `Incorrect API key provided: ${auth.slice(7, 20)}…` } });
  }
  if (p === '/openai/v1/responses') {
    const j = JSON.parse(body); mock.responses.push({ auth, body: j });
    if (auth.startsWith('Bearer at-')) {
      res.writeHead(200, { 'Content-Type': 'text/event-stream' });
      const ev = (o) => res.write(`event: ${o.type}\ndata: ${JSON.stringify(o)}\n\n`);
      if (mock.nextResponse === 'limit') { ev({ type: 'response.created' }); ev({ type: 'response.failed', response: { error: { code: 'subscription_sharing_usage_limit_exceeded' } } }); return res.end(); }
      ev({ type: 'response.created' }); ev({ type: 'response.output_text.delta', delta: '見出しの案\n1. 小型犬の' }); ev({ type: 'response.output_text.delta', delta: '預かり料金（ChatGPT）' }); ev({ type: 'response.completed', response: {} });
      return res.end();
    }
    if (auth === `Bearer ${FAKE.openai}`) return send(res, 200, { output: [{ type: 'message', content: [{ type: 'output_text', text: '見出しの案\n1. （OpenAI キー）' }] }] });
    return send(res, 401, {});
  }
  if (p === '/anthropic/v1/models') {
    if (req.headers['x-api-key'] !== FAKE.anthropic || req.headers['anthropic-version'] !== '2026-10-21') return send(res, 401, { error: { message: 'invalid x-api-key' } });
    return send(res, 200, { data: [{ id: 'claude-opus-5-5', display_name: 'Claude Opus 5.5' }, { id: 'claude-haiku-5-5', display_name: 'Claude Haiku 5.5' }] });
  }
  if (p === '/anthropic/v1/messages') { mock.responses.push({ auth: 'anthropic', body: JSON.parse(body) }); return send(res, 200, { stop_reason: 'end_turn', content: [{ type: 'text', text: '見出しの案\n1. （Claude キー）' }] }); }
  if (p === '/google/v1beta/models') {
    if (req.headers['x-goog-api-key'] !== FAKE.google || url.searchParams.has('key')) return send(res, 400, { error: { message: `API key not valid ${req.headers['x-goog-api-key']}` } });
    return send(res, 200, { models: [{ name: 'models/gemini-4-carbon', displayName: 'Gemini 4 Carbon', supportedGenerationMethods: ['generateContent'] }, { name: 'models/gemini-3.5-flash-lite', displayName: 'Gemini 3.5 Flash-Lite', supportedGenerationMethods: ['generateContent'] }] });
  }
  if (p === '/google/v1beta/models/gemini-3.5-flash-lite:generateContent') { mock.responses.push({ auth: 'google', body: JSON.parse(body) }); return send(res, 200, { candidates: [{ content: { parts: [{ text: '見出しの案\n1. （Gemini キー）' }] } }] }); }
  send(res, 404, {});
});
await new Promise((r) => mockServer.listen(0, '127.0.0.1', r));
base = `http://127.0.0.1:${mockServer.address().port}`;
const endpoints = { openai: `${base}/openai`, anthropic: `${base}/anthropic`, google: `${base}/google` };
const siwc = { issuer: `${base}/auth`, api: `${base}/openai`, preferredPort: 0 };
let passed = 0; const ok = (name) => { passed++; console.log('PASS ' + name); };

// ---- 1. 置き場所 ----
{
  const dir = await mkdtemp(join(tmpdir(), 'sgk-ai-file-'));
  const fs = fileStore(join(dir, 'ai'));
  await fs.set('claude-api', { key: FAKE.anthropic });
  assert.deepEqual(await fs.get('claude-api'), { key: FAKE.anthropic });
  assert.equal((await stat(join(dir, 'ai/claude-api.json'))).mode & 0o777, 0o600);
  assert.equal(await fs.get('openai-api'), null);
  await fs.delete('claude-api'); assert.equal(await fs.get('claude-api'), null);
  await assert.rejects(() => fs.set('../evil', {}), /invalid_account/);
  ok('file store: round trip, 0600, delete, account name guard');
  if (process.platform === 'darwin' && process.env.SGK_TEST_KEYCHAIN === '1') {
    const kc = keychainStore({ service: 'SiteGrowKit AI Test' });
    const secret = { key: 'sk-test-KEYCHAIN-PROBE-"quote\'s $(x) 9999' };
    const seen = [];
    const watcher = setInterval(() => execFile('/bin/ps', ['-axo', 'args'], (e, out) => { if (out) seen.push(out); }), 2);
    await kc.set('probe', secret); clearInterval(watcher);
    assert.deepEqual(await kc.get('probe'), secret);
    assert(!seen.some((o) => o.includes('KEYCHAIN-PROBE')), 'secret must not appear in ps');
    // 本物に近い大きさの ChatGPT の記録（ID・アクセス・更新トークンで数 KB）。`security -i` の1行の上限を越える。
    const jwtish = (n) => Buffer.from(randomUUID().repeat(n)).toString('base64url');
    const big = { email: 'owner@example.com', client_id: 'oaiapp_x', id_token: jwtish(60), access_token: jwtish(80), refresh_token: jwtish(30), scopes: ['chatgpt.tokens.use.direct'] };
    assert(JSON.stringify(big).length > 8000);
    await kc.set('probe', big); assert.deepEqual(await kc.get('probe'), big);
    const { keychainHas } = await import(pathToFileURL(join(desktop, 'ai/store.mjs')));
    assert.equal(await keychainHas('SiteGrowKit AI Test', 'probe-part-0'), true);
    await kc.set('probe', secret); assert.deepEqual(await kc.get('probe'), secret);
    assert.equal(await keychainHas('SiteGrowKit AI Test', 'probe-part-0'), false, 'old chunks removed when value shrinks');
    await kc.set('probe', big);
    await kc.delete('probe'); assert.equal(await kc.get('probe'), null);
    assert.equal(await keychainHas('SiteGrowKit AI Test', 'probe-part-0'), false, 'chunks removed on delete');
    ok(`keychain store: round trip with quotes and an ${JSON.stringify(big).length}-char record split into parts, not in ps (${seen.length} ps samples), delete`);
  }
}

// ---- 2. ID トークンの確かめ ----
{
  const now = Math.floor(Date.now() / 1000);
  const good = { iss: 'https://i', aud: 'c', sub: 's', nonce: 'n', exp: now + 60 };
  const jwks = { keys: [jwk] };
  assert.equal(verifyJwt(sign(good), jwks, { issuer: 'https://i', audience: 'c', nonce: 'n' }).sub, 's');
  for (const [label, claims] of [['nonce', { ...good, nonce: 'x' }], ['aud', { ...good, aud: 'other' }], ['iss', { ...good, iss: 'https://evil' }], ['exp', { ...good, exp: now - 3600 }]]) {
    assert.throws(() => verifyJwt(sign(claims), jwks, { issuer: 'https://i', audience: 'c', nonce: 'n' }), /id_token_invalid/, label);
  }
  const t = sign(good).split('.'); t[1] = Buffer.from(JSON.stringify({ ...good, sub: 'attacker' })).toString('base64url');
  assert.throws(() => verifyJwt(t.join('.'), jwks, { issuer: 'https://i', audience: 'c', nonce: 'n' }), /id_token_invalid/);
  ok('ID token: signature, nonce, aud, iss, exp all enforced');
}

// ---- 3. 更新トークン: 入れ替え・2本同時に使わない・死んだら再サインイン ----
{
  const store = memoryStore();
  const c = chatgptConnection({ store, config: siwc });
  await store.set('chatgpt', { client_id: 'oaiapp_test123', subject: 's', access_token: 'at-old', refresh_token: 'rt-old', expires_at: Date.now() - 1, scopes: ['chatgpt.tokens.use.direct'], model: 'gpt-6-luna' });
  const before = mock.refreshCount;
  await Promise.all([c.generate('a'), c.generate('b')]);
  assert.equal(mock.refreshCount - before, 1, 'one refresh for concurrent requests');
  const saved = await store.get('chatgpt'); assert.match(saved.refresh_token, /-r$/); assert.match(saved.access_token, /-r$/);
  await store.set('chatgpt', { ...saved, refresh_token: 'rt-dead', expires_at: 0 });
  await assert.rejects(() => c.generate('c'), /reauth/);
  const dead = await store.get('chatgpt'); assert.equal(dead.access_token, undefined); assert.equal(dead.client_id, 'oaiapp_test123'); assert.equal(dead.needs_reauth, true);
  ok('refresh: rotates together, serialized, invalid_grant clears tokens but keeps client_id');
}

// ---- 3b. 受け口は Host が 127.0.0.1:<ポート> のときだけ受ける ----
{
  const c = chatgptConnection({ store: memoryStore(), config: siwc });
  const { url } = await c.start();
  const redirect = new URL(new URL(url).searchParams.get('redirect_uri'));
  const state = new URL(url).searchParams.get('state');
  const { request } = await import('node:http');
  const status = await new Promise((done, fail) => { const r = request({ host: '127.0.0.1', port: redirect.port, path: `/auth/callback?code=x&state=${state}`, headers: { Host: 'evil.example' } }, (res) => { res.resume(); done(res.statusCode); }); r.on('error', fail); r.end(); });
  assert.equal(status, 404); assert(c._pending(), 'attempt not consumed by a wrong-Host request');
  c.close();
  ok('ChatGPT callback rejects a wrong Host header without consuming the attempt');
}

// ---- 4. 画面を通した流れ ----
const home = await realpath(await mkdtemp(join(tmpdir(), 'sgk-ai-home-')));
const project = join(home, 'SiteGrowKit Projects', 'わんわん保育園');
await mkdir(join(project, '.agentcms'), { recursive: true });
for (const f of ['artisan', 'docker-compose.yml', '.agentcms/architecture.md']) await writeFile(join(project, f), '');
const cliDir = join(home, 'bin'); await mkdir(cliDir); await writeFile(join(cliDir, 'claude'), '#!/bin/sh\n'); await chmod(join(cliDir, 'claude'), 0o755);
const store = memoryStore();
const terminalCalls = [];
const app = await startDesktop({
  appDir: resolve(here, '../../cli'), home, pickFolder: async () => ({ canceled: true }), openExternal: async () => ({ opened: true }),
  checkEnvironment: async () => ({ ready: true, checks: [] }),
  ai: { store, endpoints, siwc }, openTerminal: async (dir) => { terminalCalls.push(dir); return { opened: true }; }, cliDirs: [cliDir],
});
const browser = await chromium.launch();
const consoleLines = [];
try {
  const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
  const page = await ctx.newPage(); const errors = [];
  page.on('pageerror', (e) => errors.push(e.message)); page.on('console', (m) => consoleLines.push(m.text()));
  // 認証の外からは触れない
  assert.equal((await fetch(app.origin + '/api/ai/state', { method: 'POST' })).status, 403);
  assert.equal((await fetch(app.origin + '/ai.js')).status, 403);
  await page.goto(app.url); await page.locator('#welcome-skip').click();
  await page.locator('#workspace').waitFor({ state: 'visible' });
  const cookie = (await ctx.cookies()).map((c) => `${c.name}=${c.value}`).join('; ');
  for (const headers of [{ Cookie: cookie, Origin: 'https://evil.example', 'Content-Type': 'application/json', 'x-sitegrowkit-desktop': '1' }, { Cookie: cookie, Origin: app.origin, 'Content-Type': 'application/json' }]) {
    assert.equal((await fetch(app.origin + '/api/ai/key', { method: 'POST', headers, body: JSON.stringify({ provider: 'openai', key: FAKE.openai }) })).status, 403);
  }
  assert.equal(await store.get('openai-api'), null);
  // Mac のキーチェーン以外では、暗号化しないファイルに置くことを冒頭で言う
  assert.equal(await page.locator('#ai-storage-note').isHidden(), true);
  ok('AI API is behind the same token cookie + Origin + header guard');

  const api = (action, data = {}) => page.evaluate(async ({ action, data }) => { const r = await fetch('/api/' + action, { method: 'POST', headers: { 'Content-Type': 'application/json', 'x-sitegrowkit-desktop': '1' }, body: JSON.stringify(data) }); return { status: r.status, data: await r.json() }; }, { action, data });

  await page.locator('#ai-open').click(); await page.locator('#ai-dialog').waitFor({ state: 'visible' });
  await page.locator('[data-provider-body=openai] input').waitFor();
  assert.equal(await page.locator('#ai-storage-note').isVisible(), true, 'non-keychain store says the file is not encrypted');
  await page.screenshot({ path: join(shots, 'ai-01-empty-1280.png'), fullPage: true });

  // 違うキー: 相手のエラー本文（キーの一部を含む）を出さない
  await page.locator('[data-provider-body=openai] input').fill(BAD);
  await page.locator('[data-provider-body=openai] button').click();
  await page.getByText('キーが受け付けられませんでした', { exact: false }).waitFor();
  assert(!(await page.content()).includes(BAD.slice(7, 20)));
  assert.equal(await store.get('openai-api'), null);
  assert.equal((await api('ai/key', { provider: 'openai', key: 'short' })).status, 400);
  ok('rejected key: plain message, provider error body not relayed, nothing stored');

  for (const id of ['openai', 'anthropic', 'google']) {
    await page.locator(`[data-provider-body=${id}] input`).fill(FAKE[id]);
    await page.locator(`[data-provider-body=${id}] button`).click();
    await page.locator(`[data-provider-body=${id}] .ai-status`).waitFor();
    assert.match(await page.locator(`[data-provider-body=${id}] .ai-status`).textContent(), new RegExp(FAKE[id].slice(-4)));
  }
  const s1 = await api('ai/state');
  assert.deepEqual(s1.data.providers.map((p) => p.model), ['gpt-6-luna', 'Claude Haiku 5.5', 'Gemini 3.5 Flash-Lite']);
  const state1 = JSON.stringify(s1.data);
  for (const key of Object.values(FAKE)) { assert(!state1.includes(key)); assert(!(await page.content()).includes(key)); }
  assert.equal(mock.log.filter((l) => l.path.startsWith('/google')).some((l) => l.query.includes('key=')), false, 'Gemini key never in URL');
  await page.screenshot({ path: join(shots, 'ai-02-keys-connected-1280.png'), fullPage: true });
  ok('3 providers: verify by model list, cheap model picked, only last4 returned, key never in page/state/URL');

  // ChatGPT: 断られた場合
  mock.nextAuth = 'deny';
  const [deny] = await Promise.all([page.waitForEvent('popup'), page.locator('#ai-chatgpt-body .chatgpt-button').click()]);
  await deny.waitForLoadState(); await deny.getByText('つなぎませんでした').waitFor(); await deny.close();
  await page.locator('#ai-notice', { hasText: 'つなぎませんでした' }).waitFor();
  assert.equal(await store.get('chatgpt'), null);
  ok('ChatGPT consent declined: access_denied stops, no code exchange, nothing stored');

  // ChatGPT: つながる
  mock.nextAuth = 'ok';
  const [popup] = await Promise.all([page.waitForEvent('popup'), page.locator('#ai-chatgpt-body .chatgpt-button').click()]);
  await popup.waitForLoadState(); await popup.getByText('つながりました').waitFor();
  await popup.screenshot({ path: join(shots, 'ai-03-chatgpt-callback.png') }); await popup.close();
  const first = mock.authorize.at(-1);
  assert.equal(first.client_id, 'dynamic_agent_client'); assert.equal(first.agent_name_hint, 'SiteGrowKit');
  assert.match(first.ext_agent_host_id, /^urn:uuid:[0-9a-f-]{36}$/); assert.equal(first.code_challenge_method, 'S256');
  assert.equal(first.scope, 'openid profile email offline_access resource.invoke chatgpt.tokens.use.direct'); assert.equal(first.resource, 'https://api.openai.com/v1');
  assert.match(first.redirect_uri, /^http:\/\/127\.0\.0\.1:\d+\/auth\/callback$/);
  await page.locator('#chatgpt-welcome').waitFor({ state: 'visible' });
  await page.screenshot({ path: join(shots, 'ai-04-chatgpt-welcome-1280.png') });
  await page.locator('#chatgpt-welcome-ok').click();
  const reg = await store.get('chatgpt'); assert.equal(reg.client_id, 'oaiapp_test123'); assert.equal(reg.subject, 'user-sub-1');
  const s2 = JSON.stringify((await api('ai/state')).data);
  for (const t of ['at-siwc-FAKE', 'rt-siwc-FAKE', reg.id_token]) assert(!s2.includes(t) && !(await page.content()).includes(t));
  ok('ChatGPT sign-in: dynamic registration params per docs, issued client_id saved, tokens never reach the page');

  // 使い道: ChatGPT のプランで案を出す
  await page.locator('#ai-use-provider').selectOption('chatgpt');
  assert(await page.locator('#ai-use-plan').isVisible());
  await page.locator('#ai-use-text').fill('小型犬の預かりの料金ページ。1泊からで、夜も見守ります。');
  await page.locator('#ai-use-form button[type=submit]').click();
  await page.locator('#ai-result').waitFor({ state: 'visible' });
  assert.match(await page.locator('#ai-result-text').textContent(), /預かり料金（ChatGPT）/);
  const sent = mock.responses.at(-1).body;
  assert.equal(sent.store, false); assert.equal(sent.stream, true); assert.equal(sent.model, 'gpt-6-luna'); assert.equal(typeof sent.instructions, 'string');
  for (const banned of ['temperature', 'max_output_tokens', 'previous_response_id', 'metadata', 'user']) assert(!(banned in sent), banned);
  assert(!sent.input.some((m) => m.role === 'system'));
  await page.screenshot({ path: join(shots, 'ai-05-suggest-chatgpt-1280.png'), fullPage: true });
  ok('suggest with ChatGPT plan: store:false, stream:true, instructions (no system item), no unsupported fields, reads to response.completed');

  mock.nextResponse = 'limit';
  await page.locator('#ai-use-form button[type=submit]').click();
  await page.locator('#ai-use-status', { hasText: '使用量の上限' }).waitFor();
  mock.nextResponse = 'ok';
  ok('usage limit: subscription_sharing_usage_limit_exceeded -> guide to 使用量を管理');

  for (const [id, mark] of [['openai', 'OpenAI キー'], ['anthropic', 'Claude キー'], ['google', 'Gemini キー']]) {
    await page.locator('#ai-use-provider').selectOption(id);
    await page.locator('#ai-use-form button[type=submit]').click();
    await page.locator('#ai-result-text', { hasText: mark }).waitFor();
  }
  const claudeBody = mock.responses.find((r) => r.auth === 'anthropic').body;
  assert.equal(claudeBody.model, 'claude-haiku-5-5'); assert(!('temperature' in claudeBody)); assert.equal(claudeBody.output_config?.effort, 'low');
  ok('suggest with each API key provider');

  // 再読込しても、最初の案内は出し直さない
  await page.reload(); await page.locator('#ai-open').click(); await page.locator('#ai-chatgpt-body .ai-status').waitFor();
  await page.waitForTimeout(300); assert.equal(await page.locator('#chatgpt-welcome').isVisible(), false);
  ok('first-sign-in confirmation shown once (flag kept on the launcher side)');

  // 切る: 取り消してから消す。client の対応とホスト ID は残す
  await page.locator('#ai-chatgpt-body button.quiet').click();
  await page.locator('#ai-notice', { hasText: '切りました' }).waitFor();
  assert.equal(await page.locator('#ai-notice').textContent(), '切りました', 'no ChatGPT-side instruction when revocation succeeded');
  assert.deepEqual(mock.revoked.at(-1), { token: 'rt-siwc-FAKE', token_type_hint: 'refresh_token', client_id: 'oaiapp_test123' });
  const after = await store.get('chatgpt'); assert.equal(after.access_token, undefined); assert.equal(after.refresh_token, undefined); assert.equal(after.client_id, 'oaiapp_test123');
  const hostBefore = first.ext_agent_host_id;
  const [again] = await Promise.all([page.waitForEvent('popup'), page.locator('#ai-chatgpt-body .chatgpt-button').click()]);
  await again.getByText('つながりました').waitFor(); await again.close();
  const second = mock.authorize.at(-1);
  assert.equal(second.client_id, 'oaiapp_test123'); assert.equal(second.agent_name_hint, undefined); assert.equal(second.ext_agent_host_id, hostBefore);
  ok('sign-out revokes refresh token, keeps client_id + host id; re-sign-in reuses issued client_id without agent_name_hint');

  await page.locator('[data-provider-body=anthropic] button.quiet').click();
  await page.locator('[data-provider-body=anthropic] input').waitFor();
  assert.equal(await page.locator('#ai-notice a').getAttribute('href'), 'https://platform.claude.com/settings/keys');
  assert.equal(await store.get('claude-api'), null);
  ok('disconnect API key removes it from the store');

  for (const width of [390, 1280]) {
    await page.setViewportSize({ width, height: 900 }); await page.waitForTimeout(300);
    await page.evaluate(await readFile(require.resolve('axe-core/axe.min.js'), 'utf8'));
    const v = await page.evaluate(async () => (await axe.run(document.getElementById('ai-dialog'), { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21aa'] } })).violations.map((x) => ({ id: x.id, nodes: x.nodes.map((n) => n.target) })));
    assert.deepEqual(v, []);
    assert(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
    await page.screenshot({ path: join(shots, `ai-06-dialog-${width}.png`), fullPage: true });
  }
  await page.locator('#ai-close').click();
  ok('AI dialog: axe wcag2aa 0 violations, no horizontal scroll at 390/1280');

  // ターミナルで開く
  const id = (await page.evaluate(async () => (await fetch('/api/state')).json())).projects[0].id;
  await page.setViewportSize({ width: 1280, height: 900 });
  await page.locator(`[data-id="${id}"] [data-action=terminal]`).click();
  await page.locator('#terminal-clis li').first().waitFor();
  const clis = await page.locator('#terminal-clis').textContent();
  assert.match(clis, /Claude Code — このパソコンで見つかりました/); assert.match(clis, /Codex — 見つかりませんでした/);
  assert.equal(await page.locator('#terminal-clis a').first().getAttribute('href'), 'https://code.claude.com/docs/en/setup');
  await page.screenshot({ path: join(shots, 'ai-07-terminal-1280.png'), fullPage: true });
  await page.locator('#terminal-open').click(); await page.locator('#terminal-notice', { hasText: 'ターミナルを開きました' }).waitFor();
  assert.deepEqual(terminalCalls, [project]);
  assert.equal((await api('terminal', { id: '../../etc' })).status, 404);
  assert.equal((await api('terminal', { id, command: 'claude' })).status, 200);
  assert.deepEqual(terminalCalls, [project, project], 'only the site folder is passed, never a command');
  await page.setViewportSize({ width: 390, height: 900 }); await page.waitForTimeout(200);
  await page.screenshot({ path: join(shots, 'ai-08-terminal-390.png'), fullPage: true });
  ok('terminal: opens the validated site folder only, unknown id 404, CLI found/not found with official install links');

  // 漏れの確かめ: 偽の鍵・トークンがホームのファイル・ブラウザのログに出ていない
  const files = [];
  const walk = async (d) => { for (const e of await readdir(d, { withFileTypes: true })) { const f = join(d, e.name); if (e.isDirectory()) await walk(f); else files.push(f); } };
  await walk(home);
  const secrets = [...Object.values(FAKE), 'at-siwc-FAKE', 'rt-siwc-FAKE'];
  for (const f of files) { const text = await readFile(f, 'utf8').catch(() => ''); for (const s of secrets) assert(!text.includes(s), `${s} leaked into ${f}`); }
  for (const line of consoleLines) for (const s of secrets) assert(!line.includes(s));
  assert.deepEqual(errors, []);
  ok(`no secret in ${files.length} files under home, browser console clean, no page errors`);
} finally { await browser.close(); await app.close(); mockServer.close(); }
console.log(`ALL ${passed} PASS`);
