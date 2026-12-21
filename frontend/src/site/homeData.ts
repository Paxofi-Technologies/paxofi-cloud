import { fetchPriceList, type PriceRow } from '../screens/DomainPriceList';

/** One price in integer minor units (kobo), first term and renewal. */
export interface PlanPrice {
  firstTerm: number;
  renewal: number;
}

/** A plan on sale from GET /api/v1/catalogue, reduced to what the homepage shows. */
export interface HomePlan {
  slug: string;
  name: string;
  description: string;
  /** NGN price per month; null when the plan is not sold monthly. */
  monthly: PlanPrice | null;
  /** NGN price per year; null when the plan is not sold yearly. */
  yearly: PlanPrice | null;
}

export interface HomeProduct {
  slug: string;
  kind: 'hosting' | 'vps';
  name: string;
  plans: HomePlan[];
}

export interface HomeData {
  /** Featured extensions with prices (DS-11), at most eight. */
  extensions: PriceRow[];
  products: HomeProduct[];
}

const isMinor = (v: unknown): v is number => typeof v === 'number' && Number.isSafeInteger(v) && v >= 0;
const text = (v: unknown, max: number): string => (typeof v === 'string' ? v.slice(0, max) : '');
const isSlug = (v: unknown): v is string => typeof v === 'string' && /^[a-z0-9-]{1,64}$/.test(v);

function cycleNgn(cycles: unknown, months: number): PlanPrice | null {
  for (const raw of Array.isArray(cycles) ? cycles : []) {
    const c = raw as Record<string, unknown>;
    if (c.months !== months) continue;
    const ngn = ((c.prices ?? {}) as Record<string, unknown>).NGN as Record<string, unknown> | undefined;
    if (ngn && isMinor(ngn.first_term) && isMinor(ngn.renewal)) return { firstTerm: ngn.first_term, renewal: ngn.renewal };
  }
  return null;
}

/**
 * Parses the public catalogue field by field (commerce threat model C-09):
 * only hosting and VPS products with well-formed slugs, names and prices are
 * kept, and every value is later rendered as text.
 */
export function parseCatalogue(body: unknown): HomeProduct[] {
  const out: HomeProduct[] = [];
  const products = ((body ?? {}) as Record<string, unknown>).products;
  for (const raw of Array.isArray(products) ? products : []) {
    const p = raw as Record<string, unknown>;
    if ((p.kind !== 'hosting' && p.kind !== 'vps') || !isSlug(p.slug)) continue;
    const plans: HomePlan[] = [];
    for (const rawPlan of Array.isArray(p.plans) ? p.plans : []) {
      const plan = rawPlan as Record<string, unknown>;
      const name = text(plan.name, 80);
      if (!isSlug(plan.slug) || name === '') continue;
      plans.push({ slug: plan.slug, name, description: text(plan.description, 240), monthly: cycleNgn(plan.cycles, 1), yearly: cycleNgn(plan.cycles, 12) });
    }
    const name = text(p.name, 80);
    if (plans.length > 0 && name !== '') out.push({ slug: p.slug, kind: p.kind, name, plans });
  }
  return out;
}

async function fetchCatalogue(fetchImpl: typeof fetch): Promise<HomeProduct[]> {
  try {
    const response = await fetchImpl('/api/v1/catalogue', { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
    return response.ok ? parseCatalogue(await response.json()) : [];
  } catch {
    return [];
  }
}

/** The homepage's live data. Either half may come back empty; the page then shows no prices for it. */
export async function fetchHomeData(fetchImpl: typeof fetch = fetch): Promise<HomeData> {
  const [prices, products] = await Promise.all([fetchPriceList({ q: '', page: 1 }, fetchImpl), fetchCatalogue(fetchImpl)]);
  return { extensions: (prices?.featured ?? []).slice(0, 8), products };
}

/** The lowest monthly first-term NGN price among a kind's plans, or null. */
export function lowestMonthly(products: HomeProduct[], kind: HomeProduct['kind']): number | null {
  let low: number | null = null;
  for (const product of products) {
    if (product.kind !== kind) continue;
    for (const plan of product.plans) {
      if (plan.monthly && (low === null || plan.monthly.firstTerm < low)) low = plan.monthly.firstTerm;
    }
  }
  return low;
}

/** The lowest one-year NGN registration price among the featured extensions, or null. */
export function lowestDomain(extensions: PriceRow[]): number | null {
  let low: number | null = null;
  for (const row of extensions) if (row.register && (low === null || row.register.ngn < low)) low = row.register.ngn;
  return low;
}

/** A same-origin search path for an extension: /search?name=yourname.<tld> (PW-6). */
export function extensionSearchPath(tld: string): string {
  return `/search?${new URLSearchParams({ name: `yourname.${tld}` }).toString()}`;
}
