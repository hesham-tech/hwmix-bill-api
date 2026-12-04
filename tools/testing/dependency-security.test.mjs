import test from 'node:test';
import assert from 'node:assert/strict';
import { createServer as httpServer } from 'node:http';
import { once } from 'node:events';
import { mkdtemp, mkdir, writeFile, rm, realpath } from 'node:fs/promises';
import { join, dirname, basename } from 'node:path';
import { tmpdir } from 'node:os';
import axios from 'axios';
import { createServer } from 'vite';
import postcss from 'postcss';

async function removeFixture(directory, prefix) {
  const resolved = await realpath(directory);
  assert.equal(dirname(resolved), await realpath(tmpdir()));
  assert.ok(basename(resolved).startsWith(prefix));
  await rm(resolved, { recursive: true, force: true });
}

async function listen(t, handler) {
  const server = httpServer(handler); server.listen(0, '127.0.0.1'); await once(server, 'listening');
  t.after(() => new Promise(resolve => { server.closeAllConnections(); server.close(resolve); }));
  return `http://127.0.0.1:${server.address().port}`;
}

test('HTTP requests preserve JSON and multipart data on a loopback-only fixture', async t => {
  const origin = await listen(t, async (req, res) => {
    const chunks = []; for await (const chunk of req) chunks.push(chunk);
    res.setHeader('Content-Type', 'application/json');
    res.end(JSON.stringify({ path: req.url, auth: req.headers.authorization, type: req.headers['content-type'], body: Buffer.concat(chunks).toString() }));
  });
  const client = axios.create({ baseURL: origin, proxy: false, headers: { Authorization: 'Bearer fixture-only' } });
  const json = await client.post('/json', { name: 'منتج' });
  assert.equal(json.data.auth, 'Bearer fixture-only'); assert.deepEqual(JSON.parse(json.data.body), { name: 'منتج' });
  const data = new FormData(); data.append('file', new Blob(['fixture-csv']), 'fixture.csv');
  const upload = await client.post('/upload', data);
  assert.match(upload.data.type, /^multipart\/form-data; boundary=/);
  assert.match(upload.data.body, /fixture-csv/); assert.match(upload.data.body, /filename="fixture.csv"/);
});

test('HTTP redirect drops credentials on another loopback origin and enforces response size', async t => {
  let forwarded;
  const destination = await listen(t, (req, res) => { forwarded = req.headers; res.end('ok'); });
  const origin = await listen(t, (req, res) => {
    if (req.url === '/redirect') { res.writeHead(302, { Location: destination }); res.end(); }
    else res.end('x'.repeat(8192));
  });
  await axios.get(origin + '/redirect', { proxy: false, headers: { Authorization: 'Bearer fixture-only', Cookie: 'fixture=session' } });
  assert.equal(forwarded.authorization, undefined); assert.equal(forwarded.cookie, undefined);
  await assert.rejects(axios.get(origin + '/large', { proxy: false, maxContentLength: 1024 }), /maxContentLength/);
});

test('Vite denies fixture files outside its root and environment-file query variants', async t => {
  const directory = await realpath(await mkdtemp(join(tmpdir(), 'hwnix-vite-security-')));
  const root = join(directory, 'app'); await mkdir(root);
  const outside = join(directory, 'outside.txt');
  await writeFile(outside, 'OUTSIDE-FIXTURE-CANARY');
  await writeFile(join(root, '.env'), 'ENV-FIXTURE-CANARY');
  await writeFile(join(root, 'allowed.txt'), 'ALLOWED-FIXTURE');
  const server = await createServer({ configFile: false, envFile: false, root, cacheDir: join(directory, 'cache'),
    logLevel: 'silent', optimizeDeps: { noDiscovery: true }, server: { host: '127.0.0.1', port: 0, fs: { strict: true, allow: [root] }, watch: null } });
  t.after(async () => { await server.close(); await removeFixture(directory, 'hwnix-vite-security-'); });
  await server.listen(); const origin = `http://127.0.0.1:${server.httpServer.address().port}`;
  assert.equal(await (await fetch(origin + '/allowed.txt')).text(), 'ALLOWED-FIXTURE');
  for (const url of [`/@fs/${outside.replaceAll('\\', '/')}?raw`, '/.env?raw', '/.env?raw??', '/.env?import&raw??', '/.env?inline&import']) {
    const response = await fetch(origin + url); const body = await response.text();
    assert.ok([403, 404].includes(response.status), `${url}: ${response.status}`);
    assert.ok(!body.includes('OUTSIDE-FIXTURE-CANARY') && !body.includes('ENV-FIXTURE-CANARY'));
  }
});


test('PostCSS does not disclose an untrusted external previous source map', async t => {
  const directory = await realpath(await mkdtemp(join(tmpdir(), 'hwnix-css-map-')));
  t.after(() => removeFixture(directory, 'hwnix-css-map-'));
  const path = join(directory, 'fixture.map');
  await writeFile(path, JSON.stringify({ version: 3, sources: ['fixture.txt'], sourcesContent: ['PRIVATE-MAP-CANARY'], names: [], mappings: 'AAAA' }));
  const css = '.rtl { direction: rtl; } /*# sourceMappingURL=' + path.replaceAll('\\', '/') + ' */';
  const result = await postcss([]).process(css, { from: undefined, map: { inline: false, annotation: false } });
  assert.ok(!result.map.toString().includes('PRIVATE-MAP-CANARY'));
  assert.ok(result.css.includes('direction: rtl'));
});
