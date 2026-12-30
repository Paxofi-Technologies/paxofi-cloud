import { describe, expect, it } from 'vitest';
import { editorNodes, parseLine, parseRichText, readEditor } from './richText';

const box = (...nodes: Node[]) => {
  const div = document.createElement('div');
  div.append(...nodes);
  return div;
};
/** Test input only: the page itself never builds elements from HTML. */
const html = (source: string) => {
  const div = document.createElement('div');
  div.innerHTML = source;
  return div;
};
const plain = (text: string) => ({ text, bold: false, italic: false });

describe('formatted support messages (THREAT-MODEL-SUPPORT.md SU-2)', () => {
  it('reads bold, italic and lists', () => {
    expect(parseRichText('Do **this _now_**:\n- one\n- two\n1. first')).toEqual([
      { type: 'text', lines: [[plain('Do '), { text: 'this ', bold: true, italic: false }, { text: 'now', bold: true, italic: true }, plain(':')]] },
      { type: 'bullets', lines: [[plain('one')], [plain('two')]] },
      { type: 'numbers', lines: [[plain('first')]] },
    ]);
  });

  it('leaves a mark without a partner, and markup, as typed', () => {
    for (const text of ['2 * 3', 'my_file', 'a ** b', '<b>x</b> <img src=x onerror=alert(1)>', '-5 degrees', 'C:\\temp']) {
      expect(parseLine(text)).toEqual([plain(text)]);
    }
  });

  it('gives back exactly what was in the box', () => {
    for (const text of ['', 'Hello', 'a\n\nb', '**bold** and _italic_ and **_both_**', '- one\n- **two**\n1. x\n2. y\nend', '**a**_b_']) {
      expect(readEditor(box(...editorNodes(text)))).toBe(text);
    }
  });

  it('keeps typed marks as characters', () => {
    const typed = '2*3 ** my_file_name C:\\x';
    const stored = readEditor(box(document.createTextNode(typed)));
    expect(parseLine(stored)).toEqual([plain(typed)]);
    for (const line of ['- not a list', '1. not a list']) {
      expect(parseRichText(readEditor(box(document.createTextNode(line))))).toEqual([{ type: 'text', lines: [[plain(line)]] }]);
    }
  });

  it('reads what browsers write, and drops everything else', () => {
    expect(readEditor(html('one<div>two</div><div><br></div><div>three<br></div>'))).toBe('one\ntwo\n\nthree');
    expect(readEditor(html('<p><strong>a</strong><em>b</em></p><span style="font-weight: 700">c</span><b><span style="font-weight: normal">d</span></b>'))).toBe('**a**_b_\n**c**d');
    expect(readEditor(html('<ul><li>a</li><li><br></li><li>b&nbsp;c</li></ul><ol><li>d</li><li>e</li></ol>'))).toBe('- a\n- b c\n1. d\n2. e');
    expect(readEditor(html('<a href="https://evil.example">click</a><img src="x"><h1 style="color: red">big</h1>'))).toBe('clickbig');
    expect(readEditor(html('<br>'))).toBe('');
  });
});
