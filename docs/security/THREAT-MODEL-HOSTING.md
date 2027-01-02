# Threat Model — Shared hosting (cPanel & WHM)

| | |
|---|---|
| Epics | INT-03 Hosting/cPanel, FE-03, BE-01 cart |
| Method | STRIDE per element of the data-flow diagram |
| Requirements | CRT-004, HST-001, HST-002, HST-003, HST-006, HST-007, HST-008, SSL-001, SSL-002 (Sprint 6); HST-004, HST-005 (Sprint 8) and HST-009 (Sprint 9) are designed here where they shape the data |
| Standard | OWASP ASVS 5.0 — Level 2; **Level 3** for the WHM token |
| Status | Written **before** its code and approved by the CEO in chat, 26 Dec 2026. Parts 1 to 4 and 6 are built. §4.6 (part 7) was approved by the CEO in chat on 26 Dec 2026; its first two steps (invoice, reminders, paying; suspending, back on, ending, not renewing) are built. |

Facts about WHM come from cPanel's own reference (api.docs.cpanel.net, API version 11.140, read
26 Dec 2026). What the reference does not say is listed in §7 and must be tried on a real server.

## 1. Scope

In scope: hosting plans in the catalogue, a hosting plan with its domain at checkout, creating the cPanel
account, opening cPanel from the portal, usage, certificate status, changing plan, and the pool of WHM servers.

Renewals, reminders and suspension (Sprint 8: LIF-001, 002, 004, 005, 007, INV-006, HST-004) are designed in §4.6.

Out of scope: support tickets, website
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
                  provider worker ──────▶ WHM server(s): https, port 2087, <server>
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
| HO-3 | **Placement (HST-002).** A new account goes to the `open` server with the lowest disk use that is under both limits and whose reading is less than 30 minutes old. The server is chosen and written on the service row **before** the first call, so a retry never lands on another server. No server fits: the job needs staff, and staff are alerted. **Disk use** (changed 2 Jan 2027): WHM answers `getdiskusage` for root only, so the reading adds up the reseller's accounts' own use (`listaccts`, `diskused`) and compares it with the disk space staff set aside for accounts on each server, in GB. A server without that figure is not called and cannot be opened. The whole disk (system files, local backups) is watched by cPanel's own disk warnings to the contact address. |
| HO-4 | **Only our own server names.** The worker talks only to `<server>` on WHM's own port 2087, where the server's name ends in one suffix fixed in the deploy settings. So a stolen staff session cannot add a server that collects the token. `ProviderHttpClient` keeps all its other rules: https, verified certificate for that name, public address, no redirects. 2087 is the only port besides 443 that any endpoint may name, and the WHM endpoint is the only one that names it (changed 2 Jan 2027: on the first real server, `whm.<server>` on 443 carried a certificate for `<server>` only, while 2087 carries the certificate cPanel issues and renews for the server's own name). |
| HO-5 | **The token.** One token per server, entered in API providers, sealed and encrypted like every provider credential. It belongs to a reseller user, never `root`; has only the privileges the built calls need; is limited to our fixed outbound IPv4 (`whitelist_ip`); and has an expiry date that staff are warned about. The privilege to delete accounts (`kill-acct`) is not granted until termination is built, and is then a separate token. |
| HO-6 | **Switches.** New `hosting.writes` (create, change, suspend) follows the operating switches model: off by default, two people to turn on, one to turn off, under a deploy ceiling. Staging uses a **simulated server** that keeps accounts in our database, so everything can be built and shown before a cPanel licence is bought. |

| HO-26 | **As built in part 1.** A plan is saved whole: every billing period offered has first-term and renewal prices in both currencies and a cost, all above zero. A changed amount adds a row from now; nothing is overwritten, and a period no longer sold is marked, not deleted. A form opened before someone else's change is refused. **Active is not public by itself:** see HO-96. Servers need `provider_credentials.manage` (plans need `catalogue.manage`), because a server receives a token. A new server starts with no new accounts; opening it needs a reading under 30 minutes old and the package of every active plan. A server's host name never changes and servers are never deleted. Staff get 10 code tries per 15 minutes on these pages, not 5, because setting up a few plans takes more than 5 saves. The simulated server answers readings only; it keeps accounts from part 3, and `hosting.writes` comes with the first write call there. Production has no reader yet, so no server can be opened there. |

### 4.2 Ordering

| ID | Decision |
|---|---|
| HO-7 | **A plan needs a domain (CRT-004).** The customer picks one: a new registration in the same cart, a domain they already have with us, or a domain held elsewhere. Without one, checkout is refused. The plan, cycle, prices and domain are locked on the order line; the server recalculates every price. A domain being transferred in is not in the cart (it is its own order), so it is chosen once the transfer is complete, or proven like a domain held elsewhere. |
| HO-8 | **A domain held elsewhere must be proven.** Mail between accounts on one server is delivered on that server, so an account for a domain the customer does not own could receive other people's mail. The customer adds a TXT record with a random value to the domain, and we read it from several resolvers before the order can be placed. It is checked again just before the account is created. Public suffixes, our own domains and names already hosted here are refused. |
| HO-9 | **One live service per domain**, enforced by a unique key in the database. |
| HO-10 | **Order of work.** With a new domain in the same order, the hosting job waits for the registration to succeed. If the registration fails, the hosting line is not started and is refunded with it (PV-33). If the hosting fails, the domain stays the customer's and only the hosting line is refunded. |
| HO-27 | **Sold only when switched on.** Until 30 Dec 2026 hosting could not be ordered in production at all, in code; now the "Hosting sales" switch decides (HO-93). A plan is offered only while HO-1 holds at that moment; with no open server nothing is offered. |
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
| HO-32 | **As built: the switch.** "Hosting changes" on the Switches page (`hosting_writes`) must be on for an account to be created; production also needs `HOSTING_WRITES=enabled`. Test sites obey the switch too. With it off, a paid line goes to staff. Checking an earlier attempt and opening cPanel still work. Production uses real servers since part 5 (HO-77). |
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
| HO-38 | **As built: pointing the domain** (HO-21). When the domain uses our name servers, "Point domain here" shows a plan and applies it through the same steps as the email set-up (PV-368, PV-372): fingerprint of the plan, all or nothing, a tick before anything is removed, the DNS change limit and the audit entry. It replaces A and AAAA records of the domain, and A, AAAA and CNAME records of `www`; every other record stays. Email moves only when the domain has no mail servers, or when the customer ticks it. It needs `domains.manage`. The address comes from the server's reading, never from the browser, and must be one public IPv4 address. Other domains get the two A records to copy. The sender rule (SPF) and signing key: HO-79. |
| HO-39 | **As built: test sites.** The simulated server gives made-up usage and an address reserved for documentation. Domain checks there read the records saved in our own DNS pages, so nothing on the internet is asked. The real probe is built and tested, and comes into use with the real server in part 5; until then production reads nothing. |
| HO-40 | **As built in part 6: the price of a change.** Only to a plan on sale for the same billing period, on a package the service's own server has. The service keeps what its current term was sold for (plan, start, price before tax, currency), set when the account is made. A change costs the new plan's first-term price less that amount, times the whole days left over the days of the term, today included, rounded towards zero, in integers. More than zero: an invoice with the VAT in force. Zero or less: account credit. The new price becomes the term's price, so going up and back again never gains anything. The end of the term does not move. Refused with under 7 days left, because an unpaid invoice could outlive the term. |
| HO-41 | **As built: ask, check, confirm.** The customer picks a plan; the worker reads the usage afresh and compares disk, traffic, mailboxes and databases with the package's limits on that server; the customer then sees the amount and has 30 minutes to confirm it with the terms. The browser sends the amounts it showed, and a different amount is refused. It needs `hosting.manage` and `orders.place`. The database allows one live change per service; an unconfirmed one, or one whose order was cancelled or ran out, makes room for the next. At most 20 checks an hour per account, and the ordinary order limit. |
| HO-42 | **As built: credit for a smaller plan.** What it gives back is fixed at confirmation, one amount per paid invoice, newest first, each with that invoice's own VAT and never above what its hosting line or invoice has left. It is booked only after the server has the smaller package, as a refund to account credit with a credit note, under the refund rules (Payments RC-6): above the four-eyes limit it waits for a member of staff. It never goes back to a card or bank. The refund's ID is made from the change and the invoice, so a repeat books nothing twice. |
| HO-43 | **As built: applying it.** The same order as creating (HO-14): look at the account, change the package only when it still has the old one, look again, and believe only that second look. Another domain or package goes to staff and nothing is sent. "Hosting changes" stops it; it waits and goes on when the switch is on. A larger plan is an order line of the kind `hosting_change` and a job, so a failed one is refunded like any other (PV-33). A smaller one has no order and is tried again, at most hourly, until the server answers. The new limits show at the next reading, which is asked for at once. "Hosting accounts" shows staff each change under way, why it waits, and a credit that could not be booked. |

**The real server, as built in part 5 (first step).** Written from cPanel's WHM API 1 reference (11.140) and tested against made-up answers in its form. Nothing here has met a real server; §7 lists what must be seen on one.

| ID | Decision |
|---|---|
| HO-75 | **One client, a fixed list of calls.** `WhmClient` is the only way to a server. It allows 12 named WHM functions; deleting an account, reading a private key, setting a password and making a token are not among them. The server's name is checked against the suffix again just before its token is opened. A call that changes something may take 60 seconds, a reading 20. "No such account" is only believed from a clear, empty answer of `listaccts` for exactly that user name; `accountsummary` answers an error, which could also mean a missing right (changes HO-14). |
| HO-76 | **Answers are read strictly.** The answer must name the call that was made and say 0 or 1. Every value must have the documented form: a size, a count, "unlimited", a public IPv4 address. Anything else is "bad answer", never a guess. The server's own words (`reason`, `output.raw`) are not read, stored or shown. A package with a name we never sell is skipped, so it cannot stop the readings. The disk figure is the fuller of `/` and `/home`. |
| HO-77 | **Real servers in production only.** Every other site keeps the simulated server (HO-6), shows no place to enter a WHM token and refuses one, so a real token cannot end up on a test site. In production the suffix is `paxofi.cloud`, set in the compose file. Creating, changing and suspending need the deploy setting `HOSTING_WRITES` (the agent's `switch hosting-writes on`, given to the provider worker only) and "Hosting changes" on the Switches page. Without a server nothing is called. |
| HO-78 | **The token as built** (HO-5). Each server has its own entry under API providers, Server providers: reseller user (never `root`), token and expiry date, at most a year ahead. It is stored under a name that holds the server's ID, so one server's token cannot be used for another. The Hosting servers page shows only the expiry date, or that there is no token. Staff who may enter keys are emailed 30, 14 and 7 days before it runs out, then daily from 3 days before until it is replaced. |

**Email records and extra websites, as built in part 5 (second step).** Also from the reference only, not yet seen on a real server.

| ID | Decision |
|---|---|
| HO-79 | **SPF and DKIM come from the server** (HO-38). With each usage reading the worker asks cPanel's `EmailAuth` for the address the server sends the domain's email from and the domain's public signing key. Both are strict: one public IPv4 address, and one key in DKIM form. A failure never spoils the usage, and what was read before stays. A new account is asked again every 30 minutes for a week until its key exists. **"Point domain here" adds them only together with the email:** a sender rule, or our address added to the rule that is there (PV-370: the other senders stay), and the key at `default._domainkey`. A different key already there goes only with the customer's tick. When a domain has two sender rules, or too many senders in one, the website can still be moved and the email part says what to fix. Domains with DNS elsewhere get the MX, SPF and DKIM records to copy. The client allows four named readings of the account's own cPanel and nothing else there: the same `EmailAuth` module can also hand out private keys. |
| HO-80 | **Extra websites are counted** (closes HO-R7). The number of addon domains is read with the usage and compared with the package's `MAXADDON` before a smaller plan is offered. The page shows "Websites": those plus the account's own domain. cPanel documents that this call can answer blanks without an error, so the answer counts only when it names the account's own domain; "not counted" is never read as "none" and refuses the smaller plan. Subdomains and aliases are not counted as websites. |
| HO-81 | **Test sites** (HO-6, HO-39). The simulated server gives a made-up key that belongs to no private key. It has the four approved packages (`cloud_start`, `cloud_grow`, `cloud_business`, `cloud_max`) with their disk space and websites. A domain starting `simulate-websites` has two extra websites. |

### 4.5 The server itself

| ID | Decision |
|---|---|
| HO-24 | **Separate project and network.** WHM servers run customers' code. They have their own provider project, no route to PaxofiCloud's servers, and none of our keys. |
| HO-25 | **A written server checklist** before a server becomes `open`: automatic updates; two-step sign-in for WHM; WHM reachable only from our address and staff; account isolation (each customer in a separate environment); no shell by default; hourly mail limits per account; customers cannot add common or other people's domains; malware scan; daily backups off the server with a proven restore. It becomes a PDF setup guide. |

### 4.6 Renewals, reminders and suspension (part 7, approved and built)

The dates, for a service paid until day 0:

| Day | What happens |
|---|---|
| -14 | The renewal invoice is made and emailed |
| -7, -1, 0, +2 | One reminder each, while it is unpaid |
| +3 | The account is suspended on the server; nothing is deleted. The customer is told |
| +23 | Last warning: the hosting ends in a week |
| +30 | The service ends and the invoice closes. The account stays suspended on the server (HO-55) |

| ID | Decision |
|---|---|
| HO-44 | **The renewal invoice (INV-006).** A run in the provider worker, from 01:00 WAT each day, makes one order and invoice per service and term, 14 days before the paid period ends. The database allows one per service and term end, so a second run, a second worker or a restart makes nothing twice (LIF-001). Its line has the kind `hosting_renew`. It is payable until day +30, not 3 days like a new order. It is placed in the name of the member who bought the hosting, or the owner when that member has left; it charges nobody. Terms are accepted when it is paid. |
| HO-45 | **The price** is the renewal price of the service's plan in force when the invoice is made, with the VAT in force. A later price change does not touch an invoice already made. The email and the page show the new price next to the last one when they differ. A plan that is no longer sold still renews. When no renewal price can be found, nothing is invoiced, staff are alerted, and that service is not suspended for it. |
| HO-46 | **Paying.** Payment is what it is today, by hosted checkout. A member may also turn on "Renew from account credit" for a service. It is off by default, needs `payments.make`, and follows the rules of domain auto-renew (PV-235 to PV-242): the whole total or nothing, tried once a day from day -7. Saved cards (PAY-010, LIF-003) stay out. |
| HO-47 | **What paying gives.** The next term starts where the last one ended, also when paid early or up to day +3, so nobody gains or loses days. A service paid while suspended also gets back the days it was suspended, because it could not be used. The term, its price and its start are written once, by the paid job. |
| HO-48 | **Changing plan near a renewal** (completes HO-40 and HO-41). Confirming a change first cancels an unpaid renewal invoice, and the run makes a new one at the new plan's price. It is refused while that invoice has a payment under way, and after it is paid until the next term starts. **In a renewed term the comparison uses renewal prices on both sides.** With first-term prices, a customer could get credit back for moving to a larger plan. |
| HO-49 | **Reminders (LIF-002).** One row per service, term and stage, written with the email in one transaction, so each is sent once. After an outage only the latest stage that is due is sent, not all of them. They go to the account owner through the existing email service, and carry the domain, plan, amount and date, and a link to Billing, never a payment link. |
| HO-50 | **Suspending for non-payment (HST-004, LIF-004).** From day +3 (the CEO's decision of 26 Dec 2026; it was +7), and only when all of this still holds, read in one transaction: the invoice is unpaid, no payment on it is under way, and an overdue reminder was queued at least 2 days earlier. The worker looks at the account, suspends it with the reason `Overdue invoice PXC-…`, looks again, and believes only the second look (as HO-14). "Hosting changes" being off makes it wait. It never happens at night: only from 09:00 to 17:00 WAT. |
| HO-51 | **A brake.** When one day's run would suspend more than 10 services **and** more than 10% of the active ones, it suspends none and alerts staff. A wrong clock, a payment fault or a bad release must not switch off every customer. A member of staff who may do so releases that day's list with a fresh code. |
| HO-52 | **Back on by itself (LIF-005).** A paid renewal job lifts the suspension, looks again, and marks the service active; the target is 5 minutes. A lost answer is asked again, never guessed. The customer is told. |
| HO-53 | **Why it is suspended is kept apart.** `hosting_suspensions` holds one open row per service and reason: `billing`, `abuse` or `staff`. The account is unsuspended only when no row is open. So paying an invoice never brings back a site that was stopped for phishing. |
| HO-54 | **Staff.** On Hosting accounts, staff with a new permission `hosting.suspend` stop an account at once for abuse or another reason, and lift it again (HST-009). Both need a fresh code and a reason, are audited, and go before all other work of that server (within 1 minute). The customer gets an email with the reason in fixed words and how to appeal. Staff with billing rights can give a late customer more time once per term, up to 14 days; this moves the suspension and end dates, not the invoice. |
| HO-55 | **Ending is not deleting.** On day +30 the service becomes `terminated`: the invoice closes, it can no longer be paid or opened, and the customer is told. The account and its files stay on the server, suspended. Nothing in part 7 can delete an account, and our token has no right to (HO-5). Deletion after the 14 days of HST-005 is part 8, with its own design; the first one could be due about 6 weeks after the first sale (a monthly plan the customer chose not to renew). The domain stays taken until then; staff can bring the service back by hand during that time. |
| HO-56 | **Not renewing (LIF-007).** The customer can turn renewal off and on again until the period ends. Off: an unpaid renewal invoice is cancelled, no reminder is sent except one a week before the end, the account is suspended when the paid period ends, and the service ends that day. It needs `hosting.manage` and `orders.place`. Ending at once, and the money back within 7 days of a first purchase, are asked for through support in this part. |
| HO-57 | **Refunds.** A full refund of a renewal whose term has not started takes that term back. After it has started, a refund changes no dates and staff see a note to decide. |
| HO-58 | **Before public sale**, all of these: part 5 on a real server; this part tried there; the Terms and the Refund Policy with a hosting section (days, suspension, end, refund), approved by counsel with a new version; and real plans and prices from the CEO. Until then "Hosting sales" is Off or Test customers only in production (HO-93). |

**As built, first step (HO-44, HO-45, HO-47 to HO-49, HO-57)**

| No. | Decision |
|---|---|
| HO-59 | **An invoice survives a crash.** The run first keeps a row for the service and term (`hosting_renewals`), then places the order under a key made from that row, then links the two. A run that stopped in between finds the same row and the same order. The run and a plan change hold the same lock per service, and the run reads the service again once it has it. |
| HO-60 | **Monthly dates.** A term from 31 January ends on 28 February and the next one on 31 March: the day of the first term is used again when the month has it. |
| HO-61 | **Cancelling.** A customer cannot cancel a renewal order; not renewing is its own choice (HO-56, a later step). When staff cancel one, the next run makes a new invoice. A renewal taken back after a refund is not invoiced again for that term. |
| HO-62 | **After paying early**, the plan can be changed again once the paid term has started. Until then it is refused with that reason. |
| HO-63 | **No invoice possible** (no renewal price, no billing details, no active owner): staff get one alert a day for the order, and nothing is charged or stopped. A plan that is no longer sold still renews at its renewal price. |

**As built, second step (HO-50 to HO-53, HO-55, HO-56)**

| No. | Decision |
|---|---|
| HO-64 | **Reasons first, server second.** A reason is opened or closed in our records, and the service is marked until its server was seen to match. The worker takes marked services on every loop, those to bring back first. It looks, acts, looks again, and only then records the state. A crash, a lost answer or a payment booked while the server was being told leaves the mark, so the next loop looks again. A server that does not answer is asked after 1, 2, 4, 8 and then every 15 minutes; staff get an alert (at most one a day for each order) after 5 tries, or at once when the server refuses or does not have the account we expect. |
| HO-65 | **Checked twice.** What HO-50 asks is checked when the reason is opened and again just before the server is told. When it no longer holds, for example because a payment has started, the reason is withdrawn. A reminder that had nobody to go to does not count as a reminder. |
| HO-66 | **Suspended by hand.** The reasons we give the server start with `Overdue invoice` or `Not renewed`. An account suspended there with any other reason is never brought back by us; staff are alerted (H-29). |
| HO-67 | **The brake counts the whole day** in Lagos, so a fault cannot switch customers off a few at a time. The list is fixed when the brake trips, and nobody outside it is suspended that day. Staff with `service.suspend.billing` release it on Hosting accounts, that day or the next. Each service is checked again before it is suspended, and a released list is used for 3 days. |
| HO-68 | **Days given back** (HO-47) run from when the server was seen to have the account suspended until the payment is booked, to the second. They are not given while another reason is open. |
| HO-69 | **Who can be ended.** Only a service that is suspended for billing on its server, with nothing left that could still be paid. One that was never suspended (switched off, held by the brake, nobody to remind) is not ended; Hosting accounts shows it as "Period over, still running", and staff can stop it by hand (HO-54), after which it ends. An ended service still counts on its server and keeps its domain. |
| HO-70 | **Staff stops as built** (HO-54). `hosting.suspend` belongs to Abuse, Provisioning operator and Super admin. The cause is one of eight fixed ones: phishing, harmful software, spam, content not allowed, somebody else got in, too much load, asked to stop, or another reason. The customer reads our fixed sentence for it by email and on My hosting; the note is for staff and the audit trail only. A service has one open stop by staff at a time, and who lifted it and why is kept with it. |
| HO-71 | **At once, and told once.** A stop by staff is the next thing the worker does, before those to bring back, at any hour, and the brake and the night rule do not apply. The email goes out when the server was seen to have it suspended, also when it was already suspended for billing, because the reason is another one. While it is open we take no money from credit for the service (HO-74). The renewal invoice and its reminders still go out, because a service that is not paid still ends. A lift brings the site back only when no other reason is open (HO-53). |
| HO-72 | **Extra days as built** (HO-54). Staff with `service.suspend.billing` give 1 to 14 days once per paid period, with a code and a note, while a renewal invoice is still open. The invoice row is never changed, and the runtime database account still cannot change it: every place that asks until when it can be paid adds the days when it reads. The days move the suspension, the last two warnings and the end. A service already suspended comes back when its new date is still ahead. Time it was suspended before that is given back when the invoice is paid (HO-68), unless a stop by staff overlapped it. |
| HO-73 | **Choosing renewal from credit** (HO-46). A member with `payments.make` turns it on for one service and accepts the current Terms version; each change is a new row, never an edit, and is in the audit trail. It cannot be on while renewal is off. The invoice email then says when we will take it from credit. |
| HO-74 | **Paying from credit.** From day -7 until the invoice closes, once per service and calendar day (UTC). It is tried only when the invoice is unpaid, no payment is under way and staff have not stopped the service. The member who chose it must still be active, a member, and allowed to pay; otherwise nothing is taken. The whole total or nothing, through the same path as other credit payments. The customer is told when it worked, and once per period for each reason it did not. |

The renewal, suspension and credit runs stay off in production until the real server connection
exists (part 5).

Built in three steps: **7a** renewal invoice, reminders, price rules, paying and the new term; **7b** suspension,
the brake, back on, ending and not renewing; **7c** staff suspension, more time, and renewing from credit.

### 4.7 Deleting ended accounts (part 8, approved by the CEO on 26 Dec 2026)

What a customer sees, counted from the day the service ended (day +30 after an unpaid due date,
or the last paid day when renewal was turned off):

| Day after the end | What happens |
|---|---|
| 0 | The service is over. The email gives the exact date until which the files are kept |
| +11 | Last email: the files are deleted in 3 days, and how to keep the hosting |
| +14 | The account is on the staff list "Ready to delete" |
| +14 or later | Staff approve; the account is deleted from the server and the domain is free again |
| 7 days after deleting | The last backup copy has run out; nothing can be brought back |

| ID | Decision |
|---|---|
| HO-82 | **When.** An account may be deleted 14 days after its service ended, never sooner (HST-005; the draft Terms promise "at least 14 more days"). The files stay in place on the server for those days, instead of removing the account on day +30 and keeping only a backup as the SRS wrote: bringing it back is then one step, and works even if a backup does not. |
| HO-83 | **A person approves.** Nothing is deleted by a timer. "Ready to delete" on Hosting accounts lists each account with its domain, server, end date, last email and last off-server backup. Staff with a new permission `hosting.delete` (Provisioning operator and Super admin) tick accounts and confirm with a fresh code; at most 20 a day for the whole company. The person who ended or stopped a service by hand may not also approve its deletion. |
| HO-84 | **Keep.** Staff with `hosting.suspend` can put an account on hold with a note, for a dispute, a police or court request, or a customer who is being helped. An account on hold cannot be approved, and an approval given before is void. A hold has no end date; the list shows how old it is. |
| HO-85 | **Coming back within the 14 days.** The owner, or a member with `payments.make`, chooses "Get this hosting back" on My hosting. This makes one renewal invoice at the current renewal price, to be paid within 3 days. While it is open the account cannot be deleted. When it is paid the site comes back, and the new period starts that day: the days it was off are not charged. When it is not paid the old deletion date applies again, and there is no second try. Not possible while staff have stopped the service. |
| HO-86 | **Looked at again just before.** Read in one transaction: the service is over, 14 days have passed, no hold, no open invoice or payment under way, no staff stop opened later, and the last email was sent at least 3 days ago. Then the server is asked: the account exists under our user name, has the domain we expect, and is suspended with **our** reason. Anything else goes to staff and nothing is sent. |
| HO-87 | **No backup, no deletion.** The server must name a backup of this account at a destination that is not the server itself, made after the account was suspended. The backup time on the server goes from 2 to 7 days in the setup guide, so a mistake can be undone for a week. We never copy, open or move customers' files ourselves. |
| HO-88 | **Its own token.** Deleting uses a second token per server with only the rights for it (`kill-acct`, and reading accounts and backups), entered next to the first one and opened only by the deletion worker. The everyday token still cannot delete (HO-5). A second, separate client holds the one call `removeacct`; `WhmClient` stays without it. |
| HO-89 | **One call, then look.** The approval is stored before the call. After `removeacct` the server is asked for the account again: only a clear "no such account" (HO-75) means deleted. A lost answer is looked at, not repeated. An account that is still there goes to staff. One at a time, from 09:00 to 17:00 WAT on weekdays, and it all stops for the day at the first surprise. |
| HO-90 | **Two switches.** The deploy setting `HOSTING_DELETIONS` and a new switch "Hosting deletions", both off at the start. Turning the switch on needs two people like the others; off is at once. |
| HO-91 | **Afterwards.** The service is marked deleted with who approved it and when, the domain can be ordered again, and the readings of usage and email records are removed. Orders, invoices and the audit trail stay, as the law asks. The user name is never used again. The customer gets one email saying it is done. Records in a domain's DNS are not touched; when they still point here the email says to change them. |
| HO-92 | **Test sites** delete only on the simulated server. A domain starting `simulate-keeps` is still there after the call, and `simulate-nobackup` has no backup. |

**Who can buy hosting (30 Dec 2026).** Replaces the fixed rule of HO-27.

| ID | Decision |
|---|---|
| HO-93 | **"Hosting sales" on the Switches page** (`hosting_sales`, THREAT-MODEL-OPERATING-SWITCHES.md OS-25): Off, Test customers only, or On, starting Off on every site. The plans page, the proof of a domain, the cart, the review and the placing of the order each ask for this account at that moment, so a cart or a review from before does not pass. It covers new orders only: hosting customers already have still opens, renews, comes back and changes plan. An order placed while it was allowed can still be paid until its invoice runs out, and a paid order is still set up. |
| HO-94 | **Test customers.** At most 20 accounts, kept in `hosting_test_customers`. Staff with `operations.switches.manage` add one by the confirmed email of its owner, with a fresh code, and the account must be the only one that person owns. One person is enough, because the list does nothing until two people chose Test customers only. Each change is in the audit trail with the account, never the email. Only staff who may change the list see it. Test customers pay the normal price, and an order is a real order. |
| HO-95 | **Approved plans, filled in.** The Hosting plans page lists the four plans the CEO approved on 28 Dec 2026 (Cloud Start, Grow, Business and Max) until a plan with that name or package exists. "Add" opens the ordinary new-plan form already filled in with the name, description, package and the monthly and yearly prices before VAT, renewal equal to the first term. Nothing is saved until staff type our cost and a fresh code and press Save plan, so HO-1 and HO-26 apply unchanged and each plan starts as a draft. Our cost is never in the code, because this repository is public. Staff who may only look see no list. |
| HO-96 | **The website shows what can be bought.** `GET /api/v1/catalogue`, which the homepage reads, lists a hosting plan only while "Hosting sales" is On (not "Test customers only") and the plan can be ordered at that moment (HO-1: active, priced, with a cost, its package on every open server). A switch that cannot be read is Off. Until 2 Jan 2027 hosting was left out in code, whatever the switch said. The answer may be cached for five minutes; every order still asks the switch itself (HO-93). |
| HO-97 | **Staff choose the order of the plans.** "Change order" on the Hosting plans page (`catalogue.manage`, fresh code, audited with the number of plans and which is first) moves plans up and down. The website, the portal and the change-plan list all show that order. The request carries every plan that is not retired, before and after; if the order or the plans changed meanwhile, nothing is saved. A new plan goes last. An edit form opened before stays valid, because the order is not on it. The plans started cheapest first (migration 0106), which never overwrites an order staff chose. |
| HO-98 | **Labels.** Staff can put one label on a plan, in the plan form: Popular, Recommended, Best value or New. It is a fixed list, checked by the server and the database, so no typed text reaches the public page and no label promises a discount. The form says to use only one that is true: a false "Popular" misleads customers. |

**Connecting a new domain by itself (2 Jan 2027).** Approved by the CEO. It presses the button of HO-38 for the customer, once.

| ID | Decision |
|---|---|
| HO-99 | **Only what was bought together.** When hosting is active and its server has given its address, the provider worker connects the domain by itself. Only a domain registered by the same order, for the same account, with the same name as the hosting (`domain_source` is `cart`) is touched, and only while it uses our name servers. A domain the account already had, a transfer, and a domain held elsewhere keep the button or the records to copy. The address, sender and signing key come from the server's own reading, as in HO-38 and HO-79. |
| HO-100 | **Only adds.** It adds the website (`@` and `www`), email (MX), the sender rule (SPF) and the signing key (DKIM). If the zone already has an address, mail server, sender rule or signing key at those names, or a record for every other name (`*`), everything is left as it is and the button stays. The plan is made again under the domain's lock and refused when it would remove or change a record, or when the zone has changed since. A sender rule or signing key the server makes later is added once, and only while everything else is still as we left it. |
| HO-101 | **Once, and told once.** `hosting_domain_links` (migration 0109) holds one row per service, so nothing the customer deletes is ever put back. Hosting made before the migration is marked `before` and never touched. It waits while the "DNS writes" switch or the deploy setting is off, and gives up a week after the hosting was ready. The change is in the zone's history and the audit trail with the actor `system`. When our next reading sees that visitors are sent to the server, the owner gets one email, `hosting-connected` (THREAT-MODEL-TRANSACTIONAL-EMAIL.md E-19); it is claimed before it is queued, so a fault can lose it but never send two. |

**As built, part 8a (HO-82, HO-84, HO-85).** Nothing in this part deletes an account.

- Migration 0090: `hosting_closures` (one open row per ended service: `kept_until`, `noticed_at`, the one renewal that brings it back) and
  `hosting_closure_holds`. `HostingSuspensionStore::end()` opens the closure in the same transaction as the end. Services that ended before
  the migration get one with 14 days from their end.
- **Last warning.** The worker sends it when 3 days or less are left. A late warning moves `kept_until` to 3 days after it. It is not sent
  while there is a hold or an open invoice to come back. When there is nobody to write to, `noticed_at` stays empty, so the account can never
  become due for deletion by itself (HO-R14).
- **Keep.** `POST /admin-api/v1/hosting-services/keep` and `/stop-keeping`: `hosting.suspend`, a fresh code and a note, in the audit trail.
  The customer does not see the hold or its note.
- **Coming back.** `GET` and `POST /api/v1/hosting/comeback`: `payments.make`, 20 an hour per account, one at a time per service. The page
  sends back the total it showed, and another price is refused. The invoice is an ordinary renewal whose period starts when it was asked for;
  when it is paid the period is set to start at that moment. The service is `suspended` until the server was seen to have it back (HO-52).
- A hold keeps the return open after the 14 days. A return that was asked for in time can still be paid after them, until its invoice runs out.
- A stop by staff can be lifted after the service ended; before that the service cannot come back.

**As built, part 8b (HO-83, HO-86 to HO-92).** Tried only against the simulated server and made-up WHM answers; §7 lists what must be seen on a
real one.

- **Approving.** Migration 0091: `hosting_deletions`, one open row per closure, in the states `approved`, `sent`, `deleted`, `staff` and `void`.
  `GET /admin-api/v1/hosting-deletions` and `POST /admin-api/v1/hosting-deletions/approve`: `hosting.delete`, a fresh code, all of the chosen
  accounts or none, 20 a day from midnight in Lagos (one approval at a time, under a lock; a void approval still counts). Whoever opened any
  stop of the account is refused. Nothing is ticked in advance. The web tier only stores the row.
- **Conditions.** The same SQL decides what is ready, what may be approved, and twice before the call what is still due. A hold, a return or an
  open renewal payment makes the approval `void`, without an alert.
- **Deleting.** `HostingDeletionRun` in the provider worker: one account a minute at most, weekdays 09:00 to 17:00 in Lagos. It reads the account
  and the backups with the second token, checks the switches and conditions again, stores `sent`, makes the one call, and looks. From `sent` on it
  only looks, at any hour and also with the switch off. After a lost answer the server gets an hour before an account it still has goes to staff.
  While one is `sent`, no other is deleted, and a hold or a return is refused because it could not be kept.
- **The first surprise** is stored as `staff` with a code, sends one alert to those with `hosting.delete`, and stops deleting until the next day.
  The account is back on the list with the reason and needs a new approval.
- **Backup.** `backup_set_list_combined`: only destinations whose type is not local count, and an unknown destination does not. The backup must be
  from at least two days after the server was seen to have the account suspended, because the server names only a day, in its own time zone. The
  worker also reads backups every 6 hours for the staff page; that reading never decides.
- **The second token** is the connection `whmdel-<server id>`. `WhmRemovalClient` holds three calls: `listaccts`, `backup_set_list_combined` and
  `removeacct` (`keepdns=0`: the server's own copy of the zone goes, or the domain could not be added there again; our name servers are not
  touched). `WhmClient` cannot make the last two. Expiry reminders name which token it is.
- **Afterwards.** `hosting_services.removed_at` frees the domain and the place on the server; the state stays `terminated`, the user name stays
  taken, the readings are deleted, and one email is written in the same transaction. Audit: `hosting.deletion_approved` with who,
  `hosting.deletion_stopped` and `hosting.deleted` with who approved it.

### 4.8 Decided by the CEO for part 8

On 26 Dec 2026 the CEO approved the design with every proposal below: a person approves the list; back at the normal renewal price without a
fee; backups for 7 days.

1. **Who starts a deletion:** a member of staff approves a list (proposed), or it happens by itself on day +14.
2. **"Get this hosting back"** within the 14 days: at the normal renewal price without a late fee (proposed), with a fee, or not at all.
3. **How long backups are kept:** 7 days (proposed; may need a larger Storage Box later) or 2 days as now.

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
| H-17 | T | A plan is ordered where hosting is not sold, or after it is retired | HO-27, HO-28, HO-93 | `HostingOrderTest`: closed gate, retired plan, changed price, lost domain and no open server refused |
| H-18 | D | One account floods the worker with DNS checks | HO-29 | Limit per account; three readings a loop |
| H-19 | T | A lost or false answer makes a second account, or marks one active that does not exist | HO-14, HO-31 | `HostingCreateHandlerTest`: lost answer, unanswered check, different account; `HostingServiceIntegrationTest`: one account after a lost answer |
| H-20 | E | A member keeps a request and opens cPanel after losing the role or after a suspension | HO-33 | `CustomerHostingTest`: suspended after the press, other member, one minute, second read |
| H-21 | S | A domain's owner points it to an internal or chosen address, so the worker connects there | HO-37 | `HostingAccountReadingsTest`: no connection unless the domain points to our server; `PublicSiteProbeTest`: addresses that are not public refused |
| H-22 | T | A hostile server names an address that customers then put in their DNS | HO-38 | `HostingAccountReadingsTest`: only one public IPv4 address accepted; the records are shown before they are written |
| H-23 | T | A customer sends their own amount, confirms an old one, or gains by moving up and down | HO-40, HO-41 | `PlanChangeRulesTest`; `HostingPlanChangeIntegrationTest`: altered amount, 30 minutes, late term and unpaid order refused; up and back gives the same amount |
| H-24 | D | A smaller plan is applied to an account that does not fit, so mail and uploads stop | HO-41 | `PlanChangeRulesTest`: each limit; `HostingPlanChangeIntegrationTest`: refused with the reason |
| H-25 | T, R | A lost answer or a crash changes the plan without payment, or pays twice | HO-42, HO-43 | `HostingPackageSwitchTest`: lost answer, refusal, other package; `HostingPlanChangeIntegrationTest`: nothing before payment, no credit before the change, same refund ID once |
| H-26 | E | A plan change is used to move large sums to credit without a second person | HO-42 | `HostingPlanChangeIntegrationTest`: waits for approval |
| H-27 | D | A fault, a wrong clock or a payment outage suspends customers who paid, or all of them | HO-50, HO-51 | `HostingSuspensionIntegrationTest`: paid a moment before, payment under way or started later, no reminder or a fresh one, at night, paid while the server is told, 11 of 21 services due and the release |
| H-28 | T, R | Two runs or two workers make two invoices, two reminders or two terms | HO-44, HO-47, HO-49 | `HostingRenewalIntegrationTest`: the run and the job twice, a run stopped after the order was placed |
| H-29 | E | Paying an invoice brings back a site stopped for abuse | HO-53 | `HostingSuspensionIntegrationTest`: both reasons open, paid, abuse lifted later; `HostingSuspenderTest`: suspended by hand |
| H-30 | T | A customer gains days or money by paying late, paying early or changing plan around a renewal | HO-47, HO-48 | `HostingRenewalIntegrationTest`: paid on days -7, 0 and +24, a plan change before payment and in a renewed term; `RenewalReminderTest`: a year from the 31st |
| H-31 | E | One member of staff stops a customer's site, or keeps a friend's running for free | HO-54 | `HostingSuspensionIntegrationTest`: other roles, a wrong code, an unknown cause, an empty note, a second stop, more than 14 days or twice are refused; the invoice is unchanged; who did it and why is kept |
| H-32 | S | A false reminder email makes a customer pay someone else | HO-49 | `EmailTemplatesTest::testHostingRenewal`: one link, our own Billing page, and refused parameters |
| H-33 | D | An account is deleted by mistake, with the customer's only copy | HO-55 | `HostingSuspenderTest`: no call to a server deletes anything; `HostingSuspensionIntegrationTest`: an ended account is still on the server and its domain taken. The token right is checked in part 5 |
| H-34 | E, R | Credit is spent on a renewal nobody agreed to, twice, or for a stopped site | HO-73, HO-74 | `HostingSuspensionIntegrationTest`: no terms, another account, a member who left, one kobo short, twice in a day, stopped by staff |
| H-35 | T, S | A server, or someone in between, answers something false and an account is created twice, or a wrong one is changed | HO-75, HO-76 | `WhmHostingTest`: a refusal is never "no such account"; another user's row, another call's answer, a sign-in page, a redirect and malformed values are refused |
| H-36 | I, E | A real token is entered on a test site, for a server that does not exist, or outlives its date unnoticed | HO-77, HO-78 | `ProviderConnectionsTest`, `CredentialIntakeWorkerTest`, `HostingTokenRemindersTest` |
| H-37 | T, I | A false server answer lets strangers send email as the customer's domain, or a private signing key leaves the server | HO-79 | `WhmHostingTest`: another domain's row, extra senders, a private address and a value that is not a key are refused; only four readings are sent, private keys not among them; `DomainDnsTest`: the rule is extended, never widened, and an old key goes only with a tick |
| H-38 | D | The wrong account is deleted, or one the customer is entitled to | HO-82 to HO-87, HO-89 | `HostingClosureIntegrationTest`: 14 days at least, 3 after the last warning, no warning without a reader; only a member who may pay gets it back, once, at the price shown, and not while staff have stopped it. `HostingDeletionIntegrationTest`: each condition missing in turn sends nothing; another domain, a foreign reason or no backup goes to staff; a hold or a return after the approval keeps it. `WhmRemovalTest`: only an empty list means gone, only a backup elsewhere counts |
| H-39 | E, S | A stolen staff session, a stolen token or a compromised web tier deletes customers' sites | HO-83, HO-88, HO-90 | `HostingDeletionIntegrationTest`: fresh code, role, own stop, daily limit, both switches and the deploy setting. `WhmRemovalTest`: the everyday client cannot delete, and the other can do nothing else |
| H-40 | R, I | Nobody can say who deleted what, or files that had to be kept or removed are not | HO-84, HO-91 | `HostingClosureIntegrationTest`: a hold needs the role, a code and a note, stops the last warning, and is lifted, never removed; the customer does not see it. `HostingDeletionIntegrationTest`: orders and invoices stay, readings are gone |
| H-41 | E | Someone who is not a test customer buys hosting before it is on sale, or keeps a cart or a review from an earlier setting | HO-93, HO-94 | `HostingOrderTest`: a setting that is missing, unknown or unreadable is Off, and an account taken off the list between the review and the order is refused; `TenantIsolationRouteTest`: each setting through the real routes |
| H-42 | I | Hosting plans are shown to everyone while hosting is off or only for test customers, or the website offers a plan nobody can order | HO-96 | `PublicCatalogueTest`: test, off, missing and unreadable settings, a draft plan and no open server list nothing |
| H-43 | T | Someone without the role, or from an old page, changes the order or a label; a label carries markup or a false promise | HO-97, HO-98 | `HostingAdminTest`: role, fresh code, duplicated, missing and foreign plans, a stale order and labels outside the list change nothing. `HostingAdminIntegrationTest`: the same on MySQL |
| H-44 | T, E | The worker points a domain the customer did not buy with this hosting, writes over their website or email, undoes a later change, or sends the domain to an address someone typed | HO-99, HO-100, HO-101 | `HostingDomainLinkerTest`: every kind of record the customer may have, every later change, other name servers, switch and setting off, a stop halfway. `HostingServiceIntegrationTest`: another account, another name, a domain the account already had, and a second run on MySQL |

## 6. Build order

| Part | What | Needs a real server |
|---|---|---|
| 1 (built) | Plans, prices and servers in the admin site; simulated server | No |
| 2 (built) | Hosting plan with a domain at checkout; proof for outside domains | No |
| 3 (built) | Create the account; My hosting; open cPanel; mailboxes | No |
| 4 (built) | Usage, certificate status, DNS hints | No |
| 5 (built, not tried) | The real WHM calls, SPF and DKIM records, and extra websites against a smaller plan, written and tested against made-up answers. Still to do: trying all of it on a real server | **Yes**, for the trial |
| 6 (built) | Change plan | For the last test |
| 7 (built) | Renewals, reminders, suspension (§4.6) | For the last test |
| 8a (built, §4.7) | The 14 days after the end, last warning, keep, coming back (HO-82, HO-84, HO-85) | Approved 26 Dec 2026 |
| 8b (built, §4.7) | Approving and deleting (HO-83, HO-86 to HO-92) | Approved 26 Dec 2026 |
| | Public sale, once HO-58 is met | **Yes** |

## 7. To confirm on a real server

- Whether a session link works once only. The reference gives an expiry and a 15-minute idle limit, but does not say single use, which HST-003 asks for.
- The exact privilege names each call needs; the reference names only some.
- What `createacct` answers for a user name or domain that already exists.
- ~~That `whm.<server>` on port 443 has a certificate our client accepts.~~ It does not (web1, 2 Jan 2027); HO-4 now uses port 2087. Still to see: the first good check through 2087.
- Whether the usage calls answer for a reseller token, and how they write "unlimited".
- How long `createacct` takes, against our 60-second limit.
- How `listpkgs` writes each limit, and what `changepackage` does when extra domains or mailboxes are above the new package's limits. Extra domains are not checked yet (HO-R7).
- What visitors and senders of email see while an account is suspended, and whether incoming mail is kept or refused. The reference does not say, and the customer emails must.
- How `listaccts` shows a suspended account and its reason, and that it finds an account by exact user name for a reseller token.
- ~~Whether a reseller token may read `getdiskusage`.~~ It may not (web1, 2 Jan 2027: every other call answered, this one was refused). HO-3 now adds up the accounts' own use against the space staff set.
- That the server makes a DKIM key for each new account, that the token may read it, and that the server signs once the record is there.
- That the server sends email from the IPv4 address it names, and not over IPv6: the sender rule allows only that address.
- That each package's feature list lets `EmailAuth` and `DomainInfo` answer.
- That a token without the right to delete accounts is refused by `removeacct` (H-33).
- **Deleting (part 8b).** Which rights the second token needs besides `kill-acct` (listing accounts; `backup_set_list_combined` may need a root
  privilege); the destination `type` of the Storage Box; that suspended accounts are backed up; how long `removeacct` takes for a large account;
  that the same domain can be added again afterwards; and restoring one account from the Storage Box after deleting it.

## 8. Residual risks

| ID | Risk | Why it is accepted for now |
|---|---|---|
| HO-R1 | cPanel links may be usable more than once until they expire | Sealed, 60 seconds in our store, sent only to the signed-in member; confirmed in part 5 |
| HO-R2 | A customer who takes over their own cPanel can add other domains there | Server setting in HO-25; daily check in Sprint 9 |
| HO-R3 | One data centre per server | Off-server backups; a second server when the first is half full |
| HO-R4 | Two orders from different accounts can both be paid for the same domain | Only one becomes an account (HO-9); the other goes to staff to refund; each account must have proven the domain |
| HO-R5 | A new account cannot be told apart from one made by hand with the same random name, domain and package | Accepted: the name is random and checked as free first |
| HO-R6 | A domain behind a service such as Cloudflare always shows as pointing somewhere else | The page says it can be ignored; judging the other certificate would mean connecting to an address we do not choose (HO-37) |
| HO-R7 | An account with more extra domains than the smaller plan allows is not refused | **Closed by HO-80** |
| HO-R8 | Usage can grow between the check and the change | Minutes for a smaller plan; the server's own limits still apply and nothing is deleted |
| HO-R9 | Each late customer gets up to 3 days of hosting before being stopped, and one who never pays keeps it | Part of the 3 days' grace the CEO set; the cost per account is small, and the same domain cannot order again while it is suspended |
| HO-R10 | An ended account uses disk until part 8 exists | None can be due for deletion until about 6 weeks after the first sale |
| HO-R11 | A service that could not be suspended for 30 days (HO-69) runs on without an invoice | Closed: shown to staff on Hosting accounts, who stop it by hand; it then ends |
| HO-R12 | A customer whose stop is lifted gets no email when an unpaid invoice still keeps the site off | My hosting shows the unpaid invoice and what to do; they were told when it became unpaid |
| HO-R13 | One member of staff can stop a site or give extra days alone | Needs a fresh code and a note, is in the audit trail with their name, nothing is deleted, and extra days are at most 14 and once per period |
| HO-R14 | An ended account whose owner has no usable email address gets no last warning, so it is never due for deletion | Shown on Hosting accounts as "Last warning not sent yet"; staff reach the customer another way. It costs only disk space |
| HO-R15 | One member of staff can approve deleting up to 20 ended accounts alone | Each is over, 14 days kept, warned, backed up elsewhere, and not stopped by that person; it needs a fresh code and is in the audit trail; the backup can be restored for about a week |
| HO-R16 | A backup the server names may turn out not to be readable | We cannot open customers' files to check. Restoring one account by hand is part of the server checks before the first sale and once every quarter |
| HO-R17 | WHM's port 2087 on web1 is open to every network, not only to staff and our outbound address | The CEO's choice on 2 Jan 2027, to reach WHM from any internet provider. root has two-step sign-in, cPHulk locks out repeated failures, and the PaxofiCloud token works only from our fixed outbound IPv4 (HO-5). Test 12 of the hosting tests is recorded against this risk |

## 9. Review log

| Date | Change |
|---|---|
| 26 Dec 2026 | First version, before any code. Approved by the CEO in chat the same day. |
| 26 Dec 2026 | Part 1 built: HO-26, H-15. |
| 26 Dec 2026 | Part 2 built: HO-7 changed for transfers in; HO-27 to HO-30, H-16 to H-18, HO-R4. |
| 26 Dec 2026 | Part 3 built: HO-31 to HO-35, H-19, H-20, HO-R4 changed, HO-R5. |
| 26 Dec 2026 | Part 4 built: HO-36 to HO-39, H-21, H-22, HO-R6. HO-20 narrowed by HO-37. |
| 26 Dec 2026 | Part 6 built: HO-40 to HO-43, H-23 to H-26, HO-R7, HO-R8. |
| 26 Dec 2026 | Part 7 proposed: §4.6 (HO-44 to HO-58), H-27 to H-33, HO-R9, HO-R10. Not approved yet; no code. |
| 26 Dec 2026 | Part 7 (§4.6) approved by the CEO in chat. No code yet. |
| 26 Dec 2026 | Part 7, first step built: HO-59 to HO-63, H-28, H-30, H-32. |
| 26 Dec 2026 | The CEO changed the suspension date from day +7 to day +3. The last reminder before it moves from +3 to +2, and the notice required before suspending from 3 days to 2. The end stays at day +30. |
| 26 Dec 2026 | Part 7, second step built: HO-64 to HO-69, H-27, H-29, H-33, HO-R11. |
| 26 Dec 2026 | Part 7, third step built: HO-70 to HO-74, H-31, H-34, HO-R12, HO-R13. HO-R11 closed. |
| 26 Dec 2026 | Part 5, first step built: HO-75 to HO-78, H-35, H-36. HO-14 changed: `listaccts` instead of `accountsummary`. Not tried on a real server yet. |
| 26 Dec 2026 | Part 5, second step built: HO-79 to HO-81, H-37; HO-R7 closed. Not tried on a real server yet. |
| 26 Dec 2026 | Part 8 proposed: §4.7 and §4.8 (HO-82 to HO-92), H-38 to H-40. Not approved yet; no code. |
| 26 Dec 2026 | Part 8 approved by the CEO with all three proposals of §4.8. |
| 27 Dec 2026 | Part 8a built: HO-82, HO-84, HO-85, HO-R14; H-38 and H-40 in part. |
| 27 Dec 2026 | Part 8b built: HO-83, HO-86 to HO-92, H-38 to H-40, HO-R15, HO-R16. |
| 30 Dec 2026 | HO-93, HO-94 and H-41 added; HO-27 and HO-58 changed: a switch decides who can buy hosting, instead of a fixed rule in code. Approved by the CEO in chat before code. HO-77: the suffix is `paxofi.cloud`. |
| 2 Jan 2027 | HO-4 changed: the worker calls WHM at `<server>:2087` instead of `whm.<server>` on 443, whose certificate named only the server on web1. Chosen by the CEO in chat. HO-R17 added (port 2087 open to all, the CEO's choice). §7 item on the certificate answered. |
| 2 Jan 2027 | HO-3 changed: disk use is the accounts' own use against the disk space staff set for accounts, because `getdiskusage` is root-only. Chosen by the CEO in chat. §7 item on `getdiskusage` answered. Migration 0105. |
| 2 Jan 2027 | HO-96 and H-42 added; HO-26 changed: the public catalogue follows the "Hosting sales" switch. Reported by the CEO: the switch was on and the website showed no plans. |
| 2 Jan 2027 | HO-97, HO-98 and H-43 added: staff choose the order of the plans and a label for each. Asked for by the CEO in chat. Migrations 0106 and 0107. |
| 2 Jan 2027 | HO-99 to HO-101 and H-44 added: a new domain is connected to the hosting bought with it. Design approved by the CEO in chat. Migration 0109. |
