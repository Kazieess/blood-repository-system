import test from 'node:test';
import assert from 'node:assert/strict';
import { readFile, access } from 'node:fs/promises';
import { resolve, dirname } from 'node:path';
import { fileURLToPath } from 'node:url';

const root = fileURLToPath(new URL('../', import.meta.url));
test('public and staff pages reference existing stylesheets and scripts', async () => {
  for (const entry of ['index.html', 'connected.html', 'availability.html', 'recovery.html']) {
    const html = await readFile(resolve(root, entry), 'utf8');
    const links = [...html.matchAll(/(?:href|src)="([^"#]+\.(?:css|js))"/g)].map(match => match[1]);
    assert.ok(links.length >= 3);
    for (const path of links) { assert.ok(!path.startsWith('http')); await access(resolve(root, path.replace(/^\//, ''))); }
    assert.ok(html.includes('css/styles.css')); if (entry === 'connected.html') assert.ok(html.includes('css/experience.css'));
  }
});
test('the connected entry dependency graph never imports the fictional donor store', async () => {
  const visited = new Set();
  async function inspect(path) {
    if (visited.has(path)) return; visited.add(path);
    assert.ok(!['data.js', 'model.js', 'views.js', 'operations.js'].some(name => path.endsWith('/' + name) || path.endsWith('\\' + name)), path);
    const source = await readFile(path, 'utf8');
    for (const match of source.matchAll(/(?:from\s+|import\s*)['"](\.\.?\/[^'"]+\.js)['"]/g)) await inspect(resolve(dirname(path), match[1]));
  }
  await inspect(resolve(root, 'src/connected.js'));
  assert.ok([...visited].some(path => path.endsWith('workspace.js')));
  assert.ok([...visited].some(path => path.endsWith('api.js')));
});

test('every public entry uses the same navigation and shared layout stylesheet', async () => {
  for (const entry of ['index', 'availability', 'recovery', 'connected']) {
    const html = await readFile(resolve(root, entry + '.html'), 'utf8');
    const styles = [...html.matchAll(/<link rel="stylesheet" href="([^"]+)"/g)];
    assert.equal(styles.at(-1)[1], '/css/site-layout.css', entry);
    const nav = html.match(/<nav aria-label="Public navigation">([\s\S]*?)<\/nav>/)[1];
    assert.deepEqual([...nav.matchAll(/href="([^"]+)"/g)].map(link => link[1]), ['/', '/availability', '/workspace'], entry);
    assert.match(html, /<footer class="site-footer">/, entry);
  }
});