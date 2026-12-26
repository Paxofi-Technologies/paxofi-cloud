# Threat Model — Shared hosting (cPanel & WHM)

| | |
|---|---|
| Epics | INT-03 Hosting/cPanel, FE-03, BE-01 cart |
| Method | STRIDE per element of the data-flow diagram |
| Requirements | CRT-004, HST-001, HST-002, HST-003, HST-006, HST-007, HST-008, SSL-001, SSL-002 (Sprint 6); HST-004, HST-005 (Sprint 8) and HST-009 (Sprint 9) are designed here where they shape the data |
| Standard | OWASP ASVS 5.0 — Level 2; **Level 3** for the WHM token |
| Status | Written **before** its code and approved by the CEO in chat, 26 Dec 2026. Parts 1 to 4 are built; the rest is not. |

Facts about WHM come from cPanel's own reference (api.docs.cpanel.net, API version 11.140, read
26 Dec 2026). What the reference does not say is listed in §7 and must be tried on a real server.

## 1. Scope

In scope: hosting plans in the catalogue, a hosting plan with its domain at checkout, creating the cPanel
account, opening cPanel from the portal, usage, certificate status, changing plan, and the pool of WHM servers.

Out of scope: renewals, reminders and automatic suspension of hosting (Sprint 8, LIF), support tickets, website
builders, paid certificates (SSL-003), moving a customer's old website to us, reseller hosting for customers.

**Hosting is not sold to the public before renewals and suspension exist**, because a plan that cannot be renewed
or stopped would run for free for ever. It can be built, shown on staging and used by invited customers before that.

## 2. Assets

| Asset | Why it matters | Class |
|---|---|---|
| WHM API token of each server | Creates, suspends and opens every customer account on that server | Restricted (L3) |
| cPanel session links | Whoever holds one is inside the customer's files, databases and mail | Restricted; transient |
| Customers' websites, databases and mail | Customer content and personal data (NDPA 2023) | Confidential, on the server |
| The link between a service, a server and a cPanel user name | Tenant isolation rests on it | Integrity-critical |
| Which domain an account may use | A wrong one lets a customer receive another person's mail | Integrity-critical |
| The server's IP reputation | One spammer blocks mail for every customer on it | Availability |

## 3. Data flow and trust boundaries

```
Customer browser ──▶ web tier ──▶ MySQL (hosting_services, order lines, jobs)
                        │                 ▲
                        │ sealed request  │ outcome codes only
                        ▼                 │
                  provider worker ──────▶ WHM server(s): https, port 443, whm.<server>
                  (WHM token, egress)      token limited by privilege and by our fixed address
Customer browser ───────────────────────▶ cPanel on the server, with a short-lived session link
```

Boundaries: the internet and the web tier; the web tier and the worker (the web tier never holds a WHM token);
our platform and the WHM server (it runs customers' code, so **its answers are untrusted input**).

## 4. Design decisions

### 4.1 Plans and servers

| ID | Decision |
|---|---|
| HO-1 | **Plans live in our catalogue.** The existing catalogue tables hold the plan, cycles, NGN and USD prices and the WHM package name (`catalogue_provider_mappings`, adapter `whm`). A new admin page, Hosting plans (`catalogue.manage`, fresh step-up, audited), creates and prices them. Prices are entered by hand (commerce model), with first-term and renewal price side by side. A plan is for sale only when it has both prices, a cost and a package that every open server offers (`listpkgs`). |
| HO-2 | **A pool of servers.** `hosting_servers` holds each server: name, host name, state (`open`, `full`, `draining`, `off`), limits (accounts, disk percentage) and the last reading. No address or host name of a server is in this public repository. |
| HO-3 | **Placement (HST-002).** A new account goes to the `open` server with the lowest disk use that is under both limits and whose reading is less than 30 minutes old. The server is chosen and written on the service row **before** the first call, so a retry never lands on another server. No server fits: the job needs staff, and staff are alerted. |
| HO-4 | **Only our own server names.** The worker talks only to `whm.<server>` where the server's name ends in one suffix fixed in the deploy settings. So a stolen staff session cannot add a server that collects the token. The reference allows port 443 through that service name, so `ProviderHttpClient` keeps all its rules: https, verified certificate, public address, no redirects, no unusual port. |
| HO-5 | **The token.** One token per server, entered in API providers, sealed and encrypted like every provider credential. It belongs to a reseller user, never `root`; has only the privileges the built calls need; is limited to our fixed outbound IPv4 (`whitelist_ip`); and has an expiry date that staff are warned about. The privilege to delete accounts (`kill-acct`) is not granted until termination is built, and is then a separate token. |
| HO-6 | **Switches.** New `hosting.writes` (create, change, suspend) follows the operating switches model: off by default, two people to turn on, one to turn off, under a deploy ceiling. Staging uses a **simulated server** that keeps accounts in our database, so everything can be built and shown before a cPanel licence is bought. |

| HO-26 | **As built in part 1.** A plan is saved whole: every billing period offered has first-term and renewal prices in both currencies and a cost, all above zero. A changed amount adds a row from now; nothing is overwritten, and a period no longer sold is marked, not deleted. A form opened before someone else's change is refused. **Active is not public:** `PublicCatalogue` leaves hosting out until part 7. Servers need `provider_credentials.manage` (plans need `catalogue.manage`), because a server receives a token. A new server starts with no new accounts; opening it needs a reading under 30 minutes old and the package of every active plan. A server's host name never changes and servers are never deleted. Staff get 10 code tries per 15 minutes on these pages, not 5, because setting up a few plans takes more than 5 saves. The simulated server answers readings only; it keeps accounts from part 3, and `hosting.writes` comes with the first write call there. Production has no reader yet, so no server can be opened there. |

### 4.2 Ordering

| ID | Decision |
|---|---|
| HO-7 | **A plan needs a domain (CRT-004).** The customer picks one: a new registration in the same cart, a domain they already have with us, or a domain held elsewhere. Without one, checkout is refused. The plan, cycle, prices and domain are locked on the order line; the server recalculates every price. A domain being transferred in is not in the cart (it is its own order), so it is chosen once the transfer is complete, or proven like a domain held elsewhere. |
| HO-8 | **A domain held elsewhere must be proven.** Mail between accounts on one server is delivered on that server, so an account for a domain the customer does not own could receive other people's mail. The customer adds a TXT record with a random value to the domain, and we read it from several resolvers before the order can be placed. It is checked again just before the account is created. Public suffixes, our own domains and names already hosted here are refused. |
| HO-9 | **One live service per domain**, enforced by a unique key in the database. |
| HO-10 | **Order of work.** With a new domain in the same order, the hosting job waits for the registration to succeed. If the registration fails, the hosting line is not started and is refunded with it (PV-33). If the hosting fails, the domain stays the customer's and only the hosting line is refunded. |
| HO-27 | **Not sold in production yet.** `hosting_orders` is off in production, in code, until a service can be renewed and suspended (part 7). Elsewhere a plan is offered only while HO-1 holds at that moment; with no open server nothing is offered. |
| HO-28 | **As built in part 2: the order line.** A hosting line has the kind `hosting_create`, no registrar, exchange-rate set, years or WHOIS choice; the database refuses a mixed line. `order_line_hosting` keeps the plan, package, period and domain source as sold, and is never edited. The review and the placement each recalculate the plan, prices, tax and domain; any difference refuses the order. A paid line makes a job that waits, because its handler comes in part 3. Hosting alone shares no contact details with a registrar, so it does not ask for that agreement (PV-383). |
| HO-29 | **As built: the proof.** The TXT record is `_paxoficloud.<domain>` with `paxoficloud-verify=` and 128 random bits, one per account and domain. The web tier only asks; the provider worker reads it from two public resolvers over verified HTTPS, and **both** must show the exact value. A resolver that does not answer changes nothing; a missing record ends the proof. It counts for 24 hours, checked again at placement. 30 requests an hour and 50 domains per account. The two resolvers see the domain name, never who asked. |
| HO-30 | **As built: already hosted.** A name is refused when it is on a paid hosting line of anyone, or an unpaid one of the same account. Someone else's unpaid order does not count, so nobody can block a name for free. This is an early check; the unique key of HO-9 comes with the services table in part 3 and is what holds against two orders at once. Outside production a name starting `simulate-verified` passes without a record. |

### 4.3 Creating the account

| ID | Decision |
|---|---|
| HO-11 | **New job kind `hosting_create`** in the existing engine, with its leases, retries, circuit breaker (per server), staff actions and refunds. |
| HO-12 | **User name.** Eight characters: a letter, then seven random letters or digits; never starting with `test`. It is random, so it says nothing about the customer. It is stored before the call, checked with `verify_new_username`, and unique in our database. |
| HO-13 | **No password exists on our side.** HST-001 asks for a random password that is never shown. The reference says the server generates one when none is sent, and every WHM parameter travels in the address of the request, where server logs keep it. So we send none, ask for `showpass=n`, and customers enter through HO-16. |
| HO-14 | **Safe to repeat.** After an unclear answer the worker calls `accountsummary` for the stored user name. The account exists with the same domain and package: success. It does not exist: create it. It exists with anything else: staff. Success is recorded only after that check, never from the raw text. |
| HO-15 | **What we send.** Domain, user name, plan, contact email. Never: reseller rights, shell access, a forced DNS overwrite (`forcedns=0`), or owner. `metadata.output.raw` may contain HTML; it is never stored, logged or shown. |

| HO-31 | **As built in part 3: the record.** `hosting_services` is written with the server and user name before the first call that creates anything, and those columns can never be changed by the application. The states are `creating`, `active`, `suspended`, `terminated` and `abandoned` (the job failed and nothing was created). The unique key of HO-9 covers the first three. A domain is given back only when the job ended as failed; an unclear one goes to staff and keeps the name. The paid period starts when the account is confirmed. |
| HO-32 | **As built: the switch.** "Hosting changes" on the Switches page (`hosting_writes`) must be on for an account to be created; production also needs `HOSTING_WRITES=enabled`. Test sites obey the switch too. With it off, a paid line goes to staff. Checking an earlier attempt and opening cPanel still work. Production has no account adapter before part 5, so the job is not even claimed there. |
| HO-35 | **As built: placement and breaker.** The reading's count and our own count of live services must both be under the server's limit, so accounts made since the last reading count too. Each server has its own circuit breaker. For a domain held elsewhere the TXT record is read again just before the account is made. |

### 4.4 Using the service

| ID | Decision |
|---|---|
| HO-16 | **Open cPanel (HST-003).** The web tier checks the account, the service state and the member's role, then leaves a request with a one-use public key. The worker calls `create_user_session` for the **user name on our service row** (`cpaneld` only), seals the link to that key and stores it for at most 60 seconds; the first read deletes it. The browser goes there with `no-referrer`. The link is never logged, audited or emailed; the audit says who opened which service. At most 10 a minute per member. |
| HO-17 | **The link is checked before use:** https, the exact host name of that service's server, the cPanel port, the expected path. Anything else is an error, so a hostile answer cannot send the customer elsewhere. |
| HO-18 | **Mailboxes (HST-008)** open the same way with `app=Email_Accounts`. |
| HO-19 | **Usage (HST-007).** The worker reads disk and bandwidth from the account summary, and mailbox and database counts through the statistics call, every 6 hours. The page shows the time of the last reading, and says so when it is old. |
| HO-20 | **Certificate status (SSL-001).** The status comes from an ordinary TLS connection to the domain: valid or not, issuer, expiry. **`fetch_vhost_ssl_components` is never called: it returns every customer's private key.** After creation the worker starts one AutoSSL check. |
| HO-21 | **DNS hints (SSL-002).** We resolve the domain ourselves and compare it with the server's address. When they differ, the page shows the A record to set. For a domain on our own name servers, the A and MX records are proposed at creation and are written only when the customer agrees and the DNS switch is on. Records already there are never replaced silently. |
| HO-22 | **Changing plan (HST-006).** Up: a prorated invoice, then `changepackage` after payment. Down: refused while usage is above the new plan's limits; the difference becomes account credit. A fresh usage reading is taken first. One change at a time per service. |
| HO-23 | **Suspend, unsuspend, terminate (Sprint 8 and 9).** The states `active`, `suspended`, `terminated` exist from the first migration. A suspended service cannot open cPanel. Deleting an account is irreversible, so it waits for its own section, with the final backup and the 14 days of HST-005. |

| HO-33 | **As built: roles and opening.** `hosting.view` (every role) lists the account's hosting; `hosting.manage` (owner, admin, technical) opens cPanel and mailboxes. The key pair is made per press: the secret half goes to the browser and comes back only in a request body, and is not stored. Only the member who asked, on the same account, gets the answer, and only with that key. The service state is read again by the worker, so a suspension in between wins. The new tab has no opener; it receives our site's address without a path as referrer. On a test site no tab opens, because the simulated server does not exist. |
| HO-34 | **As built: staff.** "Hosting accounts" lists accounts with server and user name for `customer.view`. It is read only, and staff have no way to open a customer's cPanel. |
| HO-36 | **As built in part 4: readings.** `hosting_service_readings` keeps one row per active service, overwritten. The worker reads one account every 10 seconds at most: usage every 6 hours, then the domain and certificate. An account whose domain or certificate is not ready is looked at every 30 minutes for its first week, and one whose server failed until it answers. A failed reading keeps the last good one with its own time; after 13 hours the page says the numbers may be old. The customer never sees a fault code. |
| HO-37 | **As built: the certificate is read from our own server only** (changes HO-20). The check connects to the server's address, on port 443, with the customer's domain as the name, and only once the domain points there. So a domain's owner cannot make the worker connect to an address they choose, and a certificate somewhere else is not judged. Issuer and expiry are kept only from a certificate that passed verification. The AutoSSL request is sent while the domain points here without a valid certificate, at most once a day, and only while "Hosting changes" is on; asking straight after creation would fail, because the domain does not point here yet. |
| HO-38 | **As built: pointing the domain** (HO-21). When the domain uses our name servers, "Point domain here" shows a plan and applies it through the same steps as the email set-up (PV-368, PV-372): fingerprint of the plan, all or nothing, a tick before anything is removed, the DNS change limit and the audit entry. It replaces A and AAAA records of the domain, and A, AAAA and CNAME records of `www`; every other record stays. Email moves only when the domain has no mail servers, or when the customer ticks it. It needs `domains.manage`. The address comes from the server's reading, never from the browser, and must be one public IPv4 address. Other domains get the two A records to copy. The sender rule (SPF) and signing key wait for part 5, because only a real server can give them. |
| HO-39 | **As built: test sites.** The simulated server gives made-up usage and an address reserved for documentation. Domain checks there read the records saved in our own DNS pages, so nothing on the internet is asked. The real probe is built and tested, and comes into use with the real server in part 5; until then production reads nothing. |
| HO-40 | **As built in part 6: the price of a change.** Only to a plan on sale for the same billing period, on a package the service's own server has. The service keeps what its current term was sold for (plan, start, price before tax, currency), set when the account is made. A change costs the new plan's first-term price less that amount, times the whole days left over the days of the term, today included, rounded towards zero, in integers. More than zero: an invoice with the VAT in force. Zero or less: account credit. The new price becomes the term's price, so going up and back again never gains anything. The end of the term does not move. Refused with under 7 days left, because an unpaid invoice could outlive the term. |
| HO-41 | **As built: ask, check, confirm.** The customer picks a plan; the worker reads the usage afresh and compares disk, traffic, mailboxes and databases with the package's limits on that server; the customer then sees the amount and has 30 minutes to confirm it with the terms. The browser sends the amounts it showed, and a different amount is refused. It needs `hosting.manage` and `orders.place`. The database allows one live change per service; an unconfirmed one, or one whose order was cancelled or ran out, makes room for the next. At most 20 checks an hour per account, and the ordinary order limit. |
| HO-42 | **As built: credit for a smaller plan.** What it gives back is fixed at confirmation, one amount per paid invoice, newest first, each with that invoice's own VAT and never above what its hosting line or invoice has left. It is booked only after the server has the smaller package, as a refund to account credit with a credit note, under the refund rules (Payments RC-6): above the four-eyes limit it waits for a member of staff. It never goes back to a card or bank. The refund's ID is made from the change and the invoice, so a repeat books nothing twice. |
| HO-43 | **As built: applying it.** The same order as creating (HO-14): look at the account, change the package only when it still has the old one, look again, and believe only that second look. Another domain or package goes to staff and nothing is sent. "Hosting changes" stops it; it waits and goes on when the switch is on. A larger plan is an order line of the kind `hosting_change` and a job, so a failed one is refunded like any other (PV-33). A smaller one has no order and is tried again, at most hourly, until the server answers. The new limits show at the next reading, which is asked for at once. "Hosting accounts" shows staff each change under way, why it waits, and a credit that could not be booked. |

### 4.5 The server itself

| ID | Decision |
|---|---|
| HO-24 | **Separate project and network.** WHM servers run customers' code. They have their own provider project, no route to PaxofiCloud's servers, and none of our keys. |
| HO-25 | **A written server checklist** before a server becomes `open`: automatic updates; two-step sign-in for WHM; WHM reachable only from our address and staff; account isolation (each customer in a separate environment); no shell by default; hourly mail limits per account; customers cannot add common or other people's domains; malware scan; daily backups off the server with a proven restore. It becomes a PDF setup guide. |

## 5. Threats and tests

| ID | STRIDE | Threat | Controls | Test |
|---|---|---|---|---|
| H-01 | E | A customer opens or changes another customer's hosting | HO-16; account id in every query | Tenant isolation test on every new route |
| H-02 | I | The WHM token leaks from the web tier, logs or a wrong server | HO-4, HO-5 | Web tier has no token; a server outside the suffix is refused; the token is not in errors |
| H-03 | I | A cPanel link is stolen from logs, storage or a referrer | HO-16 | Second read is empty; expired link is gone; log and audit contain no link |
| H-04 | S | A hostile or broken server answers with a link to another site | HO-17 | Other host, http, user-info and odd ports refused |
| H-05 | S, I | An account is created for a domain the customer does not own, and receives its mail | HO-8, HO-9, HO-25 | No proof, stale proof, public suffix, own domain and duplicate all refused |
| H-06 | T | Two accounts are created for one order after a lost answer | HO-3, HO-12, HO-14 | Worker killed after the call: one account; mismatch goes to staff |
| H-07 | T | The price or plan is changed in the browser | HO-7 | Tampered price ignored; retired plan refused |
| H-08 | R | Nobody can tell who opened or changed a service | HO-16, HO-1 | Audit rows exist for each |
| H-09 | D | One server is down and blocks the rest | HO-11, HO-3 | Breaker opens for that server only |
| H-10 | D | One customer fills the server or gets it blocked for spam | HO-3, HO-25 | Placement refuses a full server; the rest is the checklist |
| H-11 | I | Customers' private keys pass through our systems | HO-20 | Architecture test: the function name appears in no call |
| H-12 | T | HTML in a server answer runs in the staff console | HO-15 | Raw output is dropped at the adapter |
| H-13 | E | A customer escapes to the server and reaches our platform | HO-24 | Checked at set-up; no key of ours on the server |
| H-14 | T | Creating hosting overwrites the customer's DNS | HO-15, HO-21 | Existing records unchanged without consent |
| H-15 | T | A half-priced plan, or a price typed as 0, is sold | HO-26 | `HostingAdminTest`: each missing or zero amount refused, nothing saved |
| H-16 | S | A forged or stale DNS answer proves a domain | HO-29 | `PublicDnsProofReaderTest`: one resolver, a longer value, another record type, a failure and an unknown answer all refused; stale proof refused at placement |
| H-17 | T | A plan is ordered where hosting is not sold, or after it is retired | HO-27, HO-28 | `HostingOrderTest`: closed gate, retired plan, changed price, lost domain and no open server refused |
| H-18 | D | One account floods the worker with DNS checks | HO-29 | Limit per account; three readings a loop |
| H-19 | T | A lost or false answer makes a second account, or marks one active that does not exist | HO-14, HO-31 | `HostingCreateHandlerTest`: lost answer, unanswered check, different account; `HostingServiceIntegrationTest`: one account after a lost answer |
| H-20 | E | A member keeps a request and opens cPanel after losing the role or after a suspension | HO-33 | `CustomerHostingTest`: suspended after the press, other member, one minute, second read |
| H-21 | S | A domain's owner points it to an internal or chosen address, so the worker connects there | HO-37 | `HostingAccountReadingsTest`: no connection unless the domain points to our server; `PublicSiteProbeTest`: addresses that are not public refused |
| H-22 | T | A hostile server names an address that customers then put in their DNS | HO-38 | `HostingAccountReadingsTest`: only one public IPv4 address accepted; the records are shown before they are written |
| H-23 | T | A customer sends their own amount, confirms an old one, or gains by moving up and down | HO-40, HO-41 | `PlanChangeRulesTest`; `HostingPlanChangeIntegrationTest`: altered amount, 30 minutes, late term and unpaid order refused; up and back gives the same amount |
| H-24 | D | A smaller plan is applied to an account that does not fit, so mail and uploads stop | HO-41 | `PlanChangeRulesTest`: each limit; `HostingPlanChangeIntegrationTest`: refused with the reason |
| H-25 | T, R | A lost answer or a crash changes the plan without payment, or pays twice | HO-42, HO-43 | `HostingPackageSwitchTest`: lost answer, refusal, other package; `HostingPlanChangeIntegrationTest`: nothing before payment, no credit before the change, same refund ID once |
| H-26 | E | A plan change is used to move large sums to credit without a second person | HO-42 | `HostingPlanChangeIntegrationTest`: waits for approval |

## 6. Build order

| Part | What | Needs a real server |
|---|---|---|
| 1 (built) | Plans, prices and servers in the admin site; simulated server | No |
| 2 (built) | Hosting plan with a domain at checkout; proof for outside domains | No |
| 3 (built) | Create the account; My hosting; open cPanel; mailboxes | No |
| 4 (built) | Usage, certificate status, DNS hints | No |
| 5 | The real WHM calls, tried on a test server | **Yes** |
| 6 (built) | Change plan | For the last test |
| 7 | Renewals, reminders, suspension (Sprint 8), then public sale | For the last test |

## 7. To confirm on a real server

- Whether a session link works once only. The reference gives an expiry and a 15-minute idle limit, but does not say single use, which HST-003 asks for.
- The exact privilege names each call needs; the reference names only some.
- What `createacct` answers for a user name or domain that already exists.
- That `whm.<server>` on port 443 has a certificate our client accepts.
- Whether the usage calls answer for a reseller token, and how they write "unlimited".
- How long `createacct` takes, against our 60-second limit.
- How `listpkgs` writes each limit, and what `changepackage` does when extra domains or mailboxes are above the new package's limits. Extra domains are not checked yet (HO-R7).

## 8. Residual risks

| ID | Risk | Why it is accepted for now |
|---|---|---|
| HO-R1 | cPanel links may be usable more than once until they expire | Sealed, 60 seconds in our store, sent only to the signed-in member; confirmed in part 5 |
| HO-R2 | A customer who takes over their own cPanel can add other domains there | Server setting in HO-25; daily check in Sprint 9 |
| HO-R3 | One data centre per server | Off-server backups; a second server when the first is half full |
| HO-R4 | Two orders from different accounts can both be paid for the same domain | Only one becomes an account (HO-9); the other goes to staff to refund; each account must have proven the domain |
| HO-R5 | A new account cannot be told apart from one made by hand with the same random name, domain and package | Accepted: the name is random and checked as free first |
| HO-R6 | A domain behind a service such as Cloudflare always shows as pointing somewhere else | The page says it can be ignored; judging the other certificate would mean connecting to an address we do not choose (HO-37) |
| HO-R7 | An account with more extra domains than the smaller plan allows is not refused | Our usage reading has no count of them yet; to settle in part 5, before public sale |
| HO-R8 | Usage can grow between the check and the change | Minutes for a smaller plan; the server's own limits still apply and nothing is deleted |

## 9. Review log

| Date | Change |
|---|---|
| 26 Dec 2026 | First version, before any code. Approved by the CEO in chat the same day. |
| 26 Dec 2026 | Part 1 built: HO-26, H-15. |
| 26 Dec 2026 | Part 2 built: HO-7 changed for transfers in; HO-27 to HO-30, H-16 to H-18, HO-R4. |
| 26 Dec 2026 | Part 3 built: HO-31 to HO-35, H-19, H-20, HO-R4 changed, HO-R5. |
| 26 Dec 2026 | Part 4 built: HO-36 to HO-39, H-21, H-22, HO-R6. HO-20 narrowed by HO-37. |
| 26 Dec 2026 | Part 6 built: HO-40 to HO-43, H-23 to H-26, HO-R7, HO-R8. |
