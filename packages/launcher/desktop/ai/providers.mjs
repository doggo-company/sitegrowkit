// 利用者が自分で発行した API キーで呼ぶ3社。料金は利用者と各社の間で完結し、DOGGO のサーバーは通らない。
//
// 決めごと（docs/AI_CONNECT.md）
// - キーの確かめは「モデルの一覧」を1回読むだけ（文章は作らない）
// - 使うモデルは各社が「安い・速い」と案内しているもの。一覧に無ければ同じ系統の別の物に落とす
// - 相手の返したエラー本文は画面にもログにも出さない（キーの一部が含まれることがあるため）。状態コードだけで言い分ける
export const DEFAULT_ENDPOINTS = Object.freeze({
  openai: 'https://api.openai.com',
  anthropic: 'https://api.anthropic.com',
  google: 'https://generativelanguage.googleapis.com',
});

const KEY_SHAPE = /^[A-Za-z0-9_.-]{20,400}$/;
export const validKeyShape = (key) => typeof key === 'string' && KEY_SHAPE.test(key);

export class ProviderError extends Error {
  constructor(code, status) { super(code); this.code = code; this.status = status; }
}

const failure = (status) => {
  if (status === 401 || status === 403) return new ProviderError('key_rejected', status);
  if (status === 402 || status === 429) return new ProviderError('quota', status);
  return new ProviderError('unavailable', status);
};

async function call(fetcher, url, init, timeout = 30000) {
  let response;
  try { response = await fetcher(url, { ...init, signal: AbortSignal.timeout(timeout), redirect: 'error' }); }
  catch { throw new ProviderError('network', 0); }
  if (!response.ok) { await response.body?.cancel().catch(() => {}); throw failure(response.status); }
  try { return await response.json(); } catch { throw new ProviderError('unavailable', response.status); }
}

/** 見出しと説明文の案を出す。使い道はこの1つだけ（1期）。 */
export const SUGGEST_INSTRUCTIONS = [
  'あなたはウェブサイトの文章を手伝う編集者です。',
  '利用者が書いた「どんなページか」をもとに、ページの見出しの案を3つと、検索結果に出る説明文の案を1つ、日本語で出してください。',
  '説明文は120字以内にしてください。書かれていない事実（数字・実績・受賞など）は足さないでください。',
  '形式:',
  '見出しの案',
  '1. …',
  '2. …',
  '3. …',
  '説明文の案',
  '…',
].join('\n');

const pick = (ids, preferred) => {
  for (const want of preferred) { const hit = ids.find((id) => id === want); if (hit) return hit; }
  return null;
};

export const PROVIDERS = {
  openai: {
    id: 'openai', label: 'OpenAI', keyPage: 'https://platform.openai.com/api-keys',
    // developers.openai.com/api/docs/models: GPT-6 Luna は「cost-sensitive, high-volume」向け
    preferred: ['gpt-6-luna', 'gpt-5.6-luna'],
    async verify(key, { fetcher, endpoints }) {
      const data = await call(fetcher, `${endpoints.openai}/v1/models`, { headers: { Authorization: `Bearer ${key}` } });
      const ids = Array.isArray(data?.data) ? data.data.map((m) => m?.id).filter((id) => typeof id === 'string') : [];
      const model = pick(ids, this.preferred);
      if (!model) throw new ProviderError('no_model', 200);
      return { model, modelName: model };
    },
    async generate(key, model, text, { fetcher, endpoints }) {
      const data = await call(fetcher, `${endpoints.openai}/v1/responses`, {
        method: 'POST',
        headers: { Authorization: `Bearer ${key}`, 'Content-Type': 'application/json' },
        body: JSON.stringify({ model, instructions: SUGGEST_INSTRUCTIONS, input: text, store: false }),
      }, 90000);
      const out = (data?.output ?? []).flatMap((item) => item?.content ?? []).filter((c) => c?.type === 'output_text').map((c) => c.text).join('');
      if (!out) throw new ProviderError('empty', 200);
      return out;
    },
  },
  anthropic: {
    id: 'anthropic', label: 'Claude（Anthropic）', keyPage: 'https://platform.claude.com/settings/keys',
    // Claude Haiku 5.5 が現行でいちばん安い（$0.10 / $0.50 per MTok）
    preferred: ['claude-haiku-5-5', 'claude-haiku-4-5'],
    headers(key) { return { 'x-api-key': key, 'anthropic-version': '2026-10-21' }; },
    async verify(key, { fetcher, endpoints }) {
      const data = await call(fetcher, `${endpoints.anthropic}/v1/models?limit=100`, { headers: this.headers(key) });
      const models = Array.isArray(data?.data) ? data.data : [];
      const model = pick(models.map((m) => m?.id), this.preferred);
      if (!model) throw new ProviderError('no_model', 200);
      const name = models.find((m) => m.id === model)?.display_name;
      return { model, modelName: typeof name === 'string' ? name : model };
    },
    async generate(key, model, text, { fetcher, endpoints }) {
      const data = await call(fetcher, `${endpoints.anthropic}/v1/messages`, {
        method: 'POST',
        headers: { ...this.headers(key), 'Content-Type': 'application/json' },
        // effort は Haiku 4.5 では受け付けられないので、5.5 のときだけ付ける。
        body: JSON.stringify({ model, max_tokens: 2048, system: SUGGEST_INSTRUCTIONS, ...(model === 'claude-haiku-5-5' ? { output_config: { effort: 'low' } } : {}), messages: [{ role: 'user', content: text }] }),
      }, 90000);
      if (data?.stop_reason === 'refusal') throw new ProviderError('refused', 200);
      const out = (data?.content ?? []).filter((b) => b?.type === 'text').map((b) => b.text).join('');
      if (!out) throw new ProviderError('empty', 200);
      return out;
    },
  },
  google: {
    id: 'google', label: 'Gemini（Google）', keyPage: 'https://aistudio.google.com/apikey',
    // aistudio.google.com/docs/latest-model: 「High-volume and low-cost」は gemini-3.5-flash-lite
    preferred: ['gemini-3.5-flash-lite', 'gemini-4-hydrogen'],
    async verify(key, { fetcher, endpoints }) {
      // キーは URL ではなくヘッダーで渡す（URL はログやプロキシに残りやすい）。
      const data = await call(fetcher, `${endpoints.google}/v1beta/models?pageSize=1000`, { headers: { 'x-goog-api-key': key } });
      const models = (Array.isArray(data?.models) ? data.models : [])
        .filter((m) => Array.isArray(m?.supportedGenerationMethods) && m.supportedGenerationMethods.includes('generateContent'));
      const ids = models.map((m) => String(m.name ?? '').replace(/^models\//, ''));
      const model = pick(ids, this.preferred);
      if (!model) throw new ProviderError('no_model', 200);
      const name = models.find((m) => m.name === `models/${model}`)?.displayName;
      return { model, modelName: typeof name === 'string' ? name : model };
    },
    async generate(key, model, text, { fetcher, endpoints }) {
      if (!/^[a-z0-9.-]+$/.test(model)) throw new ProviderError('no_model', 0);
      const data = await call(fetcher, `${endpoints.google}/v1beta/models/${model}:generateContent`, {
        method: 'POST',
        headers: { 'x-goog-api-key': key, 'Content-Type': 'application/json' },
        body: JSON.stringify({ systemInstruction: { parts: [{ text: SUGGEST_INSTRUCTIONS }] }, contents: [{ role: 'user', parts: [{ text }] }] }),
      }, 90000);
      const out = (data?.candidates?.[0]?.content?.parts ?? []).map((p) => p?.text ?? '').join('');
      if (!out) throw new ProviderError('empty', 200);
      return out;
    },
  },
};
