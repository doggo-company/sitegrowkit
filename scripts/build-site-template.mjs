#!/usr/bin/env node
/**
 * Desktop アプリに入れる「見本入りのサイトのもと」を作る（Docker なしの道）。
 *
 * 実行: node scripts/build-site-template.mjs <出力先>
 *
 * - template/ の git 管理下のファイルだけを写す（手元の .env・node_modules・ログを混ぜない）
 * - PHP の依存（vendor/）は本番用だけを入れ、画面部品（public/build）はここでビルドしておく
 * - 利用者の Mac では composer も pnpm も動かさない。作るのは配る側の Mac
 */
import { execFileSync } from 'node:child_process';
import { cpSync, existsSync, mkdirSync, rmSync } from 'node:fs';
import { dirname, join, resolve } from 'node:path';
import { fileURLToPath } from 'node:url';

const repoRoot = resolve(dirname(fileURLToPath(import.meta.url)), '..');
const out = process.argv[2] ? resolve(process.argv[2]) : null;
if (!out) { console.error('出力先を指定してください'); process.exit(2); }
if (existsSync(out)) { console.error(`出力先が既にあります: ${out}`); process.exit(1); }
const run = (cmd, args, cwd) => execFileSync(cmd, args, { cwd, stdio: ['ignore', 'ignore', 'inherit'], env: { ...process.env, CI: '1' } });

const files = execFileSync('git', ['ls-files', '-z', '--', 'template'], { cwd: repoRoot, encoding: 'utf8' }).split('\0').filter(Boolean);
mkdirSync(out, { recursive: true });
for (const file of files) {
  const target = join(out, file.slice('template/'.length));
  mkdirSync(dirname(target), { recursive: true });
  cpSync(join(repoRoot, file), target, { verbatimSymlinks: true });
}
console.log(`• template のファイル ${files.length} 件を写しました`);

run('composer', ['install', '--no-dev', '--no-interaction', '--no-progress', '--prefer-dist', '--optimize-autoloader'], out);
if (!existsSync(join(out, 'vendor/autoload.php'))) { console.error('vendor/autoload.php ができませんでした'); process.exit(1); }
console.log('• PHP の依存（本番用）を入れました');

run('pnpm', ['install', '--frozen-lockfile', '--silent'], out);
run('pnpm', ['run', 'build'], out);
if (!existsSync(join(out, 'public/build/manifest.json'))) { console.error('public/build/manifest.json ができませんでした'); process.exit(1); }
rmSync(join(out, 'node_modules'), { recursive: true, force: true });
// ビルドの途中で書かれる手元だけのファイルを配らない。
for (const rel of ['.env', 'bootstrap/cache/config.php', 'storage/logs/laravel.log']) rmSync(join(out, rel), { force: true });
console.log(`✔ 見本サイトのもとを作りました: ${out}`);
