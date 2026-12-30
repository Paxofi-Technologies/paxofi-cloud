import { useEffect, useId, useLayoutEffect, useRef, useState, type ReactNode } from 'react';
import { editorNodes, parseRichText, readEditor, type Span } from '../lib/richText';
import { BoldIcon, ItalicIcon, ListIcon, NumberedListIcon } from './icons';

function words(spans: readonly Span[]): ReactNode {
  return spans.map((s, i) => {
    const text = s.italic ? <em>{s.text}</em> : s.text;
    return <span key={i}>{s.bold ? <strong>{text}</strong> : text}</span>;
  });
}

/** A formatted message (THREAT-MODEL-SUPPORT.md SU-2): made of React elements only, so markup in it stays text. */
export function RichText({ body }: { body: string }) {
  return (
    <div className="pc-richtext">
      {parseRichText(body).map((block, i) => {
        if (block.type === 'text') {
          return (
            <p key={i}>
              {block.lines.map((line, n) => (
                <span key={n}>
                  {n > 0 && '\n'}
                  {words(line)}
                </span>
              ))}
            </p>
          );
        }
        const List = block.type === 'bullets' ? 'ul' : 'ol';
        return (
          <List key={i}>
            {block.lines.map((line, n) => (
              <li key={n}>{words(line)}</li>
            ))}
          </List>
        );
      })}
    </div>
  );
}

const TOOLS = [
  { command: 'bold', label: 'Bold', icon: <BoldIcon /> },
  { command: 'italic', label: 'Italic', icon: <ItalicIcon /> },
  { command: 'insertUnorderedList', label: 'List with dots', icon: <ListIcon /> },
  { command: 'insertOrderedList', label: 'Numbered list', icon: <NumberedListIcon /> },
] as const;

export interface RichTextFieldProps {
  label: string;
  /** Text with marks, see lib/richText.ts. */
  value: string;
  onChange: (value: string) => void;
  maxLength: number;
  hint?: string | undefined;
  error?: string | undefined;
  size?: 'short' | 'long';
}

/** A message box that shows bold, italic and lists as they will look. */
export function RichTextField({ label, value, onChange, maxLength, hint, error, size = 'short' }: RichTextFieldProps) {
  const id = useId();
  const editor = useRef<HTMLDivElement>(null);
  const shown = useRef('');
  const [active, setActive] = useState<readonly string[]>([]);
  const over = value.length - maxLength;
  const problem = over > 0 ? `This is ${over} ${over === 1 ? 'character' : 'characters'} too long.` : error;

  // Only a value that did not come from typing rebuilds the box; otherwise the cursor would jump.
  useLayoutEffect(() => {
    if (value === shown.current || editor.current === null) return;
    shown.current = value;
    editor.current.replaceChildren(...editorNodes(value));
  }, [value]);

  useEffect(() => {
    const box = editor.current;
    if (box === null) return;
    // Formats we do not keep, and anything dropped in, are refused here so that the box never promises them.
    const refuse = (e: InputEvent) => {
      if ((e.inputType.startsWith('format') && e.inputType !== 'formatBold' && e.inputType !== 'formatItalic') || e.inputType === 'insertFromDrop') e.preventDefault();
    };
    const look = () => {
      if (box.contains(document.getSelection()?.anchorNode ?? null)) setActive(TOOLS.filter((t) => document.queryCommandState?.(t.command)).map((t) => t.command));
    };
    box.addEventListener('beforeinput', refuse);
    document.addEventListener('selectionchange', look);
    return () => {
      box.removeEventListener('beforeinput', refuse);
      document.removeEventListener('selectionchange', look);
    };
  }, []);

  function read() {
    if (editor.current === null) return;
    shown.current = readEditor(editor.current);
    onChange(shown.current);
  }

  function apply(command: string) {
    editor.current?.focus();
    document.execCommand?.(command);
    setActive(TOOLS.filter((t) => document.queryCommandState?.(t.command)).map((t) => t.command));
    read();
  }

  return (
    <div className={`pc-field${problem ? ' pc-field--invalid' : ''}`}>
      <span id={`${id}-label`} className="pc-field__label" onClick={() => editor.current?.focus()}>
        {label}
      </span>
      <div className="pc-input pc-editor">
        <div className="pc-editor__tools" role="group" aria-label={`Format ${label.toLowerCase()}`}>
          {TOOLS.map((tool) => (
            <button
              key={tool.command}
              type="button"
              className="pc-editor__tool"
              title={tool.label}
              aria-label={tool.label}
              aria-pressed={active.includes(tool.command)}
              // Keeps the selected words selected.
              onMouseDown={(e) => e.preventDefault()}
              onClick={() => apply(tool.command)}
            >
              {tool.icon}
            </button>
          ))}
        </div>
        <div
          ref={editor}
          className={`pc-editor__box pc-richtext pc-editor__box--${size}`}
          contentEditable
          suppressContentEditableWarning
          role="textbox"
          tabIndex={0}
          aria-multiline="true"
          aria-labelledby={`${id}-label`}
          aria-invalid={problem ? true : undefined}
          aria-describedby={[hint && `${id}-hint`, problem && `${id}-error`].filter(Boolean).join(' ') || undefined}
          onInput={read}
          onPaste={(e) => {
            // The words only: another page's colours, pictures and links stay out.
            e.preventDefault();
            document.execCommand?.('insertText', false, e.clipboardData.getData('text/plain'));
          }}
        />
      </div>
      {hint && (
        <p id={`${id}-hint`} className="pc-field__hint">
          {hint}
        </p>
      )}
      {problem && (
        <p id={`${id}-error`} className="pc-field__error">
          {problem}
        </p>
      )}
    </div>
  );
}
