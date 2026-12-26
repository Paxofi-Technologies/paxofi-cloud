const REGISTRARS: Record<string, string> = { domainnameapi: 'DomainNameAPI', namecheap: 'Namecheap', dynadot: 'Dynadot', spaceship: 'Spaceship', go54: 'go54' };

export const registrarName = (id: string): string => REGISTRARS[id] ?? id;
