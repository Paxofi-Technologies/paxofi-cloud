/**
 * The registrars that receive registrant contact details, and where they are
 * (provisioning PV-355, NDPA). The Privacy Policy and the notices on
 * checkout, transfer in and contact changes are written from this list.
 * RegistrantDataRecordTest fails when the server can register with a
 * registrar that is missing here.
 */
export const REGISTRARS = [
  { id: 'domainnameapi', name: 'DomainNameAPI', country: 'Turkey and the United Kingdom' },
  { id: 'namecheap', name: 'Namecheap', country: 'the United States' },
  { id: 'dynadot', name: 'Dynadot', country: 'the United States' },
  { id: 'spaceship', name: 'Spaceship', country: 'the United States' },
  { id: 'go54', name: 'go54', country: 'Nigeria' },
] as const;

/** "DomainNameAPI (Turkey and the United Kingdom), Namecheap (the United States), …, go54 (Nigeria)". */
export function registrarList(): string {
  const items = REGISTRARS.map((r) => `${r.name} (${r.country})`);
  return `${items.slice(0, -1).join(', ')} or ${items[items.length - 1]}`;
}
