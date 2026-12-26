import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { RegistrantDataNotice } from './RegistrantDataNotice';
import { registrarList } from '../lib/registrars';

describe('RegistrantDataNotice (provisioning PV-357)', () => {
  it('says the details may leave Nigeria, names each registrar and country, and links to the Privacy Policy', () => {
    render(<RegistrantDataNotice />);

    expect(registrarList()).toBe('DomainNameAPI (Turkey and the United Kingdom), Namecheap (the United States), Dynadot (the United States), Spaceship (the United States) or go54 (Nigeria)');
    expect(screen.getByText(/may leave Nigeria/)).toHaveTextContent(registrarList());
    expect(screen.getByRole('link', { name: 'Privacy Policy' })).toHaveAttribute('href', '/legal/privacy');
  });
});
