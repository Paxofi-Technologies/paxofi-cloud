import flutterwave from './images/flutterwave.svg';
import paystack from './images/paystack.svg';
import { GATEWAY_LABELS, type Gateway } from '../lib/payments';

const LOGOS: Record<Gateway, { src: string; width: number; height: number }> = {
  paystack: { src: paystack, width: 550, height: 96 },
  flutterwave: { src: flutterwave, width: 576, height: 93 },
};

/**
 * A payment provider's own logo, in its own colours, for a white background.
 * `decorative` when the provider's name is already in the text beside it.
 */
export function GatewayLogo({ gateway, decorative = false }: { gateway: Gateway; decorative?: boolean }) {
  const { src, width, height } = LOGOS[gateway];
  return <img className="pc-gateway-logo" src={src} width={width} height={height} alt={decorative ? '' : GATEWAY_LABELS[gateway]} />;
}

/** Both providers, where the customer has not chosen one yet. */
export function GatewayLogos() {
  return (
    <ul className="pc-gateway-logos" aria-label="Payment providers">
      <li>
        <GatewayLogo gateway="paystack" />
      </li>
      <li>
        <GatewayLogo gateway="flutterwave" />
      </li>
    </ul>
  );
}
