/**
 * The four hosting plans the CEO approved on 28 Dec 2026 (Notion: PaxofiCloud
 * handover, "Approved hosting plans"), so staff can add each one with a
 * filled-in form instead of typing every price. Prices are before VAT and the
 * renewal price is the same as the first term. Our cost is never stored here:
 * this repository is public, so staff type it in the form.
 */
export interface StarterPlan {
  name: string;
  description: string;
  packageName: string;
  /** Minor units: kobo and cents. */
  monthly: { ngn: number; usd: number };
  annual: { ngn: number; usd: number };
}

export const STARTER_PLANS: readonly StarterPlan[] = [
  {
    name: 'Cloud Start',
    description: '1 website, 10 GB SSD, 10 mailboxes and 2 databases, with free SSL and daily backups.',
    packageName: 'cloud_start',
    monthly: { ngn: 250_000, usd: 300 },
    annual: { ngn: 2_500_000, usd: 3_000 },
  },
  {
    name: 'Cloud Grow',
    description: '3 websites, 15 GB SSD, 30 mailboxes and 10 databases, with free SSL and daily backups.',
    packageName: 'cloud_grow',
    monthly: { ngn: 450_000, usd: 500 },
    annual: { ngn: 4_500_000, usd: 5_000 },
  },
  {
    name: 'Cloud Business',
    description: '10 websites, 30 GB SSD, 100 mailboxes and 25 databases, with free SSL and daily backups.',
    packageName: 'cloud_business',
    monthly: { ngn: 850_000, usd: 900 },
    annual: { ngn: 8_500_000, usd: 9_000 },
  },
  {
    name: 'Cloud Max',
    description: '25 websites, 60 GB SSD, 250 mailboxes and 50 databases, with free SSL and daily backups.',
    packageName: 'cloud_max',
    monthly: { ngn: 1_500_000, usd: 1_500 },
    annual: { ngn: 15_000_000, usd: 15_000 },
  },
];

/** The approved plans not added yet: a plan already on that package or with that name counts as added. */
export function starterPlansToAdd(existing: readonly { name: string; packageName: string }[]): StarterPlan[] {
  const names = new Set(existing.map((p) => p.name.trim().toLowerCase()));
  const packages = new Set(existing.map((p) => p.packageName));
  return STARTER_PLANS.filter((s) => !names.has(s.name.toLowerCase()) && !packages.has(s.packageName));
}
