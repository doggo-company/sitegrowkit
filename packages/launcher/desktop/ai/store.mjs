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
export function keychainStore({ service = KEYCHAIN_SERVICE } = {}) {
  if (!SAFE.test(service.replaceAll(' ', ''))) throw new Error('invalid_service');
  return {
    kind: 'keychain',
    async get(account) {
      checkAccount(account);
      const { code, stdout } = await runSecurity(['find-generic-password', '-s', service, '-a', account, '-w']);
      if (code === 44) return null; // 項目が無い
      if (code !== 0) throw new Error('keychain_read_failed');
      return decode(stdout.trim());
    },
    async set(account, value) {
      checkAccount(account);
      const data = encode(value);
      if (!SAFE.test(data)) throw new Error('invalid_value');
      // 値は標準入力で渡すコマンドの中だけ。argv には `-i` しか無い。
      const { code, stdout, stderr } = await runSecurity(['-i'], `add-generic-password -U -s "${service}" -a "${account}" -w "${data}"\n`);
      // `security -i` は失敗しても 0 で終わることがあるので、書いた値を読み直して確かめる。
      if (code !== 0 || /error|fail/i.test(stdout + stderr)) throw new Error('keychain_write_failed');
      const back = await this.get(account);
      if (JSON.stringify(back) !== JSON.stringify(value)) throw new Error('keychain_write_failed');
    },
    async delete(account) {
      checkAccount(account);
      const { code } = await runSecurity(['delete-generic-password', '-s', service, '-a', account]);
      if (code !== 0 && code !== 44) throw new Error('keychain_delete_failed');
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
