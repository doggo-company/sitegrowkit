// 上級者向け「ターミナルで開く」。サイトのフォルダを作業場所にしてターミナルを開くだけ。
//
// - コマンドは打たない・流さない。claude / codex などは利用者が自分で起動し、自分の契約でログインする
// - SiteGrowKit はそのログイン情報を読まない・保存しない・仲介しない
// - CLI を勝手に入れない。見つからなければ公式の入れ方のページを案内するだけ
// - 開く対象は呼ぶ側が validProject で確かめた絶対パスだけ。shell を通さず、実行ファイル＋引数の配列で起動する
import { execFile } from 'node:child_process';
import { access, readFile } from 'node:fs/promises';
import { constants } from 'node:fs';
import { join } from 'node:path';

/** 公式の入れ方のページ（本文を開いて確かめたもの・docs/AI_CONNECT.md の出典）。 */
export const CLI_GUIDES = Object.freeze([
  { id: 'claude', label: 'Claude Code', command: 'claude', install: 'https://code.claude.com/docs/en/setup' },
  { id: 'codex', label: 'Codex', command: 'codex', install: 'https://learn.chatgpt.com/docs/codex/cli' },
]);

const run = (file, args, options = {}) => new Promise((resolve) => {
  execFile(file, args, { timeout: 10000, ...options }, (error) => resolve(!error));
});

export async function isWsl() {
  if (process.platform !== 'linux') return false;
  try { return /microsoft/i.test(await readFile('/proc/version', 'utf8')); } catch { return false; }
}

/** 既定の開き方。テストでは差し替えて、M1 の Terminal を本当に開かない。 */
export async function openTerminalAt(dir, { platform = process.platform, wsl = isWsl } = {}) {
  if (platform === 'darwin') return { opened: await run('/usr/bin/open', ['-a', 'Terminal', dir]) };
  if (platform === 'linux' && await wsl()) {
    // Windows: Windows Terminal があればそこで、無ければ PowerShell から WSL を開く。フォルダは引数か環境変数で渡す。
    if (await run('wt.exe', ['wsl.exe', '--cd', dir])) return { opened: true };
    const env = { ...process.env, SGK_TERMINAL_DIR: dir, WSLENV: `${process.env.WSLENV ? `${process.env.WSLENV}:` : ''}SGK_TERMINAL_DIR` };
    return { opened: await run('powershell.exe', ['-NoProfile', '-Command', "Start-Process wsl.exe -ArgumentList @('--cd', $env:SGK_TERMINAL_DIR)"], { env }) };
  }
  return { opened: false };
}

/** よくある置き場所に CLI があるかだけを見る（利用者のシェルの設定は走らせない）。見つからなくても入っていることはある。 */
export async function detectClis(home, { dirs } = {}) {
  const places = dirs ?? [join(home, '.local/bin'), '/opt/homebrew/bin', '/usr/local/bin', join(home, '.npm-global/bin'), join(home, '.volta/bin'), join(home, '.bun/bin')];
  const found = {};
  for (const cli of CLI_GUIDES) {
    found[cli.id] = false;
    for (const dir of places) {
      try { await access(join(dir, cli.command), constants.X_OK); found[cli.id] = true; break; } catch { /* 次の場所 */ }
    }
  }
  return CLI_GUIDES.map((cli) => ({ ...cli, found: found[cli.id] }));
}
