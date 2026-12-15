/**
 * Log lines of the logs page, kept in memory only: the page renders just the lines in view
 * (virtual scrolling), so the number of lines doesn't affect the DOM size.
 *
 * Plain module without DOM access, tested with `node --test` (tests/js/).
 */

/** Width of a timestamp column like "2026-12-15T18:02:39.253333423Z " in characters. */
export const TIMESTAMP_WIDTH = 31;
const TAB_WIDTH = 4;

/** One line as shown, like `docker logs` (with -t: timestamp first). */
export function formatLine(line, timestamps) {
  return timestamps && line.ts ? `${line.ts} ${line.text}` : line.text;
}

/** Displayed width in characters (tabs expanded), for the horizontal scroll range. */
export function displayWidth(text) {
  let width = 0;
  for (const char of text) width += char === '\t' ? TAB_WIDTH - (width % TAB_WIDTH) : 1;
  return width;
}

/**
 * Splits received NDJSON text into complete lines and the incomplete rest, which has to wait
 * for the next chunk.
 *
 * @returns {{ lines: string[], rest: string }}
 */
export function splitNdjson(buffer) {
  const parts = buffer.split('\n');
  const rest = parts.pop();
  return { lines: parts.filter((p) => p !== ''), rest };
}

/** First and last (exclusive) index of the lines to render for a scroll position. */
export function visibleRange(count, scrollTop, viewportHeight, lineHeight, overscan = 30) {
  const first = Math.max(0, Math.floor(scrollTop / lineHeight) - overscan);
  const last = Math.min(count, Math.ceil((scrollTop + viewportHeight) / lineHeight) + overscan);
  return { first, last: Math.max(first, last) };
}

export class LogBuffer {
  /** All lines (up to max), oldest first. */
  lines = [];
  /** Lines matching the filter, a subset of `lines` in the same order. */
  view = [];
  /** Widest line of the view in characters (text only). */
  maxWidth = 0;
  #needle = '';
  #seq = 0;

  constructor(max = 100_000) {
    this.max = max;
  }

  get filter() {
    return this.#needle;
  }

  /** Timestamp of the newest line, where a live stream continues from. */
  get lastTs() {
    for (let i = this.lines.length - 1; i >= 0; i--) if (this.lines[i].ts) return this.lines[i].ts;
    return '';
  }

  clear() {
    this.lines = [];
    this.view = [];
    this.maxWidth = 0;
  }

  replace(lines) {
    this.clear();
    return this.append(lines);
  }

  /**
   * Adds lines at the end. Beyond `max`, the oldest lines are dropped.
   *
   * @returns {number} how many lines were removed from the start of the view (to keep the scroll position)
   */
  append(lines) {
    for (const { ts = '', stream = 'stdout', text = '' } of lines) {
      const line = { ts, stream, text, seq: this.#seq++ };
      this.lines.push(line);
      if (this.#matches(line)) {
        this.view.push(line);
        this.maxWidth = Math.max(this.maxWidth, displayWidth(text));
      }
    }

    if (this.lines.length <= this.max) return 0;
    this.lines.splice(0, this.lines.length - this.max);
    const oldest = this.lines[0].seq;
    let dropped = 0;
    while (dropped < this.view.length && this.view[dropped].seq < oldest) dropped++;
    this.view.splice(0, dropped);
    return dropped;
  }

  /** Case-insensitive substring filter on the text, empty shows everything. */
  setFilter(text) {
    this.#needle = text.trim().toLowerCase();
    this.view = this.#needle ? this.lines.filter((l) => this.#matches(l)) : this.lines.slice();
    this.maxWidth = this.view.reduce((max, l) => Math.max(max, displayWidth(l.text)), 0);
  }

  /** The view as text, e.g. for a download. */
  text(timestamps) {
    return this.view.map((l) => `${formatLine(l, timestamps)}\n`).join('');
  }

  #matches(line) {
    return !this.#needle || line.text.toLowerCase().includes(this.#needle);
  }
}
