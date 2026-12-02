import { existsSync, mkdtempSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { randomBytes } from 'node:crypto';
import { spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const backend = fileURLToPath(new URL('../backend/', import.meta.url));
const portable = fileURLToPath(new URL('../.tools/php84/php.exe', import.meta.url));
const php = existsSync(portable) ? portable : 'php';
const scratch = mkdtempSync(join(tmpdir(), 'repository-availability-'));
const database = join(scratch, 'fictional.sqlite');
writeFileSync(database, '', { flag: 'wx' });
const env = {
  ...process.env, APP_ENV: 'testing', APP_DEBUG: 'false',
  APP_CONFIG_CACHE: join(scratch, 'config.php'),
  APP_KEY: 'base64:' + randomBytes(32).toString('base64'),
  DB_CONNECTION: 'sqlite', DB_DATABASE: database, DB_URL: '',
  SESSION_DRIVER: 'array', SESSION_COOKIE: 'fictional_availability_session',
  CACHE_STORE: 'array', MAIL_MAILER: 'array', QUEUE_CONNECTION: 'sync',
};
function run(args) {
  const result = spawnSync(php, args, { cwd: backend, env, stdio: 'inherit' });
  if (result.error) throw result.error;
  if (result.status !== 0) process.exit(result.status ?? 1);
}
run(['tests/fixtures/availability-preview.php']);
console.log('Fictional availability: http://127.0.0.1:8011/availability');
console.log('SQLite file:', database);
run(['-S', '127.0.0.1:8011', '-t', 'public', 'server.php']);
