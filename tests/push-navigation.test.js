import test from 'node:test';
import { newMessageAlerts } from '../src/app/messageAlerts.js';

test('popup queue skips the initial history, muted or read messages and stale poll results', () => {
  const item = { id: 8, popup: true, kind: 'message', target: '#client/lead?event=id' };
  const initial = newMessageAlerts(null, [item]);
  assert.deepEqual(initial, { latest: 8, messages: [] });
  const result = newMessageAlerts(initial.latest, [
    { ...item, id: 12, popup: false }, { ...item, id: 11, read: true },
    { ...item, id: 10, target: '#chat/a?message=10' }, { ...item, id: 9 }, item
  ]);
  assert.deepEqual(result.messages.map(x => x.id), [9, 10]);
  assert.deepEqual(newMessageAlerts(result.latest, [item]), { latest: 12, messages: [] });
});
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { runInNewContext } from 'node:vm';

const source = readFileSync(new URL('../public/push-sw.js', import.meta.url), 'utf8');

test('the installed app uses the full CRM name even in compact views', () => {
  const manifest = JSON.parse(readFileSync(new URL('../public/manifest.webmanifest', import.meta.url), 'utf8'));
  assert.equal(manifest.name, 'ЭФТ CRM');
  assert.equal(manifest.short_name, manifest.name);
});

test('push opens the precise client, task and chat destination', async () => {
  const listeners = {};
  const shown = [];
  const self = {
    addEventListener: (name, callback) => { listeners[name] = callback; },
    registration: {
      scope: 'https://crm.eftsip.ru/',
      showNotification: async (title, options) => { shown.push({ title, ...options }); },
    },
  };
  runInNewContext(source, { self, URL });
  const destinations = [
    '#client/lead-1?event=event-2',
    '#task/task-1?event=answer-task-1',
    '#communications?message=message-3',
    '#chat/thread-1?message=42',
  ];
  for (const destination of destinations) {
    let pending;
    listeners.push({ data: { json: () => ({ title: 'Авито · Александр · Дом 90 м²', body: 'Сколько стоит дом 90 м²?', url: destination }) }, waitUntil: (promise) => { pending = promise; } });
    await pending;
    assert.equal(shown.at(-1).title, 'Авито · Александр · Дом 90 м²');
    assert.equal(shown.at(-1).body, 'Сколько стоит дом 90 м²?');
    assert.equal(shown.at(-1).data.url, destination);
  }
  let navigated = '';
  const clients = { matchAll: async () => [{ url: 'https://crm.eftsip.ru/#overview', navigate: async (url) => { navigated = url; }, focus: async () => {} }] };
  runInNewContext(source, { self, URL, clients });
  let pending;
  listeners.notificationclick({ notification: { data: { url: destinations[0] }, close: () => {} }, waitUntil: (promise) => { pending = promise; } });
  await pending;
  assert.equal(navigated, 'https://crm.eftsip.ru/#client/lead-1?event=event-2');
});
