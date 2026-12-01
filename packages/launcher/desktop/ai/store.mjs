// AI の鍵とトークンの置き場所。ランチャー（利用者のパソコン）の中だけに置き、サイトのフォルダには書かない。
//
// - Mac: キーチェーン。値はコマンドの引数に乗せず、`security -i` の標準入力で渡す（`ps` に出さない）
// - それ以外（Windows の WSL 側を含む）: 利用者のホームの下のファイル（0600・原子的に書く）
//   Windows の資格情報マネージャーは未対応（docs/AI_CONNECT.md）
//
// 値は JSON を base64url にしてから入れる。`security -i` の引用の中で壊れる文字を持たせないため。
import { execFile, spawn } from 'node:child_process';
import { mkdir, readFile, rename, rm, writeFile } from 'node:fs/promises';
import { join } from 'node:path';

export const KEYCHAIN_SERVICE = 'SiteGrowKit AI';
const ACCOUNT = /^[a-z][a-z0-9-]{0,40}$/;
const SAFE = /^[A-Za-z0-9_-]*$/;

const encode = (value) => Buffer.from(JSON.stringify(value), 'utf8').toString('base64url');
const decode = (text) => JSON.parse(Buffer.from(text, 'base64url').toString('utf8'));
const checkAccount = (account) => { if (!ACCOUNT.test(account)) throw new Error('invalid_account'); };

/** テスト用。プロセスの外へは何も出さない。 */
export function memoryStore() {
  const items = new Map();
  return {
    kind: 'memory',
    async get(account) { checkAccount(account); return items.has(account) ? decode(items.get(account)) : null; },
    async set(account, value) { checkAccount(account); items.set(account, encode(value)); },
    async delete(account) { checkAccount(account); items.delete(account); },
    raw: items,
  };
}

/** キーチェーンが使えないときの置き場所。SIWC の文書の「0600・原子的に書く」に合わせる。 */
export function fileStore(dir) {
  const path = (account) => join(dir, `${account}.json`);
  return {
    kind: 'file',
    async get(account) {
      checkAccount(account);
      try { return decode(await readFile(path(account), 'utf8')); } catch (error) { if (error.code === 'ENOENT') return null; throw error; }
    },
    async set(account, value) {
      checkAccount(account);
      await mkdir(dir, { recursive: true, mode: 0o700 });
      const tmp = `${path(account)}.${process.pid}.${Date.now()}.tmp`;
      await writeFile(tmp, encode(value), { mode: 0o600 });
      await rename(tmp, path(account));
    },
    async delete(account) { checkAccount(account); await rm(path(account), { force: true }); },
  };
}

function runSecurity(args, input, timeout = 10000) {
  return new Promise((resolve, reject) => {
    const child = spawn('/usr/bin/security', args, { stdio: ['pipe', 'pipe', 'pipe'] });
    let stdout = '', stderr = '';
    const timer = setTimeout(() => { child.kill('SIGKILL'); reject(new Error('keychain_timeout')); }, timeout);
    child.stdout.on('data', (d) => { stdout += d; });
    child.stderr.on('data', (d) => { stderr += d; });
    child.on('error', (error) => { clearTimeout(timer); reject(error); });
    child.on('close', (code) => { clearTimeout(timer); resolve({ code, stdout, stderr }); });
    child.stdin.end(input ?? '');
  });
}

/** Mac のキーチェーン。読み出しは `-w` で値だけを標準出力に受ける（引数に値は無い）。 */
// `security -i` は1行がおよそ 4096 バイトで切れる（2026-11-30 実測: 5334 字の値が 4037 字で保存された）。
// ChatGPT のトークンの記録は数 KB あるので、CHUNK 字ずつ別の項目（<名前>-part-<n>）に分けて入れ、
// 元の項目には「parts:<数>」だけを書く。base64url に ':' は出ないので、1項目のままの値と区別できる。
export const KEYCHAIN_CHUNK = 3000;

/** Mac のキーチェーン。読み出しは `-w` で値だけを標準出力に受ける（引数に値は無い）。 */
export function keychainStore({ service = KEYCHAIN_SERVICE } = {}) {
  if (!SAFE.test(service.replaceAll(' ', ''))) throw new Error('invalid_service');
  const part = (account, i) => `${account}-part-${i}`;
  async function readRaw(account) {
    const { code, stdout } = await runSecurity(['find-generic-password', '-s', service, '-a', account, '-w']);
    if (code === 44) return null; // 項目が無い
    if (code !== 0) throw new Error('keychain_read_failed');
    return stdout.trim();
  }
  async function writeRaw(account, text) {
    // 値は標準入力で渡すコマンドの中だけ。argv には `-i` しか無い。
    const { code, stdout, stderr } = await runSecurity(['-i'], `add-generic-password -U -s "${service}" -a "${account}" -w "${text}"\n`);
    // `security -i` は失敗しても 0 で終わることがあるので、書いた値を読み直して確かめる。
    if (code !== 0 || /error|fail|unknown/i.test(stdout + stderr) || await readRaw(account) !== text) throw new Error('keychain_write_failed');
  }
  async function removeRaw(account) {
    const { code } = await runSecurity(['delete-generic-password', '-s', service, '-a', account]);
    if (code !== 0 && code !== 44) throw new Error('keychain_delete_failed');
  }
  const partsOf = (head) => { const m = /^parts:(\d{1,3})$/.exec(head ?? ''); return m ? Number(m[1]) : 0; };
  return {
    kind: 'keychain',
    async get(account) {
      checkAccount(account);
      const head = await readRaw(account);
      if (head === null) return null;
      const n = partsOf(head);
      if (!n) return decode(head);
      let text = '';
      for (let i = 0; i < n; i++) { const chunk = await readRaw(part(account, i)); if (chunk === null) throw new Error('keychain_read_failed'); text += chunk; }
      return decode(text);
    },
    async set(account, value) {
      checkAccount(account);
      const data = encode(value);
      if (!SAFE.test(data)) throw new Error('invalid_value');
      const before = partsOf(await readRaw(account));
      const chunks = data.length <= KEYCHAIN_CHUNK ? [] : data.match(new RegExp(`.{1,${KEYCHAIN_CHUNK}}`, 'g'));
      // 先に分けた項目を書き、最後に元の項目を書き換える（途中で落ちても前の値の読み出しは壊さないように、数が増える分から書く）。
      for (let i = 0; i < chunks.length; i++) await writeRaw(part(account, i), chunks[i]);
      await writeRaw(account, chunks.length ? `parts:${chunks.length}` : data);
      for (let i = chunks.length; i < before; i++) await removeRaw(part(account, i));
      if (JSON.stringify(await this.get(account)) !== JSON.stringify(value)) throw new Error('keychain_write_failed');
    },
    async delete(account) {
      checkAccount(account);
      const n = partsOf(await readRaw(account));
      for (let i = 0; i < n; i++) await removeRaw(part(account, i));
      await removeRaw(account);
    },
  };
}

/** 動いている OS に合う置き場所を選ぶ。 */
export function defaultStore(home, platform = process.platform) {
  if (platform === 'darwin') return keychainStore();
  return fileStore(join(home, '.config', 'sitegrowkit', 'ai'));
}

/** テストで「キーチェーンの項目があるか」を見るために使う（値は返さない）。 */
export const keychainHas = (service, account) => new Promise((resolve) => {
  execFile('/usr/bin/security', ['find-generic-password', '-s', service, '-a', account], (error) => resolve(!error));
});
