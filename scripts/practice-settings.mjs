import { mkdirSync, mkdtempSync, writeFileSync, existsSync, realpathSync, rmSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { basename, dirname, join } from 'node:path';
import { randomBytes } from 'node:crypto';
import { once } from 'node:events';
import { createServer } from 'node:net';
import { spawn, spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const check = process.argv.includes('--check');
const backend = fileURLToPath(new URL('../backend/', import.meta.url));
const portable = fileURLToPath(new URL('../.tools/php84/php.exe', import.meta.url));
const scratch = mkdtempSync(join(tmpdir(), 'repository-rehearsal-'));
const ownedPath = realpathSync(scratch);
const tempRoot = realpathSync(tmpdir());
process.on('exit', () => {
  if (existsSync(scratch) && realpathSync(scratch) === ownedPath && dirname(ownedPath) === tempRoot
    && basename(ownedPath).startsWith('repository-rehearsal-')) {
    rmSync(ownedPath, { recursive: true, force: true, maxRetries: 3 });
  }
});
const database = join(scratch, 'practice.sqlite');
const storage = join(scratch, 'storage');
for (const dir of ['framework/views', 'framework/cache/data', 'framework/sessions', 'app/private', 'logs']) {
  mkdirSync(join(storage, dir), { recursive: true });
}
writeFileSync(database, '', { flag: 'wx' });
const today = new Intl.DateTimeFormat('en-CA', { timeZone: 'Asia/Manila', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
function daysAgo(n) {
  const day = new Date(today + 'T00:00:00Z');
  day.setUTCDate(day.getUTCDate() - n);
  return day.toISOString().slice(0, 10);
}
const env = {
  ...process.env, APP_ENV: 'local', APP_DEBUG: 'false', APP_URL: 'http://127.0.0.1:8012',
  APP_CONFIG_CACHE: join(scratch, 'config.php'), APP_KEY: 'base64:' + randomBytes(32).toString('base64'),
  DB_CONNECTION: 'sqlite', DB_DATABASE: database, DB_URL: '', LARAVEL_STORAGE_PATH: storage,
  SESSION_DRIVER: 'database', SESSION_COOKIE: 'repository_rehearsal', SESSION_SECURE_COOKIE: 'false', SESSION_DOMAIN: '',
  CACHE_STORE: 'database', QUEUE_CONNECTION: 'sync', MAIL_MAILER: 'array',
  REPOSITORY_BACKUP_AT: '', REPOSITORY_PASSWORD_RESET_EMAIL: 'false',
  RELEASE_FORECAST_COMPONENT: 'Practice component', RELEASE_FORECAST_LOCATION: 'Practice store',
  RELEASE_FORECAST_BLOOD_TYPE: 'O+', RELEASE_FORECAST_COMPLETE_FROM: daysAgo(84), RELEASE_FORECAST_COMPLETE_THROUGH: daysAgo(1),
};
function run(args) {
  const result = spawnSync(existsSync(portable) ? portable : 'php', args, { env, cwd: backend, stdio: 'inherit' });
  if (result.error) throw result.error;
  if (result.status !== 0) process.exit(result.status ?? 1);
}
if (check) env.PRACTICE_CHECK_PASSWORD = randomBytes(32).toString('hex');
run(['tests/fixtures/practice-settings.php', check ? 'check' : 'interactive']);
if (check) await verifyWorkspace();
else {
  console.log('Practice workspace: http://127.0.0.1:8012/workspace (use a private browser window)');
  console.log('Practice staff email: practice@example.test. Stop with Ctrl+C. Each launch creates fresh fictional records.');
  run(['-S', '127.0.0.1:8012', '-t', 'public', 'server.php']);
}

async function verifyWorkspace() {
  const probe = createServer();
  await new Promise((resolve, reject) => probe.once('error', reject).listen(0, '127.0.0.1', resolve));
  const address = '127.0.0.1:' + probe.address().port;
  await new Promise(resolve => probe.close(resolve));
  const server = spawn(existsSync(portable) ? portable : 'php', ['-S', address, '-t', 'public', 'server.php'], { cwd: backend, env, stdio: 'ignore' });
  const stopped = once(server, 'exit');
  const jar = new Map();
  async function request(path, body) {
    const res = await fetch('http://' + address + path, {
      method: body ? 'POST' : 'GET',
      headers: { Accept: 'application/json', 'Content-Type': 'application/json', Cookie: [...jar.values()].join('; '),
        'X-XSRF-TOKEN': decodeURIComponent((jar.get('XSRF-TOKEN') || '').slice('XSRF-TOKEN='.length)) },
      body: body ? JSON.stringify(body) : undefined, signal: AbortSignal.timeout(10000),
    });
    for (const cookie of res.headers.getSetCookie()) {
      const pair = cookie.split(';')[0];
      jar.set(pair.split('=')[0], pair);
    }
    if (!res.ok) throw Error('Practice request failed (' + res.status + '): ' + path);
    return res;
  }
  try {
    for (let n = 0; n < 40; n++) {
      try { await request('/api/v1/health'); break; }
      catch (err) { if (server.exitCode !== null || n === 39) throw err; await new Promise(resolve => setTimeout(resolve, 150)); }
    }
    await request('/sanctum/csrf-cookie');
    await request('/api/v1/auth/login', {email: 'practice@example.test', password: env.PRACTICE_CHECK_PASSWORD});
    const alerts = await (await request('/api/v1/stock-alerts')).json();
    const fields = await (await request('/api/v1/clinical-catalog')).json();
    const forecast = await (await request('/api/v1/forecasts/releases')).json();
    if (!alerts.data.some(a => a.condition === 'out_of_stock' && a.open)
      || !fields.data.some(f => f.key === 'practice_reference') || forecast.data.status !== 'ready') {
      throw Error('Authenticated practice settings check failed.');
    }
    console.log('Verified staff sign-in, stock alert, catalog and ready forecast over HTTP.');
  } finally {
    server.kill();
    await stopped;
  }
}
