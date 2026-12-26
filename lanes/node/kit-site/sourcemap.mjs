// Source map v3 reading, just enough to map a generated position back to the
// original source FILE. Written here rather than taken from a library: the lab
// may add no third-party code without approval, and this is forty lines.
//
// Only the file matters to the lab (which package a function belongs to), so
// names are decoded past and dropped.

const BASE64 = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789+/';
const DIGIT = new Map([...BASE64].map((c, i) => [c, i]));

/**
 * Decode a `mappings` string into absolute segments, one array per generated
 * line: [generatedColumn, sourceIndex, originalLine, originalColumn]. Segments
 * that name no source (length 1) are dropped: they map to nothing.
 */
export function decodeMappings(mappings) {
  const lines = [];
  let source = 0;
  let originalLine = 0;
  let originalColumn = 0;

  for (const line of mappings.split(';')) {
    const out = [];
    let column = 0;
    if (line !== '') {
      for (const segment of line.split(',')) {
        const values = vlq(segment);
        if (values.length === 0) continue;
        column += values[0];
        if (values.length >= 4) {
          source += values[1];
          originalLine += values[2];
          originalColumn += values[3];
          out.push([column, source, originalLine, originalColumn]);
        }
      }
    }
    lines.push(out);
  }

  return lines;
}

function vlq(segment) {
  const values = [];
  let shift = 0;
  let value = 0;
  for (const c of segment) {
    const digit = DIGIT.get(c);
    if (digit === undefined) throw new Error(`invalid base64 VLQ character ${JSON.stringify(c)}`);
    value += (digit & 31) << shift;
    if (digit & 32) {
      shift += 5;
      continue;
    }
    values.push(value & 1 ? -(value >>> 1) : value >>> 1);
    value = 0;
    shift = 0;
  }
  return values;
}

const decoded = new WeakMap();

/**
 * The original position of a generated (line, column), both zero-based: the
 * last segment on that line at or before the column. Null when the line has no
 * segment that starts at or before it.
 */
export function lookup(map, line, column) {
  let lines = decoded.get(map);
  if (lines === undefined) {
    lines = decodeMappings(map.mappings ?? '');
    decoded.set(map, lines);
  }

  const segments = lines[line];
  if (!segments || segments.length === 0) return null;

  let lo = 0;
  let hi = segments.length - 1;
  let found = -1;
  while (lo <= hi) {
    const mid = (lo + hi) >> 1;
    if (segments[mid][0] <= column) {
      found = mid;
      lo = mid + 1;
    } else {
      hi = mid - 1;
    }
  }
  if (found < 0) return null;

  const [, sourceIndex, originalLine, originalColumn] = segments[found];
  const root = map.sourceRoot ? String(map.sourceRoot).replace(/\/?$/, '/') : '';
  const source = map.sources?.[sourceIndex];

  return source === undefined ? null : { source: root + source, line: originalLine, column: originalColumn };
}

/** Line starts of a text, for offset -> position; cached per text. */
const starts = new Map();

/** A V8 coverage character offset as a zero-based line and column. */
export function offsetToPosition(text, offset) {
  let lineStarts = starts.get(text);
  if (lineStarts === undefined) {
    lineStarts = [0];
    for (let i = 0; i < text.length; i++) if (text.charCodeAt(i) === 10) lineStarts.push(i + 1);
    if (starts.size > 64) starts.clear();
    starts.set(text, lineStarts);
  }

  let lo = 0;
  let hi = lineStarts.length - 1;
  while (lo < hi) {
    const mid = (lo + hi + 1) >> 1;
    if (lineStarts[mid] <= offset) lo = mid;
    else hi = mid - 1;
  }

  return { line: lo, column: offset - lineStarts[lo] };
}
