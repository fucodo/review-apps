/**
 * <review-logs token="…" containers="/api/logs/containers" logs="/api/logs" stream="/api/logs/stream" renew="/api/logs/token">
 *
 * Shows the logs of the containers of one card, like `docker logs -t`: the last N lines, then
 * (with "Follow") new lines live like `docker logs -f`. The live stream (NDJSON) is read with
 * fetch(), because EventSource can't send the token header; it ends after a few minutes or when
 * the container stops and is reopened from the last line seen. If streaming keeps failing
 * (e.g. a buffering proxy), the page falls back to fetching new lines every few seconds.
 * The short-lived token is sent as X-Review-Token and renewed before it expires.
 * Colors come from the page via CSS custom properties (--fg, --muted, --line, …).
 */

const STYLE = `
  :host { display:flex; flex-direction:column; gap:10px; min-height:0; }
  .bar { display:flex; flex-wrap:wrap; align-items:center; gap:8px 16px; font-size:.9rem; }
  select, button { font:inherit; color:var(--fg); background:var(--card); border:1px solid var(--line); border-radius:6px; padding:3px 8px; }
  button { cursor:pointer; }
  button:hover { border-color:var(--muted); }
  label { display:inline-flex; align-items:center; gap:5px; white-space:nowrap; }
  .status { color:var(--muted); margin-left:auto; }
  .status.error { color:var(--bad); }
  pre { flex:1; min-height:200px; margin:0; overflow:auto; padding:10px 12px; background:var(--card); border:1px solid var(--line); border-radius:8px;
        font:12.5px/1.45 ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; white-space:pre-wrap; overflow-wrap:anywhere; tab-size:4; }
  .empty { color:var(--muted); }
`;

const POLL_SECONDS = 3;
const STREAM_FAILURES_BEFORE_POLLING = 3;
const MAX_LINES = 20000;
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
  #lines = [];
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
    ui.status = h('span', { class: 'status', role: 'status' });
    ui.pre = h('pre', { tabindex: '0' });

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
      this.#renderAll();
    });
    ui.follow.addEventListener('change', () => {
      prefs.set('follow', ui.follow.checked);
      ui.follow.checked ? this.#follow() : this.#stopPolling();
    });
    ui.reload.addEventListener('click', () => this.#start());

    this.attachShadow({ mode: 'open' }).append(
      h('style', {}, STYLE),
      h('div', { class: 'bar' },
        ui.select, ui.tail,
        h('label', {}, ui.timestamps, 'Timestamps'),
        h('label', {}, ui.follow, 'Follow'),
        ui.reload, ui.status),
      ui.pre,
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
    const since = this.#lines.at(-1)?.ts;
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
      this.#status(`live · ${this.#lines.length} lines`);
      const reader = res.body.pipeThrough(new TextDecoderStream()).getReader();
      let buffer = '';
      for (;;) {
        const { value, done } = await reader.read();
        if (done) break;
        buffer += value;
        const parts = buffer.split('\n');
        buffer = parts.pop();
        for (const part of parts) {
          if (!part) continue;
          const msg = JSON.parse(part);
          if (msg.lines) {
            this.#append(msg.lines);
            this.#streamFailures = 0;
          }
          if (msg.end) end = msg.end;
          const state = msg.state && msg.state !== 'running' ? ` · container ${msg.state}` : '';
          if (msg.lines || msg.state) this.#status(`live · ${this.#lines.length} lines${state}`);
        }
      }
      if (!end) throw new Error('stream interrupted');
    } catch (e) {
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
    if (abort.signal.aborted) return;

    // Reopen: right away after the time limit, after a pause if the container stopped or on errors
    let delay = 0;
    if (end === 'container stopped') {
      delay = 5000;
      this.#status(`${this.#lines.length} lines · container stopped, waiting for it to start`);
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
      this.#lines = [];
      this.#ui.pre.replaceChildren(h('span', { class: 'empty' }, 'No containers found for this environment.'));
      this.#status('');
      return;
    }
    this.#load();
  }

  /** Loads the last N lines of the selected container. */
  async #load() {
    this.#stopPolling();
    this.#lines = [];
    this.#ui.pre.replaceChildren();
    this.#status('Loading …');
    try {
      const data = await this.#api(this.getAttribute('logs'), { container: this.#ui.select.value, tail: this.#ui.tail.value });
      this.#lines = data.lines;
      this.#renderAll();
      this.#updated(data);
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
    const since = this.#lines.at(-1)?.ts;
    if (!since) {
      // Nothing to continue from yet: load the last lines again a bit later
      this.#pollTimer = setTimeout(() => this.#load(), POLL_SECONDS * 1000);
      return;
    }
    try {
      const data = await this.#api(this.getAttribute('logs'), { container: this.#ui.select.value, tail: 5000, since });
      this.#append(data.lines);
      this.#updated(data);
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

  #format(line) {
    return `${this.#ui.timestamps.checked && line.ts ? `${line.ts} ` : ''}${line.text}\n`;
  }

  #renderAll() {
    const pre = this.#ui.pre;
    if (this.#lines.length > MAX_LINES) this.#lines = this.#lines.slice(-MAX_LINES);
    if (!this.#lines.length) {
      pre.replaceChildren(h('span', { class: 'empty' }, 'No log output.'));
      return;
    }
    pre.textContent = this.#lines.map((l) => this.#format(l)).join('');
    pre.scrollTop = pre.scrollHeight;
  }

  #append(lines) {
    if (!lines.length) return;
    const pre = this.#ui.pre;
    const atBottom = pre.scrollHeight - pre.scrollTop - pre.clientHeight < 40;
    const wasEmpty = !this.#lines.length;
    this.#lines.push(...lines);
    if (wasEmpty || this.#lines.length > MAX_LINES) {
      this.#renderAll();
      return;
    }
    pre.append(lines.map((l) => this.#format(l)).join(''));
    if (atBottom) pre.scrollTop = pre.scrollHeight;
  }

  #updated(data) {
    const state = data.state && data.state !== 'running' ? ` · container ${data.state}` : '';
    this.#status(`${this.#lines.length} lines · updated ${new Date().toLocaleTimeString('en-GB')}${state}`);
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
