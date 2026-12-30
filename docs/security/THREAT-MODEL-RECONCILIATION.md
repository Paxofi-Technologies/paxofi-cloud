# Threat model: nightly reconciliation

Written before the code. The CEO approved the design in chat on 30 Dec 2026 (SRS REC-001 to REC-004). Cloud servers are added with that product
(THREAT-MODEL-VPS-PROVIDERS.md D-14).

## 1. What it is

Every night the workers compare our records with the companies we use, and list each difference on the Reconciliation page of the staff console: payments with
Paystack and Flutterwave, domains with the registrars, hosting accounts with the hosting servers. A page row is a question for a person, not a repair.

## 2. Decisions

| ID | Decision |
|---|---|
| RC-1 | **It never deletes, refunds, charges, suspends or registers.** The only thing it sets in motion is the ordinary check of one payment (RC-3). Every call it makes to a company is a read. |
| RC-2 | **Payments.** The payments worker, the only process with the gateway keys (PAYMENTS PY-3), reads the successful payments of the last three days, one page at a time between its other work, at most 200 pages. Of each it keeps the gateway's number, our reference, the amount and the time; never the customer, card or bank details that come with it. |
| RC-3 | **A payment we missed** is a success at the gateway whose attempt here is closed or has waited for over an hour. It is due for the ordinary check at once, as after a webhook, and only that check, with its own question to the gateway, can mark an invoice paid (PY-8, PY-9). The list alone never moves money. The row closes by itself when the payment is settled, and becomes serious when it is still there the next night. |
| RC-4 | **Other payment differences** are only listed: a reference of ours that we do not know, a payment that carries no reference of ours, an amount other than what we booked, a second payment with the same reference, and a payment we booked that the gateway does not list as successful. |
| RC-5 | **Domains** are compared inside our database, with what the daily reads already brought (PROVISIONING §4.36, EXISTING-DOMAINS ED-2); no registrar gets a call more. Listed are our domains that are gone at the registrar (after its two answers 12 hours apart), dates that differ by more than two days, and domains that arrived in our registrar account after the first list without a customer or a member of staff who set them aside. |
| RC-6 | **Expiry dates.** When the registrar's date is earlier it is already the one customers, reminders and renewals go by (PV-305), and the difference is audited (PV-310). A later date is listed and not taken over: a wrong one would let a domain lapse (PV-T147). |
| RC-7 | **Hosting.** The provider worker reads the list of accounts of each server that is not switched off. Listed are accounts missing on the server, accounts we do not know, accounts still there although we deleted them or they never started, and accounts stopped on one side only (one that ended is kept, stopped, until its deletion is approved, HO-82). Services changed in the last ten minutes, still being set up or waiting for the server are left out. |
| RC-8 | **"Not checked" is said, never guessed.** A failed or incomplete read changes no row and closes none. The page shows for each company when it was last compared completely, and says when a few domains could not be read; without that in the last 36 hours it says so. A failed comparison is tried again every hour. |
| RC-9 | **States.** Open, seen, solved. Solving needs a note. A row a member solved stays solved while the difference is the same, and opens again when its values change. Domain and hosting rows close by themselves when a complete comparison no longer finds them; payment rows do not, because they leave the three days. |
| RC-10 | **Who.** `reports.view` reads the page. Changing a payment row needs `billing.refund.issue`; a domain or hosting row `provisioning.job.manage`. Both are checked in the service on each request. "Compare now" needs either and is only a request: at most one an hour. |
| RC-11 | **Email.** New serious rows are reported once, one email for each company and night, with the number of rows and a link; no reference, name or amount. It goes to those who may change the rows; with nobody there, to the staff managers. Domains gone at a registrar are not emailed again (PV-306 did). |
| RC-12 | **Records.** Each comparison, request and change by staff is audited with IDs and codes. Rows and notes are never deleted or edited by the runtime; notes are plain text of up to 1,000 characters. |

## 3. Threats and tests

| ID | STRIDE | Threat | Controls | Test |
|---|---|---|---|---|
| RC-T1 | T | A wrong or forged list marks an unpaid invoice paid | RC-3 | `PaymentReconciliationTest`, `ReconciliationIntegrationTest`: only the attempt's next check changes |
| RC-T2 | T | A short or cut-off list closes real differences or reports every payment as missing | RC-8; pages are read until an empty one, a repeated page or too many pages is a failure | `PaymentReconciliationTest`, client tests |
| RC-T3 | I | Customers' names, emails or card details from the list are kept or logged | RC-2 | Client tests: only four fields leave the adapter |
| RC-T4 | I | Text from a gateway or server runs in the console | Subjects are reduced to visible ASCII of at most 200 characters; React text | `DifferenceTest`, screen test |
| RC-T5 | E | A role without the permission solves a row, to hide a difference | RC-10, RC-12 | `ReconciliationAdminTest`, `AdminRouteCoverageTest` |
| RC-T6 | R | Nobody can tell who closed a difference | RC-9, RC-12 | `ReconciliationAdminTest`, runtime grants |
| RC-T7 | D | The comparison holds up checkouts or provisioning, or trips a breaker | RC-2 (a page at a time), RC-5, one server at a time; failures are not counted by any breaker | `PaymentReconciliationTest` |
| RC-T8 | D | A flood of rows hides the serious ones | Serious rows first; a comparison lists at most 500 rows and says when there were more | `ReconciliationIntegrationTest` |
| RC-T9 | S | A comparison that has not run for days looks like good news | RC-8 | Screen test |

## 4. Remaining risks

| ID | Risk | Handling |
|---|---|---|
| RC-R1 | A payment made more than three days after its page was opened is not in the list | The webhook and PS-1 (PAYMENTS §19.3) still find it; review after the first months |
| RC-R2 | A gateway account used by another Paxofi product fills the page with payments that are not ours | They are not serious. A gateway account for PaxofiCloud alone avoids it |
| RC-R3 | The live Paystack key needs the permission to read transactions | The key guide says so; without it the page says "not checked: the key may not read this" |
| RC-R4 | go54 has no list of domains, so an unknown domain there is not found | The page says that only our own domains were compared |

## 5. Review log

| Date | Change |
|---|---|
| 30 Dec 2026 | Written before the code, from the design the CEO approved in chat. RC-6 differs from that design, which took over every date: a later one is only listed, to keep PV-305 and PV-T147. |
