import test from 'node:test';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import Echo from 'laravel-echo';

test('Reverb keeps private-channel auth, events and client reconnection without Socket.IO', () => {
  const require = createRequire(import.meta.url);
  assert.throws(() => require.resolve('socket.io-client'), { code: 'MODULE_NOT_FOUND' });
  const subscriptions = new Map(); const removed = []; let disconnected = 0; let connected = 0;
  const pusher = {
    connection: { socket_id: 'fixture.1' },
    subscribe(name) {
      const bindings = new Map();
      const subscription = { bindings, bind: (event, handler) => bindings.set(event, handler),
        unbind: event => bindings.delete(event), trigger() {}, bind_global() {}, unbind_global() {} };
      subscriptions.set(name, subscription); return subscription;
    },
    unsubscribe(name) { removed.push(name); subscriptions.delete(name); },
    disconnect() { disconnected++; }, connect() { connected++; },
  };
  const echo = new Echo({ broadcaster: 'reverb', key: 'fixture-key', client: pusher,
    bearerToken: 'fixture-token', namespace: false, withoutInterceptors: true });
  let received; let rejected;
  echo.private('company.1').listen('.fixture', payload => { received = payload; }).error(error => { rejected = error; });
  assert.equal(echo.connector.options.auth.headers.Authorization, 'Bearer fixture-token');
  assert.equal(echo.socketId(), 'fixture.1');
  assert.ok(subscriptions.has('private-company.1'));
  subscriptions.get('private-company.1').bindings.get('fixture')({ id: 1 });
  assert.deepEqual(received, { id: 1 });
  subscriptions.get('private-company.1').bindings.get('pusher:subscription_error')({ status: 403 });
  assert.equal(rejected.status, 403);
  echo.connector.pusher.disconnect(); echo.connector.pusher.connect();
  subscriptions.get('private-company.1').bindings.get('fixture')({ id: 2 });
  assert.deepEqual(received, { id: 2 }); assert.equal(connected, 1); assert.equal(disconnected, 1);
  echo.leave('company.1'); assert.ok(removed.includes('private-company.1'));
  echo.disconnect();
});
