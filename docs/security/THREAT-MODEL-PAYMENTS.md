# Threat Model — Payments, webhooks and the ledger (Sprint 3)

| | |
|---|---|
| Epics | BE-03 Billing & payments, INT-03 Payment gateways, BE-04 Ledger |
| Method | STRIDE per element of the data-flow diagram |
| Requirements | PAY-001…009, PAY-011, PAY-012, LED-001…004, INV-003…005, CRT-006, CRT-007, ORD-006, SEC-004, SEC-005, SEC-012, CMP-006, CMP-008; SRS §5.1 order, §5.2 payment attempt, §5.3 invoice, §6.4 payment gateway port |
| Standard | OWASP ASVS 5.0 — **Level 3** (payments, webhooks and money; CLAUDE.md §5, SRS §9.1). PCI DSS **SAQ-A**: card data never touches PaxofiCloud. |
| Status | Written **before** any payment or ledger code (26 Oct 2026). Builds on THREAT-MODEL-COMMERCE.md rev 3 (CD-21…CD-28: billing details, tax, checkout, orders, invoices) and THREAT-MODEL-PROVIDER-CONNECTIONS.md (PC-1…PC-8: how credentials get in). |

## 1. Scope

Sprint 3 turns a placed order into a paid one. This model covers:

- **Paying an invoice** through Paystack or Flutterwave hosted checkout, in NGN or USD, with the customer choosing the gateway (PAY-002).
- **Payment attempts** and their state machine (SRS §5.2), matched to invoices only by our own reference (PAY-004).
- **Webhooks** from both gateways: signature check, de-duplication, and the rule that a webhook is only a *hint* — money moves only after our own call to the gateway's verify API (PAY-005…007).
- **The ledger**: provider-independent double-entry journal, append-only, for invoice issue, payment, gateway fee, overpayment, cancellation and refund (LED-001…004).
- **Invoice and order transitions** on payment, expiry after 72 hours and customer cancellation (CRT-006, ORD-006).
- **Refunds and credit notes** with four-eyes approval above ₦500,000 / US$500 (PAY-009, INV-004, BR-17).

Out of scope: saved cards and renewal auto-charge (PAY-010, Sprint 8), provisioning after payment (Sprint 4), the nightly comparison with the gateways' payment lists (REC-002; THREAT-MODEL-RECONCILIATION.md), invoice PDF layout (INV-005: see §12), additional gateways (Phase 2).

## 2. What we know about the gateways

**Flutterwave (v3)** — checked against the official docs on 26 Oct 2026 (developer.flutterwave.com: webhooks, Flutterwave Standard, transaction verification, refund reference):

| Fact | Value |
|---|---|
| Base URL and auth | `https://api.flutterwave.com/v3`, header `Authorization: Bearer <secret key>` |
| Hosted checkout | `POST /v3/payments` with `tx_ref`, `amount`, `currency`, `redirect_url`, `customer.email` (required), `customizations`, `meta` → `data.link` (`https://checkout.flutterwave.com/…`) |
| Return | Redirect to `redirect_url` with `status`, `tx_ref`, `transaction_id` query parameters (`status=failed` on cancel) |
| Verify | `GET /v3/transactions/{id}/verify` or `GET /v3/transactions/verify_by_reference?tx_ref=` → `data.status` (`successful`), `data.amount`, `data.currency`, `data.tx_ref`, `data.id`, `data.app_fee`, `data.charged_amount`. The envelope `status: "success"` only means the lookup worked. |
| Webhook | Header `verif-hash` equals the **secret hash** set in the dashboard. **No HMAC of the body is documented.** Events include `charge.completed` with `data.id`, `data.tx_ref`, `data.status`. Expects HTTP 200 within 60 s; up to 3 retries, 30 minutes apart, if enabled. **Source IPs are dynamic** (Flutterwave advises against IP allow-listing). The docs say to re-verify before giving value. |
| Refund | `POST /v3/transactions/{id}/refund` with optional `amount` (partial), returns `data.amount_refunded`, `data.status`; completes in 3–15 working days |
| Amounts | Docs show `amount` as a number in the currency's major unit (e.g. `100`, `app_fee` `1.4`); we parse it as exact decimal text, never a float (R-3) |
| Currencies | NGN default; USD hosted checkout is **not explicitly documented** (R-2) |

**Paystack** — the docs site refuses automated reads from our build environment (HTTP 403). The CEO captured the API reference pages (Introduction, Authentication, Rate limits, Pagination, Errors, Transactions, Customers, Dedicated Virtual Accounts, Settlements, Refunds, Webhook Events, Verification) on 26 Oct 2026; the Webhooks guide and the refund-status article followed the same day. Every row below is now confirmed from Paystack's own documentation:

| Fact | Value | Source |
|---|---|---|
| Base URL and auth | `https://api.paystack.co` for both modes; header `Authorization: Bearer <secret key>`; HTTPS only, TLS must be verified; 401 for a missing or wrong key | API docs |
| Test vs live | Keys prefixed `sk_test_` / `pk_test_` and `sk_live_` / `pk_live_`; the key alone decides the mode, and every transaction says `domain: test` or `live` | API docs |
| Responses | JSON `{status, message, data, meta}`; errors add `type` (`api_error`, `validation_error`, `processor_error`) and `code`. Verify and charge return **HTTP 200 even when the payment failed** — only `data.status` decides | API docs |
| Amounts | Integer **subunit** (kobo, cents); minimum NGN 50.00, USD 2.00 | API docs |
| Hosted checkout | `POST /transaction/initialize` (email, amount, currency, reference, callback_url, channels, metadata) → `data.authorization_url`, `access_code`, `reference`. Reference allows only letters, digits, `-`, `.`, `=` (our `PXC-<ULID>` fits) | API docs |
| Verify | `GET /transaction/verify/:reference` → `data.id` (unsigned 64-bit, stored as text), `domain`, `status` (`success`, `failed`, `abandoned`, …), `reference`, `amount`, `currency`, `paid_at`, `gateway_response` | API docs |
| Reconciliation | `GET /transaction?from&to` (offset or cursor pages, ≤ 1000 per page, default 50); `GET /settlement` and settlement transactions for payouts to our bank | API docs |
| Missed webhooks | `GET /integration/webhooks/events` (status Delivered/Pending/Failed, by transaction id) lets the reconciliation job find failed deliveries; resend is **not idempotent** (same event delivered twice) | API docs |
| Rate limits | Live 600 requests/60 s per endpoint (verify 3,000, initialize 1,200); test 100/60 s; 429 with `x-ratelimit-reset` seconds | API docs |
| Refund | `POST /refund` {transaction, amount (subunit, ≤ original, default full), currency, customer_note, merchant_note} → **queued** (async); `GET /refund/:id`, `GET /refund?transaction=`; a refund in `needs-attention` needs customer bank details (`/refund/retry_with_customer_details/:id`) | API docs |
| Webhook signature | Header `x-paystack-signature` = HMAC-SHA512 of the **raw event payload** keyed with the **secret key** (hex); verify before processing | Webhooks guide |
| Webhook source IPs | `52.31.139.75`, `52.49.173.169`, `52.214.14.220` — same for test and live; anything else is counterfeit | Webhooks guide |
| Webhook retries | Without a 200 OK: live retries every 3 minutes for the first 4 tries, then hourly for 72 hours; test retries hourly for 10 hours; 30 s timeout per attempt. Return 200 fast, do work after | Webhooks guide |
| Webhook events we use | `charge.success`; `refund.pending`, `refund.processing`, `refund.processed`, `refund.failed` (failed = amount credited back to our balance). Everything else is acknowledged and ignored | Webhooks guide |
| Refund states | Pending (amount deducted from our next payout; transaction → Reversal pending) → Processing → Processed (transaction → Reversed) or Failed (transaction back to Success, amount returned to payout) | Paystack support article |
| Currencies | **NGN only on our merchant account today**; USD needs Paystack to enable it (PA-5). USD goes through Flutterwave meanwhile | CEO, 26 Oct 2026 |

## 3. Assets

| Asset | Why it matters |
|---|---|
| Gateway secret keys (Paystack secret key, Flutterwave secret key) | Initialise, verify and **refund** — a stolen key can refund money out or read every transaction |
| Flutterwave webhook secret hash | The only thing that authenticates a Flutterwave webhook |
| Paystack secret key as webhook HMAC key | Same key that signs webhooks; anyone holding it can forge a Paystack webhook |
| Invoice and order state | "Paid" releases provisioning in Sprint 4: a false "paid" gives away domains and servers |
| Ledger | The accountant's record of every naira and dollar; tax filings depend on it (CMP-008) |
| Customer payment data at the gateway | Card numbers never reach us (SAQ-A); we hold email, name, amounts and gateway transaction IDs |
| Refund and credit-note authority | Money leaving the company |

## 4. Data flow and trust boundaries

```txt
Customer browser ──(1) POST /api/v1/invoices/{id}/payments {gateway} ──► web tier (no gateway keys)
        │                                                                     │ creates attempt INITIATED,
        │                                                                     │ queues "initialise" (Redis)
        │                                                                     ▼
        │                                                         payments worker (gateway keys)
        │                                                                     │ (2) POST initialize/payments ──► Gateway API
        │◄── (3) poll attempt → checkout URL (allow-listed host) ◄────────────┘
        │
        ├──(4) pays on gateway-hosted page (card/transfer/USSD; never on PaxofiCloud)
        │
        ├──(5) redirected to /billing/payments/{attempt} → page polls server state only
        │
Gateway ──(6) POST /webhooks/{paystack|flutterwave} ──► Cloudflare ──► payments-web (webhook endpoint only)
                                                                         │ signature check → 401 or
                                                                         │ record event (unique) → 200
                                                                         │ queue "verify"
                                                                         ▼
                                                         payments worker ──(7) GET verify ──► Gateway API
                                                                         │ one DB transaction:
                                                                         │ attempt SUCCEEDED, invoice PAID,
                                                                         │ order PAID, journal entry, audit
                                                                         ▼
                                                                       MySQL
```

Trust boundaries: the browser (untrusted), the gateway's webhook calls (untrusted until signed, and even then only a hint), the gateway APIs (trusted for payment status, reached only from the payments worker), the web tier (holds no gateway secret), the payments containers (hold gateway secrets, no registrar or server-provider keys).

## 5. Design decisions

| ID | Decision |
|---|---|
| PY-1 | **One port, our own adapters** (PAY-001, SRS §6.4). `PaymentGateway` in the Application layer: `initialise`, `verify`, `refund`, `verifyWebhook`. Paystack and Flutterwave adapters in Infrastructure use `ProviderHttpClient` (allow-listed hosts `api.paystack.co`, `api.flutterwave.com`, TLS verified, no redirects, timeouts, response caps). No gateway SDK is installed. Billing code never sees a gateway type. |
| PY-2 | **Gateway credentials enter like every provider credential** (PC-1…PC-8): Admin → API providers → **Payment gateways**, `provider_credentials.manage` + fresh authenticator code, sealed to the intake key, stored encrypted. New connection types: `paystack` {secret_key} and `flutterwave` {secret_key, webhook_secret_hash}. Never in chat, the repo, Actions variables or logs. |
| PY-3 | **The web tier never holds a gateway secret.** Gateway credentials are encrypted under a **separate payments key ring** (`PAYMENTS_KEK`), held only by the new `payments-worker` (initialise, verify, refund) and `payments-web` (webhook signature check) containers (since 29 Dec 2026 `payments-web` holds only the webhook ring instead, WK-2), both built from the same image. Neither holds the main KEK, so they cannot read registrar or server-provider keys; the main web tier, mail worker and provider worker cannot read gateway keys. The deploy agent generates `PAYMENTS_KEK` on the host. |
| PY-4 | **Environment guard on keys.** Staging accepts only gateway **test** keys (`sk_test_…`, `FLWSECK_TEST-…`); production accepts only **live** keys. The check runs at intake and again before every call; a mismatch refuses the call and alerts managers. This is the opposite of the registrar rule (DR, staging uses the live registrar key read-only): test mode is how staging exercises real payment flows safely. |
| PY-5 | **Payment attempt** (PAY-004, SRS §5.2): `payment_attempts` row created by the web tier in state `INITIATED` with reference `PXC-<ULID>` (SRS §6.4; a different shape from invoice numbers `PXC-YYYY-NNNNNN`), invoice ID, account ID, gateway, **amount and currency copied from the invoice balance at that moment**, and the customer's `Idempotency-Key` (unique per account). Two clicks with one key create one attempt and one gateway call. States: INITIATED → PENDING → SUCCEEDED / FAILED / ABANDONED / UNKNOWN / AMOUNT_MISMATCH; SUCCEEDED → REFUNDED / PARTIALLY_REFUNDED. Transitions not listed throw (Domain layer) and every transition is audited. |
| PY-6 | **Initialise through the payments worker.** The web tier queues `initialise(attempt)`; the worker calls the gateway with a **server-fixed** callback/redirect URL (`APP_URL/billing/payments/{attemptId}`), the attempt's amount and currency, the reference, and the account owner's email; it stores the returned checkout URL only if it is https on the gateway's own checkout host for the key mode (otherwise the attempt fails): Paystack `checkout.paystack.com` in both modes; Flutterwave `checkout.flutterwave.com` with live keys, and with test keys that host or its test hosts `checkout-testing.flutterwave.com` and `checkout-v2.dev-flutterwave.com` (seen on staging, 2026-12-08). Production runs only live keys (PY-4), so a test host can never be stored there. The browser polls `GET /api/v1/payments/{attemptId}` (account-scoped) until the URL is ready (target < 2 s), then navigates. Init errors or timeouts → FAILED, invoice stays UNPAID, the other gateway is offered (PAY-012). |
| PY-7 | **Webhook endpoint** on `payments-web` only: `POST /webhooks/paystack` and `POST /webhooks/flutterwave` (exact paths; everything else 404); body ≤ 64 KiB, JSON; **signature first**: Paystack `hash_equals(hex HMAC-SHA512(raw body, secret key), lower(x-paystack-signature))`; Flutterwave `hash_equals(secret hash, verif-hash)`. Failure → **401**, nothing stored, a rate-limited security event (`payment.webhook_rejected`, gateway + reason only) (PAY-005). Success → parse only the fields we need with ExactJson (event name, our reference, gateway transaction ID, status) and insert into `gateway_events` with a **unique** key `(gateway, event_key)` where `event_key` = SHA-256 of event name + gateway transaction ID + status (Paystack events carry no separate event ID). The row keeps the payload's SHA-256, not the payload (it contains customer email and card metadata). Duplicate → 200, nothing else. Then queue `verify(reference)` and return **200 only after the row is committed** (SRS §6.4). |
| PY-8 | **A webhook never moves money by itself** (PAY-006). The payments worker calls the verify API by **our** reference (Paystack) or by gateway transaction ID then checks `tx_ref` (Flutterwave). Paid only if **all** hold: gateway status is success (`success` / `successful`); reference equals the attempt's; currency equals the attempt's; amount equals the attempt's to the minor unit (Paystack integer subunits; Flutterwave decimal text converted exactly, more than 2 decimal places refused); the attempt belongs to an UNPAID or PARTIALLY_PAID invoice. Status success with any mismatch → `AMOUNT_MISMATCH`, money posted to **unallocated receipts** in the ledger, invoice untouched, alert to Billing. This is why Flutterwave's weaker `verif-hash` (no body integrity, PT-18) is acceptable. |
| PY-9 | **Exactly once** (PAY-007). Marking paid is **one MySQL transaction**: conditional `UPDATE payment_attempts SET state='SUCCEEDED' WHERE id=? AND state IN ('INITIATED','PENDING','UNKNOWN')` (zero rows = already done → stop), invoice → PAID, order → PAID, journal entry with a unique `source_key` (`payment:<attemptId>`), `gateway_events.processed_at`, audit `payment.succeeded`. Webhook duplicates, return-page checks and the reconciler all funnel into this one path. |
| PY-10 | **Return page shows server state only** (PAY-008). `/billing/payments/{attemptId}` polls `GET /api/v1/payments/{attemptId}`; query parameters from the gateway (`status`, `tx_ref`, `transaction_id`, `reference`) are ignored except to queue one extra `verify` (max 1 per attempt per 30 s) so a missed webhook does not leave the customer waiting. |
| PY-11 | **Pending attempts are re-verified on a schedule**: 2 min, 10 min, 1 h, 6 h, 24 h after init. No success after 24 h → ABANDONED. A verify timeout or 5xx → UNKNOWN, retried on the same schedule (bounded, no unbounded retries — PCF invariant); with no answer at 24 h, PS-1 (§19.3) keeps asking for 7 more days. Full nightly transaction-list reconciliation is REC-002 (Sprint 9). |
| PY-12 | **Double payment** (two gateways, or a late payment after expiry or cancellation). The second successful payment is recorded (money is real), posted to the account's **credit** (LED-003, BR-18), Billing is alerted and the customer is emailed that they can ask for a refund. No automatic gateway refund at MVP (refunds go through PY-15 so a person decides). |
| PY-13 | **Ledger** (LED-001…004). Tables `ledger_accounts`, `journal_entries`, `journal_lines`; every entry has a unique `source_key`, a currency, a posted time, and lines with debit **or** credit in integer minor units. Balanced per entry **and per currency** (checked in code before insert, inside the same transaction, and by `ledger:verify` across all entries). Runtime DB user: `SELECT, INSERT` only — no UPDATE or DELETE (LED-002, enforced like the audit log). Corrections are reversing entries. Customer credit is a per-account sub-ledger whose balance is the **sum of its lines**, never a stored counter (LED-003). Postings: invoice issued (DR receivable / CR revenue by product kind / CR VAT payable); payment (DR gateway clearing / CR receivable); gateway fee from verify data (DR fees expense / CR gateway clearing, LED-004); overpayment (DR clearing / CR customer credit); mismatch (DR clearing / CR unallocated receipts); invoice cancelled or expired (reversal of the issue entry); refund (PY-15). Account codes are fixed in code; no chart of accounts editing at MVP. |
| PY-14 | **Invoices already issued before the ledger existed** (Sprint 2 placed orders) get their issue entry **inside migration 0025** itself (run once by the schema owner during the deploy that creates the ledger; same postings and the same `invoice_issued:<invoice id>` source key the application uses, so a later application posting for that invoice is a no-op). No separate command or deploy-agent change is needed. From then on every invoice posts its issue entry in the placing transaction, and `ledger:verify` reports any invoice without one. |
| PY-15 | **Refunds and credit notes** (PAY-009, INV-004). Staff with `billing.refund.issue` start a full or partial refund of a SUCCEEDED attempt, to the **original gateway transaction only** or to account credit; a numbered credit note `CN-YYYY-NNNNNN` (gap-free, like invoices) references the invoice. Above ₦500,000 / US$500 the refund waits in `PENDING_APPROVAL` until a **different** staff member with `billing.refund.approve` approves with a fresh authenticator code. The gateway refund call is made by the payments worker with an idempotency key; ledger entries and the attempt state move only when the gateway confirms. All audited; managers emailed on every refund. |
| PY-16 | **Expiry and cancellation** (CRT-006, ORD-006). A worker job finds UNPAID new-order invoices older than 72 h. Before expiring it verifies every non-terminal attempt of that invoice; only if none succeeded: invoice → CANCELLED, order → EXPIRED, reversing ledger entry, audit. A customer may cancel an unpaid order from the portal (session + CSRF, owner) with the same verify-first rule. A payment that still arrives later follows PY-12. |
| PY-17 | **Gateway choice and currency** (PAY-002). The pay screen offers only gateways that are connected, enabled by staff, and enabled for the invoice currency (setting per gateway: NGN on/off, USD on/off; Paystack USD off until the merchant account has it). The amount sent is the invoice balance in the invoice currency; no FX at payment time. |
| PY-18 | **Edge rules.** Cloudflare: `/webhooks/paystack` accepts only Paystack's published source IPs (WAF rule, CEO action); `/webhooks/flutterwave` cannot be IP-filtered (dynamic IPs) and relies on PY-7/PY-8. On staging the Cloudflare Access gate gets a **bypass** for exactly these two paths (IaC), otherwise test webhooks never arrive. Both paths are rate-limited at the edge and in the app. |
| PY-19 | **Data minimisation and logs.** Stored per attempt: reference, gateway, gateway transaction ID, amounts, currency, fee, channel name, timestamps, state. Not stored: card numbers, card BIN/last4, bank account numbers, raw webhook bodies, gateway responses. Logs carry reference, gateway, state and fixed reason codes only; secrets are never logged (SEC-005). |
| PY-20 | **Payment processing fee** (customer pays the gateway's fee; staging finding 8 Dec 2026). Off by default. Our app adds it, never the gateway dashboard: Paystack's and Flutterwave's own "charge the customer the fee" options must stay **off** (otherwise the gateway collects a different amount from the attempt and PY-8 correctly flags a mismatch). Settings per gateway and currency in `payment_fee_settings`: enabled, percentage (0–5.00 %, in basis points), flat part (₦0–₦500), "flat part waived below" amount (optional), cap (optional, at most ₦10,000). Read with `catalogue.view`; a change needs `catalogue.manage` and a fresh authenticator code (the DX-11 rule, 5 tries per 15 min), and is audited with old and new values (`payment_fee.changed`, details `was` and `now` as short codes `on|off.percent_bp.flat_minor.waived_below_minor.cap_minor`, `none` for an empty optional value). Fee formula, integers only, rounded **up** to the kobo so we always net the invoice: flat = 0 if base < waived-below, else flat; gross = ⌈(base + flat) × 10000 ÷ (10000 − percentage_bp)⌉; fee = gross − base, then min(fee, cap). The pay screen shows each gateway's fee and total **before** the customer chooses; the attempt recomputes it from the settings at that moment and stores it (`surcharge_minor`); attempt `amount_minor` = invoice balance + fee, so PY-8's exact-amount check covers the fee too. The invoice is not changed (it is still the debt). Ledger: payment = DR clearing (total) / CR receivable (balance) / CR `payment_surcharges` (fee); a credited payment (PY-12) puts the whole amount, fee included, into customer credit; a refund (PY-15) decides on the fee. No VAT is charged on the fee until the accountant confirms the treatment (R-8). |
| PY-21 | **Admin orders screen, read-only** (staging follow-up; ORD-007, PAY-012). Staff with `customer.view` (Support, Billing, Provisioning, Abuse, Finance, Super Admin) open Admin → **Orders**: `GET /admin-api/v1/orders` (list) and `GET /admin-api/v1/orders/detail?id=` (one order). **List:** 50 per page, newest first, keyset cursor on (`placed_at`, `id`); filters: order status (fixed list) and "needs attention" (flagged for review, or an attempt in `amount_mismatch`); search is **exact match only** on one of: order number `PXO-YYYY-NNNNNN`, invoice number `PXC-YYYY-NNNNNN`, payment reference `PXC-<ULID>`, a 32-hex account or order ID, or a whole email address (matched by its lookup hash to an identity, then to the accounts it belongs to). No partial or wildcard search. **Detail:** order (number, status, times, subtotal/tax/total, tax country and rate, billing and visitor country, review flag), lines (domain, years, price, tax, total, registrar), invoice (number, status, totals, bill-to name, company and country), every payment attempt (reference, gateway, state, amount, processing fee, paid amount and currency, gateway fee, gateway transaction ID, failure reason, created, paid and last-changed times) and the customer (account ID, owner name and email). **Never returned:** provider cost, FX set or margins (CD-19), checkout URLs, idempotency keys, request hashes, the full bill-to address, phone or tax ID, the gateway payer email. Each field comes from an explicit allow-list in the presenter. **Audit:** `order.searched` (filters as fixed codes and the *kind* of search term, never the term itself) at most once per staff member per filter set per minute; `order.viewed` (order ID) at most once per staff member per order per 5 minutes. **Limits:** 120 list or detail requests per staff member per minute; over that, 429. Nothing on this screen changes state; refunds and mismatch resolution come later behind `billing.refund.*` with their own entries (PY-15). |
| PY-22 | **Refund requests** (step 7a; PY-15 in detail). A refund is a row in `refunds` (migration 0034) for one payment attempt that is `succeeded` or `partially_refunded`; nothing else is refundable (failed, open, foreign or `amount_mismatch` attempts are refused, R-9). Staff with `billing.refund.issue` send `{attempt_id, amount_minor, destination, reason, note, code}`: a positive integer amount, destination `gateway` (back to the original gateway transaction, never to any account or card we are given) or `credit` (the paying account's credit), a reason from a fixed list (`customer_request`, `duplicate_payment`, `not_delivered`, `provisioning_failed`, `goodwill`, `other`), an internal note of at most 500 characters, and a fresh authenticator code (5 tries per 15 minutes; at most 20 refund requests per staff member per hour). Inside one transaction the attempt row is locked (`SELECT … FOR UPDATE`) and the **refundable amount** is worked out again: what the gateway collected (`paid_minor`) less every refund on that attempt that is not `rejected`, `cancelled` or `failed`. An amount above it is refused, so two requests at once cannot together refund more than was paid. A payment whose money went to account credit (PY-12) can only be refunded to the gateway; `credit` would change nothing. |
| PY-23 | **Four-eyes, counted per payment** (PAY-009, BR-17). The threshold (₦500,000 / US$500) is compared with the **total** of the new request and every live refund already on the same attempt, so a large refund cannot be split into small ones that each pass alone. At or below it the refund is approved by its request; above it the refund waits in `pending_approval` until a **different** staff member with `billing.refund.approve` approves it with their own fresh code. The rule is in the application and in the table (`CHECK (decided_by IS NULL OR decided_by <> requested_by)` for approvals). An approver may also reject; the requester or an approver may cancel a pending refund. Each decision re-checks the refundable amount under the attempt lock, because other refunds may have completed meanwhile. |
| PY-24 | **Credit note and ledger at approval** (INV-004, LED-001). For a payment that paid its invoice, approval issues a credit note `CN-YYYY-NNNNNN` from `document_sequences` (kind `credit`, same row lock and gap-free rule as invoices) in the same transaction. The amount covers the invoice first and the processing fee (PY-20) only after the whole invoice is credited; the tax part is `intdiv(invoice part × invoice tax, invoice total)`, except that the note which finishes the invoice takes exactly the tax still uncredited, so the notes for one invoice always add up to its tax. Ledger entry `credit_note:<id>`: DR domain revenue (net), DR tax payable (tax), DR payment surcharges (fee part), CR the customer's credit (total). The invoice becomes `refunded` once its whole total is credited, and its order becomes `cancelled` if it is still `paid` or held in `fraud_review` (provisioning PV-63; never once fulfilment has started), so provisioning cannot run on money that has been given back. Credit notes are insert-only for the runtime user. For a payment that went to credit, no credit note is issued: the money is already the customer's credit. |
| PY-25 | **Paying the money out** (destination `gateway`). Approval moves the refund to `approved`; the payments worker calls the gateway's refund API with our refund ID as the idempotency reference (step 7b) and the refund becomes `submitted`, then `completed` or `failed` from the gateway's answer and the `refund.*` webhooks, each of which only triggers a fetch of the refund, as PY-8 does for payments. Only `completed` posts `refund:<id>`: DR the customer's credit / CR the gateway's clearing account. A failed payout posts nothing, the credit note stays and the value remains the customer's credit, and Billing is emailed. Destination `credit` completes at approval with no payout. The attempt becomes `partially_refunded`, then `refunded` once completed refunds equal `paid_minor`. Until step 7b is deployed, approved gateway refunds wait in `approved`. |
| PY-26 | **Admin API and records.** `GET /admin-api/v1/refunds?state=` (list, `billing.refund.issue`), `POST /admin-api/v1/refunds` (request, `billing.refund.issue`), `POST /admin-api/v1/refunds/approve`, `/reject` (`billing.refund.approve`) and `/cancel` (either; the requester or an approver). The order detail (PY-21) gains each payment's refundable amount, its refunds and credit notes. Audit events `refund.requested`, `refund.approved`, `refund.rejected`, `refund.cancelled`, `refund.refused` and `credit_note.issued` carry the actor, refund ID, amount, currency, destination and reason code, never the note. Staff managers and Billing are emailed on every request and decision; the account owner is emailed when a refund is approved (credit note number, amount, where it goes). The internal note is shown only in the admin console. |
| PY-27 | **Payout submission, at most once** (step 7b; PY-25 in detail). Neither gateway accepts an idempotency key of ours on a refund, so a lost answer must never lead to a second refund call. The payments worker takes `approved` gateway refunds, oldest first, at most 5 per loop. For each, **one transaction first** locks the refund and moves it `approved` → `submitted` (with `submitted_at`, `payout_tries` + 1, the first check due in 2 minutes) and commits; **only then** is the gateway called, once. The call names the original gateway transaction (`payment_attempts.gateway_transaction_id`, verified by PY-8), never anything from a request, plus the amount and currency; our refund ID goes in the gateway's free-text note (Paystack `merchant_note`, Flutterwave `comments`) so a refund can be matched later. Paystack: `POST /refund` {`transaction`, `amount` in subunits, `currency`, `merchant_note`}. Flutterwave: `POST /transactions/{id}/refund` {`amount` as exact decimal text, `comments`}. Answers: accepted with a numeric refund ID → the ID is stored (only while it is still empty); refused with a 4xx other than 429 → `failed` (`gateway_refused`), since no refund was created; anything else (timeout, 429, 5xx, unreadable) → the refund **stays `submitted` with no ID** and is never sent again by the worker. A worker that dies between the commit and the call leaves the same state: one call at most, never two. |
| PY-28 | **Following a payout to its end** (R-7; what happens after the 7-day check changed with PS-2, §19.3). Submitted refunds are checked 2 min, 10 min, 1 h, 6 h, 24 h, 3 days and 7 days after submission (`checks`, `next_check_at`). With a gateway refund ID the worker fetches that refund (Paystack `GET /refund/{id}`, Flutterwave `GET /refunds/{id}`): processed/completed → `completed`; failed → `failed` (`gateway_failed`); anything else, including Paystack `needs-attention`, waits for the next check. The answer must name the same transaction and the same amount and currency; any difference is `failed` (`gateway_mismatch`) and Billing is alerted, nothing is posted. Without an ID (PY-27 unknown answer) the worker **looks the refund up** instead of sending it again: Paystack `GET /refund?transaction={id}`; exactly one refund on that transaction whose note carries our refund ID and whose amount matches is adopted (its ID stored, then followed as above). Flutterwave has no documented lookup by transaction, so there the refund waits for a webhook or the last check. After the last check with no final answer the refund becomes `failed` (`unconfirmed`) and Billing is told to check the gateway dashboard before any retry (R-11). |
| PY-29 | **Completion and failure** (LED-001). `completed` happens in one transaction with the attempt locked first: refund `submitted` → `completed` (`completed_at`), ledger `refund:<id>` (PY-25: DR the customer's credit / CR the gateway's clearing account), and the attempt becomes `partially_refunded` or `refunded`. The entry's unique `source_key` makes a second completion impossible. A failed payout posts nothing: the credit note (if any) stays and the value **remains the customer's account credit**. So a `failed` refund still **counts against the payment's refundable amount** (this revises PY-22: only `rejected` and `cancelled` free it). Otherwise a new request could issue a second credit note for money already moved to credit. Audit: `refund.submitted`, `refund.completed`, `refund.failed` (reason code) by the system. Billing is emailed on every failure. |
| PY-30 | **Refund webhooks** (PY-7 rules). Paystack `refund.pending`, `refund.processing`, `refund.processed`, `refund.failed` (HMAC-SHA512 as for payments; `data.transaction_reference` is our `PXC-…` reference). Flutterwave: an event whose name starts with `refund.` (header `verif-hash` as for payments; the payload carries the original numeric transaction ID). A genuine refund event is recorded once in `gateway_events` under the attempt's reference and **only brings forward** the next check of that attempt's `submitted` refunds; it never completes or fails a refund itself, so a forged or replayed event can at most cause one extra gateway fetch. An event that names no attempt of ours is answered 200 and ignored. |
| PY-31 | **Retrying a failed payout.** A `failed` gateway refund can be sent again by staff with `billing.refund.approve` and a fresh authenticator code (5 tries per 15 minutes, the PY-26 write limit): `POST /admin-api/v1/refunds/retry` moves it `failed` → `approved` (same amount, same credit note, no new value). At most 3 payout tries per refund (`payout_tries`). The admin screen shows the failure reason, and for `unconfirmed` it says to check the gateway dashboard first. Retrying never needs a second approver because the refund was already decided; it is audited `refund.retried` and Billing is emailed. A failed refund nobody retries stays as the customer's credit (R-10). |

## 6. Threats (STRIDE)

| ID | STRIDE | Threat | L | I | Mitigation | Req | Test |
|---|---|---|---|---|---|---|---|
| PT-01 | S/T | Forged webhook marks an invoice paid | 3 | 3 | PY-7 signature with `hash_equals`; PY-8 verify API decides; webhook alone never moves money | PAY-005, PAY-006 | `WebhookSignatureTest`, `PaymentVerificationTest` |
| PT-02 | S/T | A genuine old webhook (another invoice, another account) is replayed | 2 | 3 | Reference binds to one attempt; verify by our reference; dedupe key; amount/currency/invoice-state checks | PAY-004, PAY-007 | `WebhookReplayTest` |
| PT-03 | T | Customer pays less than the invoice (tampered inline/hosted amount) | 2 | 3 | Server sets the amount at init; PY-8 exact amount check; mismatch → AMOUNT_MISMATCH, invoice untouched | PAY-006 | `AmountMismatchTest` |
| PT-04 | T | Currency swap (₦10,000 paid against a US$10,000 invoice) | 2 | 3 | PY-8 currency check | PAY-006 | `AmountMismatchTest` |
| PT-05 | T/S | Customer edits the return URL (`?status=successful`) to see "paid" | 3 | 2 | PY-10: return page reads server state only | PAY-008 | `PaymentReturnTest` |
| PT-06 | T | Race: webhook, return-page check and reconciler verify at once → paid twice, two ledger entries | 2 | 3 | PY-9 conditional update + unique `source_key` in one transaction | PAY-007, LED-001 | `PaymentConcurrencyIntegrationTest` |
| PT-07 | T | Two gateways both succeed for one invoice | 2 | 2 | PY-12 second payment → credit + alert; never a second "paid" | PAY-012 | `DoublePaymentTest` |
| PT-08 | I/E | A web-tier bug or RCE steals gateway secret keys and issues refunds | 2 | 3 | PY-3 separate key ring; web tier and other workers cannot decrypt; payments containers expose only two webhook paths | SEC-004, SEC-005 | `PaymentsKeyRingIsolationTest`, compose inspection |
| PT-09 | T | Live keys used on staging (real charges in tests) or test keys in production (fake payments accepted) | 2 | 3 | PY-4 key-prefix guard at intake and before every call | SEC-004 | `GatewayEnvironmentGuardTest` |
| PT-10 | D | Webhook flood fills the database or the queue | 2 | 2 | Body cap, edge + app rate limits, signature before any DB write, dedupe; 401s logged with rate limiting | PAY-005 | `WebhookLimitsTest` |
| PT-11 | T | Checkout URL from a compromised/MITM response sends the customer to a phishing page | 1 | 3 | TLS-verified pinned hosts (ProviderHttpClient); PY-6 checkout host allow-list | PAY-003 | `CheckoutUrlAllowListTest` |
| PT-12 | T/R | Ledger rows edited or deleted to hide money | 1 | 3 | PY-13 append-only grants, balanced entries, `ledger:verify`, reversal-only corrections, audit chain | LED-001, LED-002 | `RuntimeGrantsIntegrationTest`, `LedgerBalanceTest` |
| PT-13 | T | Payment for an expired or cancelled invoice revives the old price | 2 | 2 | PY-16 verify-before-expire; late payment → credit (PY-12), order not revived | CRT-006 | `ExpiryRaceTest` |
| PT-14 | I | Account A reads account B's payment attempt or checkout URL | 2 | 2 | Attempt IDs 128-bit random; every query scoped by session account; 404 for others | ACC-002 | `PaymentIsolationTest` |
| PT-15 | I | Customer PII or card metadata leaks through logs or stored webhook bodies | 2 | 2 | PY-19: payload hash only, minimal fields, redacted logs | CMP-006, NDPA | `GatewayEventStorageTest`, log inspection |
| PT-16 | E/T | A single staff member refunds large sums to an accomplice | 2 | 3 | PY-15: refund only to the original transaction or account credit; four-eyes above threshold with fresh code; audit + manager email | PAY-009 | `RefundApprovalTest` |
| PT-17 | R | Disputes over who paid, refunded or cancelled what | 2 | 2 | Every attempt/invoice/order transition and refund audited (hash chain); ledger source keys | AUD-001 | `PaymentAuditTest` |
| PT-18 | S | Flutterwave `verif-hash` is a static shared secret with no body integrity; a leaked hash allows forged webhooks | 2 | 2 | Long random hash (≥ 32 chars, generated by us, entered by the CEO); PY-8 makes a forged webhook harmless (it only triggers a verify); rotate on suspicion | PAY-005 | `WebhookSignatureTest` |
| PT-19 | S | Webhook replay outside a time window (neither gateway sends a signed timestamp) | 2 | 1 | Dedupe (PY-7) + verify-is-truth (PY-8) + exactly-once (PY-9); see R-4 | PAY-007 | `WebhookReplayTest` |
| PT-20 | T | Attacker changes the callback/redirect URL at init (open redirect, token leak) | 1 | 2 | PY-6: URL fixed server-side from configuration; no client-supplied URLs | PAY-008 | `PaymentInitTest` |
| PT-21 | D | Gateway outage leaves invoices stuck or corrupts state | 2 | 2 | PY-6/PY-11: FAILED/UNKNOWN attempts never touch invoice state; other gateway offered; bounded re-verification | PAY-012 | `GatewayOutageTest` |
| PT-22 | T | Ledger imbalance from a code bug (debits ≠ credits) | 2 | 2 | PY-13: balance check per entry per currency before commit (transaction fails); `ledger:verify` nightly and in CI integration tests | LED-001 | `LedgerBalanceTest` |
| PT-23 | T/D | A customer cancels an order while their own payment is still in flight, so money arrives for a cancelled order | 2 | 2 | PY-16 cancel refused (409 `payment_in_progress`) while any attempt is initiated, pending or unknown; the conditional invoice UPDATE re-checks this inside the transaction; money that still arrives later becomes credit (PY-12) and both emails go out | CRT-006, ORD-006 | `OrderCancellationTest`, `CancelRaceIntegration` |
| PT-24 | E/T | Another account's order, or a member who is not the owner, cancels an order (IDOR) | 2 | 2 | Order looked up by the session's account in SQL (other account → 404); owner role checked (403); session + CSRF origin check on the POST; 10 per hour per account | ORD-006 | `OrderCancellationTest`, `OrdersCancelControllerTest` |
| PT-25 | I | Payment emails leak money details to the wrong person, or a stored value turns into a link or markup | 1 | 2 | Customer email goes only to the account's owner identity (not to a billing contact typed at checkout); Billing emails only to active Billing-role staff (staff managers if none); every parameter is a fixed code or matches a strict pattern (invoice number, PXC reference, digits, currency code) and is escaped; links only from APP_URL/ADMIN_URL; staging allowlist still applies (E-9) | PAY-012 | `PaymentNoticesTest`, `EmailTemplatesTest` |
| PT-26 | R/D | A credited or mismatched payment goes unnoticed because the email fails | 2 | 2 | Emails are best effort after the money is committed (a mail failure never rolls back money); the audit events `payment.credited` / `payment.amount_mismatch` and error logs remain the record; each notice is sent once, by the single winner of the conditional attempt UPDATE | PAY-012 | `PaymentNoticesTest` |
| PT-27 | T | The browser sends its own fee or total so the customer pays less | 2 | 3 | PY-20: the fee is computed only on the server from the stored settings at attempt time; the request names order and gateway only (unchanged request shape); PY-8 compares the gateway's amount with the stored attempt total | PAY-006 | `ProcessingFeeTest`, `InvoicePaymentsTest` |
| PT-28 | T/E | A staff account (or a stolen session) sets an abusive fee | 2 | 2 | Hard bounds (≤ 5 %, ≤ ₦500 flat, cap ≤ ₦10,000); `catalogue.manage` + fresh authenticator code; audited with old and new values; the customer sees the fee before paying and the gateway page shows the total | PAY-002 | `PaymentFeesAdminTest` |
| PT-29 | T | Fee settings change between the pay screen and the click, so the charge differs from what was shown | 2 | 1 | The attempt uses the settings at the click and stores the fee; the hosted checkout shows that exact total before the customer pays; the pay screen re-reads options after a refusal | PAY-002 | `InvoicePaymentsTest` |
| PT-30 | T | The gateway dashboard also passes its fee to the customer (double fee) | 2 | 2 | Fails safe: the gateway's amount differs from the attempt, so PY-8 records a mismatch and the invoice is not paid; PA-6 keeps those options off; Billing is emailed (PY-12) | PAY-006 | `PaymentVerifierTest` |
| PT-31 | T | Rounding or overflow makes the fee wrong (we net less than the invoice, or a negative/huge fee) | 1 | 2 | Integer-only formula rounded up; inputs bounded; invoice ≤ 10^13 minor units so × 10^4 stays inside 64-bit; property-style tests check gross − gateway fee ≥ base | LED-001 | `ProcessingFeeTest` |
| PT-32 | I | Staff without a business need browse customers' orders and payments | 2 | 2 | PY-21: `customer.view` only (Catalogue and Security admin roles do not hold it); route rule in AdminRoutes checked by AdminRouteCoverageTest; every search and detail view is audited | ACC-005 | `AdminOrdersTest`, `AdminRouteCoverageTest` |
| PT-33 | I | Bulk scraping or enumeration of customers through the search box | 2 | 2 | Exact-match only (no partial, prefix or wildcard); one term kind per request; 50 rows per page; 120 requests per minute per staff member; searches audited | ACC-005 | `AdminOrdersTest` |
| PT-34 | I | The order payload leaks secrets or data the screen does not need (checkout URLs, idempotency keys, costs and margins, full address, phone, tax ID) | 2 | 2 | Presenter builds every response from an explicit field list; tests assert the forbidden keys are absent from list and detail | CD-19, PAY-012 | `AdminOrdersTest`, integration test |
| PT-35 | I | A searched email address ends up in the audit log or application logs | 2 | 1 | Only the kind of term (`email`, `order_number`, …) is recorded; the email is reduced to its lookup hash before the query and never logged | NDPA | `AdminOrdersTest` |
| PT-36 | T | A crafted filter, cursor or search term changes the query | 1 | 3 | Every input is checked against a fixed pattern or list before use (unknown keys refused with 422); prepared statements only; the cursor is a strict `<time>_<32-hex>` pair | — | `AdminOrdersQueryTest` |
| PT-37 | R | A staff member denies having looked at a customer's order | 1 | 2 | `order.searched` and `order.viewed` audit events in the hash-chained log, with staff ID and order ID | ACC-005 | `AdminOrdersTest` |
| PT-38 | T | A gateway answer (or anyone who can alter it) sends the customer to a checkout page that is not the gateway's live one: an unknown host, or a test-mode host in production | 1 | 3 | PY-6: https only, no port or user info, exact host match against the list for the key mode; Flutterwave test hosts are accepted only with test keys, and production takes only live keys (PY-4); anything else fails the attempt with `unexpected_checkout_url` and only the host is logged | PAY-008 | `FlutterwaveClientTest`, `GatewayResponsesTest` |
| PT-39 | E/T | A staff member splits a large refund into several small ones so none needs a second approver | 2 | 3 | PY-23: the threshold counts every live refund on the same payment | PAY-009 | `RefundRequestsTest` |
| PT-40 | T | Two refund requests or decisions at once, or rounding, refund more than the customer paid | 2 | 3 | PY-22: refundable amount recomputed under a row lock on the attempt in the same transaction as the insert or decision; integer minor units only | PAY-009, LED-001 | `RefundRequestsTest`, `RefundsIntegrationTest` |
| PT-41 | E | The requester approves their own refund (or uses a second session) | 2 | 3 | PY-23: different staff member required in code and by a table CHECK; approval needs the approver's own fresh code | PAY-009 | `RefundRequestsTest`, `RefundsIntegrationTest` |
| PT-42 | S/T | A refund is paid to an account the attacker controls | 2 | 3 | PY-22/PY-25: destination is only the original gateway transaction or the paying account's credit; no account, card or customer ID is accepted from the request | PAY-009 | `RefundRequestsTest` |
| PT-43 | T | A refund is raised against a payment that never succeeded, a mismatched payment, or a guessed ID | 2 | 2 | PY-22: only `succeeded`/`partially_refunded` attempts; strict ID format; unknown is 404 | PAY-009 | `RefundRequestsTest` |
| PT-44 | T/R | Credit note numbers have gaps or duplicates, or a note is altered later | 1 | 2 | PY-24: `document_sequences` row lock in the issuing transaction, unique number, insert-only grants | INV-004 | `CreditNotesTest`, `RuntimeGrantsIntegrationTest` |
| PT-45 | T | A refund reverses revenue but not VAT, or the credit notes for one invoice add up to more or less than it | 2 | 2 | PY-24: tax apportioned with the remainder on the final note; ledger entry balanced; tests sum several partial notes | INV-004, LED-001 | `CreditNotesTest` |
| PT-46 | T | A domain is still registered after the customer was fully refunded | 2 | 2 | PY-24: a fully credited invoice cancels its order while it is still `paid` or held in `fraud_review` (provisioning PV-63); provisioning (Sprint 4) takes only `paid` orders | ORD-006 | `RefundRequestsTest` |
| PT-47 | I | The internal refund note reaches the customer, the audit log or application logs | 2 | 1 | PY-26: the note is stored and shown only in the admin console | CMP-006 | `RefundRequestsTest` |
| PT-48 | T | A lost gateway answer, a worker restart or a retry loop sends the same refund twice | 2 | 3 | PY-27: `submitted` is committed before the single call; an unknown answer is looked up, never re-sent; retry is a staff decision after the refund is final `failed` | PAY-009 | `RefundPayoutsTest`, `RefundPayoutsIntegrationTest` |
| PT-49 | S/T | A refund is sent to a transaction other than the one paid, or for a different amount | 2 | 3 | PY-27: the transaction ID comes only from the verified attempt; PY-28: the gateway's answer must name the same transaction, amount and currency, otherwise `gateway_mismatch` and nothing is posted | PAY-009 | `PaystackRefundsTest`, `FlutterwaveRefundsTest` |
| PT-50 | S | A forged or replayed refund webhook marks a refund completed or failed | 3 | 2 | PY-30: webhooks are only a reason to fetch; the fetched refund decides | PAY-005 | `WebhookReceiverTest` |
| PT-51 | T | A refund is completed twice, or completed and failed, so the ledger posts twice | 1 | 3 | PY-29: state changes are conditional on the current state under the attempt lock; `refund:<id>` is a unique ledger source key | LED-001 | `RefundPayoutsIntegrationTest` |
| PT-52 | E/T | A failed payout is followed by a fresh refund of the same money, so the customer gets the money and the credit | 2 | 2 | PY-29: failed refunds keep counting against the refundable amount; PY-31: retry reuses the same refund and credit note | PAY-009 | `RefundRulesTest`, `RefundsIntegrationTest` |
| PT-53 | R | A payout stops in an in-between state and nobody notices | 2 | 2 | PY-28, PS-2: bounded schedule, then a decision by two staff members; Billing emailed on every failure; admin list filter by state | OPS-001 | `RefundPayoutsTest` |
| PT-54 | I | A gateway's refund answer (customer details, card data) reaches logs or the database | 2 | 2 | Only the refund ID, status code, amount and currency are read; logs carry reason codes only (PY-19) | CMP-006 | `PaystackRefundsTest` |

## 7. Sprint 3 build order and tests

1. This threat model (no code).
2. **Ledger core**: accounts, entries, lines, balance check, append-only grants, `ledger:verify`, invoice-issue postings in the placing transaction + backfill in migration 0025 (PY-13, PY-14).
3. **Gateway port and adapters**: Paystack and Flutterwave clients against recorded fixtures, environment guard, payment gateway connections and settings (PY-1…PY-4, PY-17).
4. **Payments runtime**: `payments-worker` and `payments-web` containers, `PAYMENTS_KEK`, attempts, pay API, webhook endpoint, verify and mark-paid transaction, re-verification schedule, Access bypass for webhook paths (PY-5…PY-11, PY-18).
5. **Portal**: pay button and gateway choice on invoices/checkout, return page polling.
6. **Expiry, cancellation, double payment** (PY-12, PY-16).
7. **Refunds and credit notes** (PY-15).

Every PR carries happy-path, failure and security-negative tests from the table above, PHPStan max, Semgrep, gitleaks, and at least one mutation check on its central rule. Before step 3 merges, both adapters run once against the gateways' **test** mode on staging (R-1, R-2).

## 8. Residual risks

| ID | Risk | Plan |
|---|---|---|
| R-1 | Paystack facts now come from Paystack's own docs (captured by the CEO), not a live read by us | Still run one test-mode initialise → pay → webhook → verify on staging before the adapter merges: a real test webhook must pass the HMAC check and a one-byte change must fail it |
| R-2 | Flutterwave USD hosted checkout is not explicitly documented | Test a USD payment in Flutterwave test mode; until it works, USD is offered only through gateways where it is proven (PY-17 setting stays off) |
| R-3 | Flutterwave `amount` unit and `phone_number`/`phonenumber` naming differ between doc pages | Amounts parsed as exact decimal text and cross-checked in the test-mode run; phone not sent (not required) |
| R-4 | Neither gateway signs a timestamp, so no replay window (CLAUDE.md §5 asks for one) | Accepted: dedupe + verify-is-truth + exactly-once make replays harmless; revisit if a gateway adds signed timestamps |
| R-5 | Paystack source-IP filter (3 published IPs, §2) depends on a Cloudflare WAF rule the CEO adds | Listed in the rollout steps; the app is safe without it (PY-7/PY-8), the rule only cuts noise |
| R-6 | Domain VAT treatment still awaits the accountant (CR-7) | Tax is data (CD-28); ledger posts whatever the invoice carries |
| R-7 | Paystack refunds are asynchronous (pending → processing → processed/failed) and can stop in `needs-attention` | Refund state follows the gateway and the `refund.*` webhooks (each one still confirmed by fetching the refund); a credit note is issued when the refund is approved, the ledger posts the payout only when the gateway reports it processed; `needs-attention` alerts Billing |
| R-8 | VAT treatment of the payment processing fee is not yet confirmed (PY-20) | No VAT on the fee and the switch stays off in production until the accountant confirms (PA-6); if VAT applies, the fee gets a tax line in a follow-up |
| R-9 | Money in unallocated receipts (`amount_mismatch`, PY-8) cannot be refunded through PY-22 yet | Billing refunds it in the gateway dashboard and records it; a refund flow for unallocated receipts is a follow-up before production |
| R-10 | Closed 27 Dec 2026: account credit pays renewals (section 16) and any invoice (section 18) | A failed refund still stays as credit; see PS-2 in section 19 for the one that was never confirmed |
| R-11 | A refund whose submission answer was lost cannot be looked up on Flutterwave, and on either gateway a lookup can miss it; it has no answer though the gateway may have paid it | Its amount stays held back to day 30 and then two staff members decide after looking in the gateway dashboard (PS-2, PS-3). A retry can only be one more payout of the same amount, and the gateway itself refuses refunds above what is left on the transaction. Confirm the refund field names and states in each sandbox before live keys (CEO action PA-7) |
| R-12 | A refund made in a gateway dashboard is detected (section 13) and can be entered in the books by two people (13.4). Flutterwave cannot be looked up, so there only the alert is given and Billing records it by hand | "Needs attention" on the order, email to Billing, and the refundable amount already counts it |

## 9. CEO actions

| ID | Action | When |
|---|---|---|
| PA-1 | Paystack: test mode secret key; set the test webhook URL to `https://cloud-staging.paxofi.com/webhooks/paystack` | Before step 4 is deployed |
| PA-2 | Flutterwave: test mode secret key; generate a long random secret hash (I will give a one-line command), set it and the webhook URL `…/webhooks/flutterwave` in the dashboard; enable webhook retries | Before step 4 is deployed |
| PA-3 | Enter both under Admin → API providers → Payment gateways (never in chat) | After step 3 is deployed |
| PA-4 | Cloudflare WAF rule: `/webhooks/paystack` only from `52.31.139.75`, `52.49.173.169`, `52.214.14.220` (staging and production) | Before production |
| PA-5 | Ask Paystack to enable USD collection (account is NGN-only today); Paystack USD stays off in PY-17 until confirmed | Before Paystack USD is switched on |
| PA-6 | Keep "charge transaction fees to the customer" **off** in both the Paystack and Flutterwave dashboards (PY-20 adds the fee itself); ask the accountant whether VAT applies to a payment processing fee before switching PY-20 on in production | Now (Paystack), and before PY-20 goes live |
| PA-7 | In each gateway's test mode, approve one small gateway refund and watch it reach `completed` (and one `refund.*` webhook arrive); confirm on Flutterwave that refund webhooks are switched on. Report anything that ends `gateway_mismatch` or `unconfirmed` | Before live keys are entered |
| PA-8 | Enter the seller details printed on invoices and credit notes (legal name, registered address, RC number, TIN, VAT registration number, support email) on the staff console's **Seller details** page, on staging and later on production (PD-4, PD-10). Until name, address and TIN are entered, the PDF downloads stay off | Before INV-005 is used in production |
| PA-9 | Make refunds from the PaxofiCloud admin (order → Refund this payment), not from the Paystack or Flutterwave dashboard. A dashboard refund is detected and flagged (§13) but does not update the invoice, ledger or credit notes | Now |

## 10. Review log

| Date | Change | By |
|---|---|---|
| 2026-10-26 | Baseline, written before any payment or ledger code. Flutterwave facts checked against official docs; Paystack facts from SRS §6.4 (R-1). | Claude (security engineering) |
| 2026-10-26 | Paystack facts confirmed from CEO captures of the API reference and Webhooks guide (signature, source IPs, retries, refund events); Paystack NGN-only (PA-5); refunds async (R-7); dedicated virtual accounts recorded as future scope (§11). | Claude (security engineering) |
| 2026-10-26 | PY-14: backfill moved into migration 0025 (no deploy-agent change); fixed chart adds per-gateway clearing accounts; reversals keyed `reversal:<entry id>` so an entry is reversed at most once. | Claude (security engineering) |
| 2026-10-26 | Step 3a (adapters): the port has `initialise`, `verify`, `webhookHint`; `refund` joins it in step 7 with the refund flow. Paystack verify also checks `data.domain` (test/live) against the environment, a second PY-4 check after the key prefix. Checkout URLs must be https on the gateway's own checkout host (Paystack `checkout.paystack.com`; Flutterwave `checkout.flutterwave.com`, test host confirmed on staging under R-2; unknown hosts fail closed). Provider request paths may now contain upper-case letters (Paystack verify path carries `PXC-<ULID>`); traversal, query, encoding and whitespace stay refused. | Claude (security engineering) |
| 2026-10-31 | Step 3b (gateway connections): gateway keys enter through the existing intake table but are sealed to a separate **payments intake key**; the provider worker reads only non-gateway rows and the payments worker only gateway rows, and each refuses a payload for the other lane. They are stored in their own table `payment_gateway_credentials` under the **payments key ring** (runtime user: SELECT/INSERT/UPDATE, no DELETE), so rotating or listing provider credentials never touches them. PY-4 is also checked at intake (wrong-mode key refused, nothing stored). One `payments-worker` container for now; the webhook endpoint (`payments-web`) comes with step 4. | Claude (security engineering) |
| 2026-10-31 | Step 4a (attempts and hosted checkout): migration 0027 `payment_attempts`; runtime user may UPDATE only `state`, `checkout_url`, `failure_reason`, `claimed_at`, `state_changed_at`. Customer API `GET /api/v1/payments/options?order_id=`, `POST /api/v1/payments` {order_id, gateway} + Idempotency-Key (owner only, 10 per hour per account, at most 5 open attempts per invoice), `GET /api/v1/payments/detail?id=`; all account-scoped in SQL. The payer email is the initiating owner's, read by the worker at claim time and not stored on the attempt. The worker claims with a conditional UPDATE; an attempt not started within 10 minutes fails as `stale`, and a claim left unfinished for 5 minutes fails as `interrupted` without a second initialise (a reference is never sent twice). PY-17 for now: a gateway is offered when it has a credential for this environment and the invoice is NGN; USD stays off (PA-5, R-2) and the staff on/off switch comes with the settings screen. Balance = invoice total until PY-9 records payments. | Claude (security engineering) |
| 2026-10-31 | Step 4b-i (verify and mark paid, before webhooks): migration 0028 adds settlement columns (`gateway_transaction_id` unique per gateway, `paid_minor`/`paid_currency`, `fee_minor`, `paid_at`) and the check schedule (`checks`, `next_check_at`); runtime UPDATE extended to exactly those columns. The payments worker verifies each pending/unknown attempt at 2 min, 10 min, 1 h, 6 h and 24 h after creation (PY-11). Any non-success answer, including `failed`, waits for the next check (a customer may retry on the same checkout page), so a later success is never shut out by an early `failed`; after the fifth check the attempt is closed as failed or abandoned. PY-9 is one transaction whose single winner is the conditional attempt UPDATE (no `FOR UPDATE`, which column-level grants may not allow): invoice and order → paid only if the invoice is still unpaid; otherwise the money is posted to customer credit (PY-12, `payment.credited` + log for Billing); the fee is posted when reported in the same currency. A mismatch posts to unallocated receipts and leaves the invoice unpaid. A recording error rolls back and is retried on the schedule, not every loop. A success after an attempt was closed (late payment) is left to the PY-12/PY-16 step. Webhooks (PY-7) follow in 4b-ii and only bring a check forward. | Claude (security engineering) |
| 2026-10-31 | Step 4b-ii (webhooks): `payments-web` is the php image with `APP_ROLE=payments-web`; its router has exactly the two webhook routes (every other path, including `/health` and `/api`, is 404), it holds only the payments key ring (no intake keys, no provider KEK, no web or mail secrets) and has no egress. nginx sends exactly `POST /webhooks/(paystack|flutterwave)` (64 KiB) to it; the web tier and admin host never answer them. Access bypass = two path-scoped Access apps with a `bypass` policy (IaC). Migration 0029 `gateway_events` (runtime SELECT/INSERT only): `event_key` = SHA-256 of event name, our reference and the payload SHA-256 (neither gateway gives an event ID; a retry resends the same body, so it dedupes); the payload itself is never stored (PT-15). Recording the event and setting the attempt's `next_check_at` to now are one transaction committed before 200; the verifier then decides (PY-8). A webhook-triggered check counts towards the five scheduled checks, so many genuine non-success webhooks can close an attempt before 24 h; accepted (both gateways send success events only for completed charges, and a late success is handled with PY-12). Responses: 200 recorded/duplicate/ignored, 401 signature missing or invalid, 400 unreadable, 503 when the gateway key cannot be loaded (gateway retries). Rejections audited at most once a minute per gateway and reason. A repeated header (e.g. two `verif-hash` values) is not trusted. | Claude (security engineering) |
| 2026-10-31 | Step 5a (expiry and late payments, PY-16/PY-12): the payments worker, once a minute, expires unpaid invoices whose `expires_at` (72 h after the order) has passed **and that have no open attempt** (initiated, pending or unknown). "Verify before expire" is met by waiting: an open attempt is settled by its own scheduled checks within 24 h, so expiry may lag by up to 24 h after `expires_at` and never throws away a payment in flight. Expiry is one transaction: a conditional invoice UPDATE (unpaid, past expiry, no open attempt) is the single winner, then order `pending_payment` → `expired` and a reversal of the invoice's issue entry (keyed `reversal:<entry id>`, so at most once); audited `order.expired`. A failure rolls back and is retried next run. Late payment: a webhook naming an attempt already closed as `failed` or `abandoned` (with a checkout URL, so it reached the gateway) reopens it as `unknown`, due now, on its last scheduled check: exactly one more gateway check, and a non-success answer closes it again. A success then goes through PY-9 and, the invoice no longer being unpaid, becomes customer credit; the order is not revived (PT-13). `amount_mismatch`, `succeeded` and `refunded` are never reopened. Still to do in step 5b: customer cancel of an unpaid order, and the customer and Billing emails for credited or mismatched payments. | Claude (security engineering) |
| 2026-12-08 | Step 5b (customer cancel and payment emails, PY-16/PY-12): `POST /api/v1/orders/cancel` {order_id} (session + CSRF origin check, owner only, 10 per hour per account; another account's order is 404). "Verify first" is met the same way as expiry: the cancel is refused with 409 `payment_in_progress` while the invoice has any attempt initiated, pending or unknown (the customer is told to wait for it to settle, at most 24 h), so nothing is cancelled under a payment on its way. The cancel is one transaction whose single winner is a conditional invoice UPDATE (unpaid, owned by the account, no open attempt) → `cancelled`; then order `pending_payment` → `cancelled` and the same reversal of the issue entry as expiry (`reversal:<entry id>`, at most once whichever path wins); audited `order.cancelled` with the acting identity. A cancelled invoice cannot be paid: PY-5 refuses non-unpaid invoices, and the attempt INSERT is now itself conditional on the invoice being unpaid (`INSERT … SELECT … WHERE status = 'unpaid'`), so a cancel or expiry that commits between that check and the insert wins (InnoDB row locks serialise the two); money that still arrives becomes credit (PY-12). Emails (PT-25, PT-26): when PY-9 credits a payment, the account owner gets `payment-credited` (amount, invoice number, our PXC reference; credit kept, refund on request through Support) and active Billing staff get `billing-payment-review`; on an amount mismatch the owner gets `payment-amount-mismatch` (invoice still unpaid, Billing will contact them; skipped when the gateway reported no amount) and Billing the same review email. Billing recipients are active holders of the Billing role; if there are none, staff managers, so the alert always lands somewhere. Sent by the payments worker after the money transaction commits, only by the attempt's single winner, best effort (a failure is logged; the audit event is the record). The payments worker already holds the outbox public key and the runtime grants (identities and account_members SELECT, email_outbox INSERT); no new secret, grant or migration. | Claude (security engineering) |
| 2026-12-08 | Checkout host diagnostics (staging finding): Flutterwave test mode returned a hosted-checkout link on a host outside our list, so PY-6 correctly refused it (`unexpected_checkout_url`), but nothing recorded *which* host, so the list could not be fixed safely. When an https link is refused for its host, the payments worker now logs and audits that **host name only**: never the scheme, path, query or fragment, which can carry the gateway's checkout token, and only when it is a syntactically valid lower-case DNS name of at most 253 characters (anything else is left out). The host goes into `payment.failed` as `host` and into the `payments.initialise_failed` log. The allowlist itself does not change here: a new host is added only after staff confirm from the gateway's own documentation or dashboard that it belongs to the gateway (PT-11). | Claude (security engineering) |
| 2026-12-08 | PY-20 payment processing fee, written before the code (backlog item from the staging finding that Paystack's own "pass charges to customers" option made a correct payment look like a mismatch). Threats PT-27 to PT-31, residual R-8, CEO action PA-6. Migration 0031: `payment_fee_settings` (runtime SELECT, INSERT, UPDATE of the setting columns only), `payment_attempts.surcharge_minor` (inserted with the attempt, never updated), ledger account `payment_surcharges` (credit). | Claude (security engineering) |
| 2026-12-08 | PY-21 admin orders screen (read-only), written before the code: PT-32 to PT-37. Permission `customer.view` (first screen to use it); exact-match search only; audited searches and views with no raw search terms; explicit field allow-list with no costs, checkout URLs, keys or full billing address. Actions (refunds, resolving a mismatch) are out of scope. | Claude (security engineering) |
| 2026-12-08 | PT-38 and PY-6 revised, before the code: Flutterwave's test checkout on staging now answers from `checkout-v2.dev-flutterwave.com`, which failed closed as designed (`payment.failed`, `unexpected_checkout_url`). The checkout host list now depends on the key mode: live keys accept only `checkout.flutterwave.com`; test keys accept it and the two test hosts. The browser's own check (frontend) lists every known host, since the server has already applied the mode rule. | Claude (security engineering) |
| 2026-12-08 | Step 7a (refunds and credit notes, PY-22 to PY-26), written before the code: refund requests with the refundable amount recomputed under the attempt lock, four-eyes counted per payment, credit notes `CN-YYYY-NNNNNN` with tax apportioned and the remainder on the last note, ledger entries `credit_note:` and `refund:`, full credit cancels an order that is still `paid`. Threats PT-39 to PT-47, residual R-9 and R-10. Step 7b adds the gateway payout and `refund.*` webhooks. | Claude (security engineering) |
| 2026-12-09 | Step 7b (gateway refund payouts, PY-27 to PY-31), written before the code. At-most-once submission (commit `submitted`, then one call; an unknown answer is looked up, never re-sent), a bounded check schedule ending in `failed`/`unconfirmed`, completion posting `refund:<id>` under the attempt lock, refund webhooks that only bring a check forward, and a staff retry of a failed payout (at most 3 tries). PY-22 revised: a `failed` refund keeps counting against the refundable amount, because its value has already moved to account credit. Migration 0035 adds `submitted_at`, `checks`, `next_check_at` and `payout_tries` to `refunds`. Threats PT-48 to PT-54, residual R-11, CEO action PA-7. The gateway refund documentation could not be fetched automatically during this step, so field names follow the gateways' published API shapes and are checked in each sandbox before go-live. | Claude (security engineering) |
| 2026-12-09 | Step 7c (admin Refunds screen and order-detail refunds, PY-26 and PY-31), written before the code. **No new endpoint or permission.** The screen uses the PY-26 and PY-31 routes. It shows Approve and Reject only to members with `billing.refund.approve` on other members' requests, Cancel to the requester or an approver, and Send again only on a failed card or bank refund. For `unconfirmed`, it says to check the gateway dashboard first. Every request, decision and retry asks for the member's own fresh code; the server enforces every rule again. The internal note appears on this screen only. The order detail (PY-21, `customer.view`) now returns each payment's refundable amount (paid less live refunds, failed ones included; null when the payment cannot be refunded) and the invoice's refunds from an explicit allow-list: ID, payment reference, state, destination, reason code, amount, currency, credit note number, failure code, and the requested and completed times. It never returns the note or the staff names. Everything is rendered as text. | Claude (security engineering) |
| 2026-12-09 | PY-21 revised, before the code: "Refund this payment" on the order detail (CEO request). The Orders screen stays read-only for `customer.view`. Only a member who also holds `billing.refund.issue` sees the button, and only on a payment with a refundable amount above zero. It opens the same request form as the Refunds screen, with the payment reference fixed and the amount starting at what is left to refund. It posts to the existing `POST /admin-api/v1/refunds`, which checks the permission, the member's fresh code, four-eyes and the refundable amount under the attempt lock again. The browser's limit on the amount is only a convenience. No new endpoint, permission or data. | Claude (security engineering) |
| 2026-12-09 | §12 invoice and credit note PDFs (INV-005), written before the code. CEO decisions of 9 Dec 2026: our own small PDF writer with the built-in PDF fonts (no new dependency, no HTML renderer), seller details from server environment settings (never committed), and credit notes in the same change. PD-1 to PD-9, threats PT-55 to PT-61, CEO action PA-8. | Claude (security engineering) |
| 2026-12-09 | §13 refunds made outside PaxofiCloud, written before the code (staging finding: a test refund made in the Paystack dashboard changed nothing here). ER-1 to ER-6, threats PT-62 to PT-67, residual R-12, CEO action PA-9. Migration 0036 adds `external_refund_checks` and `external_refunds`. Detection only: nothing is posted to the ledger, the invoice or the credit notes. | Claude (security engineering) |
| 2026-12-09 | PD-4 revised and PD-10 added, before the code (CEO decision): the seller details move from server environment settings, which the staging deploy did not deliver, to a staff console page backed by one database row (migration 0037), editable with `catalogue.manage` and a fresh authenticator code, audited. Threats PT-68 and PT-69; PA-8 reworded. | Claude (security engineering) |
| 2026-12-10 | §13.3, written before the code (CEO request after the staging dashboard refund showed nothing): ER-7 "Check the gateway for refunds" on the order detail (the web tier only makes the check due; the worker calls the gateway), ER-8 the last check's outcome, ER-9 last genuine and rejected webhook per gateway on the Payment gateways page; threats PT-70 to PT-72 | Claude (security engineering) |
| 2026-12-10 | §14 staff cancel actions, written before the code (CEO request): SC-1 cancel an unpaid order from the admin order detail under the customer's rules, with `billing.refund.issue`, a fresh code and a fixed reason; SC-3 audit and customer email without the reason; SC-4 "Cancel and refund in full" reuses the refund form; threats PT-73 to PT-76 | Claude (security engineering) |
| 2026-12-10 | §13.4 recording an outside refund, written before the code (CEO request): ER-10 marker on the Orders list, ER-11 "Record this refund" asked by a member with `billing.refund.issue` and a fresh code for a completed outside refund, always approved by a second member (CEO decision), ER-12 the approval books it as a completed refund in one transaction (credit note, ledger, attempt, invoice, order) and never as payable, ER-13 counted once; threats PT-77 to PT-80. Migration 0039 adds `external_refunds.refund_id`. | Claude (security engineering) |
| 2026-12-11 | Section 15 (automatic refunds for undelivered lines, AC-1 to AC-4, PT-81 to PT-83), written before the code. A refund may be requested by the system (`requested_via = 'compensation'`, no staff requester); every refund rule applies unchanged. | Claude (security engineering) |
| 2026-12-12 | PY-24 and PT-46 extended for the fraud-review release (provisioning §4.7): a full refund also cancels an order held in `fraud_review`, and refunds gain the reason `suspected_fraud`. | Claude (security engineering) |
| 2026-12-15 | PY-27 refinement after the Gate G3 demo, where a refund was refused and nobody could tell why. A refused refund (4xx) now fails with one **fixed** reason code instead of only `gateway_refused`: `refused_already_refunded`, `refused_low_balance`, `refused_not_settled`, `refused_currency`, `refused_amount`, `refused_unknown_payment` or `refused_not_allowed`; `gateway_refused` stays for anything unrecognised. The gateway's `message`, `code` and `type` are read only to pick the code (`GatewayResponses::refundRefusal`) and are never stored, logged or audited (PY-19, PT-54 unchanged). The log line and `REFUND_FAILED` audit event add the HTTP status. The admin Orders list marks orders with a failed refund ("Refund failed") and counts them under "Needs attention", because the invoice can read "Refunded" (credit note) while no money went back. | Claude (security engineering) |
| 2026-12-15 | Section 16 (paying a renewal from account credit, AR-1 to AR-5, PT-84, PT-85), written before the code. The first path that spends credit; gateway refunds of credited money are limited to the available credit under the account row lock. | Claude (security engineering) |
| 2026-12-16 | Section 17 (returning credit when a renewal paid from credit fails, RC-1 to RC-5, PT-86 to PT-88), written with the code. Migration 0059 lets a refund have no payment attempt only as a compensation credit return; closes provisioning R-45. | Claude (security engineering) |
| 2026-12-26 | Section 18 (adding funds to account credit and paying any invoice from credit, TF-1 to TF-12, PT-89 to PT-96, R-13, R-14), written before the code. Waiting for the CEO's approval; nothing is built. | Claude (security engineering) |
| 2026-12-26 | Section 18 approved by the CEO with the three points in 18.5; step 1 built (18.6): the top-up record, its payment, the ledger entry, the limits and the switch. Changed while building: a top-up has no state of its own, it is read from its one payment. | Claude (security engineering) |
| 2026-12-26 | Section 18, step 2 built (18.6): the "Add funds" window, the receipt, the list on Billing and the staff alert of PT-92. | Claude (security engineering) |
| 2026-12-26 | Section 18, step 3 built (18.6): paying an invoice from account credit; no credit payment while an online payment is open. | Claude (security engineering) |
| 2026-12-26 | Section 18: "Add funds" is now called "Top up" everywhere, also the switch (`top_up`), before anything was released (CEO request). | Claude (security engineering) |
| 2026-12-26 | Section 18, step 4 built (18.6): refund of an unspent top-up and the hold on credit. Added while building: payouts not yet sent wait during a hold, and a refund made in the gateway dashboard lowers the credit before it is recorded. | Claude (security engineering) |
| 2026-12-27 | Section 19 (SEC-04 review): PT-97 found and fixed; PS-1 and PS-2 proposed, waiting for the CEO. R-10 and R-12 brought up to date. | Claude (security engineering) |
| 2026-12-27 | Section 19.3: the CEO approved PS-1 and PS-2; built with PS-3 (two people decide), PS-4 (a failed refund that was paid), threats PT-98 to PT-101 and migration 0094. PY-11, PY-28, PT-53 and R-11 brought up to date. | Claude (security engineering) |
| 2027-01-01 | Section 21 (bank transfer accounts from Paystack, BT-1 to BT-15, PT-102 to PT-111, R-15 to R-17), approved by the CEO in chat and built with it (21.5, migration 0102, switch `bank_transfer_accounts` off). Section 11 points to it. RK-2 notes the two permissions it adds later. | Claude (security engineering) |
| 2027-01-01 | Section 22 (manual bank credit, MC-1 to MC-12, PT-112 to PT-121, R-18 to R-20), approved by the CEO in chat and built with it (22.5, migration 0103, switch `manual_bank_credit` off). An exception to PAY-011. | Claude (security engineering) |
| 2027-01-02 | ER-10: a completed outside refund nobody has asked to record also counts beside Orders in the staff console menu, for members with `billing.refund.issue` (identity §6.39, CEO decision 2 Jan 2027). | Claude (security engineering) |

## 11. Future scope: dedicated virtual accounts (not MVP)

**1 Jan 2027:** accounts that need no BVN are built in section 21. This section still describes what BVN handling would need.

A bank account number per customer, shown in the dashboard, that the customer can pay into directly at any time. Paystack offers it (`/dedicated_account`, `/dedicated_account/assign`; NGN only; banks such as Wema or Titan). CBN rules mean every provider (Paystack, Flutterwave, Monnify and others) needs the customer's **BVN or NIN** and validated names and phone first; Paystack's customer validation is asynchronous and reports its result by webhook. BVN and NIN are sensitive personal data under the NDPA 2023, so this feature needs its own threat model before any code: whether we store BVN at all (preferred: pass it straight to the provider and keep only the provider's customer code and validation result), consent and retention, who may see it, and how money arriving in a virtual account maps to invoices and credit (the PY-8 verify rule and the ledger apply unchanged).

## 12. Invoice and credit note PDFs (INV-005)

INV-005: "Customers and staff shall download a PDF invoice showing company details, TIN, VAT breakdown, payment status and invoice number." Acceptance: "GIVEN a paid invoice WHEN the customer downloads it THEN a PDF with matching totals is returned, generated server-side, only to the owning account." Credit notes (PY-24) get the same treatment.

### 12.1 Design decisions

| ID | Decision |
|---|---|
| PD-1 | **Endpoints.** Customer (session, read; the account is the session's, in SQL): `GET /api/v1/orders/invoice/pdf?id=<order id>` and `GET /api/v1/orders/credit-note/pdf?id=<credit note id>`. Staff (`customer.view`): `GET /admin-api/v1/orders/invoice/pdf?id=<order id>` and `GET /admin-api/v1/orders/credit-note/pdf?id=<credit note id>`. IDs are 32-hex; anything else, or another account's document, is 404 (no enumeration: numbers are never used for lookups, CD-24). The customer invoice JSON and the admin order detail gain each credit note's ID so the links can be built. |
| PD-2 | **Generated on demand from stored data only.** Every value comes from the immutable invoice, invoice line and credit note rows and the invoice's bill-to snapshot (CD-24), never from today's prices or the customer's current billing details. Nothing is written to disk or cached. The totals printed are the stored minor-unit totals, so the PDF always matches the invoice (INV-005 acceptance). |
| PD-3 | **Our own PDF writer, text and lines only** (CEO decision). It writes PDF 1.4 with the built-in Helvetica and Helvetica-Bold fonts (WinAnsi encoding), text, rules and filled boxes, each in a colour fixed in our code (`#RRGGBB`, checked and written as numbers only). The PaxofiCloud logo is drawn from fixed shapes and one fixed gradient held in the writer, not from an image file. It never writes JavaScript, actions, links, forms, annotations, embedded files or images, and it reads no input format (no HTML or template engine), so a customer-controlled field cannot become markup or code. Strings are escaped (backslash and both parentheses), control characters are removed, and text is converted to WinAnsi: common Nigerian letters outside it (ẹ ọ ṣ ń and their capitals) become their base letter, combining accents are dropped, and anything else becomes `?`. Money prints with the ISO code (`NGN 1,075,000.00`), because the built-in fonts have no ₦ sign. Each field is cut to a fixed width so it cannot overflow the page; long line lists continue on further pages. Output is deterministic (no creation date, no random IDs). |
| PD-4 | **Seller details from the staff console** (CEO decision of 9 Dec 2026, replacing server environment settings, which the staging deploy never delivered): legal name, registered address (one to five lines), RC number, TIN, VAT registration number and support email are kept in one database row (`seller_details`, migration 0037) and edited on the **Seller details** page (PD-10). They are never committed to the public repository. Name, address and TIN are required. Each value is validated on save and again on every read (length, no control characters, no `\|` inside an address line, a valid email, one to five address lines); a stored value that fails counts as missing. **While any required value is missing, the PDF endpoints return 503 `invoice_pdf_unavailable`** and the download buttons say PDFs are not available yet, so no invoice goes out without the seller's details or TIN. The details are read on each download, so a change applies to the next PDF with no redeploy. They are printed as they are **at download time**: a PDF downloaded again after a change shows the new details (the invoice's own numbers, lines and bill-to never change, PD-2). No bank account or payment instruction is ever part of the seller details. |
| PD-5 | **What the invoice shows.** Seller block; invoice number, order number, issue and due dates; bill-to snapshot (name, company, address, country, TIN if given; the phone number is **not** printed); lines (description, amount, tax, total); subtotal, tax name, rate and country with the tax amount, and total; **payment status**: Paid (with the payment date, gateway and our `PXC-` payment reference), Unpaid (with the due date), Cancelled, Refunded or Part refunded; the numbers of any credit notes issued against it. Never: gateway transaction IDs, fees, costs, margins, internal notes or staff names. |
| PD-6 | **What a credit note shows.** Seller block; credit note number and date; the original invoice number and date; bill-to snapshot from the invoice; net, tax (same tax name and rate as the invoice), processing fee refunded (only when non-zero) and total; the refund reason label and where the money went (card or bank, or account credit). Never the internal note or who approved it. |
| PD-7 | **Response.** `content-type: application/pdf`, `content-disposition: attachment; filename="<number>.pdf"` (the number matches `^(PXC|CN)-[0-9]{4}-[0-9]{6,}$` before it is used), `cache-control: no-store`, `x-content-type-options: nosniff`, and the API's usual CSP. A document is at most 2 MB; past that it is refused (it cannot happen with the line limits we have). |
| PD-8 | **Limits and audit.** Customers: 30 PDF downloads per account per 10 minutes (429 otherwise). Staff: inside the existing 120 requests per minute limit for the Orders screen. Staff downloads are audited `invoice.downloaded` or `credit_note.downloaded` (staff ID and document ID, at most once per staff member per document per 5 minutes, like `order.viewed`). Customer downloads are not audited (their own documents). |
| PD-9 | **Status codes.** Only issued documents: a draft invoice is 404. Unpaid, cancelled and expired invoices can be downloaded, with the status printed in large type, so a customer never mistakes an unpaid invoice for a receipt. |

| PD-10 | **The Seller details page** (staff console, under Billing). `catalogue.view` reads; a change needs `catalogue.manage` **and a fresh authenticator code**, at most 5 tries per 15 minutes per staff member (the DX-11 rule, as Payment fees). The whole set is saved at once and must pass PD-4's validation, or nothing is saved (422 `invalid`). Every change is audited `seller_details.changed` with the actor and which fields changed (field names only); a refused code is audited `seller_details.change_refused`. The page shows whether PDFs are available and when the details last changed. The table keeps one row (`id = 1`, enforced by a CHECK); the runtime user may SELECT, INSERT and UPDATE its value columns only, never DELETE. |

### 12.2 Threats

| ID | STRIDE | Threat | L | I | Mitigation | Test |
|---|---|---|---|---|---|---|
| PT-55 | I | A customer downloads another account's invoice or credit note by changing the ID | 2 | 3 | PD-1: account in the SQL WHERE clause; 404 for anything else; random 128-bit IDs | `InvoicePdfsTest`, `RefundsIntegrationTest` (document store cases) |
| PT-56 | T/E | A customer puts PDF syntax, JavaScript or a link in their name, company or address, so the PDF runs code in a reader or misleads an accountant | 2 | 2 | PD-3: no actions, links, forms or JavaScript are ever written; strings escaped and control characters removed; each field cut to width | `PdfWriterTest` |
| PT-57 | R/T | The PDF shows totals or a status different from the invoice (wrong tax, today's price, stale status) | 2 | 3 | PD-2: printed from the stored rows and minor-unit totals; status and payment read in the same request | `RefundsIntegrationTest` (document store cases: totals, payment and credit notes match the stored rows) |
| PT-58 | R | An invoice goes out without the seller's name, address or TIN, which is not a valid tax invoice | 2 | 2 | PD-4: 503 until the required settings are present and valid | `InvoicePdfsTest` |
| PT-59 | I | The PDF leaks data the customer should not see (gateway transaction ID, fees, cost, the internal refund note, staff names) or the phone number to whoever the PDF is forwarded to | 2 | 2 | PD-5, PD-6: fixed field lists | `InvoicePdfsTest` |
| PT-60 | D | Repeated downloads used to load the web tier | 2 | 1 | PD-8: 30 per account per 10 minutes; staff limit; small documents | `InvoicePdfsTest` |
| PT-61 | I | A PDF is cached by a shared proxy or the browser and seen by the next user of a shared computer | 1 | 2 | PD-7: `no-store`, attachment | `PdfDownloadTest` |
| PT-68 | T/S | Someone with staff access changes the seller's name, TIN or email so invoices misrepresent who is billing, or point customers to a look-alike contact | 1 | 3 | PD-10: `catalogue.manage` plus a fresh authenticator code, rate-limited; every change audited with the actor and the fields; no bank details or payment instructions are ever part of the seller block | `SellerDetailsAdminTest` |
| PT-69 | T | Stored seller details are malformed (edited in the database or by an old version) and break or inject into the PDF | 1 | 2 | PD-4: validated again on every read, an invalid row counts as missing (503); PD-3: text is escaped by the writer | `SellerDetailsAdminTest`, `SellerDetailsStoreIntegrationTest` |

## 13. Refunds made outside PaxofiCloud

Staging finding, 9 Dec 2026: a test refund made in the Paystack dashboard reached Paystack's refund list, but nothing changed here. That is by design (PY-30: a refund webhook only brings our own refunds' checks forward), but it leaves the books saying the money was received, the order looking fully refundable, and nobody told. This section adds **detection**; recording such a refund in the books is a follow-up (R-12).

### 13.1 Design decisions

| ID | Decision |
|---|---|
| ER-1 | **Trigger.** Every genuine refund webhook (signature checked, PY-30) that names one of our payments also marks that payment for an outside-refund check (`external_refund_checks`, one row per payment, due now), in the same transaction that records the event. A webhook never says what happened: it only asks the payments worker to look. Repeated webhooks for one payment update the same row. |
| ER-2 | **The gateway's API decides.** The payments worker takes at most 10 due checks per run. Paystack: it lists the transaction's refunds (`GET /refund?transaction=<id>`, the PY-28 lookup) and reads only each refund's ID, status, transaction, amount, currency and note (PT-54). A refund is **ours** if its ID is a `gateway_refund_id` of one of our refunds, or its note carries the ID of one of our refunds on that payment (PY-28 adopts those). A refund of exactly the amount of one of our `submitted` refunds that has no gateway ID yet is left for PY-28 and looked at on the next check. Every other refund on the transaction, in the payment's currency and key mode, is **outside**. Flutterwave has no documented lookup, so a Flutterwave refund webhook on a payment with no refund of ours in flight is reported to Billing as "unverified" (no amount is recorded). |
| ER-3 | **What is recorded.** `external_refunds`: gateway, gateway refund ID (unique per gateway), payment, account, invoice, amount, currency, the gateway's status (pending, completed or failed), first and last seen. Nothing else from the gateway is stored. While any outside refund on the payment is not final, the payment is checked again after 1 hour, 6 hours, 1 day and 3 days; a new webhook starts the schedule again. |
| ER-4 | **What it changes, and what it does not.** On the first sighting of an outside refund: the order shows under the Orders screen's "needs attention" filter (worked out from `external_refunds`, like an amount mismatch, so the orders table is not changed), the event is audited (`refund.external_detected`: payment, gateway refund ID, amount, currency, status) and Billing and the staff managers are emailed (invoice number, gateway, amount, status). Nothing is posted to the ledger, and the invoice status, credit notes and customer credit do not change: a dashboard refund has no reason, approver or credit note, so it is reconciled by a person (R-12). |
| ER-5 | **No double refund.** An outside refund that has not failed counts against the payment's refundable amount, in the order detail ("Left to refund") and in the refund request check under the attempt lock (PY-22), as our own live refunds do. It also counts toward the four-eyes total (PY-23), so a further refund on that payment is more likely to need a second approver. |
| ER-6 | **Display.** The admin order detail (`customer.view`) lists the outside refunds (gateway refund ID, amount, gateway status, first seen) with a note that the books are unchanged. Customers see nothing new. |

### 13.2 Threats

| ID | STRIDE | Threat | L | I | Mitigation | Test |
|---|---|---|---|---|---|---|
| PT-62 | S/T | A forged or replayed refund webhook makes us record a refund that never happened | 2 | 2 | ER-1, ER-2: the webhook signature is checked (PY-30) and the webhook only schedules a lookup; only refunds the gateway's API lists on our transaction are recorded; nothing is posted | `ExternalRefundsTest`, `ExternalRefundsIntegrationTest` |
| PT-63 | R | Money refunded in a dashboard goes unnoticed and the books stay wrong | 3 | 2 | ER-2 to ER-4: detected after the gateway's webhook, order under "needs attention", audit, Billing emailed; R-12 for the bookkeeping | `ExternalRefundsTest` |
| PT-64 | T | Staff refund a payment again in PaxofiCloud after a dashboard refund (double refund) | 2 | 3 | ER-5: outside refunds count against the refundable amount, in the display and under the attempt lock | `ExternalRefundsIntegrationTest` |
| PT-65 | D | A flood of refund webhooks makes the worker call the gateway again and again | 2 | 1 | ER-1: one check row per payment, webhook events are de-duplicated (PY-30), at most 10 checks per run | `ExternalRefundsIntegrationTest` |
| PT-66 | T | One of our own refunds is mistaken for an outside one (a false alarm, or the refundable amount counted twice) | 2 | 2 | ER-2: matched by gateway ID or our refund ID in the note; a refund that could be our own submitted, not-yet-identified refund waits for PY-28. A false alarm can only lower the refundable amount (fails safe) | `ExternalRefundsTest` |
| PT-67 | I | The gateway's refund data (customer or card details) is stored or shown | 1 | 2 | ER-3: only ID, status, amount, currency and times are kept; the reader takes only those fields (PT-54) | `ExternalRefundsTest` |

### 13.3 Checking on demand and seeing webhooks arrive (CEO request 10 Dec 2026)

Staging finding: a refund made in the Paystack dashboard showed nothing here, and nobody could tell whether the webhook never arrived (URL not set in the gateway's Test settings), arrived and was rejected (wrong key mode), or arrived and the lookup failed.

| ID | Decision |
|---|---|
| ER-7 | **"Check the gateway for refunds" on the order detail.** A member holding `billing.refund.issue` can ask for an outside-refund check on one payment that has a gateway transaction ID and is `succeeded`, `partially_refunded` or `refunded`. The admin web tier holds no gateway key and calls no gateway: the request only makes that payment's `external_refund_checks` row due now (it is inserted if missing, with no checks done; an existing row keeps its count). The payments worker does the lookup on its next run, exactly as for a webhook (ER-2 to ER-5). There is no authenticator code: the request moves no money and changes no record but the check's due time. Each staff member may ask 20 times an hour, and each request is audited (`refund.external_check_requested`: actor, payment). The request names the payment by its reference; an unknown or ineligible payment is refused (404 or 409), and the same answer is given for a payment the member cannot see. |
| ER-8 | **The last check's outcome is kept.** `external_refund_checks` gains `last_checked_at`, `last_result` (`none`: no outside refund; `found`: one or more outside refunds; `unverifiable`: the gateway has no lookup (Flutterwave); `failed`: the lookup did not complete; `no_transaction`: the payment has no gateway transaction ID) and `last_error` (a short reason code such as `timeout` or `http_401`; never a gateway message or body). The worker writes them with the schedule. The order detail shows, per payment: queued (due, with when it was asked for), or the last check's time and result. |
| ER-9 | **Webhooks received, per gateway.** A new table `gateway_webhook_status` (one row per gateway) keeps the time and event name of the last **genuine** webhook (signature valid, whether or not we act on it; the event name is null when we do not read it) and the time and reason code of the last **rejected** one. payments-web updates it on every genuine webhook, and on a rejected one only when that rejection is audited (at most once a minute per gateway and reason, PY-7), so a flood of forged requests cannot turn into a flood of writes. No payload, IP address or reference is kept here. The Payment gateways page (`provider_credentials.manage`) shows it with the webhook URL to enter in the gateway's dashboard, and says to use the gateway's Test settings on staging. |

| ID | STRIDE | Threat | L | I | Mitigation | Test |
|---|---|---|---|---|---|---|
| PT-70 | D | Staff, or a stolen staff session, press "Check" repeatedly to make the worker call the gateway again and again | 2 | 1 | ER-7: `billing.refund.issue` only; 20 per member per hour; one check row per payment, so repeated requests only keep it due; the worker still takes at most 10 checks per run (PT-65) | `ExternalRefundCheckRequestsTest`, `ExternalRefundsIntegrationTest` |
| PT-71 | E/I | The button lets a staff member make the web tier call a gateway, or learn whether a payment reference exists | 1 | 2 | ER-7: the web tier only writes a due time; the gateway key stays in payments-worker and payments-web (PY-2); `customer.view` already shows the payment; unknown and ineligible payments get plain refusals; audited | `ExternalRefundCheckRequestsTest` |
| PT-72 | D/I | Forged webhooks fill the status table, or the status page shows attacker-controlled text | 2 | 1 | ER-9: one row per gateway updated in place; rejections written only when audited (1 a minute per gateway and reason); the event name is stored only from a genuine webhook and matches the gateway_events event pattern; reasons are our own codes | `WebhookReceiverTest`, `WebhookStatusIntegrationTest` |

### 13.4 Recording an outside refund in the books (CEO request 10 Dec 2026)

ER-4 left a dashboard refund to be reconciled by a person (R-12) with no tool to do it, and the Orders list did not show it. Written before the code.

| ID | Decision |
|---|---|
| ER-10 | **Marker.** The Orders list shows "Outside refund" on a payment that has an outside refund not yet booked (`recorded_at` empty) and not failed, from the same `external_refunds` rows as the "needs attention" filter (ER-6). It stays until the second approver books it. A completed one that nobody has asked to record also counts beside Orders in the staff console menu for members with `billing.refund.issue` (identity §6.39, added 2 Jan 2027). |
| ER-11 | **Record this refund: two people (CEO decision 10 Dec 2026).** On the order detail, a member holding `billing.refund.issue` (Billing, Finance, Super Admin) may ask to record one outside refund whose gateway status is **completed** and that is not yet recorded or waiting to be. A pending refund waits for the gateway (ER-3); a failed one moved no money. The member picks a reason from the refund reasons (PY-22), may add an internal note (500 characters, staff only) and confirms with a fresh code (5 tries per 15 minutes, 20 refund writes an hour, as for refunds). This writes a `refunds` row in `pending_approval` with `needs_approval` set **whatever the amount**, carrying the gateway refund ID, and claims the outside row (`external_refunds.refund_id`). A **different** member holding `billing.refund.approve` approves or rejects it on the Refunds page with their own fresh code, under the same four-eyes rule and table guard as any refund (PY-23). Rejecting or cancelling frees the outside refund to be recorded again. Books change only on approval. |
| ER-12 | **What the approval does, in one transaction.** The approve path locks the payment attempt, the refund and the claimed outside row; the amount must still fit what is left to refund (PY-22, ER-5). The credit note, its posting, the invoice status (refunded when fully credited) and the order cancel are exactly those of an approved refund (PY-24). In the same transaction the refund goes on from `approved` to `completed` with the refund-paid posting (DR customer credit, CR gateway clearing) of a completed gateway refund (PY-25), the attempt becomes `partially_refunded` or `refunded`, and the outside row gets `recorded_at`. It is never `approved` outside this transaction, and the payout worker also skips any refund an outside row points to, so it can never be paid a second time. |
| ER-13 | **Counting and showing.** From the request on, the refund row, not the outside row, counts against the refundable amount (ER-5), so nothing is counted twice; a rejected or cancelled request puts the outside row back in the count. The order detail shows the outside refund as "waiting for a second approver" and, once booked, with its credit note. The refund carries the gateway refund ID, so later checks treat it as ours (ER-2). The request is audited as `refund.external_record_requested` (actor, refund, gateway refund ID, amount, reason); the approval as `refund.approved` and `refund.external_recorded`, plus `credit_note.issued`. Billing and the staff managers are emailed at the request and at the booking. The customer is not emailed: the gateway already returned their money. |

| ID | STRIDE | Threat | L | I | Mitigation | Test |
|---|---|---|---|---|---|---|
| PT-77 | T | Recording an outside refund makes the worker pay it out again (double refund) | 2 | 3 | ER-12: the approval completes it in the same transaction, so it is never left `approved`; the payout worker also skips any refund an outside row points to | `RefundsIntegrationTest` |
| PT-78 | T | One outside refund is booked twice, or booked and still counted against the refundable amount | 2 | 3 | ER-11, ER-13: row lock, `refund_id` unique, "completed and unclaimed" checked under the lock; a claimed row is left out of the ER-5 sum because its refund row counts | `RefundsIntegrationTest` |
| PT-79 | E/R | One member, or a stolen session, books refunds to move ledger balances | 2 | 2 | ER-11: always two people, the second with `billing.refund.approve`; each with a fresh code, write limits, audited with the actor; the table refuses a self-approval; only a refund the gateway's API reported (ER-2) can be booked, and only for its own amount | `RefundsTest`, `RefundsIntegrationTest` |
| PT-80 | T | A pending outside refund is booked and then fails at the gateway, so the books show money that never left | 2 | 2 | ER-11: only a refund whose gateway status is completed can be recorded | `RefundsTest`, `RefundsIntegrationTest` |

## 14. Staff cancel actions (CEO request 10 Dec 2026)

Staff could see an order but not cancel it for the customer, and a refund was the only way to undo a paid one. Written before the code.

### 14.1 Design decisions

| ID | Decision |
|---|---|
| SC-1 | **Cancel an unpaid order.** A member holding `billing.refund.issue` (Billing, Finance, Super Admin) may cancel an order from the admin order detail. Voiding an unpaid invoice is a lesser billing adjustment than the credit notes that permission already covers (SRS §2.2 "Issue credit note / refund ≤ threshold"), so no new permission and no SRS change. The rules are exactly the customer's (PY-16): the invoice must be `unpaid` and the order `pending_payment`, and the cancel is refused while any payment attempt is open (`initiated`, `pending`, `unknown`), so a payment on its way is never thrown away. The invoice is cancelled, the order becomes `cancelled` and the issue entry is reversed in one transaction, by the same store code the customer uses. Money that still arrives later becomes customer credit (PY-12). |
| SC-2 | **Fresh code and a reason.** Each cancel needs the member's own fresh code (authenticator, recovery code or passkey, as for refunds), 5 tries per 15 minutes per member, and at most 20 cancels per member per hour. The member picks a reason from a fixed list (customer request, duplicate order, pricing error, suspected fraud, other); no free text is taken. The request names the order by its ID; the server finds the account itself. |
| SC-3 | **Audit and the customer.** A cancel is audited as `order.cancelled` with the actor, order and reason; a refused one as `order.cancel_refused` with the actor and the reason code. The customer's owner is emailed that the order and its invoice were cancelled by our team and nothing is owed, with the order and invoice numbers. The email never states the staff reason (a "suspected fraud" note must not reach the customer); it asks them to contact support if they did not expect it. A failure to queue the email is logged and does not undo the cancel. |
| SC-4 | **Cancel and refund in full (paid orders).** No new server action. On a paid order the button opens the existing refund form for the payment with the full amount left to refund; a full refund already cancels the order and credits the invoice in full (PY-24). All refund controls apply unchanged: `billing.refund.issue`, fresh code, the second approver above the threshold (PY-23), outside refunds counted (ER-5). |
| SC-5 | **Display.** The order detail shows "Cancel order" only to members holding `billing.refund.issue`, on an unpaid order, and "Cancel and refund in full" only on a paid order with money left to refund. The server enforces every rule whatever the page shows. |

### 14.2 Threats

| ID | STRIDE | Threat | L | I | Mitigation | Test |
|---|---|---|---|---|---|---|
| PT-73 | T/E | A staff member without billing rights, or a stolen staff session, cancels customers' orders | 2 | 2 | SC-1, SC-2: `billing.refund.issue` only; the member's own fresh code; 20 an hour; audited with the actor | `StaffOrderCancellationTest` |
| PT-74 | T | A staff cancel throws away a payment that is on its way, or cancels a paid order without a refund | 2 | 3 | SC-1: same guarded update as the customer's cancel (unpaid invoice, no open attempt, in one transaction); a paid order can only be undone by a refund (SC-4) | `StaffOrderCancellationTest`, `StaffOrderCancellationIntegrationTest` |
| PT-75 | R | A customer disputes a cancel they did not ask for and nobody can say who did it or why | 2 | 2 | SC-2, SC-3: fixed reason, audited with actor and reason; the customer is told at once | `StaffOrderCancellationTest` |
| PT-76 | I | The staff reason (for example suspected fraud) is shown to the customer | 2 | 2 | SC-3: the customer email carries only order and invoice numbers; the reason stays in the audit log | `EmailTemplatesTest` |

## 15. Automatic refunds for lines that could not be delivered (CEO decision 11 Dec 2026)

The decisions are in THREAT-MODEL-PROVISIONING.md section 4.3 (PV-33 to PV-40). What changes on the payments side:

### 15.1 Design decisions

| ID | Decision |
|---|---|
| AC-1 | **A refund with no staff requester.** `refunds.requested_via` is `staff` or `compensation`; `requested_by` is set exactly when it is `staff` (a CHECK). Every rule of PY-22 to PY-31 applies unchanged: the refundable check under the attempt lock, the PY-23 threshold per payment, credit notes, the ledger and the payout steps. |
| AC-2 | **Four-eyes.** The PY-23 table CHECK still holds: an approved refund that needed approval has an approver. With no requester, any member with `billing.refund.approve` may approve; only approvers may cancel. A refund for a line a member gave up always needs approval (PV-37). |
| AC-3 | **Only to where the money came from.** Destination is always `gateway`, on the payment that paid the invoice; nothing about the destination or amount comes from a request. |
| AC-4 | **One per order.** `order_compensations` (insert-only, keyed by order) is written in the same transaction as the refund. |

### 15.2 Threats

| ID | STRIDE | Threat | L | I | Mitigation | Test |
|---|---|---|---|---|---|---|
| PT-81 | T | An automatic refund is created twice, or on top of a staff refund, so more is returned than was paid for the failed lines | 2 | 3 | AC-4; PV-35 any existing refund sends the order to staff; PY-22 under the attempt lock | `CompensationIntegrationTest` |
| PT-82 | E | Removing the staff requester weakens four-eyes (a member approves a refund they caused) | 2 | 2 | AC-2: the table CHECK is unchanged; a given-up line always needs an approver; R-9 in the provisioning model | `CompensationIntegrationTest`, `RefundsIntegrationTest` |
| PT-83 | R | Nobody can tell who asked for an automatic refund | 2 | 2 | AC-1: `requested_via = 'compensation'`; audited with the actor `system` and the order (PV-39) | `OrderCompensationsTest` |

## 16. Paying a renewal from account credit (CEO decision 15 Dec 2026)

The product decisions are in THREAT-MODEL-PROVISIONING.md section 4.29 (PV-235 to PV-246). This is the first path that spends customer credit.

### 16.1 Design decisions

| ID | Decision |
|---|---|
| AR-1 | **The posting.** A new entry kind `credit_applied`: DR `customer_credit` / CR `receivable`, both for the customer account, for the invoice total, in the invoice currency. Its source key is `credit_applied:{invoice id}`, so an invoice is paid from credit at most once (PY-9). It is posted in the same transaction as the invoice and order UPDATEs. There is no payment attempt and no gateway; the invoice shows "Paid from account credit". |
| AR-2 | **Available credit.** The ledger balance of `customer_credit` for the account and currency (credit-normal, so the customer's credit is minus the net balance), less the amount of every gateway refund for that account and currency that will take credit when it pays out: refunds `approved` or `submitted` (their credit note, or the credit they came from, is already there), and refunds `pending_approval` on a payment that was never applied to an invoice (the credit is already there; for an applied payment it comes with the credit note at approval). Refunds `failed` are not counted, because the money stays as credit (R-10). |
| AR-3 | **One lock for credit.** Every path that spends credit, or may pay credit out, locks the customer's `accounts` row (`SELECT … FOR UPDATE`) and works out available credit again under it. The refund paths keep their order: the payment attempt first, then the account row. Paying from credit locks only the account row. So there is one lock order and no deadlock. |
| AR-4 | **Refunding credited money.** A gateway refund on a payment that was not applied to an invoice (an overpayment, or a payment after the order expired) is refused as `exceeds_credit` when its amount is more than the available credit: when it is requested, when it is approved, and when a failed payout is retried (the failed payout left its money as credit, R-10, which may since have been spent). Refunds of applied payments are unchanged: their credit note brings the credit with them. |
| AR-5 | **All or nothing.** Credit is applied only when it covers the whole invoice. There are no partial credit payments, and no mix of credit and a gateway (CRT-007 is deferred). |

### 16.2 Threats

| ID | STRIDE | Threat | L | I | Mitigation | Test |
|---|---|---|---|---|---|---|
| PT-84 | T | Customer credit is spent twice: two renewals, or a renewal and a gateway refund of the same credit, at once | 2 | 3 | AR-2, AR-3, AR-4 | `AutoRenewIntegrationTest`, `RefundsIntegrationTest` |
| PT-85 | T | An invoice is marked paid from credit with no matching ledger entry, or twice | 2 | 3 | AR-1 one source key per invoice in the same transaction as the conditional UPDATEs; the ledger check (`verify`) still balances | `AutoRenewIntegrationTest`, `PaymentPostingsTest` |


## 17. Returning credit when a renewal paid from credit fails (16 Dec 2026)

Written with the code; closes R-45 in THREAT-MODEL-PROVISIONING.md (section 4.31, PV-253 to PV-257). An invoice paid from credit (AR-1) has no payment attempt, so the automatic refund of undelivered lines (section 15) could not refund it. A credit return is that refund, sent back to account credit.

### 17.1 Design decisions

| ID | Decision |
|---|---|
| RC-1 | **What a credit return is.** A refund with no payment attempt (`attempt_id` NULL), destination `credit`, reason `provisioning_failed`, requested by compensation (`requested_via = 'compensation'`, no staff requester, AC-1). It is made only for an invoice that has a `credit_applied` ledger entry and no gateway payment. Staff screens show it as "Paid from account credit". |
| RC-2 | **Never paid out.** Migration 0059 makes `refunds.attempt_id` nullable only under a table CHECK: a refund without an attempt must be a credit, compensation, `provisioning_failed` refund. The payout, retry, claim and record steps all need an attempt and destination `gateway`, so a credit return can never reach a gateway. |
| RC-3 | **Never more than was paid.** When it is requested and again when it is approved, the invoice row is locked and the amount must be in the invoice currency and no more than the invoice total less its credit notes and other pending credit returns (`exceeds_refundable`, `not_refundable`). Lock order is the refund, then the invoice; credit returns take no attempt or account lock. |
| RC-4 | **The posting.** Approval issues a credit note in the same transaction, which books DR revenue and tax / CR `customer_credit` (the same postings as any credit note). Nothing else is posted: the `credit_applied` entry stays, and the credit note puts the money back where it came from. The refund settles at once as `completed`; the invoice becomes `refunded` when fully credited. The ledger check (`verify`) still balances. |
| RC-5 | **Available credit.** A pending credit return adds nothing to available credit until it is approved, and it never holds credit back (AR-2 counts gateway refunds only). Rejecting or cancelling it changes no money. |
| RC-6 | **A smaller hosting plan** (THREAT-MODEL-HOSTING.md HO-42). `requested_via = 'plan_change'` with the reason `plan_change`: always to credit, never to a gateway, both enforced by the database. It locks the payment, then the invoice, and uses the same limits, approval threshold, credit note and ledger entry as a refund to credit staff ask for. Staff cannot choose this reason themselves. Migration 0082. |

### 17.2 Threats

| ID | STRIDE | Threat | L | I | Mitigation | Test |
|---|---|---|---|---|---|---|
| PT-86 | T | Credit is returned for an invoice that credit never paid, or a refund without a payment is sent to a gateway | 2 | 3 | RC-1, RC-2 (table CHECK) | `CreditReturnIntegrationTest` |
| PT-87 | E | A credit return of a given-up line, or of a large amount, is approved without a second person | 2 | 2 | PV-255; AC-2: only an approver may approve or cancel; the PY-23 threshold | `CreditReturnIntegrationTest` |
| PT-88 | T | More credit comes back than was paid, or the same credit comes back twice | 2 | 3 | RC-3 under the invoice lock; PV-256 once per order | `CreditReturnIntegrationTest` |


## 18. Topping up account credit (CEO request 26 Dec 2026)

**Status: approved by the CEO on 26 Dec 2026, with the three points in 18.5. All four steps of 18.4 are built (18.6); the switch stays off in production until the points under 18.3 are met.** Today credit only comes from refunds, overpayments and smaller plans, and only pays renewals that a customer set to renew from credit (section 16). This adds two things: a customer can put money in, and can pay any open invoice from credit.

### 18.1 Design decisions

| ID | Decision |
|---|---|
| TF-1 | **What it is.** "Top up" on the account credit card. The customer chooses an amount and pays it with Paystack or Flutterwave on the gateway's page, as for an invoice. The credit can only pay PaxofiCloud invoices of the same account. It earns nothing, cannot be sent to another account and cannot be drawn as cash. |
| TF-2 | **Who.** A member with `payments.make`, with a confirmed email. The account, currency and person come from the session, never from the request. The currency is the account's billing currency; an account with no fixed currency yet fixes it with its first top-up, as its first invoice does. |
| TF-3 | **Limits.** ₦1,000 to ₦500,000, or US$5 to US$500, for one top-up; at most ₦1,000,000 or US$1,000 of credit held after it; at most 5 started per hour and ₦1,000,000 or US$1,000 added per day for an account. The server checks them under the account row lock and counts top-ups still open. Refunds to credit are never blocked by the ceiling. |
| TF-4 | **Its own record, not an invoice.** Nothing is sold yet, so there is no order, invoice or revenue. A new table `credit_topups` holds a number `PXT-YYYY-NNNNNN`, the account, amount, currency, who asked and the state. A payment attempt belongs to exactly one invoice **or** one top-up, enforced by the database. |
| TF-5 | **Credit only from a verified payment.** The same path as PY-8: a webhook or the customer's return only makes us ask the gateway. Credit is added only when the gateway itself confirms success for our reference with the exact amount and currency. The attempt, the top-up and the ledger entry change in one transaction. |
| TF-6 | **The posting.** `credit_topup:{attempt id}`: DR the gateway's clearing account / CR `customer_credit`, with any processing fee booked as for invoices. One source key per attempt, so a repeated webhook adds nothing. A different amount is held as `amount_mismatch` for staff (PY-8). |
| TF-7 | **Fee and VAT.** The processing fee follows the existing setting (PY-20) and is shown before paying: adding ₦10,000 always gives ₦10,000 of credit. No VAT is taken at top-up; each invoice paid from credit carries its VAT as today. **The accountant must confirm this treatment of money received in advance before launch.** |
| TF-8 | **Receipt.** An email and a line in Billing: "Payment receipt, not a tax invoice". |
| TF-9 | **Paying an invoice from credit.** An open invoice gets "Pay from account credit" when credit covers all of it, through the existing `payOrder` (AR-1 to AR-5): whole invoice only, no mix with a card. It is refused while a card payment for that invoice is still open, and keeps the order checks (review of flagged orders, price and expiry). |
| TF-10 | **Getting it back.** Unspent money from a top-up can be refunded to the same card or bank account it came from, through staff and the existing refund rules (PY-22, AR-4, a second person above the threshold), as long as the gateway still allows it. Credit that came from elsewhere is unchanged. Credit does not expire. **Counsel must confirm the wording in the Terms and Refund Policy.** |
| TF-11 | **Card disputes.** If a customer's bank takes a top-up back, staff put a hold on the account's credit: it cannot be spent or refunded until they lift it. A hold needs `billing.refund.issue`, a note and a fresh code; lifting it needs a second person. What was already spent is followed up by Billing. |
| TF-12 | **Switch.** A new operating switch "Top up" (OS rules: two people on, one person off), off at first in every environment. Off stops new top-ups only; a payment already started is still credited, and credit can still be spent. |

### 18.2 Threats

| ID | STRIDE | Threat | L | I | Mitigation | Test |
|---|---|---|---|---|---|---|
| PT-89 | S/T | A forged or repeated webhook, or a changed return address, adds credit nobody paid for | 2 | 3 | TF-5, TF-6 | `CreditTopUpIntegrationTest` |
| PT-90 | T | A small or other-currency payment is credited as the full amount | 2 | 3 | TF-5 exact amount and currency | `CreditTopUpIntegrationTest` |
| PT-91 | E | A member without the right, or of another account, adds to or spends someone's credit | 2 | 3 | TF-2, TF-9 | `CreditTopUpControllerTest` |
| PT-92 | S | Stolen cards are tested with many small top-ups | 3 | 2 | TF-2, TF-3; the gateway's own card checks; staff alert at the limit | `CreditTopUpRulesTest` |
| PT-93 | S/R | A stolen card fills the balance, which buys domains that cannot be returned, and the bank later takes the money back | 2 | 3 | TF-3 ceilings, TF-9 keeps the review of flagged orders, TF-11; R-13 | `CreditHoldIntegrationTest`, `StaffCustomerCreditTest` |
| PT-94 | T | Two payments at once pay twice, or spend the same credit twice | 2 | 3 | AR-3 one lock; TF-9 | `CreditTopUpIntegrationTest` |
| PT-95 | T | The account is used to move money: paid in with one card, out to another | 2 | 3 | TF-1, TF-10 back to the same payment only | `CreditHoldIntegrationTest` |
| PT-96 | D | The switch is turned off and money already paid is lost | 2 | 2 | TF-12 started payments still settle | `CreditTopUpIntegrationTest` |

### 18.3 Residual risks and what is needed first

| ID | Item |
|---|---|
| R-13 | We do not receive dispute notices from the gateways automatically yet. Until then staff see disputes in the Paystack and Flutterwave dashboards and place the hold by hand. |
| R-14 | Prepaid credit of a closed kind (only our own services) is understood not to be a stored-value or e-money product. Counsel must confirm this for Nigeria before the switch is turned on in production. |

Before the switch is on in production: the accountant on TF-7, counsel on TF-10 and R-14, the text in the Terms and Refund Policy, and one small live top-up and refund at each gateway.

### 18.4 Build order

1. Top-up record, payment, verification, ledger entry, limits and switch.
2. The "Top up" window, receipt and Billing lines.
3. Pay an invoice from credit.
4. Credit hold and refund of an unspent top-up for staff.

### 18.5 Decided by the CEO (26 Dec 2026)

1. The limits in TF-3.
2. Unspent added money can be refunded to the same card or bank account (TF-10), not only kept as credit.
3. The customer pays the gateway's processing fee on a top-up, by the same setting as invoices (TF-7).

### 18.6 As built

**Step 1 (26 Dec 2026).** Migration 0088: `credit_topups`, `payment_attempts.topup_id` (unique) with a CHECK that an attempt has exactly one of invoice and top-up, the `topup` number series and the ledger kind `credit_topup`. `GET /api/v1/credit/top-ups/options` and `POST /api/v1/credit/top-ups` (`payments.make`); the payment is then followed at `/api/v1/payments/detail` like any other.

- **State (TF-4).** A top-up has one payment attempt, and its state is that attempt's. The row itself is written once (runtime grant: SELECT and INSERT only), so the top-up and its payment can never disagree and nothing can change an amount later.
- **Limits (TF-3).** "Per day" is the last 24 hours and counts top-ups that are open, paid or held for staff; the hourly limit counts every start, also failed ones (PT-92). The ceiling counts the ledger credit before refunds on their way out.
- **Dollars.** No gateway collects US dollars yet (`Gateway::collects`), so a dollar account can add nothing until one does; the dollar limits are in place.
- **Different amount.** The customer and Billing get the existing mismatch emails, worded for a top-up. No credit is added.
- A limit reached is in the audit log (`payment.top_up_refused`); the staff email about it came with step 2.

**Step 2 (26 Dec 2026).** "Top up" on the credit card of the dashboard and Billing, for members who may pay, and only while the switch is on and a gateway is connected. The window shows each gateway's total, its fee and the credit that will be added, all from the server, before anything starts. The return page says that the credit was added, not that an order is processed. `GET /api/v1/credit/top-ups` (`billing.view`) lists what was added or is still open on Billing under "Top-ups"; tries that came to nothing are left out.

- **Emails.** `credit-added` is the owner's receipt ("This is a payment receipt, not a tax invoice"), sent once by the worker that recorded the money. `billing-top-up-limit` tells Billing, or the security admins when nobody holds Billing, that an account reached the hourly limit (PT-92): the account ID only, at most once a day for each account.

**Step 3 (26 Dec 2026).** `POST /api/v1/payments/credit {order_id}` (`payments.make`) pays the whole invoice from account credit through `payOrder`. The pay screen offers it, with a second press to confirm, when credit covers the invoice. It counts against the same 10 tries an hour as online payments, and is audited `payment.credit_applied` with `via: customer`. It does not depend on the "Top up" switch (TF-12).

- `payOrder` itself now pays nothing while an online payment for the invoice is open, so this also holds for automatic renewals. A payment is recorded under a lock on the invoice row, which `payOrder` holds, so neither can slip past the other (PT-94).
- There is no key against repeats: an invoice is paid once, and a second request is told that it can no longer be paid.

**Step 4 (26 Dec 2026).** Migration 0089: `credit_holds`, and refunds without an invoice for a top-up only (`chk_refunds_subject`: such a refund names its payment and goes to the gateway). Staff page "Customer credit" with `POST /admin-api/v1/customer-credit/search`, `/hold` and `/lift` (`billing.refund.issue`).

- **Finding a customer.** Only by an exact owner email, account ID, top-up number or payment reference, at most 120 searches an hour. Each account seen is in the audit log (`credit.viewed`); the text typed is not.
- **Refund of a top-up (TF-10).** The existing refund request, second approver and payout, to the same payment only. At most what was added less what was returned, and never more than the credit still unspent. The processing fee is not returned. There is no credit note, because nothing was invoiced; the ledger entry is the refund's own.
- **Hold (TF-11).** Covers all of the account's credit; an account has at most one open hold. While it is on: `payOrder`, automatic renewals, new top-ups, new refunds of credited money and payouts not yet sent all wait or are refused; each checks it under the account row lock. A payment already started is still credited. A renewal that cannot run is treated as credit that does not cover it, so the customer is reminded in time.
- **Lifting** needs another member than the one who placed it, checked by the service and by the database (`chk_credit_holds_second_person`). Lifted holds are kept. Both need a note and a fresh code; Billing and the security admins are emailed without the note.
- **What the customer sees.** The balance, marked "On hold", with "contact our support team". Not why, and no email.
- **A hold moves no money.** The credit stays in the books. What the bank took back and what was already spent are followed up by Billing.
- **Refund made in a gateway dashboard.** It lowers what can be spent as soon as we see it, also before it is recorded, so it cannot be spent as well. It is recorded with a second approver as in section 13, for up to the whole payment including the fee, also while the credit is on hold.

## 19. Security review of payments, credit and refunds (SEC-04, 27 Dec 2026)

A read of the payment, credit, refund, webhook and ledger code against sections 5 to 18, with tests written to break it. It is an engineering review, not a penetration test, and no live gateway was used. Legal, tax and gateway contract questions stay with the people named in section 9 and 18.3.

### 19.1 What was checked

| Area | Result | Evidence |
|---|---|---|
| Amounts and currency | Totals and fees come from the server; a payment must match exactly, anything else waits for staff | `PaymentVerifierTest`, `CheckoutStarterTest`, `CreditTopUpRulesTest` |
| Paying twice, repeated requests | One winner per payment, unique ledger source keys, idempotency key tied to the request | `PaymentAttemptStoreIntegrationTest`, `CreditTopUpIntegrationTest` |
| Webhooks | Signature checked in constant time, 64 KiB limit, POST only; a webhook only brings a check forward and never moves money | `WebhookReceiverTest` |
| Who may do what | Every customer query names the account; refunds need permission, a fresh code and, above the limit, a second person | `RefundsTest`, `RefundsIntegrationTest`, `CreditHoldIntegrationTest` |
| Refund destination | Only the original payment or the customer's credit | `PaystackRefundsTest`, `FlutterwaveRefundsTest`, `RefundsIntegrationTest` |
| Refunds and credit at the same moment | **Defect found and fixed** (19.2) | `RefundsIntegrationTest`, `CompensationIntegrationTest` |
| Secrets and logs | Gateway text never reaches logs, emails or audit records | `PaymentVerifierTest`, `RefundPayoutsTest` |
| Books | Every entry balances; corrections are reversals | `JournalEntryTest`, `PaymentPostingsTest`, `LedgerIntegrationTest` |

### 19.2 Fixed

| ID | STRIDE | Threat | L | I | Control | Test |
|---|---|---|---|---|---|---|
| PT-97 | T | Two writers at once: a refund is decided on sums read before it held the lock, so credit is both spent and refunded, an automatic refund is added to a staff refund, or a fully refunded invoice stays "paid" | 2 | 3 | MySQL (REPEATABLE READ) shows a transaction the data as of its first plain read. In `MysqlRefundStore` what must be locked is looked up before the transaction; the payment and then the account are locked before anything is summed. The lock order is unchanged | `RefundsIntegrationTest`, `CompensationIntegrationTest` (the other writer commits exactly while the first waits; all six fail on the code before the fix) |

### 19.3 When the gateway gives no answer (approved by the CEO 27 Dec 2026, built)

| ID | Decision |
|---|---|
| PS-1 | **A payment the gateway never answered about.** If the fifth check (24 h, PY-11) still brings no usable answer, the payment stays open, Billing is emailed (`payment.unanswered`) and the gateway is asked once a day for 7 more days. Any real answer in that time decides as usual ("no such payment", failed or abandoned closes it at once). No answer at the last check closes it as abandoned (`unverified`) with a second email. An answered but unpaid payment still closes after 24 h without an email. The customer is not emailed, because we do not know whether they paid. While the payment is open its invoice cannot expire, be cancelled or be paid from credit, and hosting is not suspended for it: up to 8 days instead of one, only during a gateway outage. The customer can still pay again with another method (PY-12 covers both arriving) |
| PS-2 | **A refund with no final answer.** After the day-7 check (PY-28) the refund stays `submitted`, so AR-2 keeps its amount held back. Billing is emailed at day 7 (`refund.unanswered`) and the gateway is asked once a day to day 30 (30 checks at most). Paid books it and failed releases it, as before. With no answer at day 30 the checks end (`refund.checks_ended`), Billing is emailed, the Orders list marks the order, and the Refunds page asks whether it was paid |
| PS-3 | **Two people decide.** `POST /admin-api/v1/refunds/settle` {refund_id, paid, code}, `billing.refund.approve` and a fresh code (PY-26 limits). The first answer only waits. It takes effect when a different member gives the same answer: paid → `completed` with the normal ledger entry; not paid → `failed` (`staff_not_paid`), the amount is credit again and the refund can be sent again (PY-31). A different answer replaces the one before and needs its own confirmation. A late webhook still brings a check, and the gateway's own answer wins while the decision is open. Audited `refund.answer_given` and `refund.answer_confirmed`; Billing and the staff managers are emailed each time |
| PS-4 | **A refund recorded as failed that the gateway did pay.** When an outside-refund check (ER-2) lists one of our `failed` refunds as completed for the same amount and currency, it goes back to `submitted` with that gateway ID, due now: held back at once and booked by the normal check. Audited `refund.reopened`, Billing is emailed. If a refund is already booked under another gateway ID, a second completed payout of it is reported and counted like an outside refund (ER-2) |

Migration 0094 adds `checks_ended_at`, `settle_answer`, `settle_by`, `settle_at` and `settled_by` to `refunds`.

| ID | STRIDE | Threat | L | I | Control | Test |
|---|---|---|---|---|---|---|
| PT-98 | R/D | A customer pays during a long gateway outage and nobody notices | 2 | 2 | PS-1 | `PaymentVerifierTest` |
| PT-99 | T | A refund with no answer becomes spendable credit and is also paid by the gateway | 2 | 3 | PS-2, PS-4 | `RefundPayoutsTest`, `ExternalRefundsTest`, `RefundsIntegrationTest` |
| PT-100 | E/T | One member, or a stolen session, releases or books a refund with no answer | 2 | 3 | PS-3: two different members, each with a fresh code; the table refuses the same person twice; only after the checks have ended | `RefundsTest`, `RefundsIntegrationTest` |
| PT-101 | D | The customer reloads the return page to use up the extra checks, or an old refund is asked about in a loop | 2 | 1 | PS-1: the customer cannot bring the daily checks forward; the next refund check is always at least 2 minutes away; both schedules are bounded | `PaymentAttemptStoreIntegrationTest`, `RefundPayoutsTest` |

### 19.4 Known limits

- A second Flutterwave payment made with the same reference after the first one succeeded is not found by our checks; the transaction list comparison (REC-002, Sprint 9) is what finds it. Until then Billing compares the dashboard with the orders.
- Refunds on Flutterwave cannot be listed, so PS-4 works for Paystack only. For Flutterwave a refund event that matches no refund in flight is reported to Billing as unverified (ER-2).
- A refund reopened by PS-4 may find its credit already spent. The books then show the customer's credit as overspent, which is the truth; Billing is told to contact them.
- Refunds that ended `failed` (`unconfirmed`) before migration 0094 stay as they are; PS-4 still finds the ones Paystack paid if an event or a staff check asks.
- Bank disputes are not received automatically (R-13); staff put the credit on hold by hand.
- Some test names in the tables of sections 6 and 12 to 15 were planned names; where the file does not exist, 19.1 names the test that covers the area.

## 20. A limited Paystack key (SEC-05, approved by the CEO 29 Dec 2026, built)

Today one Paystack secret key does everything: it takes payments, makes
refunds, signs webhooks, and could also pay money out of our Paystack balance,
which our code never does. Paystack now offers **restricted keys** with chosen
permissions, and a separate **webhook signing secret**. This section moves us
to both before launch.

### 20.1 What Paystack documents

Read from the CEO's captures of Paystack's "API keys", "Webhooks" and "Restricted
API keys and webhook signing secrets" pages, 29 Dec 2026. The rows marked
*search* come from search summaries of the same pages, which our build
environment cannot open; RK-7 step 2 proves them on staging.

| Fact | Value |
|---|---|
| Restricted key | `rk_test_` or `rk_live_`, in the same `Authorization: Bearer` header. At most 50; an expiry of up to a year or none. It cannot be rotated: make a new one and delete the old |
| Permissions | Read or write for each resource; write includes read. Starting and confirming payments needs Transactions: Write, and refunds need Disputes & Refunds: Write, which can also answer disputes. Transfers are separate |
| Missing permission | "This restricted key is not permitted to perform this action". HTTP 403, checked before the request itself, so nothing is started (*search*) |
| Unknown, deleted or expired key | HTTP 401, "Invalid key" (*search*) |
| Signing secret | `whsec_`, separate for test and live. It can be replaced with an overlap of 1 hour, 24 hours, 3 days or 7 days |
| New webhook header | `Paystack-Signature: t=<Unix seconds>,v1=<key id>:<signature>`. The signature is a lower-case hex HMAC-SHA512 over `t`, a full stop and the raw body, keyed with the whole secret, `whsec_` included. Two `v1` values during a replacement; unknown fields are to be ignored; the window is 300 seconds |
| Retries | Signed again with a new time |
| Old webhook header | `x-paystack-signature` (section 2), keyed with the secret key, deprecated. It stops when the secret key is deleted, and without a signing secret Paystack then sends no webhooks |
| Address limit | The IP list applies to restricted keys too. Up to 10 public IPv4 addresses for each mode (*search*) |

### 20.2 Decisions

| ID | Decision |
|---|---|
| RK-1 | **Two values instead of one.** The Paystack entry in API providers takes the restricted key and the webhook signing secret. Sealing, storage, key ring and the fresh code stay as in PY-2 and PY-3 |
| RK-2 | **Only two permissions:** `transactions:write` and `disputes_refunds:write`. No transfers, balance, customers, plans or settings. The page says so next to the field. **1 Jan 2027:** bank transfer accounts (section 21) add customers and dedicated accounts, write, only once their switch is to go on (BT-14) |
| RK-3 | **Production refuses a full key.** It takes only a live restricted key and a live signing secret; `sk_live_` is refused at entry and before each call. Staging takes test values only, as in PY-4, and uses a stored old test key until it is replaced (RK-7 step 3); the form takes only the new values |
| RK-4 | **`payments-web` checks webhooks with the signing secret only.** Someone who steals it can fake a webhook, which only brings a check forward (PY-8). It cannot call Paystack. The signing secret has its own key ring, the only one `payments-web` holds (section 20.6) |
| RK-5 | **A time limit on webhooks.** With the new header the signature is checked first, over time and raw body, in constant time; then the time must be within 300 seconds of ours. Any one matching signature is enough, so the secret can be replaced without a gap. At most 5 signatures are read |
| RK-6 | **No falling back.** When a signing secret is stored, only the new header counts; the old one is ignored. A sender cannot pick the weaker check |
| RK-7 | **Order.** (1) Build and test. (2) Staging: make the test key and secret, enter them, and pay, refund and receive one webhook of each. (3) Remove the old form from the code. (4) Production starts with the restricted key; the full live key is never entered |
| RK-8 | **Limited to our address.** The production address goes on Paystack's IP list, and the approval code for transfers stays on in the dashboard |
| RK-9 | **A missing permission is visible.** A refusal for lack of permission has its own reason code, stops for staff like a refused key does, and says nothing about a payment. A refund that could not be sent ends `failed` with `key_permission`, as with a refused key: nothing was sent, billing is told, and staff can retry it |

Flutterwave is unchanged: we found no documented smaller key.

### 20.3 Threats

| ID | STRIDE | Threat | L | I | Control | Test |
|---|---|---|---|---|---|---|
| RK-T1 | E | A stolen gateway key pays our Paystack balance out to a stranger | 1 | 3 | RK-2, RK-3, RK-8 | `ProviderConnectionCatalogueTest`, `PaymentsDomainTest`, `PaystackClientTest`: a full live key is refused at entry and before a call |
| RK-T2 | S | Someone who reads the webhook container forges webhooks or calls Paystack | 1 | 2 | RK-4, PY-8 | WK-T1 |
| RK-T3 | S | An old genuine webhook is sent again | 2 | 1 | RK-5; the unique event key (PY-7) already stops a second effect | `PaystackClientTest`: too old, too new, altered time |
| RK-T4 | T | A sender uses the old header to avoid the time limit | 2 | 1 | RK-6 | `PaystackClientTest`: the old header with a stored signing secret is refused |
| RK-T5 | D | A key without the refund permission makes refunds look failed | 2 | 2 | RK-9; RK-7 step 2 tries both on staging | `PaystackClientTest`, `RefundPayoutsTest`: its own reason, never read as the gateway refusing the refund |
| RK-T6 | D | A header with thousands of signatures wastes work | 1 | 1 | RK-5: at most 5, and the header size limit | `PaystackClientTest`: six signatures, a huge header |

### 20.4 What stays

- The restricted key can still make **refunds**, which go back only to whoever paid. It can also answer bank disputes, because Paystack puts both in one permission.
- A signing secret of the wrong mode cannot be told apart at entry: it carries no mark. Webhooks are then refused and shown on the Payment gateways page, and payments are still confirmed by the scheduled checks.
- This closes R-4 for Paystack (no replay window). It stays open for Flutterwave.

### 20.5 CEO actions, when the code is ready

| ID | Action |
|---|---|
| RK-A1 | **Done 29 Dec 2026.** Send captures of the Paystack pages "Restricted API keys and webhook signing secrets", "API keys" and "Webhooks", **with no key visible** |
| RK-A2 | Make the test key and signing secret, and enter them in API providers on staging |
| RK-A3 | Before launch, the same in live mode, with our production address on the IP list |

### 20.6 A separate lock for the webhook secrets (second half of RK-4, approved by the CEO 29 Dec 2026, built)

Before this change `payments-web`, the only payments process that receives requests from the
internet, held the payments key ring. It could therefore open the whole stored
entry of either gateway. It has no outside network, so a stolen key would first
have had to be carried out in an answer. For Paystack that key can make refunds;
**for Flutterwave it is the full secret key.** So this part covers both gateways.

| ID | Decision |
|---|---|
| WK-1 | **Its own ring and table.** A new key ring, `PAYMENTS_WEBHOOK_KEYS` in `payments-webhook-keys.env`, and a new table, `payment_webhook_secrets`. The table holds only what checks a webhook: Paystack's signing secret and Flutterwave's secret hash |
| WK-2 | **`payments-web` loses the payments key ring** and gets only the new one. `payments-worker` holds both. No other process gets either |
| WK-3 | **The worker writes the copy.** It stores the entry as today, then the webhook secret under the new ring. The admin page and the intake do not change |
| WK-4 | **The copy can always be made again.** At start, and once a minute, the worker compares each copy with the stored entry and rewrites one that is missing, different or not readable. A crash between the two writes, a new ring or an older backup then repairs itself |
| WK-5 | **Changing the ring** is part of the existing `new-payment-keys` action: a new ring replaces the old one, the worker rewrites the copies, and `payments-web` starts last |
| WK-6 | **Restore.** The new file goes into backups and may be restored, but it is not required: a backup without it gets a new ring, and WK-4 fills the table |
| WK-7 | **No copy, no answer.** Without a readable copy `payments-web` answers 503, as today without a key, and the gateway sends again. It never falls back to the full entry |
| WK-8 | **The old Paystack test key gets no copy**, because it is itself the webhook key. From this release its webhooks on staging get 503, until the restricted key and signing secret are entered. Payments there are still confirmed by the scheduled checks. Production never had such a key |

| ID | STRIDE | Threat | L | I | Control | Test |
|---|---|---|---|---|---|---|
| WK-T1 | E | Someone who takes over `payments-web` opens a gateway key | 1 | 3 | WK-1, WK-2 | `ProviderConnectionsIntegrationTest`: the new ring cannot open the stored entry; the release smoke test finds no `PAYMENTS_CREDENTIAL_` value in `payments-web` |
| WK-T2 | S | The same person fakes a webhook | 1 | 1 | Accepted: it only brings a check forward (PY-8) | Existing PY-8 tests |
| WK-T3 | T | The copy is of an older secret, so genuine webhooks are refused | 2 | 1 | WK-4; scheduled checks still confirm payments | `WebhookSecretCopiesTest`: a changed, a missing and an unreadable copy are each rewritten |
| WK-T4 | D | A ring change or restore leaves webhooks unreadable | 2 | 1 | WK-4 to WK-7 | Deploy agent and restore tests, with and without the new file |

**Rollout.** One database table and one new key file. The deploy agent makes the
file, and the agent is installed only when a server is built. So a server from
before this change must be **rebuilt first**: without the file its next release
stops and the running one stays. Staging needs that once; production is rebuilt
before launch anyway.
Going back a release works: the older `payments-web` still finds the payments
key ring on the host. **CEO action:** rebuild staging before its first deploy
with this change. No new keys and no new cost.

## 21. Bank transfer accounts from Paystack (CEO decision 1 Jan 2027)

**Status: approved by the CEO in chat on 1 Jan 2027** ("DO BOTH": this section and the manual bank credit of section 22, each behind its own switch that starts off). Written with the code. It replaces section 11 for the case where Paystack does not ask us for the customer's BVN. BVN stays out of scope (BT-3).

A customer who prefers to pay by bank transfer asks for their own account number. Whatever they send to it becomes account credit, confirmed by Paystack, with no manual matching. This keeps PAY-011: money paid to a Paxofi bank account by hand is still not accepted here (section 22 is the exception, off by default).

### 21.1 What Paystack documents

Read on 1 Jan 2027 from Paystack's "Dedicated Virtual Accounts" guide and API reference. Rows marked *staging* are not shown in the documentation's samples and are proven on staging before the switch goes on (BT-14).

| Fact | Value |
|---|---|
| Who can have it | Registered businesses in Nigeria and Ghana that finished going live. Paystack turns it on for the business |
| Customer validation | Required only for Nigerian businesses in the Betting, Financial services and General services categories. Those may issue account numbers only to customers whose BVN and bank account Paystack has checked |
| Customer | `POST /customer` {email, first_name, last_name, phone} → `data.customer_code` (`CUS_…`) |
| Account | `POST /dedicated_account` {customer, preferred_bank} → `data.id`, `account_number`, `account_name`, `bank{name, slug}`, `active`, `assigned`, `customer{customer_code}`. With a test key, `preferred_bank` `test-bank` gives a test account (Nigeria only) |
| Naming | "Product Name / Customer Name" |
| Money in | `charge.success` webhook with `authorization.channel` `dedicated_nuban`, Paystack's own `reference`, the sender's name and bank, and `receiver_bank_account_number`. A transfer is reported only once it has completed |
| Verify | `GET /transaction/verify/:reference` works for Paystack's own reference like any other; *staging:* that it carries `channel`, `customer.customer_code` and `authorization.receiver_bank_account_number` |
| Limits | 1,000 accounts by default, more after review. A requery of one account at most every 10 minutes |
| Restricted key | Creating customers and accounts needs permissions beyond RK-2 (Customers and Dedicated accounts, write) |

### 21.2 Decisions

| ID | Decision |
|---|---|
| BT-1 | **What it is.** "Pay by bank transfer" on the account credit card. A member with `payments.make` and a confirmed email asks for the account's transfer account. Paystack gives a Nigerian bank account number in the account's name. Every transfer to it becomes account credit of the same amount, and credit pays invoices as in section 18 (TF-9). One account number per PaxofiCloud account, naira only: the billing currency must be NGN |
| BT-2 | **What Paystack gets.** The billing name (split into first and last name), the billing phone and the email of the member who asked. Nothing else. The screen says so before the member confirms |
| BT-3 | **No BVN.** We never ask for, store or send a BVN, NIN or the customer's own bank account number. If Paystack tells us our business category needs customer validation, the switch stays off and BVN handling gets its own design and legal review (section 11 still describes it) |
| BT-4 | **The web tier holds no key (PY-3).** It records the request. The payments worker creates the Paystack customer and account and stores what Paystack returned: customer code, account ID, account number, account name and bank name. These are **our** receiving account, not the customer's bank details (PY-19 unchanged). The screen polls until the number is shown |
| BT-5 | **Credit only from a verified transfer (PY-8).** A genuine `charge.success` whose reference is not ours and whose channel is `dedicated_nuban` is recorded once as a transfer to check, with the body's hash only. The worker then asks Paystack (`/transaction/verify/` by Paystack's reference) and credits only when **all** hold: status `success`; `domain` is this environment's mode; channel `dedicated_nuban`; currency NGN; a positive whole amount; the customer code is one of our transfer accounts; and the receiving account number, when given, is that same account's |
| BT-6 | **Exactly once.** The transfer becomes a top-up (TF-4) with a payment attempt that is `succeeded` from the start and carries Paystack's transaction ID, and the ledger entry `credit_topup:{attempt id}` (TF-6), all in one transaction under the account's credit lock (AR-3). Paystack's reference and transaction ID are each unique in `bank_transfer_receipts`, so a repeated webhook or check credits nothing more |
| BT-7 | **Money that has arrived is always credited.** A transfer cannot be refused once it has reached us. Above the TF-3 single or daily limit or the ceiling it is still credited, and Billing is told (PT-92 email). A credit hold (TF-11) stays on: the money joins the held credit |
| BT-8 | **Fee.** The customer gets credit for the whole amount they sent. Paystack's fee from the verify answer is posted as a gateway fee (LED-004), paid by us. No surcharge (PY-20 does not apply: there is no page to show it on) |
| BT-9 | **A transfer we cannot place** (unknown customer code, other account number, wrong currency or mode, not a transfer) credits nothing. The receipt keeps its reason for staff, and Billing is told once. The money stays in our Paystack balance until staff return it by hand in the Paystack dashboard |
| BT-10 | **Checks.** A transfer is checked at once, then after 1 minute, 10 minutes, 1 hour, 6 hours and 24 hours while Paystack cannot answer or does not yet say success. After the last check it is `unresolved` and Billing is told |
| BT-11 | **Missed webhooks.** The nightly comparison (RECONCILIATION RC-4) already lists Paystack payments that carry no reference of ours. Each one is now also recorded as a transfer to check (BT-5), and no longer listed once it has been credited. So a lost webhook delays the credit by a night at most |
| BT-12 | **Getting money back.** As for any top-up (TF-10): staff refund the unspent amount to the same Paystack transaction, with the second person above the threshold. Paystack may ask for the sender's bank details first (`needs-attention`); staff give them in the Paystack dashboard, and the refund stays pending here until then |
| BT-13 | **Switch.** A new operating switch "Bank transfer accounts" (two people on, one person off), off at first in every environment. Off stops new account numbers only. Transfers into accounts already issued are still checked and credited, because the money is real (as TF-12) |
| BT-14 | **Before the switch goes on in production:** Paystack has enabled the feature and confirmed that our category needs no customer validation; the live restricted key has the two extra permissions (RK-2 then reads "transactions, refunds, customers and dedicated accounts"); counsel has checked that the Privacy Policy covers the phone number given to Paystack; the accountant's TF-7 answer covers it; and one live transfer of ₦100 has been credited and refunded |
| BT-15 | **Records.** Audited: account asked for (`payment.transfer_account_requested`), issued or failed (`payment.transfer_account_issued`, `payment.transfer_account_failed`), transfer credited (`payment.topped_up` with `via: transfer`) and transfer not placed (`payment.transfer_unplaced`). IDs and fixed reason codes only; never the sender's name, bank or account number |

### 21.3 Threats

| ID | STRIDE | Threat | L | I | Control | Test |
|---|---|---|---|---|---|---|
| PT-102 | S/T | A forged or replayed webhook adds credit nobody sent | 2 | 3 | BT-5 (only Paystack's verify answer counts), BT-6 | `BankTransferReceiptsTest`, `BankTransferIntegrationTest` |
| PT-103 | T | A real transfer to one customer's account is credited to another account | 1 | 3 | BT-5 customer code and receiving account must both match one account | `BankTransferReceiptsTest` |
| PT-104 | T | The same transfer is credited twice (webhook, retry, nightly comparison) | 2 | 3 | BT-6 unique reference and transaction ID; one source key per attempt | `BankTransferIntegrationTest` |
| PT-105 | T | A test-mode transfer is credited in production | 1 | 3 | BT-5 `domain` check; PY-4 key mode | `PaystackTransferAccountsTest` |
| PT-106 | E | A member without the right, or of another account, gets or sees an account number | 2 | 2 | BT-1, session-only account; tenant isolation cases | `BankTransferControllerTest`, `TenantIsolationTest` |
| PT-107 | I | Customer personal data is sent to Paystack without reason, or kept | 2 | 2 | BT-2, BT-3; receipts keep no sender details | `PaystackTransferAccountsTest`, runtime grants |
| PT-108 | D | Switching the feature off loses money already sent | 2 | 2 | BT-13 | `BankTransferIntegrationTest` |
| PT-109 | D | A lost webhook leaves a customer's money uncredited | 2 | 2 | BT-10, BT-11 | `PaymentReconciliationTest` |
| PT-110 | S/R | Transfers are used to move money: in by transfer, out to another account | 2 | 3 | TF-10 via BT-12: refunds only to the same Paystack transaction | Existing refund tests |
| PT-111 | T | Many accounts are requested to use up Paystack's 1,000 | 2 | 1 | BT-1 one per account, confirmed email, 5 requests an hour per account | `BankTransferAccountsTest` |

### 21.4 Residual risks

| ID | Item |
|---|---|
| R-15 | If Paystack's verify answer for a transfer lacks the customer code, nothing is credited and every transfer ends `unplaced` for staff. BT-14 proves it on staging first |
| R-16 | An account number cannot be closed from PaxofiCloud yet. If one must be closed (for example a closed account), staff do it in the Paystack dashboard; transfers to it afterwards fail at the bank |
| R-17 | Paystack charges its fee on each transfer and we pay it (BT-8). Many tiny transfers cost us money. Review after the first month |

### 21.5 As built (1 Jan 2027)

Migration 0102: `bank_transfer_accounts` (one per account; customer code, account number, name and bank once issued) and `bank_transfer_receipts` (one per Paystack reference; state `pending`, `credited`, `unplaced` or `unresolved`, with a fixed reason). No sender details are stored. Runtime grants: SELECT, INSERT and named UPDATE columns, never DELETE.

- **Customer.** `GET /api/v1/credit/transfer-account` and `POST /api/v1/credit/transfer-account` with `{}` (`payments.make`), at most 5 requests an hour per account. "Pay by bank transfer" sits beside "Top up" on the credit card of the dashboard and Billing, for naira accounts, while the switch is on or a number was already given out.
- **Worker.** `payments:work` runs `TransferAccountIssuer` (up to 5 requests a loop) and `BankTransferReceipts` (up to 20 checks a loop) after the refund and compensation steps. An outage is tried again 5 minutes later, at most 5 times; a refusal, a missing permission or a wrong key ends the request as `failed` and the customer may ask again.
- **Webhook.** A `charge.success` with Paystack's own reference and channel `dedicated_nuban` is recorded as a transfer to check (`GatewayEventStore::recordTransfer`). Any other event without our reference is still ignored.
- **Credit.** A credited transfer is a top-up (`PXT-` number, `credit_topups`) with a payment attempt that is `succeeded` from the start, no checkout page and Paystack's transaction ID, and the ledger entries `credit_topup:{attempt}` and, when Paystack reports one, `gateway_fee:{attempt}`. The owner gets the usual `credit-added` receipt. Refunds, holds, the Billing list and the nightly comparison see it like any other top-up.
- **Emails to Billing.** `billing-transfer-review`, for a transfer not placed, one never confirmed, and one that went past the TF-3 limits (at most once a day per account). IDs, Paystack's reference and the reason only.
- **Not tried:** a transfer at Paystack, in test or live mode. BT-14 lists what comes first.
- **Paystack's answer (1 Jan 2027, from the CEO):** Paystack has turned Dedicated Virtual Accounts on for Paxofi, and our category needs no customer validation (no BVN). The other BT-14 items are still open.

## 22. Manual bank credit (CEO decision 1 Jan 2027)

**Status: approved by the CEO in chat on 1 Jan 2027** ("DO BOTH, then we can leave the manual credit off if we want"). Written with the code. It is a narrow exception to PAY-011 and stays off until the CEO turns it on.

Some customers pay by hand into a Paxofi company bank account. No gateway tells us about that money, so a person has to say it arrived. This section lets staff record such a payment as account credit, with a second person who checks it against our own bank statement. Section 21 is the better route whenever it is available, because there Paystack confirms every naira.

### 22.1 Decisions

| ID | Decision |
|---|---|
| MC-1 | **What it is.** Staff record money that a customer paid into a Paxofi company bank account as account credit for that customer's account. Naira only: the account's billing currency must be NGN, and the amount is from ₦100 to ₦5,000,000. Credit pays invoices as in section 18 (TF-9). Nothing else changes: no invoice, no payment attempt, no gateway |
| MC-2 | **Two people for every credit.** A member with `billing.refund.issue` asks for the credit with their own fresh code (§6.28). A **different** member with `billing.refund.approve` approves it with their own fresh code. There is no amount below which one person is enough, because no gateway confirms this money. The rule is in the code and in the database (`decided_by <> requested_by`) |
| MC-3 | **What the approver checks.** Our own bank statement or internet banking, never a screenshot, receipt or email from the customer. To approve, the member must tick "I found this payment in our own bank statement". They see everything the asker entered and the customer it goes to (account name, owner name and email) |
| MC-4 | **What is recorded.** The account; the amount; the day the money arrived (not in the future, at most 90 days ago); the bank's reference for the payment as it shows on our statement; the name of the sender as the bank shows it; the last 4 digits of the Paxofi account it arrived in; and a note. Each request gets a `PXM-` number (gap-free per year). No customer bank account number, BVN or card detail is ever asked for |
| MC-5 | **One payment, one credit.** The bank reference, in capitals and without spaces, is unique among credits that are waiting or done. A rejected or cancelled request frees it. Two different payments with the same reference cannot both be recorded; staff add the date to the reference and say so in the note |
| MC-6 | **The ledger.** A new account, `bank_receipts` (asset, debit-normal): money received in Paxofi bank accounts. On approval, the entry `manual_credit:{id}` posts DR `bank_receipts` / CR the customer's credit, in one transaction with the state change, under the account's credit lock (AR-3). A credit hold (TF-11) stays on: the money joins the held credit. The accountant reconciles `bank_receipts` against the bank statements every month |
| MC-7 | **Taking it back.** A credit recorded in error, returned to the customer or recalled by the bank is reversed, again by two people (asked with `billing.refund.issue`, approved by another member with `billing.refund.approve`, each with a fresh code). The reversal takes back the **whole** amount with a reversing ledger entry, and only if the customer still has that much unspent credit when it is approved (balance less refunds on their way out, under the lock). If part was already spent, staff settle the rest outside PaxofiCloud and write that in the note. Paying money back to a customer happens in our bank, outside PaxofiCloud; the reversal records it |
| MC-8 | **Bound decisions.** An approval or rejection names the stage it decides (`credit` or `reversal`), so a click on an old page can never decide a later stage. The member who asked can cancel their own request while it waits |
| MC-9 | **Switch.** A new operating switch "Manual bank credit" (two people on, one person off), off at first in every environment. Off stops new requests and approvals; requests that wait stay waiting. Reversals still work, because taking back a wrong credit must never be blocked |
| MC-10 | **Who is told.** Billing and the staff managers get an email for every request, approval, rejection, cancellation and reversal, with the number, the amount, the account ID and who did it. The account owner gets a receipt when the credit is added and an email when it is taken back. No email carries the sender's name, the bank reference or the note |
| MC-11 | **Records.** Audited: `payment.manual_credit_requested`, `_approved`, `_rejected`, `_cancelled`, `_reversal_requested`, `_reversed`, `_reversal_rejected`, `_reversal_cancelled`, and `payment.manual_credit_refused` with a fixed reason. IDs, amounts and reason codes only |
| MC-12 | **Limits.** At most 20 manual credit actions an hour per member, 10 code checks in 15 minutes, and 10 requests waiting for approval across the whole company at once |

### 22.2 Threats

| ID | STRIDE | Threat | L | I | Control | Test |
|---|---|---|---|---|---|---|
| PT-112 | E/T | One member of staff gives credit to their own or a friend's account with no money behind it | 2 | 3 | MC-2 two people, fresh codes, database check; MC-10 managers told; MC-6 monthly bank reconciliation | `ManualBankCreditTest`, `ManualBankCreditIntegrationTest` |
| PT-113 | S | A customer sends a fake transfer receipt | 3 | 3 | MC-3 the approver checks our own statement | Procedure; tick box required by the server |
| PT-114 | T | The same bank payment is credited twice | 2 | 3 | MC-5 unique reference; MC-10 Billing sees every credit | `ManualBankCreditIntegrationTest` |
| PT-115 | T | Money is credited to the wrong customer's account | 2 | 2 | MC-3 the approver sees the account and its owner; MC-7 reversal | `ManualBankCreditTest` |
| PT-116 | S | A stolen staff session asks for or approves a credit | 2 | 3 | MC-2 fresh code for each action; MC-12 code attempts limited | `ManualBankCreditTest` |
| PT-117 | R | Staff deny asking for or approving a credit | 2 | 2 | MC-11; both names stored on the row, rows never deleted | Runtime grants |
| PT-118 | T | A reversal takes more than the customer has, or races a purchase | 2 | 2 | MC-7 whole amount only, checked under the credit lock at approval | `ManualBankCreditIntegrationTest` |
| PT-119 | T | A stale approval decides a later stage (a reversal nobody looked at) | 1 | 3 | MC-8 | `ManualBankCreditTest` |
| PT-120 | E | Two members working together credit money that never arrived | 1 | 3 | Residual R-18 | — |
| PT-121 | I | The sender's name and bank reference leak | 2 | 1 | Shown only to members with `billing.refund.issue`; not in emails or audit details (MC-10, MC-11) | `EmailTemplatesTest` |

### 22.3 Residual risks

| ID | Item |
|---|---|
| R-18 | Two members who work together can still credit money that never arrived. The monthly reconciliation of `bank_receipts` against the bank statements (MC-6) finds it afterwards; until then the emails to staff managers are the control. Keep the roles that can approve small |
| R-19 | A customer with a transfer account (section 21) may also tell staff about the same transfer. The approver must check the customer's top-ups on the same page before approving |
| R-20 | Manual credits are not yet listed in the customer's top-up history on the Billing page. The email receipt is the customer's record until then |

### 22.4 Before the switch goes on in production

The CEO decides which members hold `billing.refund.approve`. The accountant agrees how `bank_receipts` is reconciled each month and where the statements are kept. Counsel checks that the Refund Policy covers money paid by bank transfer and returned by bank transfer. One ₦100 payment is recorded, approved and reversed on staging.

### 22.5 As built (1 Jan 2027)

Migration 0103: ledger account `bank_receipts`, entry kind `manual_credit`, document kind `manual`, and `manual_credits` (one row per request; states `pending_approval`, `rejected`, `cancelled`, `credited`, `reversal_pending`, `reversed`; both people and both entries on the row). Runtime grants: SELECT, INSERT and named UPDATE columns, never DELETE.

- **Admin.** On the Customer credit page: "Record a bank payment" on a found customer, and the list "Bank payments recorded by staff" with Approve, Reject, Cancel and Take back. Routes under `/admin-api/v1/manual-credits`.
- **Emails.** `manual-credit` to the account owner (added, taken back) and `billing-manual-credit` to Billing and staff managers.
