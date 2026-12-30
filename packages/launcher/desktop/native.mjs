// Docker を使わずに、アプリに同梱した PHP と SQLite でサイトを作って動かす。
// 利用者にはターミナルもフォルダ選びも求めない。生の出力は画面にもログにも出さない。
import { execFile, spawn } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { existsSync } from 'node:fs';
import { chmod, cp, mkdir, readdir, readFile, realpath, rename, rm, symlink, writeFile } from 'node:fs/promises';
import { createServer } from 'node:net';
import { dirname, join } from 'node:path';
import { promisify } from 'node:util';
import { nativeLoginReset } from './login-recovery.mjs';

const exec = promisify(execFile);
export const NATIVE_MARK = '.agentcms/local/native.json';
const CREDENTIALS = '.agentcms/local/admin-credentials.json';
const LINK_RE = /^http:\/\/127\.0\.0\.1:\d+\/login\/once\/[A-Za-z0-9]{64}$/;
const FIRST_PORT = 8180;
const SERVER_INI = ['-d', 'memory_limit=512M', '-d', 'upload_max_filesize=64M', '-d', 'post_max_size=64M', '-d', 'display_errors=0', '-d', 'log_errors=1'];

/** 同梱物がそろっているときだけ、Docker なしの道を使う。 */
export function nativeRuntime(resources) {
  const php = join(resources, 'php/bin/php');
  const template = join(resources, 'site-template');
  if (!existsSync(php) || !existsSync(join(template, 'artisan')) || !existsSync(join(template, 'vendor/autoload.php'))) return null;
  // 同梱の PHP は php.ini を読まない（利用者の Mac の設定に左右されない）。
  return { php, template, args: ['-n'] };
}

export const isNativeProject = (root) => existsSync(join(root, NATIVE_MARK));
const STAGING = /^\.[^/]*\.creating-\d+$/;

/** ほかのサイトが一度でも使った番号。止まっているサイトの番号も取らない。 */
export async function reservedPorts(base) {
  const ports = new Set();
  for (const name of await readdir(base).catch(() => [])) {
    try { const { port } = await readMark(join(base, name)); if (Number.isInteger(port)) ports.add(port); continue; } catch { /* 印の無いフォルダ */ }
    // 前からある Docker 型のサイトの番号も取らない（止まっていても、起動したときにぶつかる）。
    try { const port = Number((await readFile(join(base, name, '.env'), 'utf8')).match(/^APP_PORT=(\d+)$/m)?.[1]); if (Number.isInteger(port) && port > 0) ports.add(port); } catch { /* .env が無い */ }
  }
  return ports;
}

/**
 * 作っている途中でアプリが落ちたときの作りかけを片付ける。
 * 消すのは、このアプリが作った印があって、まだ作り終えていないものだけ（利用者のデータはまだ無い）。
 */
export async function cleanupUnfinished(home) {
  const base = join(home, 'SiteGrowKit Projects');
  for (const name of await readdir(base).catch(() => [])) {
    const path = join(base, name);
    if (STAGING.test(name)) { await rm(path, { recursive: true, force: true }); continue; }
    try { if ((await readMark(path)).state === 'creating') await rm(path, { recursive: true, force: true }); } catch { /* 印の無いフォルダは触らない */ }
  }
}

/** .env の1行を差し替える。無ければ末尾に足す。 */
export function setEnv(text, key, value) {
  const line = `${key}=${value}`;
  const pattern = new RegExp(`^${key}=.*$`, 'm');
  return pattern.test(text) ? text.replace(pattern, () => line) : `${text.replace(/\n*$/, '\n')}${line}\n`;
}
const dropEnv = (text, key) => text.replace(new RegExp(`^${key}=.*\\n?`, 'm'), '');

function listenable(port, host) {
  return new Promise((resolve) => {
    const probe = createServer();
    probe.once('error', (error) => resolve(error.code === 'EAFNOSUPPORT' || error.code === 'EADDRNOTAVAIL'));
    probe.listen({ port, host, exclusive: true }, () => probe.close(() => resolve(true)));
  });
}
// 127.0.0.1 だけでなく、全体（0.0.0.0・::）で待ち受けている別のアプリとも取り合わない。
async function portFree(port) {
  for (const host of ['127.0.0.1', '0.0.0.0', '::']) if (!(await listenable(port, host))) return false;
  return true;
}
export async function freePort(start = FIRST_PORT, taken = new Set()) {
  for (let port = start; port < start + 200; port++) if (!taken.has(port) && await portFree(port)) return port;
  throw new Error('空いている番号が見つかりません');
}

async function nextFolder(base) {
  for (let i = 1; i < 1000; i++) {
    const name = i === 1 ? 'my-site' : `my-site-${i}`;
    if (!existsSync(join(base, name))) return join(base, name);
  }
  throw new Error('保存先の名前を決められません');
}

// 同梱の PHP だけを使う。利用者の PATH・Homebrew・設定ファイルを読まない。
function phpEnv(home) {
  return { PATH: '/usr/bin:/bin', HOME: home, LANG: 'ja_JP.UTF-8', PHP_INI_SCAN_DIR: '' };
}
async function artisan(runtime, root, home, args, timeout = 120000) {
  return exec(runtime.php, [...(runtime.args ?? []), '-d', 'memory_limit=512M', 'artisan', ...args], { cwd: root, env: phpEnv(home), timeout, maxBuffer: 4 * 1024 * 1024 });
}
/**
 * 分類の定義（content/taxonomies/）をデータへ入れる。CLI 版の `agentcms dev` と同じ命令。
 * これが無いと、ニュースの最初の記事の保存が 409 で止まる。足りない分だけを入れるので、何度流しても同じ結果になる。
 */
const syncTaxonomies = (runtime, root, home, timeout = 30000) => artisan(runtime, root, home, ['agentcms:taxonomy-sync', '--no-interaction'], timeout);
/** 前の版で作ったサイトを直すときに待つ長さ。ふだんは 1 秒かからない。固まったサイトの起動を長く待たせない。 */
export const REPAIR_TIMEOUT = 5000;
export const REPAIR_LOG = '.agentcms/local/taxonomy-sync.log';
/** 前の版で作ったサイトを直す。直せなくても、サイトの起動やログインは止めず、理由だけをサイトの中に残す。 */
async function repairTaxonomies(runtime, root, home, timeout = REPAIR_TIMEOUT) {
  const from = Date.now();
  try { await syncTaxonomies(runtime, root, home, timeout); } catch (error) {
    // 生の出力や場所は書かない。直近の 20 回だけ残す。
    const reason = error?.killed ? '時間切れ' : `失敗（終了コード ${Number.isInteger(error?.code) ? error.code : '不明'}）`;
    const line = `${new Date().toISOString()} 分類の同期: ${reason}・${Date.now() - from}ms`;
    const file = join(root, REPAIR_LOG);
    const before = (await readFile(file, 'utf8').catch(() => '')).split('\n').filter(Boolean).slice(-19);
    await writeFile(file, [...before, line].join('\n') + '\n', { mode: 0o600 }).catch(() => {});
  }
}
const readMark = async (root) => JSON.parse(await readFile(join(root, NATIVE_MARK), 'utf8'));

/**
 * 印に書いた場所と、いまの場所が違うとき（Finder で名前を変えた・動かした・複製した）に印を合わせる。
 * - 元の場所にまだサイトがある → 複製。サーバーも番号も cookie も元と分ける（元を操作しない）
 * - 元の場所に無い → 移動。前の場所を配っていたサーバーを止める（場所が変わると画像や画面の部品が 404 になる）
 */
let reconciling = Promise.resolve();
async function reconcileMark(root) {
  // 同じ親フォルダの番号を見比べるので、合わせる処理は1つずつ行う。
  const run = reconciling.then(() => reconcileOne(root));
  reconciling = run.catch(() => {});
  return run;
}
async function reconcileOne(root) {
  const mark = await readMark(root);
  const here = await realpath(root);
  if (mark.root === here) return mark;
  if (typeof mark.root !== 'string') { const next = { ...mark, root: here }; await writeMark(root, next); return next; }
  const copied = existsSync(join(mark.root, NATIVE_MARK));
  if (!copied && await ownServer(mark.pid, null, mark)) killGroup(mark.pid);
  const next = { version: mark.version, port: mark.port, root: here };
  // 複製と移動が重なる（アプリを閉じている間に複製して元の名前も変える）と、どちらが元か分からない。
  // そこで場所が変わったサイトは、毎回 cookie 名を新しくし、同じ番号の仲間がいれば番号も分ける。
  const siblings = new Set();
  for (const name of await readdir(dirname(here)).catch(() => [])) {
    const other = join(dirname(here), name);
    if (other === here) continue;
    try { const m = await readMark(other); if (Number.isInteger(m.port)) siblings.add(m.port); } catch { /* 印の無いフォルダ */ }
  }
  let env = await readFile(join(root, '.env'), 'utf8');
  if (copied || siblings.has(next.port)) {
    next.port = await freePort(FIRST_PORT, new Set([...siblings, ...await reservedPorts(dirname(here))]));
    env = setEnv(setEnv(env, 'APP_URL', `http://127.0.0.1:${next.port}`), 'APP_PORT', String(next.port));
  }
  env = setEnv(env, 'SESSION_COOKIE', `sitegrowkit_${randomBytes(6).toString('hex')}_session`);
  await writeFile(join(root, '.env'), env, { mode: 0o600 });
  await writeMark(root, next);
  return next;
}
const writeMark = (root, mark) => writeFile(join(root, NATIVE_MARK), JSON.stringify(mark) + '\n', { mode: 0o600 });

/**
 * 見本入りのサイトを1つ作る。途中で失敗したら作りかけを残さない。
 * onStep には画面に出してよい日本語だけを渡す。
 */
export async function createNativeSite({ runtime, home, onStep = () => {}, takenPorts = new Set() }) {
  const base = join(home, 'SiteGrowKit Projects');
  await mkdir(base, { recursive: true });
  const root = await nextFolder(base);
  // 写している途中のものは、点で始まる名前にして一覧に出さない。
  const staging = join(base, `.${root.split('/').at(-1)}.creating-${process.pid}`);
  let moved = false;
  try {
    onStep('サイトのファイルを用意しています');
    await cp(runtime.template, staging, { recursive: true, verbatimSymlinks: true, errorOnExist: true, force: false });
    await mkdir(join(staging, '.agentcms/local'), { recursive: true, mode: 0o700 });
    const port = await freePort(FIRST_PORT, new Set([...takenPorts, ...await reservedPorts(base)]));
    await writeMark(staging, { version: 1, port, state: 'creating' });
    await rename(staging, root);
    moved = true;
    const password = randomBytes(12).toString('base64url');
    let env = await readFile(join(root, '.env.example'), 'utf8');
    for (const key of ['DB_HOST', 'DB_PORT', 'DB_DATABASE', 'DB_USERNAME', 'DB_PASSWORD', 'DB_FORWARD_PORT']) env = dropEnv(env, key);
    for (const [key, value] of [
      ['APP_KEY', `base64:${randomBytes(32).toString('base64')}`],
      ['APP_URL', `http://127.0.0.1:${port}`], ['APP_PORT', String(port)],
      ['DB_CONNECTION', 'sqlite'], ['MAIL_MAILER', 'log'],
      // 失敗したときに英語の例外やファイルの場所を画面に出さない。1回きりのログインのため APP_ENV は local のまま。
      ['APP_DEBUG', 'false'], ['LOG_LEVEL', 'warning'],
      // このパソコンの中だけのサイトなので、2時間でログインが切れて知らないパスワードを聞かれないようにする（30日）。
      ['SESSION_LIFETIME', '43200'],
      // 127.0.0.1 の番号違いでも cookie は共有されるので、サイトごとに名前を分ける（別のサイトに入るとログアウトされるのを防ぐ）。
      ['SESSION_COOKIE', `sitegrowkit_${randomBytes(6).toString('hex')}_session`],
      ['ADMIN_EMAIL', '"admin@example.test"'], ['ADMIN_PASSWORD', password],
    ]) env = setEnv(env, key, value);
    await writeFile(join(root, '.env'), env, { mode: 0o600 });
    await writeFile(join(root, CREDENTIALS), JSON.stringify({ email: 'admin@example.test', password }) + '\n', { mode: 0o600 });
    await writeFile(join(root, 'database/database.sqlite'), '', { flag: 'wx', mode: 0o600 });
    onStep('見本のページとデータを入れています');
    await artisan(runtime, root, home, ['migrate', '--force', '--seed', '--no-interaction']);
    await syncTaxonomies(runtime, root, home);
    // storage:link と同じ置き場所へ、フォルダを動かしても切れない相対のリンクを張る。
    if (!existsSync(join(root, 'public/storage'))) await symlink('../storage/app/public', join(root, 'public/storage'));
    await chmod(join(root, 'database/database.sqlite'), 0o600);
    await writeMark(root, { version: 1, port, root: await realpath(root) });
    return { root, port };
  } catch (error) {
    await rm(staging, { recursive: true, force: true });
    // 消すのは自分が作って移したものだけ。途中で同じ名前のフォルダが現れても、利用者のものには触らない。
    if (moved) await rm(root, { recursive: true, force: true });
    throw new Error('サイトを作れませんでした。もう一度お試しください。続くときは、アプリを開き直してください', { cause: error });
  }
}

/** 動いているかを HTTP の応答だけで見る。 */
/**
 * 印の pid が、いまもこのサイトのために立てた PHP かを確かめる。
 * Mac を再起動すると pid は別のプロセスに使い回されるので、生きているだけでは止めない・稼働中と言わない。
 */
// サーバーごとの英数字の印（sgk.site=…）を引数に入れて見分ける。場所の文字列は使わない:
// Finder から起動した環境では ps が日本語のフォルダ名を化けて出し、名前を変えると場所も変わるため。
const tagOf = (mark) => (typeof mark?.tag === 'string' && /^[a-f0-9]{24}$/.test(mark.tag) ? mark.tag : null);
async function groupMembers(pgid) {
  try {
    const { stdout } = await exec('/bin/ps', ['-A', '-o', 'pid=,pgid=,command='], { timeout: 3000, maxBuffer: 8 * 1024 * 1024 });
    return stdout.split('\n').map((line) => line.trim().match(/^(\d+)\s+(\d+)\s+(.*)$/)).filter((m) => m && Number(m[2]) === pgid).map((m) => ({ pid: Number(m[1]), command: m[3] }));
  } catch { return []; }
}
/** 印の pid が、いまもこのサイトのために立てた PHP の組か（親が落ちて子だけ残っていても見つける）。 */
export async function ownServer(pid, root, mark) {
  if (!Number.isInteger(pid) || pid <= 1) return false;
  const tag = tagOf(mark ?? await readMark(root).catch(() => null));
  if (!tag) return false;
  return (await groupMembers(pid)).some((m) => m.command.includes(` -S 127.0.0.1:`) && m.command.includes(`sgk.site=${tag}`));
}
const alive = (pid) => { try { process.kill(pid, 0); return true; } catch { return false; } };
const killGroup = (pid) => { try { process.kill(-pid, 'SIGTERM'); } catch { try { process.kill(pid, 'SIGTERM'); } catch { /* 既に止まっている */ } } };
/** フォルダが消えた・名前が変わったときに、前の場所で動いていたサーバーを止める。 */
export async function stopOrphan(pid, mark) { if (mark && await ownServer(pid, null, mark)) killGroup(pid); }
export async function nativeCredential(root) {
  try {
    const value = JSON.parse(await readFile(join(root, CREDENTIALS), 'utf8'));
    return typeof value.email === 'string' && typeof value.password === 'string' ? { email: value.email, password: value.password } : null;
  } catch { return null; }
}
export async function nativeStatus(root) {
  try {
    const mark = await reconcileMark(root);
    const { port, pid } = mark;
    // 番号だけで見ると、同じ番号で動いている別のものを「稼働中」と取り違える。自分が立てたサーバーかを先に見る。
    if (!(await ownServer(pid, root, mark))) return { running: false };
    // 親だけ落ちて子が残っている組は、止めて「停止中」に戻す（番号を握ったまま残さない）。
    if (!alive(pid)) { killGroup(pid); return { running: false }; }
    // PHP が止まっても 200 を返すことがあるので、Laravel の応答確認の口を見る。
    const response = await fetch(`http://127.0.0.1:${port}/up`, { signal: AbortSignal.timeout(3000), redirect: 'manual' });
    const body = await response.text();
    return response.status === 200 && !/Fatal error|Warning<\/b>/.test(body) ? { running: true, url: `http://127.0.0.1:${port}/`, pid } : { running: false, pid };
  } catch { return { running: false }; }
}

/** PHP の組み込みサーバーで起動し、トップが 200 を返すまで待つ。 */
export async function startNativeSite({ runtime, root, home, takenPorts = new Set(), timeout = 30000, repairTimeout }) {
  const mark = await reconcileMark(root);
  await repairTaxonomies(runtime, root, home, repairTimeout);
  if ((await nativeStatus(root)).running) return { url: `http://127.0.0.1:${mark.port}/` };
  // アプリを閉じている間に名前を変えた・親が落ちた、などで残った前の組を先に止める。
  if (await ownServer(mark.pid, root, mark)) { killGroup(mark.pid); await new Promise((resolve) => setTimeout(resolve, 500)); }
  const tag = randomBytes(12).toString('hex');
  let port = mark.port;
  if (!(await portFree(port))) {
    // 別のアプリが番号を使っていたら、空いている番号へ移す。
    const base = dirname(root);
    const reserved = await reservedPorts(base); reserved.delete(port);
    port = await freePort(FIRST_PORT, new Set([...takenPorts, ...reserved]));
    let env = await readFile(join(root, '.env'), 'utf8');
    env = setEnv(setEnv(env, 'APP_URL', `http://127.0.0.1:${port}`), 'APP_PORT', String(port));
    await writeFile(join(root, '.env'), env, { mode: 0o600 });
  }
  const router = join(root, 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php');
  // 英語のエラーやファイルの場所をブラウザに出さない。router は作業フォルダを公開フォルダとして読む。
  const child = spawn(runtime.php, [...(runtime.args ?? []), ...SERVER_INI, '-d', `sgk.site=${tag}`, '-S', `127.0.0.1:${port}`, '-t', join(root, 'public'), router], {
    cwd: join(root, 'public'), env: { ...phpEnv(home), PHP_CLI_SERVER_WORKERS: '4' }, stdio: 'ignore', detached: true,
  });
  child.unref();
  await writeMark(root, { version: mark.version, port, root: mark.root, pid: child.pid, tag });
  const until = Date.now() + timeout;
  while (Date.now() < until) {
    if ((await nativeStatus(root)).running) return { url: `http://127.0.0.1:${port}/` };
    if (child.exitCode !== null) break;
    await new Promise((resolve) => setTimeout(resolve, 300));
  }
  // 応答しないサーバーを残さない（押し直すたびに増えるのを防ぐ）。
  killGroup(child.pid);
  await writeMark(root, { version: mark.version, port, root: mark.root });
  throw new Error('サイトを起動できませんでした。アプリを開き直してください');
}

export async function stopNativeSite(root) {
  // 複製のカードで「停止」を押しても、元のサイトのサーバーは止めない。
  const mark = await reconcileMark(root);
  // 組み込みサーバーは子のプロセスを持つので、まとめて止める。自分のサーバーでなければ触らない。
  if (await ownServer(mark.pid, root, mark)) killGroup(mark.pid);
  await writeMark(root, { version: mark.version, port: mark.port, root: mark.root });
}

/** 1回きりのログインリンク。この PC の同じサイト宛て以外は返さない。 */
export async function nativeLoginLink({ runtime, root, home, repairTimeout }) {
  const { port } = await reconcileMark(root);
  // アプリを新しくしても、動いたままのサイトは起動を通らない。管理画面へ入る前にも直す。
  await repairTaxonomies(runtime, root, home, repairTimeout);
  const { stdout } = await artisan(runtime, root, home, ['agentcms:login-link'], 30000);
  const last = stdout.split(/\r?\n/).map((line) => line.trim()).filter(Boolean).at(-1) ?? '';
  if (!LINK_RE.test(last) || new URL(last).port !== String(port)) throw new Error('ログイン用のリンクを作れませんでした');
  return last;
}

/** 「パスワードを忘れた」の受け口。外へメールを送らず、この PC のサイトの再設定画面を開くリンクを作る。 */
export async function nativePasswordReset({ runtime, root, home }, data) {
  const { port } = await reconcileMark(root);
  const runner = { command: runtime.php, args: [...(runtime.args ?? []), '-d', 'memory_limit=512M'], env: phpEnv(home), missing: 'サイトを起動してから、もう一度お試しください' };
  return nativeLoginReset({ root, port, runner }, data);
}
