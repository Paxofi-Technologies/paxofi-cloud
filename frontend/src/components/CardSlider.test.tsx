import { act, fireEvent, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { CardSlider } from './CardSlider';

function device({ phone, still }: { phone: boolean; still?: boolean }) {
  vi.stubGlobal('matchMedia', (query: string) => ({ matches: query.includes('reduced-motion') ? still === true : phone, addEventListener: vi.fn(), removeEventListener: vi.fn() }));
}

/** jsdom has no layout: the row shows 200 of 400 px and each card is 100 px on from the last. */
function setup() {
  render(
    <CardSlider label="Cards" className="x" everyMs={1000}>
      <button>One</button>
      <button>Two</button>
      <button>Three</button>
    </CardSlider>,
  );
  const row = screen.getByRole('button', { name: 'One' }).parentElement as HTMLElement;
  const moves: number[] = [];
  let left = 0;
  Object.defineProperties(row, { scrollLeft: { get: () => left }, clientWidth: { value: 200 }, scrollWidth: { value: 400 } });
  row.scrollTo = ((o: ScrollToOptions) => {
    left = o.left ?? 0;
    moves.push(left);
  }) as typeof row.scrollTo;
  ['One', 'Two', 'Three'].forEach((name, i) => {
    screen.getByRole('button', { name }).getBoundingClientRect = () => ({ left: i * 100 - left }) as DOMRect;
  });
  return { row, moves };
}

const wait = (ms: number) => act(() => vi.advanceTimersByTime(ms));

describe('CardSlider', () => {
  beforeEach(() => vi.useFakeTimers());
  afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
  });

  it('moves one card at a time on a phone and starts again after the last', () => {
    device({ phone: true });
    const { moves } = setup();
    wait(4000);
    expect(moves).toEqual([100, 200, 0, 100]);
  });

  it('pauses and goes on with the button', () => {
    device({ phone: true });
    const { moves } = setup();
    fireEvent.click(screen.getByRole('button', { name: 'Pause the moving cards' }));
    wait(5000);
    expect(moves).toEqual([]);
    fireEvent.click(screen.getByRole('button', { name: 'Move the cards by themselves' }));
    wait(1000);
    expect(moves).toEqual([100]);
  });

  it.each([
    ['touched', (row: HTMLElement) => fireEvent.pointerDown(row)],
    ['used with the keyboard', (row: HTMLElement) => fireEvent.keyDown(row, { key: 'Tab' })],
  ])('stops for good once it is %s', (_, use) => {
    device({ phone: true });
    const { row, moves } = setup();
    use(row);
    wait(5000);
    expect(moves).toEqual([]);
    expect(screen.getByRole('button', { name: 'Move the cards by themselves' })).toBeInTheDocument();
  });

  it('does not start for someone who asked for less movement', () => {
    device({ phone: true, still: true });
    const { moves } = setup();
    wait(5000);
    expect(moves).toEqual([]);
  });

  it('stays still while it is scrolled out of sight', () => {
    device({ phone: true });
    const { row, moves } = setup();
    row.getBoundingClientRect = () => ({ top: -500, bottom: -300 }) as DOMRect;
    wait(3000);
    expect(moves).toEqual([]);
  });

  it('is a plain grid without controls on a computer', () => {
    device({ phone: false });
    const { moves } = setup();
    wait(3000);
    expect(moves).toEqual([]);
    expect(screen.queryByRole('button', { name: /cards/ })).toBeNull();
  });
});
