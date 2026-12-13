/** How many domains an order row lists before "+N more"; the invoice lists them all. */
export const ORDER_ITEMS_SHOWN = 3;

/**
 * The domains on an order, one per line, so a long name or a long list wraps inside its table
 * column instead of stretching the table (and the page) sideways.
 */
/** `publicDomains`: the names registered without WHOIS privacy (PV-109); every other name is private. */
export function OrderItems({ domains, publicDomains }: { domains: readonly string[]; publicDomains?: readonly string[] }) {
  const shown = domains.slice(0, ORDER_ITEMS_SHOWN);
  const more = domains.length - shown.length;
  return (
    <ul className="pc-order-items" aria-label={domains.length > 1 ? `${domains.length} domains` : undefined}>
      {shown.map((domain, i) => (
        <li key={`${i}-${domain}`}>
          {domain}
          {publicDomains?.includes(domain) && <span className="pc-small pc-muted"> · WHOIS public</span>}
        </li>
      ))}
      {more > 0 && <li className="pc-order-items__more">+{more} more</li>}
    </ul>
  );
}
