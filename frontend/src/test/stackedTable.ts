import { within } from '@testing-library/react';
import { expect } from 'vitest';

/**
 * On small screens the header row is hidden and each cell shows its data-label
 * instead, so a label must always match the header above it. The first cell
 * (the row's title) and an actions column have no label.
 */
export function expectLabelledCells(table: HTMLElement) {
  const headers = within(table).getAllByRole('columnheader');
  const names = headers.map((h, i) => (i === 0 || h.querySelector('.pc-visually-hidden') ? null : h.textContent));
  const rows = within(table).getAllByRole('row').slice(1);
  expect(rows.length).toBeGreaterThan(0);
  for (const row of rows) expect([...row.children].map((cell) => cell.getAttribute('data-label'))).toEqual(names);
}
