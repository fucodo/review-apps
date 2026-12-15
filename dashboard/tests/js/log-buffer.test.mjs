// Run with: node --test tests/js/
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { LogBuffer, displayWidth, formatLine, splitNdjson, visibleRange } from '../../public/log-buffer.js';

const line = (text, ts = '2026-12-15T10:00:00.000000001Z', stream = 'stdout') => ({ ts, stream, text });

test('formatLine adds the timestamp like docker logs -t', () => {
  assert.equal(formatLine(line('hello'), false), 'hello');
  assert.equal(formatLine(line('hello'), true), '2026-12-15T10:00:00.000000001Z hello');
  assert.equal(formatLine(line('no ts', ''), true), 'no ts');
});

test('displayWidth expands tabs to the next tab stop', () => {
  assert.equal(displayWidth('abc'), 3);
  assert.equal(displayWidth('\tx'), 5);
  assert.equal(displayWidth('ab\tx'), 5);
});

test('splitNdjson keeps an incomplete line for the next chunk', () => {
  assert.deepEqual(splitNdjson('{"a":1}\n{"b":2}\n{"c"'), { lines: ['{"a":1}', '{"b":2}'], rest: '{"c"' });
  assert.deepEqual(splitNdjson('{"a":1}\n'), { lines: ['{"a":1}'], rest: '' });
  assert.deepEqual(splitNdjson('partial'), { lines: [], rest: 'partial' });
  assert.deepEqual(splitNdjson('\n\n'), { lines: [], rest: '' });
});

test('visibleRange covers the viewport plus overscan and stays within bounds', () => {
  assert.deepEqual(visibleRange(1000, 0, 180, 18, 5), { first: 0, last: 15 });
  assert.deepEqual(visibleRange(1000, 1800, 180, 18, 5), { first: 95, last: 115 });
  assert.deepEqual(visibleRange(100, 1790, 180, 18, 5), { first: 94, last: 100 });
  assert.deepEqual(visibleRange(0, 0, 180, 18), { first: 0, last: 0 });
});

test('a huge log only ever renders a small window', () => {
  const buffer = new LogBuffer(1_000_000);
  buffer.append(Array.from({ length: 500_000 }, (_, i) => line(`line ${i}`)));
  const { first, last } = visibleRange(buffer.view.length, 250_000 * 18, 900, 18);
  assert.ok(last - first <= 110, `renders ${last - first} lines`);
  assert.equal(buffer.view[first + 30].text, 'line 250000');
});

test('append drops the oldest lines beyond max and reports how many left the view', () => {
  const buffer = new LogBuffer(5);
  assert.equal(buffer.append([1, 2, 3].map((i) => line(`l${i}`))), 0);
  assert.equal(buffer.append([4, 5, 6, 7].map((i) => line(`l${i}`))), 2);
  assert.deepEqual(buffer.lines.map((l) => l.text), ['l3', 'l4', 'l5', 'l6', 'l7']);
  assert.deepEqual(buffer.view.map((l) => l.text), ['l3', 'l4', 'l5', 'l6', 'l7']);
});

test('dropped lines outside the filter do not count as removed from the view', () => {
  const buffer = new LogBuffer(3);
  buffer.append([line('error a'), line('info b'), line('info c')]);
  buffer.setFilter('ERROR');
  assert.equal(buffer.append([line('info d')]), 1); // "error a" dropped
  assert.equal(buffer.append([line('info e')]), 0); // "info b" was not in the view
  assert.deepEqual(buffer.view, []);
});

test('setFilter matches case-insensitively and new lines respect it', () => {
  const buffer = new LogBuffer();
  buffer.append([line('GET /a 200'), line('POST /b 500'), line('GET /c 500')]);
  buffer.setFilter('  get ');
  assert.deepEqual(buffer.view.map((l) => l.text), ['GET /a 200', 'GET /c 500']);
  buffer.append([line('get /d 200'), line('PUT /e')]);
  assert.deepEqual(buffer.view.map((l) => l.text), ['GET /a 200', 'GET /c 500', 'get /d 200']);
  buffer.setFilter('');
  assert.equal(buffer.view.length, 5);
});

test('maxWidth follows the view', () => {
  const buffer = new LogBuffer();
  buffer.append([line('short'), line('a much longer line')]);
  assert.equal(buffer.maxWidth, 18);
  buffer.setFilter('short');
  assert.equal(buffer.maxWidth, 5);
});

test('lastTs is the newest timestamp, where the live stream continues', () => {
  const buffer = new LogBuffer();
  assert.equal(buffer.lastTs, '');
  buffer.append([line('a', '2026-12-15T10:00:01Z'), line('continued', '')]);
  assert.equal(buffer.lastTs, '2026-12-15T10:00:01Z');
});

test('text() exports the filtered view for the download', () => {
  const buffer = new LogBuffer();
  buffer.append([line('one', 'T1'), line('two', 'T2')]);
  assert.equal(buffer.text(false), 'one\ntwo\n');
  assert.equal(buffer.text(true), 'T1 one\nT2 two\n');
  buffer.setFilter('two');
  assert.equal(buffer.text(false), 'two\n');
  buffer.replace([line('three')]);
  assert.equal(buffer.text(false), '');  // filter "two" still active
});
