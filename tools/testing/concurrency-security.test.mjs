import test from 'node:test';
import assert from 'node:assert/strict';
import { mkdtemp, writeFile, readFile, rm, realpath } from 'node:fs/promises';
import { join, dirname, delimiter, basename } from 'node:path';
import { tmpdir } from 'node:os';
import { Writable } from 'node:stream';
import { createRequire } from 'node:module';
import concurrently from 'concurrently';

const require = createRequire(import.meta.url);
const shellQuote = require(require.resolve('shell-quote', { paths: [require.resolve('concurrently')] }));

test('shell quoting keeps metacharacters and newlines as literal arguments', () => {
  const values = ['safe', 'a;b', '$(fixture)', '`fixture`', 'a\nb', '&& fixture', 'عربي'];
  assert.deepEqual(shellQuote.parse(shellQuote.quote(values)), values);
});

test('concurrently stops its owned child process when its sibling fails', { timeout: 15000 }, async t => {
  const directory = await realpath(await mkdtemp(join(tmpdir(), 'hwnix-concurrently-')));
  const fixture = join(directory, 'fixture.cjs');
  const pidFile = join(directory, 'pid');
  await writeFile(fixture, `const fs=require('node:fs');
    if(process.argv[2]==='hold'){fs.writeFileSync(process.argv[3],String(process.pid));setInterval(()=>{},1000);}
    else {const deadline=Date.now()+5000;const timer=setInterval(()=>{if(fs.existsSync(process.argv[3])){clearInterval(timer);process.exit(1);}else if(Date.now()>deadline)process.exit(2);},20);}`);
  const command = mode => `node "${fixture}" ${mode} "${pidFile}"`;
  let finished = false;
  const running = concurrently([command('hold'), command('fail')], {
    killOthersOn: ['failure'], successCondition: 'all', env: { ...process.env, PATH: dirname(process.execPath) + delimiter + process.env.PATH },
    outputStream: new Writable({ write(chunk, encoding, done) { done(); } }),
  });
  t.after(async () => {
    if (!finished) for (const child of running.commands) { try { child.kill(); } catch {} }
    const resolved = await realpath(directory);
    assert.equal(dirname(resolved), await realpath(tmpdir()));
    assert.ok(basename(resolved).startsWith('hwnix-concurrently-'));
    await rm(resolved, { recursive: true, force: true });
  });
  await assert.rejects(running.result.finally(() => { finished = true; }));
  const pid = Number(await readFile(pidFile, 'utf8'));
  assert.ok(pid > 0 && pid !== process.pid);
  assert.throws(() => process.kill(pid, 0), { code: 'ESRCH' });
});
