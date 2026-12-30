import { fireEvent, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import { afterEach, describe, expect, it, vi } from 'vitest';
import { RichText, RichTextField } from './RichText';

function Form({ start = '', max = 100, onValue = () => {} }: { start?: string; max?: number; onValue?: (value: string) => void }) {
  const [value, setValue] = useState(start);
  return (
    <>
      <RichTextField
        label="Message"
        value={value}
        maxLength={max}
        onChange={(next) => {
          setValue(next);
          onValue(next);
        }}
      />
      <button type="button" onClick={() => setValue('**New**')}>
        Replace
      </button>
    </>
  );
}

describe('RichText (THREAT-MODEL-SUPPORT.md SU-2)', () => {
  it('shows formats as elements and everything else as text', () => {
    const { container } = render(<RichText body={'**Hi** _there_\n- one\n- <img src=x onerror=alert(1)>\n[x](https://evil.example)'} />);
    expect(container.querySelector('strong')).toHaveTextContent('Hi');
    expect(container.querySelector('em')).toHaveTextContent('there');
    expect(within(screen.getByRole('list')).getAllByRole('listitem')[1]).toHaveTextContent('<img src=x onerror=alert(1)>');
    expect(container.querySelector('img, a')).toBeNull();
    expect(container).toHaveTextContent('[x](https://evil.example)');
  });
});

describe('RichTextField', () => {
  afterEach(() => {
    Reflect.deleteProperty(document, 'execCommand');
  });

  it('is a labelled box that starts with the text and follows a new one', async () => {
    const user = userEvent.setup();
    render(<Form start={'**Dear** customer\n- one'} />);
    const box = screen.getByRole('textbox', { name: 'Message' });
    expect(box.querySelector('b')).toHaveTextContent('Dear');
    expect(box.querySelector('ul li')).toHaveTextContent('one');
    await user.click(screen.getByRole('button', { name: 'Replace' }));
    expect(box).toHaveTextContent(/^New$/);
  });

  it('formats the selection with the buttons, and pastes words only', async () => {
    const user = userEvent.setup();
    const command = vi.fn(() => true);
    Object.defineProperty(document, 'execCommand', { value: command, configurable: true });
    render(<Form />);
    const box = screen.getByRole('textbox', { name: 'Message' });
    for (const name of ['Bold', 'Italic', 'List with dots', 'Numbered list']) await user.click(screen.getByRole('button', { name }));
    expect(command.mock.calls).toEqual([['bold'], ['italic'], ['insertUnorderedList'], ['insertOrderedList']]);
    expect(box).toHaveFocus();
    const allowed = fireEvent.paste(box, { clipboardData: { getData: (type: string) => (type === 'text/plain' ? 'words' : '<b>words</b>') } });
    expect(allowed).toBe(false);
    expect(command).toHaveBeenLastCalledWith('insertText', false, 'words');
  });

  it('refuses formats we do not keep', () => {
    render(<Form />);
    const box = screen.getByRole('textbox', { name: 'Message' });
    const goes = (inputType: string) => box.dispatchEvent(new InputEvent('beforeinput', { inputType, cancelable: true, bubbles: true }));
    expect(['formatUnderline', 'formatFontColor', 'insertFromDrop'].map(goes)).toEqual([false, false, false]);
    expect(['formatBold', 'formatItalic', 'insertText'].map(goes)).toEqual([true, true, true]);
  });

  it('says when the text is too long', async () => {
    const user = userEvent.setup();
    const onValue = vi.fn();
    render(<Form max={5} onValue={onValue} />);
    const box = screen.getByRole('textbox', { name: 'Message' });
    await user.type(box, 'Hello!!');
    expect(onValue).toHaveBeenLastCalledWith('Hello!!');
    expect(screen.getByText('This is 2 characters too long.')).toBeInTheDocument();
    expect(box).toBeInvalid();
  });
});
