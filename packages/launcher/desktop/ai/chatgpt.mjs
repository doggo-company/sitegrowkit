// Sign in with ChatGPT（オープンソース・手元で動くアプリ向けの口）。
// 手順は OpenAI の公式文書どおり（developers.openai.com/siwc/token-sharing-open-source/*）。
//
// - 初回は client_id=dynamic_agent_client で登録し、戻ってきた client_id を保存して次からはそれを使う
// - ext_agent_host_id は初回の前に urn:uuid: で作って保存する（メールなど本人が分かる値は使わない）
// - 受け口は 127.0.0.1 の /auth/callback。localhost は使わない。変えてよいのはポートだけ
// - state・nonce・PKCE(S256) は毎回作り直す。ID トークンは署名・iss・aud・exp・nonce を確かめる
// - プランを使ってよいかは、トークン応答の scope に chatgpt.tokens.use.direct があるかで決める
// - トークンはランチャーの置き場所（store）だけに置く。画面・ログ・URL には出さない
import { createServer } from 'node:http';
import { createHash, createPublicKey, randomBytes, randomUUID, verify as verifySignature } from 'node:crypto';
import { SUGGEST_INSTRUCTIONS } from './providers.mjs';

export const SIWC_DEFAULTS = Object.freeze({
  issuer: 'https://auth.openai.com',
  api: 'https://api.openai.com',
  resource: 'https://api.openai.com/v1',
  callbackPath: '/auth/callback',
  preferredPort: 1455,
  agentName: 'SiteGrowKit',
});
const SCOPE = 'openid profile email offline_access resource.invoke chatgpt.tokens.use.direct';
const PLAN_SCOPE = 'chatgpt.tokens.use.direct';
const REG = 'chatgpt';
const HOST = 'chatgpt-host';
const REFRESH_DEAD = new Set(['invalid_grant', 'invalid_refresh_token', 'token_expired', 'refresh_token_expired', 'refresh_token_invalidated', 'refresh_token_reused']);
const b64url = (buf) => Buffer.from(buf).toString('base64url');

export class ChatGPTError extends Error { constructor(code) { super(code); this.code = code; } }

/** 受け口が返す画面。CSP の厳しい既定のまま、文字だけを出す。 */
const callbackPage = (title, text) => `<!doctype html><html lang="ja"><head><meta charset="utf-8"><title>SiteGrowKit</title></head><body><h1>${title}</h1><p>${text}</p></body></html>`;

export function verifyJwt(token, jwks, { issuer, audience, nonce, now = Date.now() / 1000, skew = 120 }) {
  const parts = String(token).split('.');
  if (parts.length !== 3) throw new ChatGPTError('id_token_invalid');
  let header, payload;
  try { header = JSON.parse(Buffer.from(parts[0], 'base64url')); payload = JSON.parse(Buffer.from(parts[1], 'base64url')); }
  catch { throw new ChatGPTError('id_token_invalid'); }
  const jwk = (jwks?.keys ?? []).find((k) => k.kid === header.kid) ?? ((jwks?.keys ?? []).length === 1 && !header.kid ? jwks.keys[0] : null);
  if (!jwk) throw new ChatGPTError('id_token_invalid');
  const data = Buffer.from(`${parts[0]}.${parts[1]}`);
  const sig = Buffer.from(parts[2], 'base64url');
  let ok = false;
  const key = createPublicKey({ key: jwk, format: 'jwk' });
  if (header.alg === 'RS256') ok = verifySignature('RSA-SHA256', data, key, sig);
  else if (header.alg === 'ES256') ok = verifySignature('SHA256', data, { key, dsaEncoding: 'ieee-p1363' }, sig);
  if (!ok) throw new ChatGPTError('id_token_invalid');
  const aud = Array.isArray(payload.aud) ? payload.aud : [payload.aud];
  if (payload.iss !== issuer || !aud.includes(audience)) throw new ChatGPTError('id_token_invalid');
  if (typeof payload.exp !== 'number' || payload.exp + skew < now) throw new ChatGPTError('id_token_invalid');
  if (payload.nonce !== nonce || typeof payload.sub !== 'string' || !payload.sub) throw new ChatGPTError('id_token_invalid');
  return payload;
}

export function chatgptConnection({ store, fetcher = fetch, config = {}, onChange = () => {} } = {}) {
  const cfg = { ...SIWC_DEFAULTS, ...config };
  let pending = null, refreshing = null, discovery = null, lastResult = null;

  async function json(url, init, timeout = 20000) {
    let response;
    try { response = await fetcher(url, { ...init, signal: AbortSignal.timeout(timeout), redirect: 'error' }); }
    catch { throw new ChatGPTError('network'); }
    let body = null;
    try { body = await response.json(); } catch { /* 本文なし */ }
    return { status: response.status, ok: response.ok, body };
  }
  async function meta() {
    if (discovery) return discovery;
    const r = await json(`${cfg.issuer}/.well-known/openid-configuration`);
    if (!r.ok || typeof r.body?.jwks_uri !== 'string') throw new ChatGPTError('discovery_failed');
    discovery = r.body; return discovery;
  }
  async function hostId() {
    const host = (await store.get(HOST)) ?? {};
    if (typeof host.ext_agent_host_id === 'string') return host;
    const next = { ...host, ext_agent_host_id: `urn:uuid:${randomUUID()}` };
    await store.set(HOST, next); return next;
  }
  const form = (fields) => ({ method: 'POST', headers: { 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(fields).toString() });

  async function state() {
    const reg = await store.get(REG);
    const host = (await store.get(HOST)) ?? {};
    const connected = Boolean(reg?.access_token && reg?.refresh_token);
    return {
      connected,
      email: connected ? reg.email ?? null : null,
      planEnabled: connected && Array.isArray(reg.scopes) && reg.scopes.includes(PLAN_SCOPE),
      needsReauth: Boolean(reg?.needs_reauth),
      welcomed: Boolean(host.welcomed),
      pending: Boolean(pending),
      lastResult,
      model: connected ? reg.model_name ?? null : null,
    };
  }

  function stopPending() {
    if (!pending) return;
    clearTimeout(pending.timer); pending.server.close(); pending.server.closeAllConnections?.(); pending = null;
  }

  async function listen() {
    const server = createServer((req, res) => { void onCallback(req, res); });
    const tryPort = (port) => new Promise((resolve, reject) => {
      server.once('error', reject); server.listen(port, '127.0.0.1', () => { server.off('error', reject); resolve(); });
    });
    try { await tryPort(cfg.preferredPort); } catch { await tryPort(0); }
    return server;
  }

  /** 1回のサインインを始め、既定のブラウザで開く URL を返す。 */
  async function start() {
    stopPending();
    const host = await hostId();
    const reg = await store.get(REG);
    const server = await listen();
    const redirectUri = `http://127.0.0.1:${server.address().port}${cfg.callbackPath}`;
    const verifier = b64url(randomBytes(32));
    const attempt = {
      server, redirectUri, verifier, state: b64url(randomBytes(24)), nonce: b64url(randomBytes(24)),
      clientId: typeof reg?.client_id === 'string' ? reg.client_id : null, subject: reg?.subject ?? null, hostId: host.ext_agent_host_id,
    };
    const params = new URLSearchParams({
      client_id: attempt.clientId ?? 'dynamic_agent_client',
      ext_agent_host_id: attempt.hostId,
      response_type: 'code', redirect_uri: redirectUri, scope: SCOPE, resource: cfg.resource,
      state: attempt.state, nonce: attempt.nonce, code_challenge_method: 'S256',
      code_challenge: b64url(createHash('sha256').update(attempt.verifier).digest()),
    });
    if (!attempt.clientId) params.set('agent_name_hint', cfg.agentName);
    else if (reg?.email) params.set('login_hint', reg.email);
    attempt.timer = setTimeout(() => { if (pending === attempt) { lastResult = 'timeout'; stopPending(); onChange(); } }, 10 * 60000);
    attempt.timer.unref?.();
    pending = attempt; lastResult = null;
    return { url: `${cfg.issuer}/api/accounts/authorize?${params}` };
  }

  async function onCallback(req, res) {
    res.setHeader('Cache-Control', 'no-store'); res.setHeader('Referrer-Policy', 'no-referrer');
    res.setHeader('Content-Security-Policy', "default-src 'none'");
    const attempt = pending;
    const url = new URL(req.url, 'http://127.0.0.1');
    // 別の名前（DNS の差し替えなど）で届いたものは受けない。受け口は 127.0.0.1:<ポート> だけ。
    if (!attempt || req.headers.host !== new URL(attempt.redirectUri).host || req.method !== 'GET' || url.pathname !== cfg.callbackPath) { res.writeHead(404, { 'Content-Type': 'text/plain; charset=utf-8' }); return res.end('Not found'); }
    const q = url.searchParams;
    const page = (status, title, text) => { res.writeHead(status, { 'Content-Type': 'text/html; charset=utf-8' }); res.end(callbackPage(title, text)); };
    if (q.get('state') !== attempt.state) return page(400, 'つなげませんでした', 'SiteGrowKit の画面から、もう一度お試しください。');
    try {
      if (q.get('error')) { lastResult = q.get('error') === 'access_denied' ? 'declined' : 'failed'; return page(200, 'つなぎませんでした', 'SiteGrowKit の画面に戻ってください。このタブは閉じて大丈夫です。'); }
      lastResult = await finish(attempt, q);
      page(200, lastResult === 'connected' ? 'つながりました' : 'つなげませんでした', 'SiteGrowKit の画面に戻ってください。このタブは閉じて大丈夫です。');
    } catch (error) {
      lastResult = error instanceof ChatGPTError ? error.code : 'failed';
      page(200, 'つなげませんでした', 'SiteGrowKit の画面から、もう一度お試しください。');
    } finally { if (pending === attempt) stopPending(); onChange(); }
  }

  async function finish(attempt, q) {
    const code = q.get('code');
    if (!code) throw new ChatGPTError('failed');
    const returned = q.get('client_id');
    let clientId = attempt.clientId;
    if (!clientId) {
      // 新しい登録: 戻ってきた client_id を使う。dynamic_agent_client は保存しない。
      if (!returned || returned === 'dynamic_agent_client') throw new ChatGPTError('registration_incomplete');
      clientId = returned;
    } else if (returned && returned !== clientId) throw new ChatGPTError('client_mismatch');
    const token = await json(`${cfg.issuer}/api/accounts/oauth/token`, form({
      grant_type: 'authorization_code', client_id: clientId, code, code_verifier: attempt.verifier, redirect_uri: attempt.redirectUri, resource: cfg.resource,
    }));
    if (!token.ok || typeof token.body?.access_token !== 'string' || typeof token.body?.id_token !== 'string' || typeof token.body?.refresh_token !== 'string') throw new ChatGPTError(token.body?.error === 'invalid_grant' ? 'invalid_grant' : 'token_failed');
    const m = await meta();
    const jwks = await json(m.jwks_uri);
    if (!jwks.ok) throw new ChatGPTError('discovery_failed');
    const claims = verifyJwt(token.body.id_token, jwks.body, { issuer: cfg.issuer, audience: clientId, nonce: attempt.nonce });
    // 同じ client で戻ってきたのに別の人なら、前の登録を上書きしない。
    if (attempt.clientId && attempt.subject && claims.sub !== attempt.subject) throw new ChatGPTError('account_mismatch');
    const scopes = String(token.body.scope ?? '').split(/\s+/).filter(Boolean);
    const record = {
      email: typeof claims.email === 'string' ? claims.email : null, issuer: cfg.issuer, subject: claims.sub,
      client_id: clientId, ext_agent_host_id: attempt.hostId, id_token: token.body.id_token,
      access_token: token.body.access_token, refresh_token: token.body.refresh_token, token_type: token.body.token_type ?? 'Bearer',
      expires_at: Date.now() + Number(token.body.expires_in ?? 3600) * 1000, scopes, saved_at: new Date().toISOString(),
    };
    if (scopes.includes(PLAN_SCOPE)) {
      try { const picked = await pickModel(record.access_token); record.model = picked.slug; record.model_name = picked.name; }
      catch { /* モデルは使うときにもう一度選ぶ */ }
    }
    await store.set(REG, record);
    return 'connected';
  }

  async function pickModel(accessToken) {
    const r = await json(`${cfg.api}/v1/models`, { headers: { Authorization: `Bearer ${accessToken}` } });
    if (!r.ok) throw new ChatGPTError(r.status === 401 ? 'reauth' : 'unavailable');
    const models = (Array.isArray(r.body?.models) ? r.body.models : []).filter((m) => m?.visibility === 'list' && typeof m.slug === 'string');
    if (!models.length) throw new ChatGPTError('no_model');
    // 一覧の並びは OpenAI のまま。軽い Luna があればそれを使う。
    const m = models.find((x) => /luna/i.test(x.slug)) ?? models[0];
    return { slug: m.slug, name: typeof m.display_name === 'string' ? m.display_name : m.slug };
  }

  async function fresh() {
    const reg = await store.get(REG);
    if (!reg?.access_token || !reg?.refresh_token) throw new ChatGPTError('not_connected');
    if (reg.expires_at - 60000 > Date.now()) return reg;
    // 入れ替わる更新トークンを2本同時に使わない。
    refreshing ??= (async () => {
      const r = await json(`${cfg.issuer}/api/accounts/oauth/token`, form({ grant_type: 'refresh_token', client_id: reg.client_id, refresh_token: reg.refresh_token, resource: cfg.resource }));
      if (!r.ok) {
        const code = r.body?.error ?? r.body?.error_code;
        if (REFRESH_DEAD.has(code)) { await store.set(REG, clearTokens(reg, true)); throw new ChatGPTError('reauth'); }
        throw new ChatGPTError('unavailable');
      }
      const next = { ...reg, access_token: r.body.access_token, refresh_token: r.body.refresh_token ?? reg.refresh_token,
        expires_at: Date.now() + Number(r.body.expires_in ?? 3600) * 1000, scopes: r.body.scope ? String(r.body.scope).split(/\s+/).filter(Boolean) : reg.scopes, saved_at: new Date().toISOString() };
      await store.set(REG, next); return next;
    })().finally(() => { refreshing = null; });
    return refreshing;
  }

  const clearTokens = (reg, needsReauth = false) => ({
    // client と人の対応、ホスト ID は残す（次のサインインで同じ client を使うため）。
    email: reg.email ?? null, issuer: reg.issuer, subject: reg.subject, client_id: reg.client_id, ext_agent_host_id: reg.ext_agent_host_id,
    needs_reauth: needsReauth,
  });

  /** 見出しと説明文の案。Responses API を store:false・stream:true で呼び、response.completed まで読む。 */
  async function generate(text) {
    let reg = await fresh();
    if (!reg.scopes?.includes(PLAN_SCOPE)) throw new ChatGPTError('plan_off');
    if (!reg.model) { const picked = await pickModel(reg.access_token); reg = { ...reg, model: picked.slug, model_name: picked.name }; await store.set(REG, reg); }
    let response;
    try {
      response = await fetcher(`${cfg.api}/v1/responses`, {
        method: 'POST', signal: AbortSignal.timeout(120000), redirect: 'error',
        headers: { Authorization: `Bearer ${reg.access_token}`, 'Content-Type': 'application/json', Accept: 'text/event-stream' },
        body: JSON.stringify({ model: reg.model, instructions: SUGGEST_INSTRUCTIONS, input: [{ role: 'user', content: text }], store: false, stream: true }),
      });
    } catch { throw new ChatGPTError('network'); }
    if (!response.ok) {
      let body = null; try { body = await response.json(); } catch { /* 本文の形は決まっていない */ }
      throw new ChatGPTError(errorCode(response.status, body?.error?.code));
    }
    let out = '', completed = false, buffer = '';
    const decoder = new TextDecoder();
    const handle = (raw) => {
      const data = raw.split('\n').filter((l) => l.startsWith('data:')).map((l) => l.slice(5).trimStart()).join('\n');
      if (!data || data === '[DONE]') return;
      let event; try { event = JSON.parse(data); } catch { return; }
      if (event.type === 'response.output_text.delta' && typeof event.delta === 'string') out += event.delta;
      else if (event.type === 'response.completed') completed = true;
      else if (event.type === 'response.failed' || event.type === 'error') throw new ChatGPTError(errorCode(0, event.response?.error?.code ?? event.error?.code ?? event.code));
      else if (event.type === 'response.incomplete') throw new ChatGPTError('incomplete');
    };
    for await (const chunk of response.body) {
      buffer += decoder.decode(chunk, { stream: true });
      let i;
      while ((i = buffer.indexOf('\n\n')) >= 0) { handle(buffer.slice(0, i)); buffer = buffer.slice(i + 2); }
    }
    if (buffer.trim()) handle(buffer);
    if (!completed) throw new ChatGPTError('incomplete');
    return { text: out, model: reg.model_name ?? reg.model };
  }

  function errorCode(status, code) {
    if (code === 'subscription_sharing_usage_limit_exceeded') return 'usage_limit';
    if (code === 'subscription_sharing_user_not_eligible') return 'not_eligible';
    if (code === 'subscription_sharing_usage_unavailable' || code === 'subscription_sharing_user_unavailable' || status === 503) return 'unavailable';
    if (code === 'subscription_sharing_invalid_user' || status === 401) return 'reauth';
    return 'failed';
  }

  /** サインアウト: 更新トークンを取り消してから手元のトークンを消す。client の対応とホスト ID は残す。 */
  async function signOut() {
    stopPending();
    const reg = await store.get(REG);
    if (!reg) return { revoked: true };
    let revoked = !reg.refresh_token;
    if (reg.refresh_token) {
      try {
        const m = await meta();
        const endpoint = typeof m.revocation_endpoint === 'string' ? m.revocation_endpoint : null;
        if (endpoint) {
          for (let i = 0; i < 3 && !revoked; i++) {
            try { const r = await json(endpoint, form({ token: reg.refresh_token, token_type_hint: 'refresh_token', client_id: reg.client_id })); revoked = r.status === 200; if (r.status < 500) break; }
            catch { /* 通信の失敗は少し待ってやり直す */ }
            if (!revoked) await new Promise((r) => setTimeout(r, 300 * (i + 1)));
          }
        }
      } catch { /* 取り消せなかったことは画面で伝える */ }
    }
    await store.set(REG, clearTokens(reg));
    lastResult = null;
    return { revoked };
  }

  async function markWelcomed() { const host = (await store.get(HOST)) ?? {}; await store.set(HOST, { ...host, welcomed: true }); }

  return { state, start, generate, signOut, markWelcomed, close: stopPending, _pending: () => pending };
}
