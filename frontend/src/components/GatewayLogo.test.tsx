import { render, screen } from '@testing-library/react';
import { describe, expect, it } from 'vitest';
import { isGateway } from '../lib/payments';
import { GatewayLogo, GatewayLogos } from './GatewayLogo';

describe('GatewayLogo', () => {
  it('names both providers for people who cannot see the logos', () => {
    render(<GatewayLogos />);
    expect(screen.getByRole('list', { name: 'Payment providers' })).toBeInTheDocument();
    expect(screen.getByRole('img', { name: 'Paystack' })).toBeInTheDocument();
    expect(screen.getByRole('img', { name: 'Flutterwave' })).toBeInTheDocument();
  });

  it('is silent where the name is already in the text', () => {
    render(<GatewayLogo gateway="paystack" decorative />);
    expect(screen.queryByRole('img')).not.toBeInTheDocument();
  });

  it('has a logo only for providers we use', () => {
    expect(isGateway('flutterwave')).toBe(true);
    expect(isGateway('stripe')).toBe(false);
    expect(isGateway('toString')).toBe(false);
  });
});
