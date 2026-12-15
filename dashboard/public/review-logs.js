/**
 * <review-logs token="…" containers="/api/logs/containers" logs="/api/logs" stream="/api/logs/stream" renew="/api/logs/token">
 *
 * Shows the logs of the containers of one card, like `docker logs -t`: the last N lines, then
 * (with "Follow") new lines live like `docker logs -f`. The live stream (NDJSON) is read with
 * fetch(), because EventSource can't send the token header; it ends after a few minutes or when
 * the container stops and is reopened from the last line seen. If streaming keeps failing
 * (e.g. a buffering proxy), the page falls back to fetching new lines every few seconds.
 * The short-lived token is sent as X-Review-Token and renewed before it expires.
 *
 * Any number of lines stays fast: they are kept in memory (LogBuffer) and only the lines in view
 * are in the DOM (virtual scrolling with a fixed line height, so lines don't wrap). Because the
 * browser's search only sees rendered lines, there is a filter field and a download of all lines.
 * Colors come from the page via CSS custom properties (--fg, --muted, --line, …).
 */

import { LogBuffer, TIMESTAMP_WIDTH, formatLine, splitNdjson, visibleRange } from './log-buffer.js';

const STYLE = `
  :host { display:flex; flex-direction:column; gap:10px; min-height:0; }
  .bar { display:flex; flex-wrap:wrap; align-items:center; gap:8px 16px; font-size:.9rem; }
  select, button { font:inherit; color:var(--fg); background:var(--card); border:1px solid var(--line); border-radius:6px; padding:3px 8px; }
  button { cursor:pointer; }
  button:hover { border-color:var(--muted); }
  label { display:inline-flex; align-items:center; gap:5px; white-space:nowrap; }
  .status { color:var(--muted); margin-left:auto; }
  .status.error { color:var(--bad); }
  input[type=search] { font:inherit; color:var(--fg); background:var(--card); border:1px solid var(--line); border-radius:6px; padding:3px 8px; width:12rem; }
  .viewport { flex:1; min-height:200px; position:relative; overflow:auto; background:var(--card); border:1px solid var(--line); border-radius:8px; contain:content; }
  .viewport:focus-visible { outline:2px solid var(--link); outline-offset:1px; }
  .sizer { pointer-events:none; }
  .rows { position:absolute; top:0; left:0; margin:0; padding:0 12px; min-width:100%; box-sizing:border-box; will-change:transform;
          font:12.5px/18px ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; white-space:pre; tab-size:4; }
  .empty { position:absolute; inset:10px 12px; color:var(--muted); }
`;

/** Fixed line height in px (CSS .rows), the base of the virtual scrolling. */
const LINE_HEIGHT = 18;
/** Vertical padding at the top and bottom of the log area. */
const PADDING = 10;

const POLL_SECONDS = 3;
const STREAM_FAILURES_BEFORE_POLLING = 3;
/** Lines kept in memory; older ones are dropped (100 000 × 18 px stays far below browser limits). */
const MAX_LINES = 100_000;
const TAILS = [100, 500, 1000, 5000];

function h(tag, attrs = {}, ...children) {
  const el = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (v === true) el.setAttribute(k, '');
    else if (v !== null && v !== undefined && v !== false && v !== '') el.setAttribute(k, v);
  }
  el.append(...children.filter((c) => c !== null && c !== undefined));
  return el;
}

/** Remembered per browser, but the page works without storage. */
const prefs = {
  get(key, fallback) {
    try {
      return JSON.parse(localStorage.getItem(`review-logs.${key}`)) ?? fallback;
    } catch {
      return fallback;
    }
  },
  set(key, value) {
    try {
      localStorage.setItem(`review-logs.${key}`, JSON.stringify(value));
    } catch {
      /* ignore */
    }
  },
};

class TokenError extends Error {}

class ReviewLogs extends HTMLElement {
  #token = '';
  #renewTimer = null;
  #pollTimer = null;
  #abort = null;
  #streamAbort = null;
  #streamFailures = 0;
  #polling = false;
  #containers = [];
  #buffer = new LogBuffer(MAX_LINES);
  #frame = null;
  #filterTimer = null;
  #emptyText = '';
  #live = false;
  #state = '';
  #ui = {};
  #onVisibility = () => (document.hidden ? this.#stopPolling() : this.#follow());

  constructor() {
    super();
    const ui = this.#ui;
    ui.select = h('select', { 'aria-label': 'Container' });
    ui.tail = h('select', { 'aria-label': 'Lines' }, ...TAILS.map((n) => h('option', { value: n }, `last ${n} lines`)));
    ui.timestamps = h('input', { type: 'checkbox' });
    ui.follow = h('input', { type: 'checkbox' });
    ui.reload = h('button', { type: 'button' }, 'Reload');
    ui.filter = h('input', { type: 'search', placeholder: 'Filter lines', 'aria-label': 'Filter lines' });
    ui.download = h('button', { type: 'button', title: 'Download all lines (as filtered)' }, 'Download');
    ui.status = h('span', { class: 'status', role: 'status' });
    ui.sizer = h('div', { class: 'sizer' });
    ui.rows = h('pre', { class: 'rows' });
    ui.empty = h('div', { class: 'empty' });
    ui.viewport = h('div', { class: 'viewport', tabindex: '0', role: 'log', 'aria-label': 'Log output' }, ui.sizer, ui.rows, ui.empty);

    ui.tail.value = String(prefs.get('tail', 500));
    ui.timestamps.checked = prefs.get('timestamps', false);
    ui.follow.checked = prefs.get('follow', true);

    ui.select.addEventListener('change', () => {
      history.replaceState(null, '', `#container=${encodeURIComponent(ui.select.value)}`);
      this.#load();
    });
    ui.tail.addEventListener('change', () => {
      prefs.set('tail', Number(ui.tail.value));
      this.#load();
    });
    ui.timestamps.addEventListener('change', () => {
      prefs.set('timestamps', ui.timestamps.checked);
      this.#render();
    });
    ui.follow.addEventListener('change', () => {
      prefs.set('follow', ui.follow.checked);
      ui.follow.checked ? this.#follow() : this.#stopPolling();
    });
    ui.reload.addEventListener('click', () => this.#start());
    ui.filter.addEventListener('input', () => {
      clearTimeout(this.#filterTimer);
      this.#filterTimer = setTimeout(() => {
        this.#buffer.setFilter(ui.filter.value);
        this.#render({ toBottom: true });
        this.#updated();
      }, 150);
    });
    ui.download.addEventListener('click', () => this.#download());
    ui.viewport.addEventListener('scroll', () => this.#scheduleRender(), { passive: true });
    new ResizeObserver(() => this.#scheduleRender()).observe(ui.viewport);

    this.attachShadow({ mode: 'open' }).append(
      h('style', {}, STYLE),
      h('div', { class: 'bar' },
        ui.select, ui.tail,
        h('label', {}, ui.timestamps, 'Timestamps'),
        h('label', {}, ui.follow, 'Follow'),
        ui.reload, ui.filter, ui.download, ui.status),
      ui.viewport,
    );
  }

  connectedCallback() {
    this.#token = this.getAttribute('token') ?? '';
    this.removeAttribute('token');
    this.#scheduleRenew();
    document.addEventListener('visibilitychange', this.#onVisibility);
    this.#start();
  }

  disconnectedCallback() {
    document.removeEventListener('visibilitychange', this.#onVisibility);
    clearTimeout(this.#renewTimer);
    this.#stopPolling();
  }

  // --- Token ---------------------------------------------------------------------------------

  #expiresAt() {
    try {
      const payload = this.#token.split('.')[1].replace(/-/g, '+').replace(/_/g, '/');
      return JSON.parse(atob(payload)).exp * 1000;
    } catch {
      return 0;
    }
  }

  #scheduleRenew() {
    clearTimeout(this.#renewTimer);
    const delay = Math.max(5_000, this.#expiresAt() - Date.now() - 60_000);
    this.#renewTimer = setTimeout(() => this.#renew().catch(() => {}), delay);
  }

  async #renew() {
    const res = await fetch(this.getAttribute('renew'), {
      method: 'POST',
      headers: { 'Content-Type': 'application/json', 'X-Review-Token': this.#token },
      body: '{}',
      credentials: 'same-origin',
    });
    if (!res.ok) throw new TokenError('Access expired – reload the page.');
    this.#token = (await res.json()).token;
    this.#scheduleRenew();
  }

  /** GET with the token; renews it once if the dashboard reports it as expired. */
  async #api(path, params = {}, retry = true) {
    const url = new URL(path, location.href);
    for (const [k, v] of Object.entries(params)) if (v !== null && v !== undefined && v !== '') url.searchParams.set(k, v);

    this.#abort?.abort();
    const abort = (this.#abort = new AbortController());
    const timeout = setTimeout(() => abort.abort(), 40_000);
    try {
      const res = await fetch(url, {
        headers: { Accept: 'application/json', 'X-Review-Token': this.#token },
        credentials: 'same-origin',
        cache: 'no-store',
        signal: abort.signal,
      });
      const data = await res.json().catch(() => ({}));
      if (res.status === 401 && retry) {
        await this.#renew();
        return this.#api(path, params, false);
      }
      if (res.status === 401) throw new TokenError('Access expired – reload the page.');
      if (!res.ok) throw new Error(data.error || `HTTP ${res.status}`);
      return data;
    } finally {
      clearTimeout(timeout);
    }
  }

  // --- Live stream ---------------------------------------------------------------------------

  /** Starts following: live stream, or fetching new lines periodically if streaming failed. */
  #follow() {
    this.#stopPolling();
    if (!this.#ui.follow.checked || document.hidden || !this.#ui.select.value) return;
    this.#polling ? this.#poll() : this.#stream();
  }

  async #openStream(container, retry = true) {
    const url = new URL(this.getAttribute('stream'), location.href);
    url.searchParams.set('container', container);
    const since = this.#buffer.lastTs;
    if (since) url.searchParams.set('since', since);

    const res = await fetch(url, {
      headers: { Accept: 'application/x-ndjson', 'X-Review-Token': this.#token },
      credentials: 'same-origin',
      cache: 'no-store',
      signal: this.#streamAbort.signal,
    });
    if (res.status === 401 && retry) {
      await this.#renew();
      return this.#openStream(container, false);
    }
    if (res.status === 401) throw new TokenError('Access expired – reload the page.');
    if (!res.ok || !res.body) {
      const data = await res.json().catch(() => ({}));
      throw new Error(data.error || `HTTP ${res.status}`);
    }
    return res;
  }

  async #stream() {
    const abort = (this.#streamAbort = new AbortController());
    const container = this.#ui.select.value;
    let end = null;
    try {
      const res = await this.#openStream(container);
      this.#live = true;
      this.#updated();
      const reader = res.body.pipeThrough(new TextDecoderStream()).getReader();
      let rest = '';
      for (;;) {
        const { value, done } = await reader.read();
        if (done) break;
        const split = splitNdjson(rest + value);
        rest = split.rest;
        for (const part of split.lines) {
          const msg = JSON.parse(part);
          if (msg.lines) {
            this.#append(msg.lines);
            this.#streamFailures = 0;
          }
          if (msg.state) this.#state = msg.state;
          if (msg.end) end = msg.end;
          if (msg.lines || msg.state) this.#updated();
        }
      }
      if (!end) throw new Error('stream interrupted');
    } catch (e) {
      this.#live = false;
      if (abort.signal.aborted) return;
      if (e instanceof TokenError) {
        this.#fail(e);
        return;
      }
      if (++this.#streamFailures >= STREAM_FAILURES_BEFORE_POLLING) {
        // Streaming doesn't get through (proxy, network): fetch new lines periodically instead
        this.#polling = true;
        this.#status('Live stream unavailable, refreshing every few seconds', true);
        this.#scheduleNext();
        return;
      }
      end = null;
    }
    this.#live = false;
    if (abort.signal.aborted) return;

    // Reopen: right away after the time limit, after a pause if the container stopped or on errors
    let delay = 0;
    if (end === 'container stopped') {
      delay = 5000;
      this.#status(`${this.#buffer.view.length} lines · container stopped, waiting for it to start`);
    } else if (end === null) {
      delay = 2000 * this.#streamFailures;
      this.#status(`Live stream interrupted, reconnecting …`, true);
    } else if (end !== 'time limit') {
      delay = 5000;
      this.#status(end, true);
    }
    this.#pollTimer = setTimeout(() => this.#follow(), delay);
  }

  // --- Loading -------------------------------------------------------------------------------

  async #start() {
    this.#stopPolling();
    this.#status('Loading …');
    try {
      this.#containers = (await this.#api(this.getAttribute('containers'))).containers;
    } catch (e) {
      this.#fail(e);
      return;
    }
    this.#renderSelect();
    if (!this.#containers.length) {
      this.#buffer.clear();
      this.#render({ empty: 'No containers found for this environment.' });
      this.#status('');
      return;
    }
    this.#load();
  }

  /** Loads the last N lines of the selected container. */
  async #load() {
    this.#stopPolling();
    this.#buffer.clear();
    this.#render({ empty: '' });
    this.#status('Loading …');
    try {
      const data = await this.#api(this.getAttribute('logs'), { container: this.#ui.select.value, tail: this.#ui.tail.value });
      this.#buffer.replace(data.lines);
      this.#state = data.state;
      this.#render({ toBottom: true });
      this.#updated();
    } catch (e) {
      if (e.name === 'AbortError') return;
      this.#fail(e);
      return;
    }
    this.#follow();
  }

  /** Follow without streaming: fetches only lines newer than the last one. */
  async #poll() {
    this.#stopPolling();
    if (!this.#ui.follow.checked || document.hidden || !this.#ui.select.value) return;
    const since = this.#buffer.lastTs;
    if (!since) {
      // Nothing to continue from yet: load the last lines again a bit later
      this.#pollTimer = setTimeout(() => this.#load(), POLL_SECONDS * 1000);
      return;
    }
    try {
      const data = await this.#api(this.getAttribute('logs'), { container: this.#ui.select.value, tail: 5000, since });
      this.#append(data.lines);
      this.#state = data.state;
      this.#updated();
    } catch (e) {
      if (e.name === 'AbortError') return;
      this.#fail(e);
      if (e instanceof TokenError) return;
    }
    this.#scheduleNext();
  }

  #scheduleNext() {
    clearTimeout(this.#pollTimer);
    if (this.#ui.follow.checked && !document.hidden) this.#pollTimer = setTimeout(() => this.#poll(), POLL_SECONDS * 1000);
  }

  /** Stops following (stream or periodic fetching) and any request in flight. */
  #stopPolling() {
    clearTimeout(this.#pollTimer);
    this.#pollTimer = null;
    this.#abort?.abort();
    this.#abort = null;
    this.#streamAbort?.abort();
    this.#streamAbort = null;
  }

  // --- Rendering -----------------------------------------------------------------------------

  #renderSelect() {
    const wanted = new URLSearchParams(location.hash.slice(1)).get('container') ?? this.#ui.select.value;
    const variants = [...new Set(this.#containers.map((c) => c.variant))];
    const option = (c) => h('option', { value: c.container, title: c.status },
      `${c.name} – ${c.container}${c.state === 'running' ? '' : ` (${c.state})`}`);
    this.#ui.select.replaceChildren(...(variants.length > 1
      ? variants.map((v) => h('optgroup', { label: v ? `Variant ${v}` : 'Default' },
        ...this.#containers.filter((c) => c.variant === v).map(option)))
      : this.#containers.map(option)));
    if (this.#containers.some((c) => c.container === wanted)) this.#ui.select.value = wanted;
  }

  // --- Virtual scrolling ---------------------------------------------------------------------

  #scheduleRender() {
    if (this.#frame === null) this.#frame = requestAnimationFrame(() => this.#render());
  }

  /**
   * Renders only the lines in view (plus some above and below). The sizer gives the scroll area
   * the height of all lines and the width of the longest one.
   */
  #render({ toBottom = false, empty = null } = {}) {
    if (this.#frame !== null) cancelAnimationFrame(this.#frame);
    this.#frame = null;
    const { viewport, sizer, rows } = this.#ui;
    const view = this.#buffer.view;
    const timestamps = this.#ui.timestamps.checked;

    const width = this.#buffer.maxWidth + (timestamps ? TIMESTAMP_WIDTH : 0);
    sizer.style.height = `${view.length * LINE_HEIGHT + 2 * PADDING}px`;
    sizer.style.width = `calc(${width}ch + 24px)`;
    if (toBottom) viewport.scrollTop = viewport.scrollHeight;

    const { first, last } = visibleRange(view.length, Math.max(0, viewport.scrollTop - PADDING), viewport.clientHeight, LINE_HEIGHT);
    rows.style.transform = `translateY(${PADDING + first * LINE_HEIGHT}px)`;
    let text = '';
    for (let i = first; i < last; i++) text += `${formatLine(view[i], timestamps)}\n`;
    rows.textContent = text;

    if (empty !== null) this.#emptyText = empty;
    else if (!view.length) this.#emptyText = this.#buffer.lines.length ? 'No lines match the filter.' : 'No log output.';
    this.#ui.empty.textContent = view.length ? '' : this.#emptyText;
  }

  #append(lines) {
    if (!lines.length) return;
    const viewport = this.#ui.viewport;
    const atBottom = viewport.scrollHeight - viewport.scrollTop - viewport.clientHeight < 2 * LINE_HEIGHT;
    const dropped = this.#buffer.append(lines);
    // Lines dropped at the top would shift the content: keep what the reader looks at in place
    if (dropped && !atBottom) viewport.scrollTop -= dropped * LINE_HEIGHT;
    this.#render({ toBottom: atBottom });
  }

  #download() {
    const name = `${this.#ui.select.value || 'logs'}-${new Date().toISOString().replace(/[:.]/g, '-')}.log`;
    const url = URL.createObjectURL(new Blob([this.#buffer.text(this.#ui.timestamps.checked)], { type: 'text/plain' }));
    const link = h('a', { href: url, download: name });
    this.shadowRoot.append(link);
    link.click();
    link.remove();
    setTimeout(() => URL.revokeObjectURL(url), 10_000);
  }

  #updated() {
    const { view, lines } = this.#buffer;
    const count = this.#buffer.filter ? `${view.length} of ${lines.length} lines` : `${lines.length} lines`;
    const state = this.#state && this.#state !== 'running' ? ` · container ${this.#state}` : '';
    this.#status(`${this.#live ? 'live · ' : ''}${count}${this.#live ? '' : ` · updated ${new Date().toLocaleTimeString('en-GB')}`}${state}`);
  }

  #status(text, error = false) {
    this.#ui.status.textContent = text;
    this.#ui.status.classList.toggle('error', error);
  }

  #fail(e) {
    this.#status(e.message || String(e), true);
  }
}

customElements.define('review-logs', ReviewLogs);
