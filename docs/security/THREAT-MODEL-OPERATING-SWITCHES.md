# Threat Model — Operating switches (turning live features on and off from the admin console)

| | |
|---|---|
| Epics | OPS (operations), INT-02 registrar, DNS hosting |
| Method | STRIDE per element of the data-flow diagram |
| Requirements | ADM-005 (settings), AUD-001 (audit), SEC-004 (least privilege) |
| Standard | OWASP ASVS 5.0 — **Level 3** (the switches decide whether real money is spent at registrars) |
| Status | Written **before** its code (20 Dec 2026). Extends THREAT-MODEL-DOMAIN-REGISTRAR.md (DR-4 write guard), THREAT-MODEL-PROVISIONING.md (PV-268, PV-284, the renewal list) and the DNS hosting write guard. |

## 1. Scope

Today the features that spend money or change customers' domains are switched in two places, neither of them the admin console:

- **Deploy settings**, changed with a GitHub workflow run: `REGISTRAR_WRITES` (every registrar write: register, renew, transfer, name servers, lock, privacy) and `DNS_WRITES` (writes to our own name servers).
- **Code lists**, changed with a pull request: which registrars renew, take transfers in, and offer lock, transfer code and transfer-out watch in production.

The CEO asked (20 Dec 2026) for every such switch, and every future one, to be in the admin console, so that staff can act without a deploy. This model covers the switch catalogue, the admin page and API, how the workers read a switch, and how a switch is turned on and off.

Out of scope: secrets and provider credentials (provider connections model), prices (domain pricing model), and which code is built (a registrar whose call is not built cannot be switched on: OS-3).

## 2. Assets

| Asset | Why it matters |
|---|---|
| Reseller balances at the registrars | Registrar writes spend them |
| Customers' domains | Transfers out, lock changes and name server changes can take a domain away or offline |
| Our own DNS zones | DNS writes change where customers' sites and mail go |
| The switch state and its history | Who turned what on, and when, must be provable |

## 3. Data flow and trust boundaries

```
Staff browser ──(admin host, Cloudflare Access + WebAuthn session)──▶ web tier
   web tier: lists switches, records requests and approvals (fresh step-up)
        │ MySQL (operating_switches, operating_switch_changes)
        ▼
   provider worker / provisioning worker / DNS worker
        reads the switch before every write it would make
        effective = deploy ceiling AND built in code AND switch on
GitHub "production" environment ──▶ deploy ceiling (REGISTRAR_WRITES, DNS_WRITES)
```

Trust boundaries: the staff browser and the web tier (a stolen staff session), the web tier and the database (a compromised web tier), and GitHub and the server (the deploy ceiling).

## 4. Design decisions

| ID | Decision |
|---|---|
| OS-1 | **One catalogue in code.** Every switch is a case of one `OperatingSwitch` enum with its key, its scope (one global switch, or one per registrar), a plain-language label and help text, and the effect of turning it on. The admin page and API are built from the catalogue, so a new switch appears in the console when its case is added, with the same rules. A test fails if a case has no label, no help text or no guard that reads it. |
| OS-2 | **The first switches.** Registrar writes (global); DNS writes (global); renewals, per registrar; transfers in, per registrar; lock, transfer code and transfer-out watch, per registrar. Added 21 Dec 2026: owner contact changes, per registrar (provisioning §4.38, PV-325); it starts off (OS-5). |
| OS-3 | **Three layers, all needed.** A switch takes effect only when (1) the deploy ceiling allows it (`REGISTRAR_WRITES=enabled` or `DNS_WRITES=enabled`, in production only, as today: DR-4); (2) the registrar's call is built in code (the existing code lists become the "built" lists: PV-268, PV-284 and the renewal list); and (3) the switch is on in the console. A registrar that is not built is shown as "Not available yet" and cannot be switched on. |
| OS-4 | **The deploy ceiling stays, as the break-glass.** The ceilings are set to `enabled` once, at launch, with the existing workflow; from then on staff use the console. Setting a ceiling back to off with the workflow turns everything under it off, whatever the console says, so a compromised console or database cannot spend money while the ceiling is off. |
| OS-5 | **Off by default; unreadable is off.** A new switch starts off. A worker that cannot read the switch table treats every switch as off and does not write (fail closed). A renewal or transfer-in job held back by a switch is deferred for 15 minutes with its attempt given back, so it waits for as long as the switch is off and goes ahead by itself once it is on; nothing is failed or refunded because of it. An unlock or transfer-code request held back is retried on the lock worker's schedule and then goes to staff, never to failed. Customers are not offered renewals, transfers in or lock and transfer code at a registrar whose switch is off, so new orders do not pile up behind it. |
| OS-6 | **Turning off is one person, now.** Any staff member with `operations.switches.manage` can turn a switch off with a fresh step-up (their authenticator code or security key, as for other sensitive admin changes). It takes effect at the next write any worker would make (OS-9). It is the emergency brake. |
| OS-7 | **Turning on needs two people.** A staff member with `operations.switches.manage` asks, with a fresh step-up and a reason; a **different** staff member with the same permission approves, with their own fresh step-up, within 24 hours, after which the request expires. The person who asked can cancel. One open request per switch. |
| OS-8 | **Who.** New permissions `operations.switches.view` (Security Admin, Operations, Support read the page) and `operations.switches.manage` (Security Admin only). Denials are audited, as for every admin permission. |
| OS-9 | **Reading in the workers.** Each worker reads the switch row inside the same call that would write, through a small cache of at most 30 seconds, so turning a switch off stops new writes within 30 seconds. A write already sent to a registrar is not recalled. |
| OS-10 | **Storage.** `operating_switches` holds the current state (key, registrar or none, on or off, when, by whom, which change). `operating_switch_changes` is the append-only history: each request, approval, cancellation, expiry and turn-off, with the people, reasons and times. The runtime user may insert history rows and update only the state columns of `operating_switches`; it cannot delete either. |
| OS-11 | **Every change is visible.** Each request, approval, turn-on, turn-off, cancellation and expiry is audited (`operations.switch_*`) and emailed to every active staff member with `operations.switches.manage`. The console shows each switch's state, who changed it last and the history. |
| OS-12 | **Same rules on staging.** Staging shows the same page, so it can be tried, but its ceilings are off (DR-4: writes are impossible outside production), so a switch there changes nothing real. |
| OS-13 | **Moving the code lists.** Today a registrar in a code list is live in production. When this ships, the live state of each existing entry (renewals at five registrars) is carried over as **on** by the migration, so nothing that works today stops. Transfers and transfer out start **off** (their lists are empty today). |

## 5. Threats (STRIDE)

| ID | STRIDE | Threat | L | I | Mitigation | Test |
|---|---|---|---|---|---|---|
| OS-T1 | E | One stolen staff session turns registrar writes on and spends the reseller balance | 2 | 3 | OS-7 two people, each with a fresh step-up; OS-4 ceiling; OS-11 every staff admin is emailed | approval tests |
| OS-T2 | S | The same person approves their own request with a second account or session | 2 | 3 | OS-7: approver must be a different staff member; requests are tied to staff ids, not sessions | approval tests |
| OS-T3 | T | A compromised web tier or database row flips a switch directly, without approval | 1 | 3 | OS-4: the deploy ceiling still has to allow it; OS-10 runtime grants; OS-11 history and audit make it visible | grants test |
| OS-T4 | D | A switch cannot be read and the workers keep writing, or fail and refund paid orders | 2 | 2 | OS-5 fail closed and defer | worker tests |
| OS-T5 | R | Nobody can say who turned writes on before a costly mistake | 2 | 2 | OS-10 append-only history, OS-11 audit and email | history tests |
| OS-T6 | E | A switch is turned on for a registrar whose call was never built or tested | 1 | 3 | OS-3: only built registrars can be switched on; the API refuses others | catalogue tests |
| OS-T7 | D | An attacker or a mistake turns switches off to stop sales | 2 | 1 | Off is safe by design (orders wait, nothing is lost); OS-11 alerts every staff admin at once; turning back on takes two people | — |
| OS-T8 | T | Turning a switch off is undone by a request approved earlier | 1 | 2 | A turn-off cancels every open request for that switch | approval tests |

## 6. Residual risks

| ID | Risk | Owner / action |
|---|---|---|
| OS-R1 | Two-person turn-on needs two active staff with `operations.switches.manage` in production. With one, switches can be turned off but not on. | CEO: make sure a second Security Admin is set up in production before launch week. |
| OS-R2 | A write already sent when a switch goes off is not recalled (OS-9). | Accepted: registrars have no recall; the job's own result handling applies. |

## 7. Review log

| Date | Change |
|---|---|
| 20 Dec 2026 | First version, before code (CEO request: every switch, and every future one, in the admin console). |
| 20 Dec 2026 | CEO approved: two people to turn on, renewals carried over as on, a second Security Admin in production before launch week (OS-R1). Built: held-back jobs are deferred rather than sent to staff (OS-5); step-up attempts are counted only when a code is checked (5 per 15 minutes), other actions 20 an hour per person; customer offers follow the switches (OS-5). |
