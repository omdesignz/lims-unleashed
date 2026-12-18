import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';

const source = readFileSync(new URL('../../resources/js/lib/echo.js', import.meta.url), 'utf8');
let loads = 0;

/**
 * Loads resources/js/lib/echo.js against the installed laravel-echo, with a recording stand-in for
 * pusher-js and fixed Reverb settings, so the test pins what the browser asks the socket to do.
 */
async function loadSubscription() {
  const log = [];
  const pushers = [];

  class RecordingChannel {
    constructor(name) {
      this.name = name;
      this.handlers = {};
    }

    bind(event, callback) {
      log.push(`bind ${event}`);
      (this.handlers[event] ??= []).push(callback);
      return this;
    }

    bind_global(callback) {
      this.global = callback;
      return this;
    }

    unbind() {
      return this;
    }

    unbind_global() {
      return this;
    }

    emit(event, data) {
      (this.handlers[event] ?? []).forEach((callback) => callback(data));
      this.global?.(event, data);
    }
  }

  class RecordingPusher {
    constructor(key, options) {
      this.key = key;
      this.options = options;
      this.channels = {};
      this.connection = { bind() {}, socket_id: 'socket.1' };
      pushers.push(this);
    }

    subscribe(name) {
      log.push(`subscribe ${name}`);
      return (this.channels[name] ??= new RecordingChannel(name));
    }

    channel(name) {
      return this.channels[name];
    }

    unsubscribe(name) {
      log.push(`unsubscribe ${name}`);
    }

    disconnect() {
      log.push('disconnect');
    }
  }

  globalThis.__realtimeTest = {
    Pusher: RecordingPusher,
    env: { VITE_REVERB_APP_KEY: 'app-key', VITE_REVERB_HOST: 'reverb.example.test', VITE_REVERB_PORT: 8080, VITE_REVERB_SCHEME: 'https' },
  };

  const module = source
    .replace("from 'laravel-echo'", `from '${import.meta.resolve('laravel-echo')}'`)
    .replace("import Pusher from 'pusher-js'", 'const Pusher = globalThis.__realtimeTest.Pusher')
    .replaceAll('import.meta.env.', 'globalThis.__realtimeTest.env.')
    .concat(`\n// load ${++loads}\n`);

  const { subscribe } = await import(`data:text/javascript;base64,${Buffer.from(module).toString('base64')}`);

  return { subscribe, log, pushers };
}

test('a user subscribes to their own private channel on Reverb with the configured connection', async () => {
  const { subscribe, log, pushers } = await loadSubscription();

  const stop = subscribe(7, () => {}, () => {});

  assert.equal(pushers.length, 1);
  assert.equal(pushers[0].key, 'app-key');
  assert.equal(pushers[0].options.wsHost, 'reverb.example.test');
  assert.equal(pushers[0].options.wsPort, 8080);
  assert.equal(pushers[0].options.wssPort, 8080);
  assert.equal(pushers[0].options.forceTLS, true);
  assert.deepEqual(pushers[0].options.enabledTransports, ['ws', 'wss']);
  assert.ok(log.includes('subscribe private-users.7'));

  stop();
});

test('broadcast notifications and the subscription confirmation reach their callbacks', async () => {
  const { subscribe, pushers } = await loadSubscription();
  const received = [];

  const stop = subscribe(7, (notification) => received.push(notification.type), () => received.push('subscribed'));
  const channel = pushers[0].channels['private-users.7'];

  channel.emit('pusher:subscription_succeeded', {});
  channel.emit('Illuminate\\Notifications\\Events\\BroadcastNotificationCreated', { type: 'App\\Notifications\\SampleReady' });

  assert.deepEqual(received, ['subscribed', 'App\\Notifications\\SampleReady']);

  stop();
});

test('stopping the subscription leaves the channel and closes the socket', async () => {
  const { subscribe, log } = await loadSubscription();

  const stop = subscribe(7, () => {}, () => {});
  stop();

  assert.deepEqual(log.slice(-2), ['unsubscribe private-users.7', 'disconnect']);
});
