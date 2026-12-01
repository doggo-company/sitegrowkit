// 「AI をつなぐ」画面の裏側。サイト一覧のサーバー（server.mjs）の認証・Origin 確認の内側からだけ呼ぶ。
// 鍵やトークンは画面に返さない。返すのは「つながっているか」「末尾4文字」「使うモデルの名前」だけ。
import { DEFAULT_ENDPOINTS, PROVIDERS, ProviderError, validKeyShape } from './providers.mjs';
import { ChatGPTError, chatgptConnection } from './chatgpt.mjs';

const KEY_ACCOUNT = { openai: 'openai-api', anthropic: 'claude-api', google: 'gemini-api' };
const MAX_TEXT = 1000;

const MESSAGES = {
  key_shape: 'キーの形が違うようです。発行画面でコピーした文字を、そのまま貼り付けてください',
  key_rejected: 'キーが受け付けられませんでした。発行画面で、キーが有効かを確かめてください',
  quota: '使える量の上限に達したか、支払いの登録が済んでいないようです。各社の管理画面で確かめてください',
  network: 'つながりませんでした。インターネットの接続を確かめて、もう一度お試しください',
  unavailable: '相手のサービスが応答しませんでした。少し待ってから、もう一度お試しください',
  no_model: 'このキーで使えるモデルが見つかりませんでした',
  empty: '案を受け取れませんでした。もう一度お試しください',
  refused: 'この内容では案を出せませんでした。書き方を変えてお試しください',
  not_connected: 'まだつながっていません',
  reauth: 'ChatGPT とのつながりが切れました。「Continue with ChatGPT」からつなぎ直してください',
  plan_off: 'ChatGPT のプランを使う許可が出ていません。つなぎ直して許可するか、API キーを使ってください',
  usage_limit: 'ChatGPT のプランの使用量の上限に達しました。「使用量を管理」から確かめてください',
  not_eligible: 'この ChatGPT のアカウントでは、プランをほかのアプリで使えません',
  incomplete: '案が途中で止まりました。もう一度お試しください',
  failed: 'うまくいきませんでした。もう一度お試しください',
};
export const messageFor = (code) => MESSAGES[code] ?? MESSAGES.failed;

export function aiService({ store, fetcher = fetch, endpoints = DEFAULT_ENDPOINTS, siwc = {}, onChange } = {}) {
  const chatgpt = chatgptConnection({ store, fetcher, config: siwc, onChange });
  const ctx = { fetcher, endpoints: { ...DEFAULT_ENDPOINTS, ...endpoints } };
  let busy = false;

  async function state() {
    const providers = [];
    for (const [id, provider] of Object.entries(PROVIDERS)) {
      const saved = await store.get(KEY_ACCOUNT[id]);
      providers.push({ id, label: provider.label, keyPage: provider.keyPage, connected: Boolean(saved?.key), last4: saved?.last4 ?? null, model: saved?.modelName ?? null });
    }
    return { providers, chatgpt: await chatgpt.state(), storage: store.kind };
  }

  async function exclusive(fn) {
    if (busy) throw new ProviderError('busy', 409);
    busy = true;
    try { return await fn(); } finally { busy = false; }
  }

  /** 保存の前に1回だけ確かめる（モデルの一覧を読むだけで、文章は作らない）。通ったものだけ保存する。 */
  async function saveKey(id, key) {
    const provider = PROVIDERS[id];
    if (!provider) throw new ProviderError('unknown', 404);
    const trimmed = typeof key === 'string' ? key.trim() : '';
    if (!validKeyShape(trimmed)) throw new ProviderError('key_shape', 400);
    return exclusive(async () => {
      const { model, modelName } = await provider.verify(trimmed, ctx);
      await store.set(KEY_ACCOUNT[id], { key: trimmed, model, modelName, last4: trimmed.slice(-4), savedAt: new Date().toISOString() });
      return { connected: true, last4: trimmed.slice(-4), model: modelName };
    });
  }

  async function disconnect(id) {
    if (id === 'chatgpt') return chatgpt.signOut();
    if (!KEY_ACCOUNT[id]) throw new ProviderError('unknown', 404);
    await store.delete(KEY_ACCOUNT[id]);
    return { revoked: true };
  }

  async function suggest(id, text) {
    const body = typeof text === 'string' ? text.trim() : '';
    if (!body || body.length > MAX_TEXT) throw new ProviderError('text', 400);
    return exclusive(async () => {
      if (id === 'chatgpt') { const r = await chatgpt.generate(body); return { text: r.text, model: r.model, usingPlan: true }; }
      const provider = PROVIDERS[id];
      if (!provider) throw new ProviderError('unknown', 404);
      const saved = await store.get(KEY_ACCOUNT[id]);
      if (!saved?.key) throw new ProviderError('not_connected', 409);
      return { text: await provider.generate(saved.key, saved.model, body, ctx), model: saved.modelName, usingPlan: false };
    });
  }

  return {
    state, saveKey, disconnect, suggest,
    startChatGPT: () => chatgpt.start(),
    welcomed: () => chatgpt.markWelcomed(),
    close: () => chatgpt.close(),
    isError: (error) => error instanceof ProviderError || error instanceof ChatGPTError,
  };
}

/** server.mjs から呼ぶ入口。応答の本文はここで決め、例外の中身（相手の返した文）は外へ出さない。 */
export async function handleAi(service, path, data) {
  try {
    switch (path) {
      case '/api/ai/state': return [200, await service.state()];
      case '/api/ai/key': return [200, await service.saveKey(data?.provider, data?.key)];
      case '/api/ai/disconnect': return [200, await service.disconnect(data?.provider)];
      case '/api/ai/chatgpt-start': return [200, await service.startChatGPT()];
      case '/api/ai/chatgpt-welcomed': await service.welcomed(); return [200, { ok: true }];
      case '/api/ai/suggest': return [200, await service.suggest(data?.provider, data?.text)];
      default: return [404, { error: '見つかりません' }];
    }
  } catch (error) {
    if (error?.code === 'unknown') return [404, { error: '見つかりません' }];
    if (error?.code === 'busy') return [409, { error: '前の操作が終わるまでお待ちください' }];
    if (error?.code === 'text') return [400, { error: `ページの説明を1〜${MAX_TEXT}字で書いてください` }];
    if (service.isError(error)) return [error.code === 'key_shape' ? 400 : 409, { error: messageFor(error.code), code: error.code }];
    return [500, { error: messageFor('failed') }];
  }
}
