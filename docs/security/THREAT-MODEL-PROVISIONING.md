# Threat Model — Provisioning Job Engine

| | |
|---|---|
| Epics | Service lifecycle and provisioning orchestration (WS-10) |
| Method | STRIDE per element of the data-flow diagram |
| Requirements | PRV-001…006, PRV-011, ORD-003, ORD-005, NFR-005, OPS-011 |
| Standard | OWASP ASVS 5.0 — Level 2 |
| Status | Engine written **before** its code (10 Dec 2026). Section 4.1, the domain registration handler, added before its code (11 Dec 2026). Section 4.2, staff actions on jobs, added before its code (11 Dec 2026). Section 4.3, automatic refund, added before its code (11 Dec 2026). Section 4.4, staff alerts, and section 4.5, the registrar circuit breaker, added before their code (12 Dec 2026). The fraud-review release adds its own section before its code. Section 4.9, the fraud-hold alert, added before its code (13 Dec 2026). |

## 1. Scope

In scope:

- Starting fulfilment when an order is paid: one durable job per order line.
- The job table, its states and the worker that runs jobs: claiming, leases, retries with backoff, error classification, recovery after a worker dies.
- Rolling job results up into the order's status.
- The staff view of an order's jobs.

Out of scope, each with its own section or model:

- What a handler does at a provider (domain registration: THREAT-MODEL-DOMAIN-REGISTRAR.md and a PV section before that code; hosting and VPS later).
- Compensation and refunds after a failure (refund rules: THREAT-MODEL-PAYMENTS.md).
- Customer-facing service screens.

## 2. Assets

| Asset | Why it matters |
|---|---|
| Paid orders | Customers paid; every paid line must be delivered once, or failed visibly |
| Provider spend | A duplicated registration or server costs real money at the provider |
| Order and job state | Decides what is delivered, refunded or shown to staff and customers |
| Provider credentials | Held only by the provider worker (PC-6); jobs never carry them |

## 3. Data flow and trust boundaries

```
payments worker / webhook ── order paid (status 'paid', in the payment transaction)
provider worker loop
   ├─ FulfilmentStarter: paid order ──(one transaction, invoice row locked)──▶ status fulfilling + one job per line
   │                       └─ flagged order ──▶ status fraud_review, no jobs
   ├─ reclaim: running job whose lease ran out ──▶ retry_wait, marked uncertain
   └─ ProvisioningWorker: claim one due job (FOR UPDATE SKIP LOCKED, lease token)
          ──▶ handler (outside the transaction; provider calls through ProviderHttpClient)
          ──▶ record outcome only while the lease token still matches ──▶ events, order roll-up
admin console ── read-only: an order's jobs and their timeline (orders.view)
```

Boundaries:

1. Job rows hold **references** (order id, line number, kind), never copies of customer data or credentials. A handler reads the immutable order line when it runs.
2. Provider replies are untrusted. Only fixed outcome codes reach the job table, never provider text.
3. The web tier never runs jobs, and nothing a customer sends can create, change or retry one.

## 4. Design decisions

| ID | Decision |
|---|---|
| PV-1 | **The order status is the outbox.** A payment sets the order to `paid` (unchanged). The provider worker's `FulfilmentStarter` picks up paid orders and, in one transaction, locks the invoice row, moves the order `paid → fulfilling` with a conditional update, and inserts one job per order line. So either the order is fulfilling and all its jobs exist, or nothing changed. A crash between payment and start loses nothing: the order is still `paid` and is started on the next loop. |
| PV-2 | **No fulfilment for money that is being given back.** The starter runs only when the invoice is `paid` and the invoice has no refund in `pending_approval`, `approved` or `submitted`. Refunds lock the same invoice row (PT-46), so a full refund and the start cannot both win: either the order is cancelled before it starts, or it starts and the refund leaves it as it is (the existing rule). An order waiting on a refund decision is not started; it starts once the refund is rejected or cancelled. |
| PV-3 | **Fraud hold (ORD-005).** An order placed with `flagged_for_review` moves `paid → fraud_review` instead, with no jobs, and the hold is audited. Releasing it is a staff action that moves it straight to `fulfilling` and starts its jobs (section 4.7). |
| PV-4 | **One job per line and kind, enforced by the database.** `UNIQUE (order_id, line_no, kind)`, so a second start, a replay or a race inserts nothing. Jobs have a ULID-style random id; kinds are a fixed list (`domain_register` today) checked by a CHECK constraint. |
| PV-5 | **States.** `queued → running → succeeded | retry_wait | failed | needs_staff`; `retry_wait → running`; `running → retry_wait` when its lease runs out. `succeeded` and `failed` are final. `needs_staff` stays open until staff act (a later section). Any other change throws, and every write is a conditional update on the expected state. |
| PV-6 | **Leases, not locks held across provider calls.** A worker claims one due job with `SELECT … FOR UPDATE SKIP LOCKED`, sets it `running` with a fresh random lease token, a 10-minute lease and `attempts + 1`, and commits **before** calling the handler. The outcome is written only `WHERE id = ? AND state = 'running' AND lease_token = ?`, so a worker that was presumed dead cannot overwrite a newer attempt. Two workers never run the same job at once while its lease holds. |
| PV-7 | **A killed worker loses nothing (PRV-003).** Each loop first moves `running` jobs whose lease has run out to `retry_wait`, due now, with `uncertain = 1` and the code `worker_lost`. *Uncertain* tells the handler that the last attempt may have reached the provider, so it must check the provider's state before acting again (for registration: look the domain up in our account first). An uncertain job that has used all its attempts goes to `needs_staff`, never to `failed`, because money may have been spent. |
| PV-8 | **Error classification (PRV-004).** A handler returns exactly one outcome: `succeeded` (with an optional provider reference of at most 64 safe characters), `retry` (transient: transport, timeout, rate limit, provider 5xx), `failed` (permanent and certain that nothing was bought: e.g. the name is taken, the extension is not offered), or `needs_staff` (only a person can fix it: credential refused, provider balance too low, writes disabled, state unknown). An exception from a handler counts as `retry` with `handler_error`, and, because it may have happened after a provider call, it also marks the job uncertain. The worker logs `provisioning.handler_error` with the job, its kind and attempt, the exception class (and the class of the exception that caused it), its code (for a database error, the SQLSTATE and driver code) and the file and line it was thrown from. The message is never logged, because it may hold provider or customer data. A `failed` result on an uncertain job becomes `needs_staff`. Outcome codes match `^[a-z][a-z_]{0,31}$`; anything else is stored as `invalid_code`. Provider bodies, headers and customer data are never stored or logged. |
| PV-9 | **Backoff (PRV-005).** At most 6 attempts. Waits after attempts 1–5: 1, 5, 15, 60 and 240 minutes, each with up to 20% random jitter, so failures do not retry in step. A `retry` after the last attempt becomes `failed`, or `needs_staff` if the job is uncertain (PV-7). |
| PV-10 | **Only kinds with a handler are claimed.** The worker claims only kinds it has a handler for. Until the registration handler ships, paid domain orders move to `fulfilling` and their jobs wait `queued`; nothing is marked failed for lack of code. |
| PV-11 | **Roll-up (ORD-003).** After each outcome, in the same transaction, the order is finished once none of its jobs is open (`queued`, `running`, `retry_wait`, `needs_staff`): all succeeded → `fulfilled`; none succeeded → `failed`; otherwise → `partially_fulfilled`. The update is conditional on `fulfilling`. |
| PV-12 | **Timeline (OPS-011, PRV-006).** Every change appends a row to `provisioning_job_events` (job, time, event, attempt, code). The runtime user may only SELECT and INSERT there; jobs get SELECT, INSERT and UPDATE of the state columns only. |
| PV-13 | **Staff view.** The admin order detail lists the order's jobs: line, domain, kind, state, attempts, next attempt, last code, uncertain flag and the timeline. Same `orders.view` permission as the rest of the page; no new write endpoints in this change. |
| PV-14 | **Where it runs.** The engine runs in the provider worker, the only service with the provider credential key and egress (PC-6). The database is the source of truth; the worker polls it every loop (about every second). Redis dispatch is not used: at our volume it adds a second source of truth without a real gain, and a lost Redis message could never lose a job anyway. |

### 4.1 Domain registration handler (PV-15 to PV-24)

CEO decision, 11 Dec 2026: staging never registers a real domain. It runs the whole flow against a simulated registrar; the first real registrations happen in production, watched by staff. No registrar test credentials are used.

| ID | Decision |
|---|---|
| PV-15 | **One handler, one port.** `DomainRegisterHandler` runs `domain_register` jobs. Registrars are reached through a `DomainRegistrar` port with two calls: `register` and `find` (is this domain in our account). The registrar is the one stored on the order line at checkout, never chosen again. Only DomainNameAPI and go54 have a registration adapter; a line priced at any other registrar goes to `needs_staff` with `registrar_unsupported` and nothing is called. |
| PV-16 | **Staging simulates, production registers.** Outside production the handler is wired to `SimulatedRegistrar` for each registrar production can register at (DomainNameAPI and go54, so staging gives `registrar_unsupported` for the same lines production does) and never to a real adapter. The simulator refuses to be built when `APP_ENV` is `production`. In production the real adapters are used and the DR-4 write guard still applies underneath (writes need `REGISTRAR_WRITES=enabled`). To test the other paths on staging, a name starting `simulate-taken-` is refused by the simulator and one starting `simulate-timeout-` behaves like a timeout. Domains recorded by the simulator are marked `simulated`. |
| PV-17 | **Registrant from the invoice.** Registrant, admin, tech and billing contacts are the invoice's bill-to details, which are frozen when the order is placed, plus the account owner's email. The handler checks them before any call: name, address line 1, city, region, a two-letter country and an E.164 phone, split into country calling code and number (E.164 country codes are prefix-free, so the split needs no per-country table). Anything missing or malformed goes to `needs_staff` with `registrant_invalid`. Contact data goes only to the registrar; it is never stored in jobs, events, logs or audit details. |
| PV-18 | **Name servers.** `DOMAIN_DEFAULT_NAMESERVERS` may list 2 to 4 host names. When it is empty, DomainNameAPI gets its own parking name servers and go54 gets none, so go54 applies its own default. An invalid setting does not stop the worker: each job goes to `needs_staff` with `nameservers_invalid`. |
| PV-19 | **Loss guard (DX-7).** Before every register call, the handler reads the latest accepted register cost for the line's registrar and extension and the latest accepted exchange rates. It converts the cost into the order currency, rounding up, and compares it with the line's price before tax. If the cost is higher, the job goes to `needs_staff` with `loss_hold` and the hold is audited as `provisioning.loss_hold` with the registrar, extension, cost and price. A missing cost or missing rates give `cost_unknown`. The registrar is not called in either case. Lines are one year today; any other period gives `period_unsupported`. Staff approval of a held job comes with the staff actions (R-2). The guard also runs on staging. |
| PV-20 | **Never register twice.** On an uncertain job (PV-7) the handler only calls `find`. If the domain is in our account, it is recorded and the job succeeds. Otherwise the job is retried as uncertain with `registration_unconfirmed`, and after its last attempt it goes to `needs_staff`. An uncertain job never calls `register` again, because a registration that timed out may still complete at the registry. |
| PV-21 | **Reply classification.** Only status codes and a few named fields are read; provider text is never kept. **DomainNameAPI:** a 2xx reply naming the same domain and without `success: false` means `succeeded`, with the numeric id as reference. A 2xx `success: false`, 400, 404, 409 or 422 means `failed` with `registrar_refused`. 401, 403 or a redirect means `needs_staff` with `registrar_unauthorised`. 429 means `retry` with `rate_limited`. 5xx, a transport failure or an unreadable 2xx means `retry`, marked uncertain. **go54** (replies undocumented, GO-10): a 2xx JSON object without an `error` field is confirmed with `find`. If the domain is in our account, the job succeeds; otherwise it is retried as uncertain. A JSON object with a string `error`, on a 2xx or 4xx, means `failed` with `registrar_refused`. Unauthorised, rate-limited and 5xx or transport replies are handled as for DomainNameAPI, and a non-JSON reply is uncertain. **Both:** a write-guard refusal means `needs_staff` with `writes_disabled`, and a missing credential means `needs_staff` with `credential_missing`. A refusal on an uncertain job still becomes `needs_staff` (PV-8). |
| PV-22 | **Uncertain without an exception.** A handler can return `retry` marked uncertain (`JobOutcome::retryUncertain`), so a timeout after sending is recorded as uncertain without throwing. |
| PV-23 | **Domain record.** A registered domain gets one row in `domains`: account, order line, name, registrar, provider reference, `simulated` flag, registration time and expiry, which is computed from our clock plus the line's years. `UNIQUE (order_id, line_no)` makes the insert idempotent: a crash between the insert and the job outcome leaves an uncertain job, which finds the domain and records nothing new. The runtime user may only SELECT and INSERT, so the insert is a plain `INSERT`, and only a duplicate-key error on `uq_domains_line` is treated as "already recorded". `INSERT ... ON DUPLICATE KEY UPDATE` needs the UPDATE privilege even when nothing is duplicated: on staging it failed every registration (12 Dec 2026, PV-T43). |
| PV-24 | **go54 write calls.** Two new fixed operations: `POST /order/domains/register` (form body, declared as a Register write) and `GET /domains/{domain}/information` (declared as a DomainDetails read; replaced by the approved domain sync in PV-57). The domain is put in the path only after it is checked as a lower-case name of LDH or punycode labels; no other value reaches a path. |

### 4.2 Staff actions on jobs that need staff (PV-25 to PV-32)

A job in `needs_staff` waits for a person (PV-5). These are the only ways a person changes a job. Compensation (section 4.3), alerts, the circuit breaker and the fraud-review release (section 4.7) add their own sections.

| ID | Decision |
|---|---|
| PV-25 | **Who and how.** One endpoint, `POST /admin-api/v1/orders/jobs/action`, with the job id, one fixed action, the member's own fresh authenticator code and, where PV-29 asks for it, a confirmation flag. It needs `provisioning.job.manage` (the Provisioning Operator role), checked on the route and again in the service. Limits per member: 30 actions an hour, and 5 code attempts in 15 minutes. The shape is checked before the code, so a malformed request never spends a recovery code. Only the provider worker ever runs a job; an action only changes the job row, so the web tier still never calls a provider (PC-6, boundary 3). |
| PV-26 | **Only on `needs_staff`, in one transaction.** The order row and then the job row are locked (the PV-11 lock order). The action applies only if the job is still `needs_staff`; otherwise it is refused with `job_not_waiting` and nothing changes. So two members acting at once, or an action racing the worker, change the job once. The state machine gains exactly two moves: `needs_staff → queued` and `needs_staff → failed`. |
| PV-27 | **Retry.** `needs_staff → queued`, due now, with a fresh budget of attempts (the count restarts at 0, so PV-9 applies again). The uncertain flag is **kept**: an uncertain job still only looks the domain up (PV-20). Use it once the cause is fixed: a credential, the registrar balance, the name-server setting, the write switch, a registrar outage. |
| PV-28 | **Approve the price.** Only when the last code is `loss_hold` or `cost_unknown` and the job is not uncertain. It sets `loss_approved` on the job and queues it as in PV-27. The handler then skips the loss guard (PV-19) for that job only; every other check still runs. The approval is audited with the actor; the cost and price were audited when the job was held. |
| PV-29 | **Register again (uncertain jobs).** Only on an uncertain job, and only with `confirm_not_registered: true`: the member states they looked in the registrar account and the domain is not there. It clears the uncertain flag and queues the job as in PV-27, so the worker calls `register` again. This is the one action that can lead to a second register call, so it needs the confirmation, the fresh code and the audit record. A registry never registers one name twice, so being wrong costs a refusal rather than a second domain. |
| PV-30 | **Give up.** `needs_staff → failed` with the code `staff_gave_up`, and the order is rolled up (PV-11). On an uncertain job it also needs `confirm_not_registered: true`, because a failed line is refunded and money may have been spent (PV-T8). Once the order is finished, the line is refunded automatically (section 4.3). |
| PV-31 | **Record.** Each action appends one `staff_action` event to the job's timeline, with the action as its code, and one audit record: `provisioning.job_action` (actor, order, job, action, the code the job was waiting on and whether it was uncertain). Every refusal is audited as `provisioning.job_action_refused` with a fixed reason. Neither holds customer data. The runtime user may update the new `loss_approved` column too; nothing else changes in the grants. |
| PV-32 | **Plain words.** The order page shows each job's last code as a sentence a member can act on (for example `writes_disabled`: "Real registrations are switched off on this server"), with the code kept beside it. The actions a job allows are the only buttons shown for it, and only to members with the permission; the server checks everything again. |

### 4.3 Automatic refund of failed lines (PV-33 to PV-40)

CEO decision, 11 Dec 2026: a line that could not be delivered is refunded automatically to the card or bank account that paid for it, under the staff refund rules (THREAT-MODEL-PAYMENTS.md PY-22 to PY-31, section 15).

| ID | Decision |
|---|---|
| PV-33 | **When.** Once per order, after it is finished (PV-11): status `failed` or `partially_fulfilled`, with at least one `failed` job, and no compensation recorded for it yet. Both statuses are final, so the lines to refund cannot change afterwards. `needs_staff` jobs are never refunded: the order is not finished while one is open. |
| PV-34 | **Where it runs.** The payments worker, the service that already pays refunds out (PY-27), takes at most 5 orders a loop. It writes rows only; the money leaves through the existing payout steps. The provider worker and the web tier are not changed. |
| PV-35 | **Which payment.** The invoice's one payment attempt that paid it (PY-9: a `payment` ledger entry for the attempt) and is `succeeded`, in the invoice's currency. No such payment, more than one, or one that already has a refund that counts (PY-22, ER-5: any live refund or unclaimed outside refund) means nothing is refunded automatically and the order is marked `needs_staff` with a fixed code, so a person decides. |
| PV-36 | **How much.** A `failed` order: everything still refundable on the payment, which includes the processing fee (PY-20), because nothing was delivered. A `partially_fulfilled` order: the sum of the failed lines' totals including VAT, from the stored order lines; the fee is kept because part of the order was delivered. The amount is worked out and checked again under the payment-attempt lock (PY-22), in the same transaction as the refund it creates. |
| PV-37 | **The refund.** One refund with destination `gateway` and reason `provisioning_failed`, marked as requested by `compensation` instead of a staff member. At or below the PY-23 threshold it is approved at once: credit note, ledger entry, and the payments worker pays it out (PY-27). Above the threshold it waits in `pending_approval` for any member with `billing.refund.approve`. If any failed line was given up by a member (PV-30, code `staff_gave_up`), the refund always waits for an approver, whatever the amount, so a member's decision to give up and the money leaving are two separate steps. |
| PV-38 | **Once only.** The compensation row is keyed by the order and written in the same transaction as the refund, under the attempt lock. A second worker, a crash or a replay finds the row and does nothing. The outcome is one of `requested` (with the refund), `nothing_left` (the payment was already fully refunded) or `needs_staff` (with a code). Rows are insert-only for the runtime user. |
| PV-39 | **Record and notices.** Each compensation is audited as `provisioning.compensated` (order, outcome, code, refund, amount, currency), and the refund as `refund.requested` with the actor `system`; an approved refund also records `refund.approved` and `credit_note.issued`. Billing and the staff managers get the usual refund notice; the customer gets the usual refund email with the credit note once it is approved (PY-26). A `needs_staff` result is logged as a warning and shown on the order page. |
| PV-40 | **Staff view.** The order page shows the compensation: outcome, code in plain words, and the refund it created. The Refunds screen shows "PaxofiCloud (automatic)" as the requester. Any approver may approve or reject an automatic refund; nobody can be "the requester" of one, so the own-refund rule does not apply, and only approvers can cancel it. A rejected or cancelled automatic refund is not created again; staff refund by hand if needed. |

### 4.4 Staff alerts (PV-41 to PV-48)

Closes R-7: until now a job or a compensation that needs a person waited silently on the order page.

| ID | Decision |
|---|---|
| PV-41 | **When.** (a) The provider worker records a job as `needs_staff` (PV-5): only after the write succeeded, so a stale worker whose lease was lost (PV-6) sends nothing. This includes a job whose lease ran out on its last attempt (PV-7, code `worker_lost`, always uncertain). (b) The payments worker records a compensation with the outcome `needs_staff` (PV-38). Refunds that wait for an approver are already emailed (PY-26) and are unchanged. Staff actions, retries, reclaimed leases and succeeded jobs send nothing. |
| PV-42 | **Who.** Read at send time, active members only (a suspended or revoked member gets nothing). (a) Jobs: holders of a role with `provisioning.job.manage` (Provisioning Operator) and the staff managers. (b) Compensations: holders of a role with `billing.refund.issue` (Billing) and the staff managers, because the fix is a refund by hand. |
| PV-43 | **Content: references and codes only.** The order number (`PXO-…`), the alert type (`job` or `compensation`), the job kind, the fixed code (`^[a-z][a-z_]{0,31}$`), whether the job is uncertain (with the line "it may already have been bought: check the registrar account before acting"), the time, and a link to the admin Orders page (PV-48). Never the domain name, the customer's name, email or address, amounts, registrant data or provider text. The member opens the order page, which needs `customer.view`, to see more. |
| PV-44 | **No flood.** (1) At most one alert per order per alert type per UTC day, claimed with a Redis `SET NX` key that lives 26 hours, so an order with several stuck lines sends one email. (2) At most **20** alerts per hour in all, counted by the existing Redis rate limiter, so a registrar outage that sends many jobs to staff at once cannot fill the members' inboxes or use up the email quota. An alert over the cap is not sent; it is logged as `provisioning.staff_alert_suppressed`, and the daily summary (PV-45) covers it. (3) If Redis cannot be reached, nothing is sent (a fault never becomes a flood) and `provisioning.staff_alert_failed` is logged. Limits are code constants, not settings. |
| PV-45 | **Daily summary.** Once per UTC day, at the first provider-worker loop after 07:00 UTC (08:00 in Lagos), claimed with a Redis `SET NX` key, if any job is `needs_staff` the job recipients (PV-42 a) get one email with the number of waiting jobs, how many are uncertain, and when the oldest started waiting. It catches alerts that were capped, lost to a Redis fault or missed. No summary is sent when nothing waits. It is not counted against the hourly cap. |
| PV-46 | **Alerts never change the work.** Alerts run after the job or compensation transaction has committed. Any failure (directory, outbox, Redis, template) is caught, logged with the exception class only, and never changes the outcome, the job state or the order, and never stops the worker loop. |
| PV-47 | **Evidence.** Each alert or summary sent logs `provisioning.staff_alert` and appends the audit event `provisioning.staff_alert` with codes and counts only: alert type, order id (not for the summary), code, uncertain flag, number of members emailed, and for the summary the waiting and uncertain counts. The job's own timeline already records the `needs_staff` event (PV-12). |
| PV-48 | **Findable.** The Orders page's "Needs attention only" filter also lists orders with a job in `needs_staff`, so the order number in an alert leads straight to it. Compensations that needed staff are not in the filter: the record has no open or closed state (R-12). |

### 4.5 Registrar circuit breaker (PV-49 to PV-56)

PRV-011 and VPS D-13: when a registrar is down, stop calling it for a while instead of spending every waiting job's attempts against it. This section covers the registrars, the only providers the engine calls today; VPS providers will use the same breaker when their handlers ship.

| ID | Decision |
|---|---|
| PV-49 | **Per registrar, shared by all workers.** One breaker per registrar name (`domainnameapi`, `go54`), wrapped around its `register` and `find` calls. The staging simulator is wrapped too, so the breaker can be tried there with `simulate-timeout-` names (PV-16). Its state is in Redis (PCF reference: "circuit breaker per provider, state in Redis"), so every provider worker sees the same state. Keys hold only the registrar name, counts and times. |
| PV-50 | **What counts as a failure.** Only replies that say the registrar could not be reached or could not answer: the codes `transport`, `registrar_error`, `reply_unreadable` and `rate_limited`, and an exception thrown by the adapter. An answer, good or bad, is not a failure: success, `registrar_refused`, `registration_unconfirmed` (the domain is not in our account) and every `needs_staff` code (credentials, writes switched off) reset the count. So a registrar that refuses one domain, or a wrong setting, never trips the breaker. |
| PV-51 | **When it opens.** After **5 failures in a row** (the count lives 2 hours). It opens for **5 minutes**; each time it opens again within 24 hours the time doubles (10, 20, 40), up to **60 minutes**. |
| PV-52 | **While open: defer, do not spend.** A job whose registrar is open does not call it. The job goes back to `retry_wait` with the code `circuit_open`, due when the breaker may close plus up to 60 seconds of random spread, and **the attempt is given back**: the 6-attempt budget (PV-9) is for real calls. The uncertain flag is unchanged: an uncertain job still only looks the domain up (PV-20) when it runs again. The timeline gets a `retry` event with the code `circuit_open`. |
| PV-53 | **Half-open probe.** When the open time is over, **one** job at a time may call the registrar, claimed with a Redis `SET NX` key that lives 120 seconds (longer than the call timeout). Others are deferred by 60 seconds. A probe that gets an answer closes the breaker (count and level cleared); a probe that fails opens it again for the next, longer time. |
| PV-54 | **Fail open on Redis faults.** If Redis cannot be reached, calls go ahead as if there were no breaker and the fault is logged as `provisioning.circuit_failed`. The backoff (PV-9) still limits retries, and a Redis fault never stops registrations. |
| PV-55 | **Staff are told.** Opening logs `provisioning.circuit_opened` and appends the audit event `provisioning.circuit_opened` (registrar, open seconds, level). Provisioning Operators and staff managers get one email per registrar per UTC day (PV-42 a recipients, PV-44 claim and hourly cap), with the template `registrar-unavailable`: the registrar's name, how long calls are paused and that jobs will retry by themselves. Closing logs `provisioning.circuit_closed`. |
| PV-56 | **Plain words.** The order page shows `circuit_open` as "The registrar has been failing, so calls to it are paused for a few minutes. The job will try again by itself and has not used up an attempt." |

### 4.6 go54's approved API actions (PV-57 to PV-59)

On 12 Dec 2026 go54 support pointed us to its list of approved reseller API actions ("Domain Reseller API actions" in its knowledge base): register, transfer, renew, EPP code, contact details (get and update), transfer sync, domain sync, registrar lock (get and update) and nameservers (get and update). Each has a documented call and request fields; replies are still not documented (R-3). `GET /domains/{domain}/information`, which `find` used (PV-24), is not on the list.

| ID | Decision |
|---|---|
| PV-57 | **`find` uses the approved domain sync.** `POST /domains/{domain}/sync` with the form field `domain`, declared as a DomainDetails **read**: it asks go54 for the domain's status and expiry and changes nothing at the registry, so the DR-4 write guard passes it on staging. The domain is put in the path and the form only after the PV-24 name check. Replaces `GET /domains/{domain}/information`. |
| PV-58 | **What counts as "registered".** A sync reply proves the domain is in our account only when it is a 2xx JSON object with no `error` field **and** either `active` is true or `expirydate` is a real calendar date (`YYYY-MM-DD`, optionally with a time). Anything else (an error, an empty or HTML reply, a list, `active` false with no date) is *not confirmed*: the job stays uncertain and is retried with `find`, never marked succeeded. 401 or 403 needs staff (`registrar_unauthorised`), as before. Only `error`, `active` and `expirydate` are read; nothing from the reply is stored or logged. |
| PV-59 | **Register sends every documented contact.** The documented register call lists `contacts[registrant]`, `[tech]`, `[billing]` and `[admin]` as required, each with `firstname`, `lastname`, `fullname`, `companyname`, `email`, `address1`, `address2`, `city`, `state`, `zipcode`, `country` and `phonenumber`. We send the same customer contact in all four (the order's registrant, exactly the data the customer entered for this domain), add `fullname` (first and last name) and `zipcode`, and keep `postcode` and `tax_id`, which go54's own WHMCS module sends. No other personal data is added, and nothing is sent to anyone but go54 (PV-21). |

### 4.7 Fraud-review release (PV-60 to PV-65)

An order placed with `flagged_for_review` (the billing country has a lower tax rate than where the visitor is, CD-12) waits in `fraud_review` once paid, with no jobs (PV-3). A person then decides: deliver it, or give the money back. Until now there was no way to deliver it, and giving the money back left the order "under review" for ever, because a full refund cancels only an order that is still `paid` (PY-24).

| ID | Decision |
|---|---|
| PV-60 | **Who and how.** One endpoint, `POST /admin-api/v1/orders/release`, with the order id, one reason from a fixed list (`customer_confirmed`, `payment_confirmed`, `known_customer`, `other`) and the member's own fresh authenticator code. It needs `provisioning.job.manage` (the Provisioning Operator role, which the founder holds), checked on the route and again in the service: a release spends nothing by itself and delivers only what was paid, like a job retry. Limits per member: 20 releases an hour, and 5 code attempts in 15 minutes. The shape is checked before the code, so a malformed request never spends a recovery code. |
| PV-61 | **One transaction, the starter's locks.** The invoice and then the order are locked (the PV-11 order, the same as refunds). The release applies only if the order is still `fraud_review`, its invoice is `paid` and no refund that may still give money back is open (PV-2); otherwise it is refused with `not_held`, `not_paid` or `refund_open` and nothing changes. Two members releasing at once, or a release racing a refund approval, change the order once. |
| PV-62 | **Straight to delivery.** The order moves `fraud_review → fulfilling` in one conditional update (checked as `fraud_review → paid → fulfilling` against the CD-25 state machine, which is unchanged), and one queued job is created per line by the same code as a normal start (PV-1, PV-4 unique key). It never goes back to `paid`, because the starter would hold it again: `flagged_for_review` stays set as a record of why it was held, and the runtime user cannot change it (CD-24). No grant changes. Nothing here calls a provider; the worker runs the jobs as usual. |
| PV-63 | **Rejecting is a refund.** There is no reject action. "Cancel and refund in full" (payments SC-4) is already offered on a held order, with every refund control (`billing.refund.issue`, fresh code, the second approver above the threshold). Refunds gain the reason `suspected_fraud` (a migration widens the reason check constraint). When the refund credits the invoice in full, the order is cancelled if it is still `paid` **or `fraud_review`** (PY-24 extended); an order already released stays as it is. While that refund is open, the order cannot be released (PV-61). |
| PV-64 | **Record.** A release is audited as `order.fraud_released` (actor, order, reason) and each refusal as `order.fraud_release_refused` with a fixed reason. Neither holds customer data. The customer is not emailed: they were never told about the hold, and the normal delivery emails follow. |
| PV-65 | **On the order page.** A held order shows "Release for delivery" beside "Cancel and refund in full", only to members with the permission and only while the order is `fraud_review` with a paid invoice; the server checks everything again. The dialog shows why it was flagged (billing and visitor country), the fixed reasons and the code field, and says that rejecting means refunding in full. |

### 4.8 Simulated orders shown to the customer (PV-66)

| ID | Decision |
|---|---|
| PV-66 | **"Simulated" on the customer's orders (13 Dec 2026).** On staging every registration goes to `SimulatedRegistrar` (PV-16), so a finished test order said "Complete" as if the domain were really registered. The customer orders API (`GET /api/v1/orders`, `GET /api/v1/orders/detail`) now gives each line `simulated` (true only when its `domains` row has `simulated = 1`) and each order `simulated` (true when any line is). The value is read from the account's own rows with the existing account scope; nothing new is stored. The dashboard's recent orders and the Billing order list show a "Simulated" badge next to the status, and the dashboard shows one note, "Test orders on staging: orders marked Simulated went through the whole flow, but no real domain was registered and no registrar was charged." Production can never build the simulator (PV-16), so production rows are always `simulated = 0` and nothing is shown there. |

### 4.9 Staff alert on a fraud hold (PV-67 to PV-70)

Closes R-14. Builds on section 4.4 (staff alerts) and section 4.7 (release).

| ID | Decision |
|---|---|
| PV-67 | **When.** The provider worker's starter moves an order `paid → fraud_review` (PV-3) and audits `order.fraud_hold`. Only after that conditional update has committed, and only in the call that made it, does it raise the alert, so an order is held, and alerted, once. A failure to alert never changes the hold (PV-46). |
| PV-68 | **Who.** Read at send time, active members only: holders of a role with `provisioning.job.manage` (they can release it, PV-60), holders of a role with `billing.refund.issue` (they can cancel and refund it, PV-63), and the staff managers. |
| PV-69 | **Content and limits.** The section 4.4 alert with the type `fraud_hold` and the code `flagged_for_review`: the order number, the time, the two ways forward (release for delivery, or cancel and refund in full) and a link to Orders. Never why it was flagged (billing and visitor country stay on the order page, behind `customer.view`), the customer, the domains or amounts. The same claim (one per order per type per UTC day) and the same shared cap (20 alerts an hour) as PV-44; Redis down sends nothing (R-11). Logged and audited as `provisioning.staff_alert` with type, order id, code and members (PV-47). |
| PV-70 | **In the daily summary.** The PV-45 summary also counts orders waiting in `fraud_review`, so a capped or lost alert is caught the next morning. It is sent when any job waits **or** any order is held; it says how many of each. The order count is read with constant SQL; nothing else about the orders is read. |

### 4.10 Premium and availability check before registration (PV-71 to PV-76)

CEO decision, 13 Dec 2026: trust our registrar's answer for each name, keep refusing premium names (CRT-003), and ignore other registrars' "premium" labels. Checkout already blocks taken, unknown and premium names (CD-23), but a name can change between checkout and registration (a registry sets a premium price, or someone else registers it first), and a paid order is not registered until the worker runs it. So the handler asks again, for that one name, just before it buys.

| ID | Decision |
|---|---|
| PV-71 | **When.** On every job that would call `register`: after the period, name-server, registrant and loss-guard checks (PV-17 to PV-19), and immediately before the call. A staff price approval (PV-28) skips only the loss guard, never this check. An uncertain job (PV-20) only looks the domain up, so it is not checked. |
| PV-72 | **Who answers.** The same availability check customer search uses (`RoutedAvailabilityChecker`, GO-16): today DomainNameAPI answers every zone, Nigerian ones included, because go54 has no approved lookup. One name per job, so one extra read call per registration; reads are allowed by the DR-4 write guard. Only the answer's status and premium flag are used; a premium price, if one came back, is audited but never decides anything. |
| PV-73 | **Premium.** A name the registrar marks premium, whatever its status, is not bought: the job goes to `needs_staff` with `premium_name`, and the hold is audited as `provisioning.premium_hold` with the order, line, registrar and extension (and the premium cost when the registrar gave one). The PV-41 alert tells staff. Staff can retry (the check runs again) or give up, which refunds the line (PV-33); *Approve price* is not offered, so a premium name is never bought at the standard price by a click. |
| PV-74 | **Taken or unavailable.** The name was free at checkout and is not now. Nothing has been sent to the registrar for this job (a job that may have reached it is uncertain, PV-7, and never gets here), so the job ends `failed` with `domain_taken` or `domain_unavailable`, and the line is refunded automatically (PV-33). We do not look the domain up in our account first: a second customer who ordered the same name before the first was registered must not be handed the first customer's domain. |
| PV-75 | **No answer.** An `unknown` answer, or a registrar call that failed with a retryable reason, gives `retry` with `availability_unknown`, not uncertain, because nothing was bought; the normal backoff applies (PV-9). A refused or missing credential gives `needs_staff` with `registrar_unauthorised` or `credential_missing`. No check connected, or no answer at all for the name (its checking registrar is not connected), gives `needs_staff` with `availability_unchecked`. The register call is never made without an `available`, non-premium answer. |
| PV-76 | **Staging.** Staging still never buys (PV-16). Its handler uses the real check when one is connected, so a real premium name also holds there, wrapped by a simulator that answers names starting `simulate-premium-` as premium and `simulate-taken-` as taken without asking anyone. With no check connected, other names are answered as available, so staging can still be tested end to end. The simulator refuses to be built in production. |

## 5. Threats (STRIDE)

| ID | STRIDE | Threat | L | I | Mitigation | Test |
|---|---|---|---|---|---|---|
| PV-T1 | T | The same line is provisioned twice (double start, replayed webhook, two workers), spending twice at the provider | 2 | 3 | PV-1 conditional start, PV-4 unique key, PV-6 SKIP LOCKED + lease token | `FulfilmentStarterTest`, `ProvisioningWorkerTest`, `ProvisioningStoreIntegrationTest` |
| PV-T2 | D | A worker dies mid-job and the paid line is never delivered | 2 | 3 | PV-7 lease expiry → retry, uncertain → check first; PV-1 start survives a crash | `ProvisioningWorkerTest`, integration |
| PV-T3 | T | A stale worker that was presumed dead overwrites a newer attempt's result | 1 | 2 | PV-6 outcome written only with the matching lease token | `ProvisioningStoreIntegrationTest` |
| PV-T4 | E | An order whose money is being refunded, or one flagged as fraud, is delivered anyway | 2 | 3 | PV-2 invoice lock and refund check, PV-3 fraud hold | `FulfilmentStarterTest`, integration |
| PV-T5 | D | A failing provider is hammered by tight retries, or a bad job loops forever | 2 | 2 | PV-9 bounded attempts with backoff and jitter | `ProvisioningWorkerTest` |
| PV-T6 | R | Nobody can tell what happened to a paid order | 2 | 2 | PV-12 append-only timeline, PV-13 staff view, PV-3 audit | `ProvisioningWorkerTest`, `AdminOrdersTest` |
| PV-T7 | I | Provider replies or customer data leak into job rows, logs or the admin view | 2 | 2 | PV-8 fixed codes only, references not copies (boundary 1) | `ProvisioningWorkerTest` |
| PV-T8 | T | A job is marked failed (and later refunded) although the provider did act | 2 | 3 | PV-7/PV-8: uncertain jobs never become `failed`, exceptions mark uncertain | `ProvisioningWorkerTest` |
| PV-T9 | E | A customer or staff request creates or changes jobs | 1 | 3 | Boundary 3: no write endpoints; jobs created only by the starter | `AdminRouteCoverageTest` |
| PV-T10 | T | A registration times out, is retried and the domain is bought twice | 2 | 3 | PV-20: an uncertain job only looks up the domain, it never registers again | `DomainRegisterHandlerTest` |
| PV-T11 | E | Staging registers a real domain and spends real money | 2 | 3 | PV-16: simulator wired outside production and refused in production; DR-4 write guard underneath | `SimulatedRegistrarTest`, `RegistrarWriteCoverageTest` |
| PV-T12 | T | A domain is registered at a loss after a cost rise or rate move | 2 | 2 | PV-19 loss guard before every register call, audited hold | `DomainRegisterHandlerTest` |
| PV-T13 | I | Registrant contact data leaks into job rows, logs, audit or the admin view | 2 | 2 | PV-17: contacts sent only to the registrar; fixed codes only (PV-8) | `DomainRegisterHandlerTest` |
| PV-T14 | T | A refusal is read as success (customer told the domain is theirs) or a success as a refusal (refund for a bought domain) | 2 | 3 | PV-21 strict classification; go54 success confirmed with `find`; unclear replies are uncertain, never failed | `DomainNameApiRegistrarTest`, `Go54RegistrarTest` |
| PV-T15 | T | A crafted domain name changes the go54 request path | 1 | 3 | PV-24 name checked before it reaches the path; fixed operations only | `Go54RegistrarTest` |
| PV-T16 | E | Someone without the provisioning role, or with a stolen session, retries, approves or gives up a job | 2 | 3 | PV-25 permission on route and service, fresh code, limits, audit | `StaffJobActionsTest`, `AdminRouteCoverageTest` |
| PV-T17 | T | A staff action makes the same domain be bought twice, or a bought domain be refunded | 2 | 3 | PV-27 keeps the uncertain flag; PV-29 and PV-30 need a stated check of the registrar account on uncertain jobs | `StaffJobActionsTest`, `ProvisioningStoreIntegrationTest` |
| PV-T18 | T | An action races the worker or another member and changes a job that is no longer waiting | 2 | 2 | PV-26 locks and the `needs_staff` condition | `ProvisioningStoreIntegrationTest` |
| PV-T19 | T | A loss is approved by mistake or without trace | 2 | 2 | PV-28 only on held jobs, per job, fresh code, audited with the actor | `StaffJobActionsTest`, `DomainRegisterHandlerTest` |
| PV-T20 | R | Nobody can tell who changed a job or why | 2 | 2 | PV-31 timeline event and audit record for every action and refusal | `StaffJobActionsTest` |
| PV-T21 | T | A failed line is refunded twice (two workers, a crash, a replay), or refunded on top of a staff refund | 2 | 3 | PV-38 one row per order under the attempt lock; PV-35 any existing refund sends the order to staff; PY-22 check under the lock | `OrderCompensationsTest`, `CompensationIntegrationTest` |
| PV-T22 | T | A delivered line is refunded, or more than the failed lines cost | 2 | 3 | PV-33 only `failed` jobs of finished orders; PV-36 amounts from stored lines, the fee only when nothing was delivered; uncertain jobs never become `failed` (PV-7, PV-30) | `CompensationIntegrationTest` |
| PV-T23 | E | A member gives up a job and the money leaves on their decision alone | 2 | 2 | PV-37 a given-up line always waits for an approver with `billing.refund.approve` | `CompensationIntegrationTest` |
| PV-T24 | T | Money is sent somewhere other than where it came from | 1 | 3 | PV-37 destination is always the paying card or bank account through the gateway (PY-27); no account or destination is ever taken from input | `CompensationIntegrationTest` |
| PV-T25 | R | A customer is not told, or nobody can say why money was returned | 2 | 2 | PV-39 audit, staff notice and customer email; PV-40 order page | `OrderCompensationsTest` |
| PV-T26 | D/R | A paid line waits for staff for days because nobody looks at the order page | 2 | 2 | PV-41 alert at once, PV-45 daily summary while anything waits | `ProvisioningStaffAlertsTest`, `ProvisioningWorkerTest` |
| PV-T27 | D | A registrar outage sends dozens of jobs to staff and the alerts flood the members' inboxes and the email quota | 2 | 2 | PV-44 one per order per day, 20 per hour in all, nothing sent when Redis fails; PV-45 summary instead | `ProvisioningStaffAlertsTest` |
| PV-T28 | I | An alert email exposes the customer, the domain or the registrant's details to a mailbox outside the admin | 2 | 2 | PV-43 order number and fixed codes only; details stay behind the admin sign-in | `EmailTemplatesTest`, `ProvisioningStaffAlertsTest` |
| PV-T29 | T/D | An alert failure changes a job, blocks the worker or repeats the job | 1 | 3 | PV-46 alerts after commit, every failure caught and logged | `ProvisioningWorkerTest`, `OrderCompensationsTest` |
| PV-T30 | E/I | A member who left or lost the role keeps getting order alerts | 1 | 2 | PV-42 active holders read at send time | `ProvisioningStaffAlertsTest` |
| PV-T31 | D | A registrar outage burns every waiting job's attempts, so they all end `failed` or `needs_staff` and paid orders are refunded or stuck | 2 | 2 | PV-52 deferral gives the attempt back; PV-51 breaker | `CircuitBreakingRegistrarTest`, `ProvisioningWorkerTest` |
| PV-T32 | D | Workers keep hammering a failing registrar and get our account rate-limited or blocked | 2 | 2 | PV-51 open after 5 failures, longer each time; PV-53 one probe at a time | `RegistrarCircuitTest` |
| PV-T33 | D | A wrong setting or one bad domain trips the breaker and pauses every registration | 2 | 2 | PV-50 only "could not reach or answer" counts; an answer resets the count | `RegistrarCircuitTest` |
| PV-T34 | T | A deferred job loses its uncertain flag and buys a domain twice | 1 | 3 | PV-52 flag unchanged; the deferral never calls the registrar | `ProvisioningWorkerTest` |
| PV-T35 | D | A Redis fault stops all registrations | 1 | 2 | PV-54 fail open, logged | `RegistrarCircuitTest` |
| PV-T36 | T/R | `find` reads a go54 reply it does not understand as "registered", so an order line is marked done for a domain we never got | 2 | 3 | PV-58: success only on `active` true or a real expiry date with no error; everything else stays uncertain and is retried | `Go54RegistrarTest` |
| PV-T37 | D | go54 refuses a call that is not on its approved list (as it did for the lookup), so uncertain registrations can never be confirmed, or registrations fail for missing contacts | 2 | 2 | PV-57 approved sync call; PV-59 every documented contact | `Go54RegistrarTest` |
| PV-T38 | E | Someone without the provisioning role, or with a stolen session, releases a held order so a fraudulent order is delivered | 2 | 3 | PV-60 permission on route and service, fresh code, limits, fixed reason, audit | `FraudReleaseTest`, `AdminRouteCoverageTest` |
| PV-T39 | T | A held order is delivered and also refunded (a release races the rejection refund) | 2 | 3 | PV-61 invoice-then-order locks, paid invoice and no open refund; PV-63 a full refund cancels only `paid` or `fraud_review` | `ProvisioningStoreIntegrationTest` |
| PV-T40 | T | A release runs twice and the domains are ordered twice | 1 | 3 | PV-62 conditional update on `fraud_review`, PV-4 unique job key | `ProvisioningStoreIntegrationTest` |
| PV-T41 | D/R | A rejected order stays "under review" for ever, or a released one is held again | 2 | 2 | PV-63 a full refund cancels a held order; PV-62 never back to `paid` | `ProvisioningStoreIntegrationTest` |
| PV-T42 | R | Nobody can tell who released a held order or why | 2 | 2 | PV-64 audit with actor and fixed reason, every refusal audited | `FraudReleaseTest` |
| PV-T43 | D/R | A registration the registrar confirmed is never recorded, so every attempt ends in `needs_staff` with `handler_error`, and nobody can see why | 2 | 3 | PV-23 plain insert within the runtime grants, duplicate line treated as recorded; PV-8 the error class, code and place are logged | `ProvisioningStoreIntegrationTest` (as the runtime user), `ProvisioningWorkerTest` |
| PV-T44 | S/R | A staging tester, or a customer shown a staging screen, believes a simulated order registered a real domain | 2 | 1 | PV-66: `simulated` from the account's own `domains` rows, "Simulated" badge and note on the dashboard and Billing; never set in production (PV-16) | `OrdersIntegrationTest`, `DashboardScreen.test.tsx` |
| PV-T45 | D/R | A held order waits for days, and the customer who paid gets nothing, because nobody opens the Orders page | 2 | 2 | PV-67 alert at once to the people who can act (PV-68); PV-70 daily summary while it waits | `FulfilmentStarterTest`, `ProvisioningStaffAlertsTest` |
| PV-T46 | I | The alert tells a mailbox outside the admin who was flagged and why | 2 | 2 | PV-69 order number and fixed code only; the reasons stay on the order page | `EmailTemplatesTest`, `ProvisioningStaffAlertsTest` |
| PV-T47 | T/D | An alert failure releases, re-holds or blocks the order, or stops the worker | 1 | 3 | PV-67 alert after the hold commits; every failure caught (PV-46) | `FulfilmentStarterTest` |
| PV-T48 | T/R | A name that became premium after checkout is bought at the premium price while the customer paid the standard price | 2 | 3 | PV-71 check before every register call; PV-73 premium holds for staff, not bypassed by a price approval | `DomainRegisterHandlerTest` |
| PV-T49 | T | A name registered by someone else after checkout is sent to the registrar, or a second customer is recorded as owning the first customer's domain | 2 | 3 | PV-74 taken or unavailable fails and refunds without a lookup in our account | `DomainRegisterHandlerTest` |
| PV-T50 | D | A registrar outage on the check blocks registrations, or a missing answer is read as "available" | 2 | 2 | PV-75 never registers without an available, non-premium answer; unknown retries with backoff; nothing connected goes to staff | `DomainRegisterHandlerTest` |
| PV-T51 | S | Staging buys a real name, or the test prefixes work in production | 1 | 3 | PV-76 simulator refuses production; staging registrars stay simulated (PV-16) | `SimulatedAvailabilityTest` |

## 6. Residual risks

| ID | Risk | Owner / action |
|---|---|---|
| R-1 | ~~Until the registration handler ships, paid domain orders wait queued.~~ Closed by section 4.1. | — |
| R-3 | go54's replies are undocumented and neither registrar has been called for a real registration. Unexpected shapes become uncertain and then `needs_staff`, so they cost staff time, not money. | CEO: first production registrations are watched (a cheap .name.ng first). |
| R-4 | Registrants without a postcode (common in Nigeria) are sent an empty postcode, which a registry may refuse (`registrar_refused`). | Claude: watch the first real registrations; add a fallback only if a registry needs one. |
| R-5 | A worker that dies before its register call reached the registrar leaves an uncertain job, which ends in `needs_staff` although nothing was bought. | Accepted: rare, and staff can see the domain is not in our account. |
| R-6 | Only DomainNameAPI and go54 can register. ~~Extensions priced cheapest at Namecheap, Dynadot or Spaceship go to `needs_staff`.~~ Closed for new orders by domain-pricing DX-16 (13 Dec 2026): only registrars with an adapter are chosen. Lines placed before it still stop at `registrar_unsupported`. | Staff give up and refund those older lines; Claude adds adapters if the CEO wants the other registrars. |
| R-2 | ~~`needs_staff` jobs have no staff action yet.~~ Closed by section 4.2. Alerts come with compensation. | — |
| R-7 | ~~Giving up a line does not refund it yet.~~ Closed by section 4.3. ~~Nobody is alerted when a job or a compensation needs staff.~~ Closed by section 4.4. | — |
| R-8 | ~~The founder roles do not include Provisioning Operator.~~ Closed: CEO decision 11 Dec 2026 adds it to the founder roles (identity threat model §6.23). The founder runs `staff-bootstrap` again to receive it. | — |
| R-9 | A member who holds both Provisioning Operator and a role with `billing.refund.approve` can give up a job and approve its refund. The founder roles do not include refund approval. | CEO: keep the two roles with different people once there are enough staff. |
| R-10 | An automatic refund above the threshold waits until someone with `billing.refund.approve` exists and acts; today the founder has no such role. | CEO: grant Billing to a second manager before launch. |
| R-11 | While Redis is down, no alert or summary is sent (PV-44). Jobs still wait safely and the Orders page lists them with "Needs attention only". | Accepted: Redis faults are already alerted by the host monitoring. |
| R-12 | A compensation that needs staff is emailed once; it is not repeated in the daily summary, because the compensation record has no open or closed state. | Claude: add it to the summary if staff miss one. |
| R-13 | The breaker is per registrar, not per call type or extension: a registrar whose `.ng` registry is down while others work pauses all its registrations. | Accepted: both registrars fail as a whole far more often than per extension. Revisit if a registry outage pauses other extensions. |
| R-14 | ~~Nobody is emailed when an order is held for review (PV-3).~~ Closed by section 4.9. | — |
| R-15 | The check before registration (PV-71) does not go through the registrar circuit breaker (PV-49). While the registrar is down, each job uses an attempt on the check instead of waiting for the breaker. After its last attempt it fails and is refunded, as a register call that kept failing would be. | Accepted: one read call per job, and the breaker still guards the register call. Revisit if outages use up attempts. |

## 7. Review log

| Date | Change |
|---|---|
| 10 Dec 2026 | First version before code: PV-1 to PV-14, PV-T1 to PV-T9. |
| 11 Dec 2026 | Domain registration handler before code: PV-15 to PV-24, PV-T10 to PV-T15, R-3 to R-6; R-1 closed. CEO chose a simulated registrar on staging. |
| 11 Dec 2026 | Staff actions before code: PV-25 to PV-32, PV-T16 to PV-T20, R-7, R-8; R-2 closed. |
| 11 Dec 2026 | R-8 closed: CEO added Provisioning Operator to the founder roles. |
| 11 Dec 2026 | Automatic refund of failed lines before code: PV-33 to PV-40, PV-T21 to PV-T25, R-9, R-10; R-7 narrowed to alerts. CEO chose refunds to the paying card or bank account. |
| 12 Dec 2026 | Staff alerts before code: PV-41 to PV-48, PV-T26 to PV-T30, R-11, R-12; R-7 closed. |
| 12 Dec 2026 | Registrar circuit breaker before code: PV-49 to PV-56, PV-T31 to PV-T35, R-13. |
| 12 Dec 2026 | go54's approved API actions before code: PV-57 to PV-59, PV-T36, PV-T37; PV-24 amended (`find` moves to the approved domain sync; register sends all four documented contacts). |
| 12 Dec 2026 | Fraud-review release before code: PV-60 to PV-65, PV-T38 to PV-T42, R-14; PV-3 amended (a release goes straight to `fulfilling`). Rejecting stays a full refund, which now also cancels a held order. |
| 12 Dec 2026 | Staging order stuck in `needs_staff` (`handler_error`, 6 attempts): the domain record used `ON DUPLICATE KEY UPDATE`, which the runtime user's grants (SELECT, INSERT) refuse. PV-23 amended (plain insert, duplicate line is a no-op), PV-8 amended (handler errors are logged by class, code and place), PV-T43. |
| 13 Dec 2026 | Before code: PV-66, PV-T44. Simulated staging orders are marked "Simulated" on the customer's dashboard and Billing, so a test order is not mistaken for a real registration. |
| 13 Dec 2026 | Before code: section 4.9, PV-67 to PV-70, PV-T45 to PV-T47; R-14 closed. Staff are emailed when an order is held for review, and held orders join the daily summary. |
| 13 Dec 2026 | Before code: section 4.10, PV-71 to PV-76, PV-T48 to PV-T51, R-15. The registrar is asked about each name again just before it is registered; a premium name holds for staff and a taken one is refunded. Commerce C-42 corrected to match. |
