export interface ParsedPdfPayload {
  name: string;
  base64: string;
  text: string;
  sizeBytes: number;
}

/**
 * Checks whether a candidate string is clean, human-readable prose or technical study text
 * rather than compressed binary or font-encoding gibberish.
 */
export function isCleanHumanText(value: string): boolean {
  const clean = value.replace(/\s+/g, ' ').trim();
  if (clean.length < 18) return false;

  for (let i = 0; i < clean.length; i += 1) {
    const code = clean.charCodeAt(i);
    if ((code < 0x20 && code !== 0x09 && code !== 0x0a && code !== 0x0d) || code === 0x7f) {
      return false;
    }
  }

  const totalLen = clean.length;
  const letters = (clean.match(/[a-zA-Z]/g) || []).length;
  const digits = (clean.match(/[0-9]/g) || []).length;
  const spaces = (clean.match(/ /g) || []).length;
  const junkSymbols = (clean.match(/[\\$^~`|[\]{}]/g) || []).length;

  if (junkSymbols >= 3 || junkSymbols / totalLen > 0.04) {
    return false;
  }

  if ((letters + digits + spaces) / totalLen < 0.72) {
    return false;
  }

  const vowels = (clean.match(/[aeiouAEIOU]/g) || []).length;
  if (letters > 0) {
    const vowelRatio = vowels / letters;
    if (vowelRatio < 0.18 || vowelRatio > 0.68) {
      return false;
    }
  }

  const realWords = clean.match(/\b[a-zA-Z]{2,}\b/g) || [];
  if (realWords.length < 3) {
    return false;
  }

  const tokens = clean.split(' ').filter(Boolean);
  if (tokens.length >= 6) {
    const singleCharTokens = tokens.filter((t) => t.replace(/[^a-zA-Z0-9]/g, '').length === 1).length;
    if (singleCharTokens / tokens.length > 0.42) {
      return false;
    }
  }

  return true;
}

async function tryInflateBytes(bytes: Uint8Array, format: 'deflate' | 'deflate-raw'): Promise<Uint8Array | null> {
  if (typeof DecompressionStream === 'undefined') return null;
  try {
    const ds = new DecompressionStream(format);
    const writer = ds.writable.getWriter();
    writer.write(bytes as unknown as BufferSource).catch(() => {});
    writer.close().catch(() => {});

    const reader = ds.readable.getReader();
    const chunks: Uint8Array[] = [];
    let total = 0;
    while (true) {
      const { done, value } = await reader.read();
      if (done) break;
      if (value) {
        chunks.push(value);
        total += value.byteLength;
        if (total > 768_000) break;
      }
    }
    const output = new Uint8Array(total);
    let offset = 0;
    for (const chunk of chunks) {
      output.set(chunk, offset);
      offset += chunk.byteLength;
    }
    return output;
  } catch {
    return null;
  }
}

function unescapePdfLiteral(str: string): string {
  // Handle UTF-16BE BOM literals (\xFE\xFF...)
  if (str.length >= 2 && str.charCodeAt(0) === 0xfe && str.charCodeAt(1) === 0xff) {
    let out = '';
    for (let i = 2; i + 1 < str.length; i += 2) {
      const code = (str.charCodeAt(i) << 8) | str.charCodeAt(i + 1);
      if (code >= 0x20 && code !== 0x7f) {
        out += String.fromCharCode(code);
      }
    }
    return out;
  }

  let out = '';
  for (let i = 0; i < str.length; i += 1) {
    const ch = str[i];
    if (ch !== '\\') {
      out += ch;
      continue;
    }
    i += 1;
    if (i >= str.length) break;
    const esc = str[i];
    if (esc === 'n') out += '\n';
    else if (esc === 'r' || esc === 't') out += ' ';
    else if (esc === 'b') out += '';
    else if (esc === 'f') out += '\n';
    else if (esc === '\r' || esc === '\n') {
      if (esc === '\r' && str[i + 1] === '\n') i += 1;
    } else if (esc >= '0' && esc <= '7') {
      let oct = esc;
      for (let j = 0; j < 2 && i + 1 < str.length && str[i + 1] >= '0' && str[i + 1] <= '7'; j += 1) {
        i += 1;
        oct += str[i];
      }
      const code = parseInt(oct, 8);
      if (code >= 0x20) out += String.fromCharCode(code);
    } else {
      out += esc;
    }
  }
  return out.replace(/[^\x20-\x7E\n\r]/g, ' ');
}

function decodeHexToUnicode(hexInput: string, cmap: Map<number, string>): string {
  const hex = hexInput.replace(/[^0-9A-Fa-f]/g, '');
  if (!hex) return '';

  // UTF-16BE BOM inside hex string
  if (hex.toUpperCase().startsWith('FEFF') && hex.length >= 8) {
    let text = '';
    for (let i = 4; i + 3 < hex.length; i += 4) {
      const cp = parseInt(hex.slice(i, i + 4), 16);
      if (cp >= 0x20 && cp !== 0x7f) {
        text += String.fromCharCode(cp);
      }
    }
    return text;
  }

  // Try 4-hex CID lookup if CMap uses 2-byte codes or string is divisible by 4 and maps nicely
  if (cmap.size > 0 && hex.length % 4 === 0) {
    let hits4 = 0;
    let out4 = '';
    const steps4 = hex.length / 4;
    for (let i = 0; i < hex.length; i += 4) {
      const code = parseInt(hex.slice(i, i + 4), 16);
      const mapped = cmap.get(code);
      if (mapped !== undefined) {
        hits4 += 1;
        out4 += mapped;
      }
    }
    if (hits4 > 0 && hits4 >= steps4 * 0.5) {
      return out4;
    }
  }

  let out = '';
  for (let i = 0; i + 1 < hex.length; i += 2) {
    const code = parseInt(hex.slice(i, i + 2), 16);
    const mapped = cmap.get(code);
    if (mapped !== undefined) {
      out += mapped;
    } else if (code >= 0x20 && code <= 0x7e) {
      out += String.fromCharCode(code);
    } else if (code === 0x09 || code === 0x0a || code === 0x0d) {
      out += ' ';
    }
  }
  return out;
}

function decodeHexCodepointSequence(hex: string): string {
  const clean = hex.replace(/[^0-9A-Fa-f]/g, '');
  if (!clean) return '';
  if (clean.length % 4 === 0) {
    let out = '';
    for (let i = 0; i + 3 < clean.length; i += 4) {
      const cp = parseInt(clean.slice(i, i + 4), 16);
      if (cp >= 0x20) out += String.fromCodePoint(cp);
    }
    if (out) return out;
  }
  let out = '';
  for (let i = 0; i + 1 < clean.length; i += 2) {
    const cp = parseInt(clean.slice(i, i + 2), 16);
    if (cp >= 0x20 && cp <= 0x7e) out += String.fromCharCode(cp);
  }
  return out;
}

function extractToUnicodeCMap(streams: string[]): Map<number, string> {
  const map = new Map<number, string>();
  for (const s of streams) {
    if (!s.includes('beginbfchar') && !s.includes('beginbfrange')) continue;

    const bfcharBlocks = s.match(/beginbfchar\s+([\s\S]*?)\s+endbfchar/g) || [];
    for (const block of bfcharBlocks) {
      const pairRegex = /<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>/g;
      let m: RegExpExecArray | null;
      while ((m = pairRegex.exec(block)) !== null) {
        const src = parseInt(m[1], 16);
        const dst = decodeHexCodepointSequence(m[2]);
        if (dst) map.set(src, dst);
      }
    }

    const bfrangeBlocks = s.match(/beginbfrange\s+([\s\S]*?)\s+endbfrange/g) || [];
    for (const block of bfrangeBlocks) {
      const lineRegex = /<([0-9A-Fa-f]+)>\s*<([0-9A-Fa-f]+)>\s*(?:<([0-9A-Fa-f]+)>|\[([\s\S]*?)\])/g;
      let m: RegExpExecArray | null;
      while ((m = lineRegex.exec(block)) !== null) {
        const start = parseInt(m[1], 16);
        const end = parseInt(m[2], 16);
        if (end - start > 512) continue;
        if (m[3]) {
          let dstCode = parseInt(m[3], 16);
          for (let c = start; c <= end; c += 1) {
            if (dstCode >= 0x20) {
              map.set(c, String.fromCodePoint(dstCode));
            }
            dstCode += 1;
          }
        } else if (m[4]) {
          const items = m[4].match(/<([0-9A-Fa-f]+)>/g) || [];
          for (let idx = 0; idx < items.length && start + idx <= end; idx += 1) {
            const dst = decodeHexCodepointSequence(items[idx].slice(1, -1));
            if (dst) map.set(start + idx, dst);
          }
        }
      }
    }
  }
  return map;
}

function parseTjArray(inner: string, cmap: Map<number, string>): string {
  let out = '';
  let i = 0;
  while (i < inner.length) {
    const ch = inner[i];
    if (ch === '(') {
      let literal = '';
      let depth = 1;
      i += 1;
      while (i < inner.length && depth > 0) {
        const c = inner[i];
        if (c === '\\' && i + 1 < inner.length) {
          literal += c + inner[i + 1];
          i += 2;
        } else if (c === '(') {
          depth += 1;
          literal += c;
          i += 1;
        } else if (c === ')') {
          depth -= 1;
          if (depth > 0) literal += c;
          i += 1;
        } else {
          literal += c;
          i += 1;
        }
      }
      out += unescapePdfLiteral(literal);
    } else if (ch === '<' && inner[i + 1] !== '<') {
      const end = inner.indexOf('>', i + 1);
      if (end === -1) break;
      out += decodeHexToUnicode(inner.slice(i + 1, end), cmap);
      i = end + 1;
    } else if ((ch === '-' || (ch >= '0' && ch <= '9')) && (i === 0 || /\s|\)|>/.test(inner[i - 1]))) {
      let numStr = ch;
      i += 1;
      while (i < inner.length && /[\d.]/.test(inner[i])) {
        numStr += inner[i];
        i += 1;
      }
      const val = parseFloat(numStr);
      if (!Number.isNaN(val) && val <= -110 && out.length > 0 && !out.endsWith(' ')) {
        out += ' ';
      }
    } else {
      i += 1;
    }
  }
  return out;
}

function extractTextFromDecodedStream(decoded: string, cmap: Map<number, string>): string[] {
  if (!decoded.includes('BT') || !decoded.includes('ET')) {
    return [];
  }

  const lines: string[] = [];
  const btBlocks = decoded.match(/BT[\s\S]*?ET/g) || [];

  for (const block of btBlocks) {
    let blockText = '';
    let lastTmY: number | null = null;
    const opRegex = /\[([\s\S]*?)\]\s*TJ|(\((?:\\.|[^\\()])*\))\s*(Tj|'|")|(<[0-9A-Fa-f\s]+>)\s*(Tj|'|")|(-?\d+(?:\.\d+)?)\s+(-?\d+(?:\.\d+)?)\s+(Td|TD)|(?:-?\d+(?:\.\d+)?\s+){4}(-?\d+(?:\.\d+)?)\s+(-?\d+(?:\.\d+)?)\s+Tm\b|\bT\*/g;
    let m: RegExpExecArray | null;

    while ((m = opRegex.exec(block)) !== null) {
      if (m[1] !== undefined) {
        blockText += parseTjArray(m[1], cmap) + ' ';
      } else if (m[2] !== undefined) {
        blockText += unescapePdfLiteral(m[2].slice(1, -1));
        if (m[3] === "'" || m[3] === '"') blockText += '\n';
      } else if (m[4] !== undefined) {
        blockText += decodeHexToUnicode(m[4].slice(1, -1), cmap);
        if (m[5] === "'" || m[5] === '"') blockText += '\n';
      } else if (m[8] !== undefined) {
        const dy = parseFloat(m[7] || '0');
        if (Math.abs(dy) >= 2) {
          blockText += '\n';
        } else if (blockText && !blockText.endsWith(' ') && !blockText.endsWith('\n')) {
          blockText += ' ';
        }
      } else if (m[10] !== undefined) {
        const y = parseFloat(m[10] || '0');
        if (lastTmY !== null && Math.abs(y - lastTmY) >= 2) {
          blockText += '\n';
        } else if (blockText && !blockText.endsWith(' ') && !blockText.endsWith('\n')) {
          blockText += ' ';
        }
        lastTmY = y;
      } else if (m[0] === 'T*') {
        blockText += '\n';
      }
    }

    for (const part of blockText.split(/\n+/)) {
      const normalized = part.replace(/\s+/g, ' ').trim();
      if (normalized.length >= 3 && /[a-zA-Z]{2,}/.test(normalized)) {
        lines.push(normalized);
      }
    }
  }

  return lines;
}

function extractPrecedingDictionary(raw: string, streamKeywordIdx: number): string {
  let end = streamKeywordIdx - 1;
  while (end >= 0 && /\s/.test(raw[end])) end -= 1;
  if (end < 1 || raw.slice(end - 1, end + 1) !== '>>') return '';

  let depth = 0;
  for (let i = end - 1; i >= 0; i -= 1) {
    if (raw[i] === '>' && raw[i - 1] === '>') {
      depth += 1;
      i -= 1;
    } else if (raw[i] === '<' && raw[i + 1] === '<') {
      depth -= 1;
      if (depth <= 0) {
        return raw.slice(i, end + 1);
      }
      i -= 1;
    }
  }
  return raw.slice(Math.max(0, end - 500), end + 1);
}

/**
 * Reads a PDF file in the browser, returning its filename, Base64 representation,
 * and verified human-readable text extracted from decompressed PDF text streams.
 */
export async function readPdfFile(file: File): Promise<ParsedPdfPayload> {
  const base64 = await new Promise<string>((resolve, reject) => {
    const reader = new FileReader();
    reader.onload = () => {
      const result = typeof reader.result === 'string' ? reader.result : '';
      const cleaned = result.replace(/^data:application\/pdf;base64,/i, '');
      resolve(cleaned);
    };
    reader.onerror = () => reject(new Error('Could not read the selected PDF file.'));
    reader.readAsDataURL(file);
  });

  let extractedText = '';
  try {
    const buffer = await file.arrayBuffer();
    const bytes = new Uint8Array(buffer);
    const decoder = new TextDecoder('latin1');
    const raw = decoder.decode(bytes);

    const decodedStreams: string[] = [];
    const streamHeaderRegex = /\bstream\r?\n/g;
    let headerMatch: RegExpExecArray | null;
    let streamCount = 0;

    while ((headerMatch = streamHeaderRegex.exec(raw)) !== null && streamCount < 400) {
      const dict = extractPrecedingDictionary(raw, headerMatch.index);
      if (/\/Subtype\s*\/Image|\/FontFile\d*|\/Type\s*\/XRef/i.test(dict)) {
        continue;
      }

      const dataStart = headerMatch.index + headerMatch[0].length;
      const endIndex = raw.indexOf('endstream', dataStart);
      if (endIndex === -1) break;

      let dataEnd = endIndex;
      if (raw[dataEnd - 1] === '\n') dataEnd -= 1;
      if (raw[dataEnd - 1] === '\r') dataEnd -= 1;

      streamHeaderRegex.lastIndex = endIndex + 9;
      if (dataEnd <= dataStart || dataEnd - dataStart > 768_000) {
        continue;
      }

      streamCount += 1;
      const streamSlice = bytes.subarray(dataStart, dataEnd);
      if (/\/FlateDecode/i.test(dict)) {
        const inflated =
          (await tryInflateBytes(streamSlice, 'deflate')) ||
          (await tryInflateBytes(streamSlice, 'deflate-raw'));
        if (!inflated) continue;
        decodedStreams.push(decoder.decode(inflated));
      } else {
        decodedStreams.push(raw.slice(dataStart, dataEnd));
      }
    }

    const cmap = extractToUnicodeCMap(decodedStreams);
    const collectedChunks: string[] = [];
    for (const ds of decodedStreams) {
      const lines = extractTextFromDecodedStream(ds, cmap);
      if (lines.length > 0) {
        collectedChunks.push(lines.join(' '));
      }
    }

    const joined = collectedChunks.join('\n');
    const rawSentences = joined
      .split(/(?<=[.!?])\s+|\n+/)
      .map((s) => s.replace(/\s+/g, ' ').trim())
      .filter((s) => isCleanHumanText(s));

    extractedText = Array.from(new Set(rawSentences)).join(' ').slice(0, 24000);
  } catch {
    extractedText = '';
  }

  return {
    name: file.name,
    base64,
    text: extractedText,
    sizeBytes: file.size,
  };
}
