// 「AI をつなぐ」と上級者向け「ターミナルで開く」。鍵やトークンは画面に戻ってこない（つながっているか・末尾4文字だけ）。
(() => {
  const $ = (id) => document.getElementById(id);
  const USAGE_URL = 'https://chatgpt.com/settings/usage';
  let aiState = null, aiBusy = false, terminalSite = null;
  async function call(action, data = {}) {
    const response = await fetch(`/api/${action}`, { method: 'POST', headers: { 'Content-Type': 'application/json', 'x-sitegrowkit-desktop': '1' }, body: JSON.stringify(data) });
    let result = {}; try { result = await response.json(); } catch { /* 本文なし */ }
    if (!response.ok) throw new Error(result.error || '操作できませんでした');
    return result;
  }
  const el = (tag, props = {}, ...children) => { const node = document.createElement(tag); Object.assign(node, props); node.append(...children.filter((c) => c != null)); return node; };
  const link = (href, text) => el('a', { href, textContent: text, target: '_blank', rel: 'noopener noreferrer' });
  const say = (text) => { $('ai-notice').textContent = text; };

  function renderChatGPT(s) {
    const box = $('ai-chatgpt-body'); box.replaceChildren();
    const c = s.chatgpt;
    if (c.connected) {
      box.append(el('p', { className: 'ai-status', textContent: c.planEnabled ? `つながっています${c.email ? `（${c.email}）` : ''}` : 'サインインはできましたが、プランを使う許可が出ていません' }));
      const actions = el('div', { className: 'ai-actions' });
      if (!c.planEnabled) actions.append(chatgptButton());
      actions.append(link(USAGE_URL, '使用量を管理 ↗'), disconnectButton('chatgpt'));
      box.append(actions);
      return;
    }
    if (c.needsReauth) box.append(el('p', { className: 'ai-status', textContent: 'つなぎ直しが必要です' }));
    if (c.pending) box.append(el('p', { className: 'small', textContent: '開いたブラウザの画面で、ChatGPT にサインインしてください' }));
    box.append(el('div', { className: 'ai-actions' }, chatgptButton()));
  }
  function chatgptButton() {
    const button = el('button', { type: 'button', className: 'chatgpt-button', textContent: 'Continue with ChatGPT' });
    button.setAttribute('data-oai-siwc-button', '');
    button.addEventListener('click', () => { void startChatGPT(); });
    return button;
  }
  function disconnectButton(provider) {
    const button = el('button', { type: 'button', className: 'quiet', textContent: '切る' });
    button.addEventListener('click', () => { void disconnect(provider); });
    return button;
  }
  function renderKeys(s) {
    for (const p of s.providers) {
      const box = document.querySelector(`[data-provider-body="${p.id}"]`); box.replaceChildren();
      if (p.connected) {
        box.append(el('p', { className: 'ai-status', textContent: `つながっています（キーの末尾 ${p.last4}・${p.model}）` }), el('div', { className: 'ai-actions' }, disconnectButton(p.id)));
        continue;
      }
      const id = `ai-key-${p.id}`;
      const input = el('input', { id, type: 'password', autocomplete: 'off', spellcheck: false, placeholder: 'ここに貼り付け' });
      input.setAttribute('autocapitalize', 'off');
      const save = el('button', { type: 'button', className: 'primary', textContent: '確かめて保存' });
      save.addEventListener('click', () => { void saveKey(p.id, input); });
      box.append(el('label', { htmlFor: id, textContent: `${p.label} の API キー` }), el('div', { className: 'login-row' }, input, save), el('p', { className: 'small' }, link(p.keyPage, 'キーの発行画面を開く ↗')));
    }
  }
  function renderUse(s) {
    const select = $('ai-use-provider'); const before = select.value; select.replaceChildren();
    if (s.chatgpt.connected && s.chatgpt.planEnabled) select.append(el('option', { value: 'chatgpt', textContent: 'ChatGPT のプラン' }));
    for (const p of s.providers) if (p.connected) select.append(el('option', { value: p.id, textContent: `${p.label}（API キー）` }));
    const any = select.options.length > 0;
    $('ai-use-empty').hidden = any; $('ai-use-form').hidden = !any;
    if ([...select.options].some((o) => o.value === before)) select.value = before;
    $('ai-use-plan').hidden = select.value !== 'chatgpt';
  }
  function render(s) {
    aiState = s; renderChatGPT(s); renderKeys(s); renderUse(s);
    $('ai-storage').textContent = s.storage === 'keychain' ? 'このパソコンのキーチェーン' : 'このパソコンの中（あなただけが読めるファイル）';
    $('ai-storage-note').hidden = s.storage === 'keychain';
    if (s.chatgpt.connected && s.chatgpt.planEnabled && !s.chatgpt.welcomed && !$('chatgpt-welcome').open) $('chatgpt-welcome').showModal();
  }
  async function refresh() { render(await call('ai/state')); }
  async function guarded(fn) {
    if (aiBusy) return; aiBusy = true;
    try { await fn(); } catch (error) { say(error.message); } finally { aiBusy = false; }
  }
  const saveKey = (provider, input) => guarded(async () => {
    say('キーが使えるかを確かめています');
    const key = input.value; input.value = '';
    await call('ai/key', { provider, key });
    say('保存しました'); await refresh();
  });
  const disconnect = (provider) => guarded(async () => {
    const result = await call('ai/disconnect', { provider });
    if (provider === 'chatgpt') say(result.revoked ? '切りました' : 'この画面では切りましたが、ChatGPT 側の取り消しを確かめられませんでした。ChatGPT の設定から、このアプリの接続を外してください');
    else {
      // キーはこのパソコンから消えるだけで、キーそのものは各社の側で生きている。止める場所を案内する。
      const page = aiState?.providers.find((p) => p.id === provider)?.keyPage;
      $('ai-notice').replaceChildren('切りました。キーはこのパソコンから消しました。キーそのものを使えなくするときは、発行した画面で操作してください。', ...(page ? [' ', link(page, 'キーの管理画面を開く ↗')] : []));
    }
    await refresh();
  });
  // ブラウザのクリック中にタブを確保してから URL を入れる（ポップアップ抑止を避ける）。
  const startChatGPT = () => guarded(async () => {
    const popup = window.open('about:blank', '_blank'); if (popup) popup.opener = null;
    try {
      const { url } = await call('ai/chatgpt-start');
      if (popup) popup.location.replace(url); else window.open(url, '_blank', 'noopener');
      say('開いたブラウザの画面で、ChatGPT にサインインしてください'); await refresh(); void watch();
    } catch (error) { popup?.close(); throw error; }
  });
  async function watch() {
    for (let i = 0; i < 600 && $('ai-dialog').open; i++) {
      await new Promise((r) => setTimeout(r, 1000));
      const s = await call('ai/state').catch(() => null);
      if (!s || s.chatgpt.pending) continue;
      render(s);
      const r = s.chatgpt.lastResult;
      say(r === 'connected' ? 'ChatGPT とつながりました' : r === 'declined' ? 'つなぎませんでした' : r === 'timeout' ? '時間切れになりました。もう一度お試しください' : r ? 'つなげませんでした。もう一度お試しください' : '');
      return;
    }
  }
  $('ai-use-provider').addEventListener('change', () => { $('ai-use-plan').hidden = $('ai-use-provider').value !== 'chatgpt'; });
  $('ai-use-form').addEventListener('submit', (event) => {
    event.preventDefault();
    void guarded(async () => {
      $('ai-result').hidden = true; $('ai-use-status').textContent = '案を作っています';
      try {
        const result = await call('ai/suggest', { provider: $('ai-use-provider').value, text: $('ai-use-text').value });
        $('ai-result-text').textContent = result.text; $('ai-result-model').textContent = `使ったモデル: ${result.model}`;
        $('ai-result').hidden = false; $('ai-use-status').textContent = '';
      } catch (error) { $('ai-use-status').textContent = error.message; }
    });
  });
  $('ai-open').addEventListener('click', () => { say(''); $('ai-dialog').showModal(); void refresh().catch((error) => say(error.message)); });
  $('ai-close').addEventListener('click', () => $('ai-dialog').close());
  $('chatgpt-welcome-ok').addEventListener('click', () => { $('chatgpt-welcome').close(); void call('ai/chatgpt-welcomed').catch(() => {}); });

  // 上級者向け: サイトのフォルダでターミナルを開く。コマンドは打たない。
  window.sgkOpenTerminal = async (site) => {
    terminalSite = site; $('terminal-site').textContent = site.name; $('terminal-notice').textContent = '';
    $('terminal-clis').replaceChildren(); $('terminal-dialog').showModal();
    try {
      const { clis } = await call('terminal-info', {});
      for (const cli of clis) {
        $('terminal-clis').append(el('li', {}, el('strong', { textContent: cli.label }), ` — ${cli.found ? 'このパソコンで見つかりました' : '見つかりませんでした'}。`, link(cli.install, '公式の入れ方 ↗')));
      }
    } catch (error) { $('terminal-notice').textContent = error.message; }
  };
  $('terminal-open').addEventListener('click', async () => {
    if (!terminalSite) return;
    try { await call('terminal', { id: terminalSite.id }); $('terminal-notice').textContent = 'ターミナルを開きました'; }
    catch (error) { $('terminal-notice').textContent = error.message; }
  });
  $('terminal-close').addEventListener('click', () => $('terminal-dialog').close());
})();
