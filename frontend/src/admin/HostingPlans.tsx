import { useEffect, useState, type FormEvent, type ReactNode } from 'react';
import { Alert, Badge, Button, Card, Checkbox, Modal, PLAN_LABELS, PlanLabel, TextField } from '../components';
import { TagIcon } from '../components/icons';
import { formatMoney, type Currency } from '../lib/money';
import { fetchHostingPlans, moveHostingPlan, orderHostingPlans, saveHostingPlan, type HostingCycle, type HostingPlan, type HostingPlanBody, type HostingPlans, type StaffSession } from './adminApi';
import { amountToMinor } from './DomainExtensions';
import { hostingFailure } from './hostingFailure';
import { starterPlansToAdd, type StarterPlan } from './starterPlans';
import { isStepUpCode, STEP_UP_CODE_MISSING, StepUpCodeField } from './StepUpCode';

const CYCLES = [
  { cycle: 'monthly', label: 'Monthly' },
  { cycle: 'annual', label: '1 year' },
  { cycle: 'biennial', label: '2 years' },
  { cycle: 'triennial', label: '3 years' },
] as const;

const STATES: Record<string, { label: string; tone: 'neutral' | 'success' | 'info' | 'warning' }> = {
  draft: { label: 'Draft', tone: 'neutral' },
  active: { label: 'Active', tone: 'success' },
  limited: { label: 'Paused', tone: 'warning' },
  deprecated: { label: 'Closing', tone: 'warning' },
  retired: { label: 'Retired', tone: 'neutral' },
};

/** What each move does, in plain words; the server decides which are possible. */
const MOVES: Record<string, { action: string; explain: string }> = {
  active: { action: 'Make active', explain: 'The plan can be sold. Customers see it and can order it while "Hosting sales" is on.' },
  limited: { action: 'Pause', explain: 'No new orders. Customers who already have the plan keep it and can renew. You can make it active again.' },
  deprecated: { action: 'Close', explain: 'No new orders, and this cannot be undone. Customers who already have the plan keep it and can renew.' },
  retired: { action: 'Retire', explain: 'The plan ends for good: no new orders and no renewals. This cannot be undone.' },
};

const MISSING: Record<string, string> = {
  prices_incomplete: 'Prices are missing',
  cost_missing: 'Our cost is missing',
  no_open_server: 'No server is open',
  package_missing: 'An open server lacks this package',
};

const cycleLabel = (cycle: string): string => CYCLES.find((c) => c.cycle === cycle)?.label ?? cycle;
const amount = (minor: number | null, currency: Currency): string => (minor === null ? '—' : formatMoney({ minor, currency }));

/** True when a price in the cost's own currency is under the cost; other currencies are not compared. */
export function belowCost(cycle: HostingCycle): boolean {
  if (cycle.cost === null || cycle.costCurrency === null) return false;
  const prices = cycle.costCurrency === 'NGN' ? [cycle.ngnFirst, cycle.ngnRenewal] : [cycle.usdFirst, cycle.usdRenewal];
  return prices.some((price) => price !== null && cycle.cost !== null && price < cycle.cost);
}

/**
 * Hosting plans (THREAT-MODEL-HOSTING.md HO-1): the plans, their prices in
 * naira and dollars for the first term and renewals, our cost, and the package
 * on the servers. Every change needs a fresh code. Text only.
 */
export function HostingPlansPage({ session, fetchImpl }: { session: StaffSession; fetchImpl?: typeof fetch | undefined }) {
  const [data, setData] = useState<HostingPlans | 'loading' | 'failed'>('loading');
  const [version, setVersion] = useState(0);
  const [editing, setEditing] = useState<HostingPlan | 'new' | null>(null);
  const [preset, setPreset] = useState<StarterPlan | null>(null);
  const [moving, setMoving] = useState<{ plan: HostingPlan; to: string } | null>(null);
  const [ordering, setOrdering] = useState(false);

  useEffect(() => {
    let live = true;
    void fetchHostingPlans(fetchImpl).then((result) => {
      if (live) setData(result.kind === 'ok' ? result.data : 'failed');
    });
    return () => {
      live = false;
    };
  }, [fetchImpl, version]);

  if (data === 'loading') return <Card title="Hosting plans" icon={<TagIcon />}>Loading hosting plans…</Card>;
  if (data === 'failed') return <Card title="Hosting plans" icon={<TagIcon />}><Alert tone="danger">The hosting plans could not be loaded. Refresh to try again.</Alert></Card>;

  const done = () => {
    setEditing(null);
    setPreset(null);
    setMoving(null);
    setOrdering(false);
    setVersion((v) => v + 1);
  };
  const close = () => {
    setEditing(null);
    setPreset(null);
  };
  const live = data.plans.filter((p) => p.state !== 'retired');
  const toAdd = data.canManage ? starterPlansToAdd(data.plans) : [];

  return (
    <>
      <div className="pc-page-header">
        <div>
          <h1>Hosting plans</h1>
          <p className="pc-muted">The web hosting plans we sell and what they cost. A price change applies from now; earlier prices stay on record.</p>
        </div>
        {data.canManage && (
          <div className="pc-row">
            {live.length > 1 && (
              <Button variant="secondary" onClick={() => setOrdering(true)} aria-haspopup="dialog">
                Change order
              </Button>
            )}
            <Button
              onClick={() => {
                setPreset(null);
                setEditing('new');
              }}
              aria-haspopup="dialog"
            >
              Add a plan
            </Button>
          </div>
        )}
      </div>
      <Alert tone="info">Customers see a plan when it is Active, nothing is missing, and "Hosting sales" is on (Switches page). The website shows a change within about five minutes.</Alert>
      {toAdd.length > 0 && (
        <Card title="Approved plans to add" icon={<TagIcon />}>
          <p>The plans approved on 28 Dec 2026. Each one opens filled in with its prices before VAT, monthly and yearly. You type our cost and your code, then save it as a draft.</p>
          <ul className="pc-lines" aria-label="Approved plans to add">
            {toAdd.map((s) => (
              <li key={s.packageName} className="pc-row">
                <span>
                  <strong>{s.name}</strong> <span className="pc-muted">{formatMoney({ minor: s.monthly.ngn, currency: 'NGN' })} a month or {formatMoney({ minor: s.annual.ngn, currency: 'NGN' })} a year</span>
                </span>
                <Button
                  variant="secondary"
                  onClick={() => {
                    setPreset(s);
                    setEditing('new');
                  }}
                  aria-haspopup="dialog"
                  aria-label={`Add ${s.name}`}
                >
                  Add
                </Button>
              </li>
            ))}
          </ul>
        </Card>
      )}
      {data.plans.length === 0 && (
        <Card title="No plans yet" icon={<TagIcon />}>
          <p>{data.canManage ? 'Add your first plan to set its name, prices and server package.' : 'No hosting plan has been added.'}</p>
        </Card>
      )}
      {data.plans.map((plan) => (
        <PlanCard key={plan.id} plan={plan} canManage={data.canManage} onEdit={() => setEditing(plan)} onMove={(to) => setMoving({ plan, to })} />
      ))}
      <Modal
        open={editing !== null}
        size="lg"
        title={editing === 'new' || editing === null ? (preset === null ? 'Add a hosting plan' : `Add ${preset.name}`) : `Edit ${editing.name}`}
        description={editing === 'new' ? 'The plan is saved as a draft. You make it active afterwards.' : 'New prices apply from now.'}
        onClose={close}
      >
        {editing !== null && (
          <PlanForm
            plan={editing === 'new' ? null : editing}
            preset={editing === 'new' ? preset : null}
            packages={data.packages}
            session={session}
            fetchImpl={fetchImpl}
            onCancel={close}
            onSaved={done}
          />
        )}
      </Modal>
      <Modal open={ordering} title="Change the order of the plans" description="Customers see the plans in this order on the website and in their account." onClose={() => setOrdering(false)}>
        {ordering && <OrderForm plans={live} session={session} fetchImpl={fetchImpl} onCancel={() => setOrdering(false)} onSaved={done} />}
      </Modal>
      <Modal open={moving !== null} title={moving === null ? '' : `${MOVES[moving.to]?.action ?? 'Change'}: ${moving.plan.name}`} description={moving === null ? '' : MOVES[moving.to]?.explain} onClose={() => setMoving(null)}>
        {moving !== null && (
          <ConfirmForm
            label={MOVES[moving.to]?.action ?? 'Change'}
            danger={moving.to === 'retired' || moving.to === 'deprecated'}
            onCancel={() => setMoving(null)}
            onSaved={done}
            send={(code) => moveHostingPlan(session.csrfToken, { id: moving.plan.id, version: moving.plan.version, state: moving.to, code }, fetchImpl)}
          />
        )}
      </Modal>
    </>
  );
}

/** HO-97: up and down buttons, so it works with a keyboard, a screen reader and a phone. */
function OrderForm({ plans, session, fetchImpl, onCancel, onSaved }: { plans: HostingPlan[]; session: StaffSession; fetchImpl?: typeof fetch | undefined; onCancel: () => void; onSaved: () => void }) {
  const [order, setOrder] = useState(plans);
  const [said, setSaid] = useState('Use Up and Down to move a plan.');
  const from = plans.map((p) => p.id);
  const to = order.map((p) => p.id);

  const shift = (index: number, by: -1 | 1) => {
    const next = [...order];
    const [plan] = next.splice(index, 1);
    if (!plan) return;
    next.splice(index + by, 0, plan);
    setOrder(next);
    setSaid(`${plan.name} is now number ${index + by + 1} of ${next.length}.`);
  };

  return (
    <ConfirmForm
      label="Save order"
      problem={from.join() === to.join() ? 'Move a plan first.' : null}
      onCancel={onCancel}
      onSaved={onSaved}
      send={(code) => orderHostingPlans(session.csrfToken, { from, to, code }, fetchImpl)}
    >
      <ol className="pc-lines" aria-label="Plans in order">
        {order.map((plan, index) => (
          <li key={plan.id} className="pc-row-between">
            <span>
              {index + 1}. <strong>{plan.name}</strong> {plan.state !== 'active' && <Badge tone={STATES[plan.state]?.tone ?? 'neutral'}>{STATES[plan.state]?.label ?? plan.state}</Badge>}
            </span>
            <span className="pc-row">
              <Button variant="secondary" disabled={index === 0} onClick={() => shift(index, -1)} aria-label={`Move ${plan.name} up`}>
                Up
              </Button>
              <Button variant="secondary" disabled={index === order.length - 1} onClick={() => shift(index, 1)} aria-label={`Move ${plan.name} down`}>
                Down
              </Button>
            </span>
          </li>
        ))}
      </ol>
      <p className="pc-small pc-muted" role="status">
        {said}
      </p>
    </ConfirmForm>
  );
}

function PlanCard({ plan, canManage, onEdit, onMove }: { plan: HostingPlan; canManage: boolean; onEdit: () => void; onMove: (to: string) => void }) {
  const state = STATES[plan.state] ?? { label: plan.state, tone: 'neutral' as const };
  return (
    <Card title={plan.name} icon={<TagIcon />}>
      <p>
        <Badge tone={state.tone}>{state.label}</Badge> <PlanLabel label={plan.label} /> <span className="pc-muted">Server package: {plan.packageName}</span>
      </p>
      {plan.description !== '' && <p>{plan.description}</p>}
      <div className="pc-table-scroll pc-table-scroll--stack pc-table-scroll--stack-narrow">
        <table className="pc-table" role="table" aria-label={`Prices of ${plan.name}`}>
          <thead role="rowgroup">
            <tr role="row">
              <th scope="col" role="columnheader">Billing period</th>
              <th scope="col" role="columnheader">First term</th>
              <th scope="col" role="columnheader">Renewal</th>
              <th scope="col" role="columnheader">Our cost</th>
            </tr>
          </thead>
          <tbody role="rowgroup">
            {plan.cycles.map((c) => (
              <tr key={c.cycle} role="row">
                <th scope="row" role="rowheader">{cycleLabel(c.cycle)}</th>
                <td role="cell" data-label="First term">
                  {amount(c.ngnFirst, 'NGN')} / {amount(c.usdFirst, 'USD')}
                </td>
                <td role="cell" data-label="Renewal">
                  {amount(c.ngnRenewal, 'NGN')} / {amount(c.usdRenewal, 'USD')}
                </td>
                <td role="cell" data-label="Our cost">
                  {c.costCurrency === null ? '—' : amount(c.cost, c.costCurrency)} {belowCost(c) && <Badge tone="danger">Priced below cost</Badge>}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      </div>
      {plan.state !== 'retired' && plan.missing.length > 0 && (
        <p>
          <Badge tone="warning">Not ready</Badge> {plan.missing.map((m) => MISSING[m] ?? m).join('. ')}.
        </p>
      )}
      {canManage && plan.state !== 'retired' && (
        <div className="pc-row">
          <Button variant="secondary" onClick={onEdit} aria-haspopup="dialog" aria-label={`Edit ${plan.name}`}>
            Edit
          </Button>
          {plan.nextStates.map((to) => (
            <Button
              key={to}
              variant="secondary"
              onClick={() => onMove(to)}
              aria-haspopup="dialog"
              aria-label={`${MOVES[to]?.action ?? to}: ${plan.name}`}
              disabled={to === 'active' && plan.missing.length > 0}
            >
              {MOVES[to]?.action ?? to}
            </Button>
          ))}
        </div>
      )}
    </Card>
  );
}

/** A code and one button; shared by the plan and server state changes. */
export function ConfirmForm({
  label,
  danger = false,
  problem = null,
  children,
  send,
  onCancel,
  onSaved,
}: {
  label: string;
  danger?: boolean;
  /** What is still missing from the fields given as children. */
  problem?: string | null;
  children?: ReactNode;
  send: (code: string) => ReturnType<typeof moveHostingPlan>;
  onCancel: () => void;
  onSaved: () => void;
}) {
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (problem !== null || !isStepUpCode(code)) {
      setError(problem ?? STEP_UP_CODE_MISSING);
      return;
    }
    setSaving(true);
    setError(null);
    const result = await send(code);
    setSaving(false);
    setCode('');
    if (result.kind === 'ok') onSaved();
    else setError(hostingFailure(result));
  }

  return (
    <form onSubmit={(e) => void submit(e)} aria-label={label}>
      {children !== undefined && <div className="pc-stack">{children}</div>}
      <StepUpCodeField value={code} onChange={setCode} />
      {error && <Alert tone="danger">{error}</Alert>}
      <div className="pc-modal__actions">
        <Button variant="secondary" onClick={onCancel}>
          Cancel
        </Button>
        <Button type="submit" variant={danger ? 'danger' : 'primary'} loading={saving}>
          {label}
        </Button>
      </div>
    </form>
  );
}

interface CycleFields {
  on: boolean;
  ngnFirst: string;
  ngnRenewal: string;
  usdFirst: string;
  usdRenewal: string;
  cost: string;
  costCurrency: Currency;
}

const plain = (minor: number | null): string => (minor === null ? '' : `${Math.trunc(minor / 100)}${minor % 100 === 0 ? '' : `.${String(minor % 100).padStart(2, '0')}`}`);
/** "20,000" is how people write naira; the commas carry no meaning. */
const typed = (text: string): number | null => amountToMinor(text.replace(/,/g, ''));

function startFields(plan: HostingPlan | null, cycle: string, preset: StarterPlan | null = null): CycleFields {
  if (plan === null && preset !== null) {
    const p = cycle === 'monthly' ? preset.monthly : cycle === 'annual' ? preset.annual : null;
    return {
      on: p !== null,
      ngnFirst: plain(p?.ngn ?? null),
      ngnRenewal: plain(p?.ngn ?? null),
      usdFirst: plain(p?.usd ?? null),
      usdRenewal: plain(p?.usd ?? null),
      cost: '',
      costCurrency: 'USD',
    };
  }
  const c = plan?.cycles.find((x) => x.cycle === cycle);
  return {
    on: c !== undefined || (plan === null && cycle === 'annual'),
    ngnFirst: plain(c?.ngnFirst ?? null),
    ngnRenewal: plain(c?.ngnRenewal ?? null),
    usdFirst: plain(c?.usdFirst ?? null),
    usdRenewal: plain(c?.usdRenewal ?? null),
    cost: plain(c?.cost ?? null),
    costCurrency: c?.costCurrency ?? 'USD',
  };
}

function PlanForm({
  plan,
  preset = null,
  packages,
  session,
  fetchImpl,
  onCancel,
  onSaved,
}: {
  plan: HostingPlan | null;
  /** An approved plan to start from; only for a new plan. */
  preset?: StarterPlan | null;
  packages: string[];
  session: StaffSession;
  fetchImpl?: typeof fetch | undefined;
  onCancel: () => void;
  onSaved: () => void;
}) {
  const [name, setName] = useState(plan?.name ?? preset?.name ?? '');
  const [description, setDescription] = useState(plan?.description ?? preset?.description ?? '');
  const [planLabel, setPlanLabel] = useState(plan?.label ?? 'none');
  const [packageName, setPackageName] = useState(plan?.packageName ?? preset?.packageName ?? '');
  const [fields, setFields] = useState<Record<string, CycleFields>>(() => Object.fromEntries(CYCLES.map(({ cycle }) => [cycle, startFields(plan, cycle, preset)])));
  const [code, setCode] = useState('');
  const [error, setError] = useState<string | null>(null);
  const [saving, setSaving] = useState(false);

  const set = (cycle: string, change: Partial<CycleFields>) => setFields((all) => ({ ...all, [cycle]: { ...(all[cycle] as CycleFields), ...change } }));

  async function submit(event: FormEvent) {
    event.preventDefault();
    if (name.trim() === '' || packageName.trim() === '') {
      setError('Enter the plan name and the server package.');
      return;
    }
    const cycles: HostingPlanBody['cycles'] = [];
    for (const { cycle, label } of CYCLES) {
      const f = fields[cycle];
      if (!f?.on) continue;
      const [ngnFirst, ngnRenewal, usdFirst, usdRenewal, cost] = [typed(f.ngnFirst), typed(f.ngnRenewal), typed(f.usdFirst), typed(f.usdRenewal), typed(f.cost)];
      if (!ngnFirst || !ngnRenewal || !usdFirst || !usdRenewal || !cost) {
        setError(`${label}: enter all four prices and our cost, each above 0, like 20000 or 19.99.`);
        return;
      }
      cycles.push({
        cycle,
        ngn_first_minor: ngnFirst,
        ngn_renewal_minor: ngnRenewal,
        usd_first_minor: usdFirst,
        usd_renewal_minor: usdRenewal,
        cost_minor: cost,
        cost_currency: f.costCurrency,
      });
    }
    if (cycles.length === 0) {
      setError('Choose at least one billing period.');
      return;
    }
    if (!isStepUpCode(code)) {
      setError(STEP_UP_CODE_MISSING);
      return;
    }
    setSaving(true);
    setError(null);
    const result = await saveHostingPlan(
      session.csrfToken,
      { id: plan?.id ?? null, version: plan?.version ?? null, name: name.trim(), description: description.trim(), label: planLabel, package: packageName.trim(), cycles, code },
      fetchImpl,
    );
    setSaving(false);
    setCode('');
    if (result.kind === 'ok') onSaved();
    else setError(hostingFailure(result));
  }

  return (
    <form onSubmit={(e) => void submit(e)} aria-label="Hosting plan">
      <fieldset className="pc-form-section">
        <legend>Plan</legend>
        <div className="pc-form-grid">
          <TextField label="Plan name" hint="What customers see, for example Starter." maxLength={60} value={name} onChange={(e) => setName(e.target.value)} />
          <TextField
            label="Server package"
            hint={packages.length === 0 ? 'The exact package name on the hosting server.' : `On our servers: ${packages.join(', ')}.`}
            maxLength={64}
            autoComplete="off"
            spellCheck={false}
            value={packageName}
            onChange={(e) => setPackageName(e.target.value)}
          />
          <div className="pc-field">
            <label className="pc-field__label" htmlFor="plan-label">
              Label
            </label>
            <select id="plan-label" className="pc-input" aria-describedby="plan-label-hint" value={planLabel} onChange={(e) => setPlanLabel(e.target.value)}>
              <option value="none">No label</option>
              {Object.entries(PLAN_LABELS).map(([value, text]) => (
                <option key={value} value={value}>
                  {text}
                </option>
              ))}
            </select>
            <p id="plan-label-hint" className="pc-field__hint">
              Shown on the plan. Only use one that is true, for example Popular once many customers have bought it.
            </p>
          </div>
          <div className="pc-form-grid__wide">
            <TextField label="Description" hint="One short sentence. You can leave it empty." maxLength={500} value={description} onChange={(e) => setDescription(e.target.value)} />
          </div>
        </div>
      </fieldset>
      {CYCLES.map(({ cycle, label }) => {
        const f = fields[cycle] as CycleFields;
        return (
          <fieldset key={cycle} className="pc-form-section">
            <legend>{label}</legend>
            <Checkbox label={`Sell this plan for ${label === 'Monthly' ? '1 month' : label} at a time`} checked={f.on} onChange={(e) => set(cycle, { on: e.target.checked })} />
            {f.on && (
              <div className="pc-form-grid">
                <TextField label="First term (₦)" inputMode="decimal" value={f.ngnFirst} onChange={(e) => set(cycle, { ngnFirst: e.target.value })} />
                <TextField label="Renewal (₦)" inputMode="decimal" value={f.ngnRenewal} onChange={(e) => set(cycle, { ngnRenewal: e.target.value })} />
                <TextField label="First term ($)" inputMode="decimal" value={f.usdFirst} onChange={(e) => set(cycle, { usdFirst: e.target.value })} />
                <TextField label="Renewal ($)" inputMode="decimal" value={f.usdRenewal} onChange={(e) => set(cycle, { usdRenewal: e.target.value })} />
                <TextField label="Our cost" hint="For the whole period. Customers never see it." inputMode="decimal" value={f.cost} onChange={(e) => set(cycle, { cost: e.target.value })} />
                <div className="pc-field">
                  <label className="pc-field__label" htmlFor={`cost-currency-${cycle}`}>
                    Cost currency
                  </label>
                  <select id={`cost-currency-${cycle}`} className="pc-input" value={f.costCurrency} onChange={(e) => set(cycle, { costCurrency: e.target.value === 'NGN' ? 'NGN' : 'USD' })}>
                    <option value="USD">Dollars ($)</option>
                    <option value="NGN">Naira (₦)</option>
                  </select>
                </div>
              </div>
            )}
          </fieldset>
        );
      })}
      <fieldset className="pc-form-section">
        <legend>Confirm</legend>
        <StepUpCodeField value={code} onChange={setCode} />
      </fieldset>
      {error && <Alert tone="danger">{error}</Alert>}
      <div className="pc-modal__actions">
        <Button variant="secondary" onClick={onCancel}>
          Cancel
        </Button>
        <Button type="submit" loading={saving}>
          Save plan
        </Button>
      </div>
    </form>
  );
}
