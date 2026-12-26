import { useState } from 'react';
import { Alert, Badge, Button, Card, Modal } from '../components';
import { RenewIcon } from '../components/icons';
import { CodeForm, type Common } from './ExistingDomainAssignments';
import { registrarName } from './registrarNames';
import { turnOffRenewal, type ExistingDomains, type RegistrarSync, type RenewingDomain, type UnpaidRenewal } from './adminApi';

const dateText = (iso: string): string => new Date(iso).toLocaleDateString('en-NG', { dateStyle: 'medium', timeZone: 'Africa/Lagos' });

function Setting({ sync }: { sync: RegistrarSync }) {
  const { on, off, unknown, byHand, checkedAt, checkDue } = sync.renewals;
  if (byHand)
    return (
      <>
        {checkDue ? <Badge tone="warning">Check it now</Badge> : <Badge tone="success">Checked by hand</Badge>}
        <p className="pc-small">{checkedAt === null ? 'Never checked. This registrar does not tell us, so look on its own site.' : `Last checked ${dateText(checkedAt)}.`}</p>
      </>
    );
  if (on + off + unknown === 0) return <Badge tone="neutral">Not known yet</Badge>;
  return (
    <>
      {on > 0 ? <Badge tone="warning">{`${on} on`}</Badge> : unknown > 0 ? <Badge tone="neutral">Not known</Badge> : <Badge tone="success">All off</Badge>}
      {unknown > 0 && <p className="pc-small">Not known for {unknown}.</p>}
    </>
  );
}

function What({ domain }: { domain: RenewingDomain }) {
  if (domain.code !== null) return <Badge tone="danger">Did not work, we try again</Badge>;
  if (domain.turningOff) return <Badge tone="info">Being turned off</Badge>;
  return <Badge tone="warning">Waits for you</Badge>;
}

/**
 * The registrars' own automatic renewal, which would spend Paxofi's money
 * without a customer's payment (THREAT-MODEL-EXISTING-DOMAINS.md ED-23 to ED-28).
 */
export function RegistrarRenewalsCard({
  data,
  csrfToken,
  fetchImpl,
  busy,
  onSaved,
  onClose,
  onChecked,
}: Common & { data: ExistingDomains; busy: boolean; onClose: (renewal: UnpaidRenewal) => void; onChecked: (registrar: string) => void }) {
  const [asking, setAsking] = useState<RenewingDomain | null>(null);
  const table = (label: string, heads: string[], actions: boolean) => (
    <thead role="rowgroup">
      <tr role="row">
        {heads.map((h) => (
          <th key={h} role="columnheader" scope="col">
            {h}
          </th>
        ))}
        {actions && (
          <th role="columnheader" scope="col">
            <span className="pc-visually-hidden">{label} actions</span>
          </th>
        )}
      </tr>
    </thead>
  );

  async function send(domain: RenewingDomain, code: string) {
    const result = await turnOffRenewal(csrfToken, { id: domain.id, code }, fetchImpl);
    if (result.kind === 'ok') {
      setAsking(null);
      onSaved(`Automatic renewal for ${domain.name} is being turned off at ${registrarName(domain.registrar)}.`);
    }
    return result;
  }

  return (
    <Card title="Automatic renewal at the registrars" icon={<RenewIcon />}>
      <div className="pc-stack">
        <p className="pc-muted">
          Only PaxofiCloud should renew domains, after the customer pays. If a registrar renews one by itself, Paxofi pays for it. For customers&apos; domains we turn that off by ourselves, while the Registrar writes switch is on.
        </p>
        <div className="pc-table-scroll pc-table-scroll--stack">
          <table className="pc-table" role="table" aria-label="Automatic renewal by registrar">
            {table('Registrar', ['Registrar', 'Automatic renewal there'], data.canManage)}
            <tbody role="rowgroup">
              {data.registrars.map((r) => (
                <tr role="row" key={r.registrar}>
                  <td role="cell">{registrarName(r.registrar)}</td>
                  <td role="cell" data-label="Automatic renewal there">
                    <Setting sync={r} />
                  </td>
                  {data.canManage && (
                    <td role="cell">
                      {r.renewals.byHand && (
                        <Button variant="secondary" size="sm" disabled={busy} onClick={() => onChecked(r.registrar)} aria-label={`I checked ${registrarName(r.registrar)}, it is off`}>
                          I checked, it is off
                        </Button>
                      )}
                    </td>
                  )}
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        {data.renewing.length > 0 && (
          <>
            <h3>Renews at the registrar ({data.renewing.length})</h3>
            <div className="pc-table-scroll pc-table-scroll--stack">
              <table className="pc-table" role="table" aria-label="Renews at the registrar">
                {table('Domain', ['Domain', 'Registrar', 'Renews on', 'Customer', 'State'], data.canLink)}
                <tbody role="rowgroup">
                  {data.renewing.map((d) => (
                    <tr role="row" key={d.id}>
                      <td role="cell">{d.name}</td>
                      <td role="cell" data-label="Registrar">
                        {registrarName(d.registrar)}
                      </td>
                      <td role="cell" data-label="Renews on">
                        {d.expiresAt === null ? 'Not given' : dateText(d.expiresAt)}
                      </td>
                      <td role="cell" data-label="Customer">
                        {d.withCustomer ? 'With a customer' : 'None yet'}
                      </td>
                      <td role="cell" data-label="State">
                        <What domain={d} />
                      </td>
                      {data.canLink && (
                        <td role="cell">
                          {!d.withCustomer && (!d.turningOff || d.code !== null) && (
                            <Button variant="secondary" size="sm" onClick={() => setAsking(d)} aria-label={`Turn off ${d.name} at the registrar`}>
                              Turn off at registrar
                            </Button>
                          )}
                        </td>
                      )}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
            <p className="pc-small pc-muted">Nobody is reminded about a domain without a customer. Assign it first if you can, so it does not expire unnoticed.</p>
          </>
        )}
        {data.unpaid.length > 0 && (
          <>
            <h3>Renewed without payment ({data.unpaid.length})</h3>
            <Alert tone="warning">These were renewed at the registrar, but nobody paid for it in PaxofiCloud. The customer was not charged. Check each one at the registrar and settle it with the customer.</Alert>
            <div className="pc-table-scroll pc-table-scroll--stack">
              <table className="pc-table" role="table" aria-label="Renewed without payment">
                {table('Domain', ['Domain', 'Registrar', 'Expired on', 'Now expires', 'Customer'], data.canManage)}
                <tbody role="rowgroup">
                  {data.unpaid.map((u) => (
                    <tr role="row" key={u.id}>
                      <td role="cell">{u.name}</td>
                      <td role="cell" data-label="Registrar">
                        {registrarName(u.registrar)}
                      </td>
                      <td role="cell" data-label="Expired on">
                        {dateText(u.expiresBefore)}
                      </td>
                      <td role="cell" data-label="Now expires">
                        {dateText(u.expiresAt)}
                      </td>
                      <td role="cell" data-label="Customer">
                        {u.withCustomer ? 'With a customer' : 'None yet'}
                      </td>
                      {data.canManage && (
                        <td role="cell">
                          <Button variant="secondary" size="sm" disabled={busy} onClick={() => onClose(u)} aria-label={`${u.name} is settled`}>
                            Settled
                          </Button>
                        </td>
                      )}
                    </tr>
                  ))}
                </tbody>
              </table>
            </div>
          </>
        )}
      </div>
      <Modal
        open={asking !== null}
        title={`Turn off automatic renewal for ${asking?.name ?? ''}?`}
        description="It has no customer here, so nobody will be reminded before it expires. It is lost if nobody renews it."
        onClose={() => setAsking(null)}
      >
        {asking !== null && <CodeForm label="Turn off" danger ready={() => null} send={(code) => send(asking, code)} onClose={() => setAsking(null)} />}
      </Modal>
    </Card>
  );
}
