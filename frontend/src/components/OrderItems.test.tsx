import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { OrderItems } from './OrderItems';

describe('OrderItems', () => {
  it('lists each domain on its own line', () => {
    render(<OrderItems domains={['a.com', 'b.ng']} />);
    expect(screen.getAllByRole('listitem').map((li) => li.textContent)).toEqual(['a.com', 'b.ng']);
  });

  it('shows the first three and how many more', () => {
    render(<OrderItems domains={['a.com', 'a.org', 'a.ng', 'a.it.com', 'a.net']} />);
    expect(screen.getAllByRole('listitem').map((li) => li.textContent)).toEqual(['a.com', 'a.org', 'a.ng', '+2 more']);
    expect(screen.getByRole('list', { name: '5 domains' })).toBeInTheDocument();
  });
});
