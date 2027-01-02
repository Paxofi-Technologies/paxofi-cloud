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
| OS-14 | **New domain orders, per registrar, with four settings** (CEO request, 24 Dec 2026). The switch `new_orders` has a setting instead of on or off. **On**: may be chosen for new orders; when several are on, the domain pricing choice (DX-3) picks the cheapest. **Backup only**: never chosen for a new order, but may receive one by failover (provisioning PV-315). **Off**: never chosen and never a backup; orders already paid for at that registrar still complete there. **Paused**: as Off, and paid orders not yet sent to that registrar also wait. It covers new registrations only: renewals, transfers and contact changes keep their own switches, and existing domains keep their registrar. |
| OS-15 | **go54 has two scopes.** `go54-ng` covers Nigerian extensions (`ng` and `*.ng`) and `go54` every other extension, so go54 can sell one without the other. The scope is worked out in code from the registrar and the extension (`OrderScope::of`), never from staff input. `go54-ng` cannot be Backup only, because no other registrar may sell these extensions (GO-13). No setting lets another registrar sell them: GO-13 is applied after this switch and is unchanged. |
| OS-16 | **Tighter is one person, looser is two.** The order from loosest to tightest is On, Backup only, Off, Paused. A change to a tighter setting is made by one person at once (as OS-6) and cancels any open request (OS-T8). A change to a looser one is a request that a different person approves (as OS-7). Leaving Paused therefore always takes two people, including to Off, because it lets held orders spend money again. The server decides which applies; the console only explains it. |
| OS-17 | **Where it is read.** Customer prices, search, basket and checkout take their registrar from one quote (`ExtensionQuotes`), which drops the offers of every registrar that is not On before choosing. An extension with no offer left is not sold. A staff pin (DX-3) to a registrar that is not On is unavailable, and the cheapest On registrar is used. Failover considers only On and Backup only registrars. The registration job checks for Paused before it moves, checks or buys anything, and defers for 15 minutes with its attempt given back (code `registrar_paused`). An uncertain job still looks the domain up, because that never buys. |
| OS-18 | **Unreadable is Paused.** If the settings cannot be read, every registrar is Paused: nothing new is sold and paid orders wait (OS-5). A registrar with no row is Off. The same 30-second cache applies (OS-9). An unknown stored value cannot exist (database ENUM), and would be read as Paused. |
| OS-19 | **Starting settings** (CEO decision, 24 Dec 2026), set by the migration: DomainNameAPI On; go54 On for Nigerian extensions and On for all others; Namecheap, Dynadot and Spaceship Backup only. |
| OS-20 | **Hosting changes** (26 Dec 2026). The switch `hosting_writes` allows creating web hosting accounts, for all servers together, off at first and turned on by two people (OS-7). Its ceiling in production is `HOSTING_WRITES` (THREAT-MODEL-HOSTING.md HO-32). Unlike OS-12, test sites obey it, because their server is simulated and the switch can be tried there. |
| OS-21 | **Automatic linking of existing domains** (26 Dec 2026). The switch `domain_matching` lets a domain already in our registrar accounts go to the customer whose confirmed email is its owner email (THREAT-MODEL-EXISTING-DOMAINS.md ED-8, ED-20). It starts off and takes two people to turn on. It can be neither asked for nor approved while the list of Paxofi and shared emails is empty (`switch_not_ready`). |
| OS-22 | **Top up** (26 Dec 2026). The switch `top_up` lets customers add money to their account credit (THREAT-MODEL-PAYMENTS.md TF-12). One switch for everything, off at first, two people to turn on. Off stops new top-ups only: a payment already started is still added and credit can still be spent. |
| OS-23 | **Hosting deletions** (27 Dec 2026). The switch `hosting_deletions` allows deleting ended hosting accounts that staff approved, off at first, two people to turn on. Its ceiling in production is `HOSTING_DELETIONS`, and "Hosting changes" must be on too (THREAT-MODEL-HOSTING.md HO-90). Off stops the next deletion at once; approved accounts wait. Test sites obey it. |
| OS-24 | **Domain changes without two-step verification** (29 Dec 2026). The switch `password_only_domain_changes` lets customers without two-step verification change name servers, unlock, get a transfer code and change the owner contact with their password alone (THREAT-MODEL-PROVISIONING.md PV-393, PV-394). One switch for everything, off at first, so two-step verification is required. It is looser when on, so turning it on needs two people (OS-7). It has no deploy ceiling: it changes what a customer must prove, not what is sent to a registrar. |
| OS-25 | **Hosting sales** (CEO decision, 30 Dec 2026). The switch `hosting_sales` says who can buy new web hosting (THREAT-MODEL-HOSTING.md HO-93, HO-94). It has a setting, as in OS-14 to OS-16: **On**, every customer; **Test customers only**, just the accounts staff named; **Off**, nobody. It starts Off everywhere. A looser setting needs a second person, a tighter one is one person at once. The web tier reads it on every request, without the cache of OS-9; a setting that cannot be read is Off. It has no deploy ceiling of its own: it sells, and only `HOSTING_WRITES` and "Hosting changes" (OS-20) let anything reach a server. Unlike OS-12, test sites obey it. |
| OS-26 | **DNS for outside domains** (CEO decision, 30 Dec 2026). The switch `outside_dns` says who can add a domain registered with another company to our DNS (THREAT-MODEL-PROVISIONING.md PV-402). It has the settings, the list of test customers and the rules of OS-25: Off everywhere at first, two people for a looser setting, one for a tighter one, read on every request, and Off when it cannot be read. Off stops new ones only. It has no deploy ceiling of its own: records reach our DNS servers only through `DNS_WRITES` and "DNS writes". |
| OS-27 | **Bank transfer accounts** (CEO decision, 1 Jan 2027). The switch `bank_transfer_accounts` lets customers get their own Paystack bank account number and pay into their account credit by bank transfer (THREAT-MODEL-PAYMENTS.md BT-13). One switch for everything, off at first, two people to turn on. Off stops new account numbers only: money sent to numbers already given out is still checked and added to credit. |
| OS-28 | **Manual bank credit** (CEO decision, 1 Jan 2027). The switch `manual_bank_credit` lets staff record money a customer paid by hand into a Paxofi bank account as account credit, two people for every credit (THREAT-MODEL-PAYMENTS.md MC-9). Off at first, two people to turn on. Off stops new requests and approvals; requests that wait stay waiting, and reversals still work. |
| OS-29 | **Public abuse report form.** The switch `abuse_form` opens the form of THREAT-MODEL-ABUSE-REPORTS.md (AB-1). It is off at first; off, or unreadable, the page shows the abuse mailbox. |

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
| OS-T9 | E | One stolen staff session opens a registrar the company does not want, or releases orders held by a pause | 2 | 2 | OS-16 every looser setting needs a second person; OS-11 emails | level tests |
| OS-T10 | T | A setting makes another registrar sell a Nigerian extension, or go54 is stopped for Nigerian names by a change meant for the others | 1 | 3 | OS-15 separate scopes worked out in code; GO-13 applied independently | scope and quote tests |
| OS-T11 | D | The settings cannot be read, so orders go to a registrar that was switched off, or paid orders are refunded | 2 | 2 | OS-18 unreadable is Paused; held orders are deferred, never failed | reader and handler tests |
| OS-T12 | T | A paid order leaves a paused registrar through failover, or fails over to one that is off | 2 | 2 | OS-17: the pause is checked before failover; failover skips Off and Paused | handler and failover tests |
| OS-T13 | E | One stolen staff session puts hosting on sale before it has been tested, or names its own account as a test customer | 2 | 2 | OS-16, OS-25 opening needs a second person; a name needs a fresh code, is audited, and matters only after two people chose Test customers only; the buyer pays the normal price | `OperatingSwitchesTest`, `HostingTestCustomersTest` |

## 6. Residual risks

| ID | Risk | Owner / action |
|---|---|---|
| OS-R1 | Two-person turn-on needs two active staff with `operations.switches.manage` in production. With one, switches can be turned off but not on. | CEO: make sure a second Security Admin is set up in production before launch week. |
| OS-R2 | A write already sent when a switch goes off is not recalled (OS-9). | Accepted: registrars have no recall; the job's own result handling applies. |
| OS-R3 | A pause holds paid orders for as long as it lasts, and the name may be taken by someone else meanwhile. | Accepted: the order is then refunded (PV-74). Use Off, not Paused, when paid orders should still complete. |
| OS-R4 | Customer prices can change when a registrar's setting changes, because prices follow the chosen registrar's cost. | Accepted by the CEO, 24 Dec 2026. The price at checkout is the price charged; paid orders are unaffected. |

## 7. Review log

| Date | Change |
|---|---|
| 20 Dec 2026 | First version, before code (CEO request: every switch, and every future one, in the admin console). |
| 20 Dec 2026 | CEO approved: two people to turn on, renewals carried over as on, a second Security Admin in production before launch week (OS-R1). Built: held-back jobs are deferred rather than sent to staff (OS-5); step-up attempts are counted only when a code is checked (5 per 15 minutes), other actions 20 an hour per person; customer offers follow the switches (OS-5). |
| 24 Dec 2026 | Before code: new domain orders per registrar with On, Backup only, Off and Paused (OS-14 to OS-19, OS-T9 to OS-T12, OS-R3, OS-R4). CEO approved in chat, and asked for Paused and for go54 to stay able to win other extensions. Amends DX-3, DX-16 and PV-315. |
| 26 Dec 2026 | Hosting changes added (OS-20), with part 3 of shared hosting. |
| 26 Dec 2026 | Automatic linking of existing domains added (OS-21), with part 3 of existing domains. |
| 27 Dec 2026 | Hosting deletions added (OS-23), with part 8b of shared hosting. |
| 30 Dec 2026 | Hosting sales added (OS-25, OS-T13): Off, Test customers only and On. Approved by the CEO in chat before code. |
| 30 Dec 2026 | DNS for outside domains added (OS-26): Off, Test customers only and On. Approved by the CEO in chat before code. |
| 1 Jan 2027 | Bank transfer accounts (OS-27) and manual bank credit (OS-28) added. Approved by the CEO in chat ("DO BOTH"); both off at first. |
| 2 Jan 2027 | Public abuse report form added (OS-29), off at first. The CEO approved the form's design in chat. |
