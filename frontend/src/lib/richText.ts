/**
 * Formatted support messages (THREAT-MODEL-SUPPORT.md SU-2). A message is sent and
 * kept as text; a few marks in it stand for bold, italic and lists. Nothing here
 * reads or writes HTML: whatever is not one of these marks is shown as typed.
 *
 *   **bold**   _italic_   "- item"   "1. item"   a backslash keeps the next mark as typed
 */
export interface Span {
  text: string;
  bold: boolean;
  italic: boolean;
}
export type Block = { type: 'text' | 'bullets' | 'numbers'; lines: Span[][] };

const LIST = /^(- |\d{1,3}\. )/;

/** One line; a mark without its partner on the same line is ordinary text. */
export function parseLine(line: string): Span[] {
  const spans: Span[] = [];
  let bold = false;
  let italic = false;
  let text = '';
  const end = () => {
    if (text !== '') spans.push({ text, bold, italic });
    text = '';
  };
  const closes = (mark: string, from: number) => {
    for (let i = from; i < line.length; i++) {
      if (line[i] === '\\') i++;
      else if (line.startsWith(mark, i)) return true;
    }
    return false;
  };
  for (let i = 0; i < line.length; i++) {
    const c = line.charAt(i);
    if (c === '\\' && /[\\*_.-]/.test(line.charAt(i + 1))) {
      text += line.charAt(++i);
    } else if (line.startsWith('**', i) && (bold || closes('**', i + 2))) {
      end();
      bold = !bold;
      i++;
    } else if (c === '_' && (italic || closes('_', i + 1))) {
      end();
      italic = !italic;
    } else {
      text += c;
    }
  }
  end();
  return spans;
}

export function parseRichText(body: string): Block[] {
  const blocks: Block[] = [];
  for (const line of body.split('\n')) {
    const mark = LIST.exec(line)?.[0];
    const type = mark === undefined ? 'text' : mark === '- ' ? 'bullets' : 'numbers';
    const spans = parseLine(line.slice(mark?.length ?? 0));
    const last = blocks.at(-1);
    if (last?.type === type) last.lines.push(spans);
    else blocks.push({ type, lines: [spans] });
  }
  return blocks;
}

function write(spans: Span[], prefix: string): string {
  const joined: Span[] = [];
  for (const span of spans) {
    const last = joined.at(-1);
    if (last && last.bold === span.bold && last.italic === span.italic) last.text += span.text;
    else joined.push({ ...span });
  }
  const line = joined
    .map((s) => {
      const text = s.text.replace(/[\\*_]/g, '\\$&');
      const inner = s.italic ? `_${text}_` : text;
      return s.bold ? `**${inner}**` : inner;
    })
    .join('');
  // Typed by hand at the start of a line, it is not a list.
  return prefix + (prefix === '' ? line.replace(/^-(?= )/, '\\-').replace(/^(\d{1,3})\.(?= )/, '$1\\.') : line);
}

/** What the editor shows, as text with marks. Everything but words, line ends, bold, italic and lists is dropped. */
export function readEditor(root: Node): string {
  const lines: string[] = [];
  let line: Span[] | null = null;
  let list: { type: 'bullets' | 'numbers'; n: number } | null = null;
  const flush = () => {
    if (line === null) return;
    if (list === null) lines.push(write(line, ''));
    else if (line.some((s) => s.text.trim() !== '')) lines.push(write(line, list.type === 'bullets' ? '- ' : `${++list.n}. `));
    line = null;
  };
  const walk = (node: Node, bold: boolean, italic: boolean) => {
    if (node.nodeType === Node.TEXT_NODE) {
      const parts = (node.nodeValue ?? '').replace(/\u00a0/g, ' ').replace(/\u200b/g, '').split('\n');
      parts.forEach((text, i) => {
        if (i > 0) {
          line ??= [];
          flush();
        }
        if (text !== '') (line ??= []).push({ text, bold, italic });
      });
      return;
    }
    if (!(node instanceof HTMLElement)) return;
    const inside = (b = bold, i = italic) => node.childNodes.forEach((child) => walk(child, b, i));
    switch (node.tagName) {
      case 'BR':
        line ??= [];
        flush();
        return;
      case 'UL':
      case 'OL': {
        flush();
        const outer = list;
        list = { type: node.tagName === 'UL' ? 'bullets' : 'numbers', n: 0 };
        inside();
        flush();
        list = outer;
        return;
      }
      case 'DIV':
      case 'P':
      case 'LI':
        flush();
        inside();
        flush();
        return;
      default: {
        // Browsers also write bold and italic as a style when they join two lines.
        const weight = node.style.fontWeight;
        const isBold = weight === '' ? bold || node.tagName === 'B' || node.tagName === 'STRONG' : weight === 'bold' || Number(weight) >= 600;
        const isItalic = node.style.fontStyle === '' ? italic || node.tagName === 'I' || node.tagName === 'EM' : node.style.fontStyle === 'italic';
        inside(isBold, isItalic);
      }
    }
  };
  root.childNodes.forEach((child) => walk(child, false, false));
  flush();
  return lines.join('\n');
}

/** The same text as elements for the editor, built node by node and never from HTML. */
export function editorNodes(body: string): Node[] {
  if (body === '') return [];
  const fill = (tag: string, spans: Span[]) => {
    const element = document.createElement(tag);
    for (const span of spans) {
      let node: Node = document.createTextNode(span.text);
      for (const mark of [span.italic && 'i', span.bold && 'b']) {
        if (!mark) continue;
        const wrap = document.createElement(mark);
        wrap.append(node);
        node = wrap;
      }
      element.append(node);
    }
    if (spans.length === 0) element.append(document.createElement('br'));
    return element;
  };
  return parseRichText(body).flatMap((block): Node[] => {
    if (block.type === 'text') return block.lines.map((spans) => fill('div', spans));
    const list = document.createElement(block.type === 'bullets' ? 'ul' : 'ol');
    list.append(...block.lines.map((spans) => fill('li', spans)));
    return [list];
  });
}
