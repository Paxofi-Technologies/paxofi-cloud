# Threat model: domains customers already hold with us

Written before any code, 26 December 2026. Status: **approved by the CEO on 26 December 2026** (in chat), including the second staff member who approves each assignment (ED-11). Parts 1 to 4 are built (section 10). The renewal guard (section 11) was approved by the CEO the same day.

## 1. Scope

Paxofi already manages domains for customers in its registrar reseller accounts, most of them at DomainNameAPI and Namecheap. They were registered outside PaxofiCloud, so their owners cannot see them there. This design:

- reads the domains in those reseller accounts into a staff list;
- shows a domain in My domains once its owner is proven;
- gives staff a page to sync every registrar, and to assign any domain found there to its rightful customer, whatever email the customer signed up with.

Out of scope: domains held in someone else's registrar account (that is a transfer in), moving a domain between registrars, importing old invoices, and inviting owners by email.

## 2. Assets

- Control of a domain: whoever has it in My domains can change its name servers, DNS and contacts, unlock it and transfer it away.
- Contact details of people who may not be PaxofiCloud customers.
- The reseller balance, which renewals spend.

## 3. Data flow and trust boundaries

1. The provider worker lists the domains at each registrar. It is the only part that holds the registrar credentials.
2. It stores one row per domain that PaxofiCloud does not already have.
3. A match, a code or a staff link creates the domain in one account.
4. From then on it is an ordinary domain: daily sync, reminders, renewal, DNS.

The web tier and the staff console never call a registrar. They leave a request that the worker carries out.

## 4. Design decisions

### 4.1 Reading the registrars

| ID | Decision |
|---|---|
| ED-1 | **Reads only.** Pulling uses only list and detail calls: DomainNameAPI `GET /api/v1/domains` and `GET /api/v1/domains/info`; Namecheap `domains.getList`, `domains.getInfo` and `domains.getContacts`. They are declared as reads behind the existing write guard, so a pull can never change or renew a domain. |
| ED-2 | **When.** Once a day, and when staff press "Sync now". Requests are spread out and use the registrar's existing breaker. Owner details need one call per domain, so they are read for new domains, on "Sync now", and otherwise weekly. |
| ED-3 | **What is stored.** Name, registrar, its reference, registration and expiry dates, status, when it was read, a keyed hash of the owner's email and a masked form of it (`s•••@g•••.com`). The full email, name, phone and address are not stored. |
| ED-4 | **A partial pull removes nothing.** Only a complete list may mark a domain as no longer there, and only after two complete lists at least 12 hours apart, as in PV-306. |
| ED-5 | **Real customer data stays in production.** Staging can read the live registrar account, so it is excluded here in code: outside production a pull reads a simulated list only. |
| ED-6 | **Every registrar.** The sync covers all five: DomainNameAPI and Namecheap first, then Dynadot and Spaceship through their domain lists (calls to confirm, section 7). go54's approved actions have no list, so for go54 staff enter the names, and each is checked with the approved domain sync before it is added. |

### 4.2 Proving the owner

| ID | Decision |
|---|---|
| ED-7 | **Never by name.** A name is not proof: anyone can sign up with it. Staff see no "same name" suggestion either. |
| ED-8 | **Automatic match.** A domain is linked when its owner email at the registrar equals the **confirmed** email of the **owner** of exactly one account. It is checked when an email is confirmed and after each pull. The owner email is read again from the registrar just before linking; if it changed or cannot be read, nothing is linked. |
| ED-9 | **Shared addresses never match.** Staff keep a list of emails that prove nothing (Paxofi's own, a web designer's). The list must be filled in before automatic matching can be turned on. Besides that, an email on more than 10 domains waits for staff. |
| ED-10 | **A code to the old email.** A customer whose email differs can press "Add my existing domain" and enter it. If we hold it and its owner email is usable, a six-digit code goes to that email: 15 minutes, five tries. The page gives the same answer whether or not we hold the domain. Limits: 5 requests an hour per account, 3 codes a day per domain. |
| ED-11 | **Staff assign a domain to a customer.** This does not depend on the emails matching: it is for an active domain whose owner signed up with another address. One staff member finds the customer by email, name or account, sees both sides together (domain, registrar, expiry, masked owner email; customer name and confirmed email) and writes what proof was seen. A second approves. Each uses a fresh sign-in code. This follows the two-person rule in STAFF-DOMAIN-CONTROL-POLICY.md. Works for any domain that is waiting; a linked one must be unlinked first, and a hidden one shown first. |
| ED-12 | **Both sides are told.** Each link emails the account owner and the registrar's owner email, with "this was not me" instructions. After a staff link, unlocking, the transfer code and contact changes are held for 7 days. |

### 4.3 What the customer gets

| ID | Decision |
|---|---|
| ED-13 | **An ordinary domain.** It appears in My domains with its real expiry date, and with the same functions as any other domain at that registrar. Nothing at the registrar changes when it is linked: name servers, DNS, lock, privacy and contacts stay as they are. |
| ED-14 | **Renewal** is at PaxofiCloud's current price, with an invoice shown before payment. Automatic renewal starts **off**, and the registrar's own automatic renewal is not touched, so linking a domain never spends money by itself. No other system bills these customers: they used to pay by bank transfer and Paxofi bought or renewed by hand in the registrar account. **Once a domain is linked, its customer orders, pays and renews in PaxofiCloud only** (CEO, 26 December 2026), and staff no longer renew it by hand. The expiry is read from the registrar again before a renewal is sold. |
| ED-15 | **DNS.** Our DNS pages show records only when the domain uses our name servers. Otherwise the page says where its DNS is, and changes nothing. |
| ED-16 | **Storage.** The `domains` table requires an order today. An existing domain has none, so the order becomes optional and a `source` column says `order` or `existing`; a check allows a missing order only for `existing`. Many stores lock a domain through its order. They change to lock the domain's own row, and every one of them gets a test with an existing domain. A unique key allows a name at a registrar one live holder. |

### 4.4 Staff control

| ID | Decision |
|---|---|
| ED-17 | **"Existing domains" page.** **Sync all registrars** starts every one; each registrar also has its own **Sync now**, its last sync, the number found and any fault. The list shows domain, registrar, expiry, masked owner email, and state: *waiting*, *assigned* (with the customer), *hidden* or *gone*. It can be searched and filtered. |
| ED-18 | **Actions.** *Sync now* (all registrars, one registrar or one domain, at most once every 10 minutes for each registrar); *Assign to customer* (ED-11); *Unlink* (two people; the domain leaves the account, nothing changes at the registrar; refused while an order or change for it is open); *Hide* for Paxofi's own domains, which can then never be matched, claimed or linked until shown again. |
| ED-19 | **Permissions.** The page needs `customer.view`. Pull and hide need `provisioning.job.manage`; propose and approve need a new `domains.link`, given to Super Admin and Provisioning Operator. |
| ED-20 | **Switch.** "Automatic linking of existing domains" on the Switches page starts off and takes two people to turn on. With it off, pulls, codes and staff links still work, so the first list can be checked by hand. |
| ED-21 | **Audit.** Every pull, match, code sent, claim, proposal, approval, unlink and hide is recorded with ids and fixed codes, never an email address. |
| ED-22 | **Any registrar, by name.** For a domain missing from a list, or a registrar without one, staff pick any of the five registrars and enter the name. The worker reads that one domain with the call the daily sync already uses. If it is in our account it joins the list, and can then be assigned like any other. |

## 5. Threats and tests

| ID | Type | Threat | Answer | Test |
|---|---|---|---|---|
| E-01 | S | Someone signs up with a customer's name to take the domain | ED-7, ED-8 | Same name with another email links nothing |
| E-02 | S | Someone signs up with the customer's email but cannot confirm it | ED-8 | An unconfirmed email links nothing |
| E-03 | E | One shared or company email hands many domains to one account | ED-9 | Listed address and the eleventh domain wait for staff; an empty list blocks the switch |
| E-04 | I | The claim page is used to learn which domains we hold, or an owner's email | ED-10 | Same answer, status and limits for held, unknown and hidden names |
| E-05 | E | One staff member gives a domain to a friend's account | ED-11, ED-12, ED-21 | The proposer cannot approve; both emails are queued |
| E-06 | T | A failed or short list makes domains disappear | ED-4 | Failure on page two changes nothing |
| E-07 | T | A domain is in two accounts | ED-16 | Two links at once: one succeeds |
| E-08 | T | The customer pays twice, here and in the old billing | ED-14 | Automatic renewal is off; a changed expiry stops the sale |
| E-09 | I | Real owners' details reach staging, logs or the audit | ED-3, ED-5, ED-21 | The live list refuses to run outside production; no address in rows, logs or audit |
| E-10 | D | Pulls use up the registrar's call limit, so orders fail | ED-2, ED-18 | Pacing, the 10-minute limit and an open breaker |
| E-11 | E | A customer reads or changes another account's domain through the missing order | ED-16 | Tenant isolation test on every domain route with an existing domain |

## 6. Build order

| Part | What |
|---|---|
| 1 | Sync from the registrars (ED-6), the staff page with Sync now and Hide |
| 2 | Domains without an order; assign to a customer and unlink |
| 3 | Automatic match, code to the old email, My domains, emails, switch |
| 4 | Renewal guard (section 11) |

Part 1 alone shows how many domains have a usable owner email, before anything is given to anyone.

## 7. To confirm

| What | How |
|---|---|
| How these customers pay for renewals today, and whether that system also renews by itself | **Answered by the CEO, 26 December 2026:** by bank transfer, with Paxofi buying and renewing by hand. From now on they do everything in PaxofiCloud (ED-14) |
| Whether automatic renewal is on inside the registrar accounts | The CEO believes it is off (26 December 2026); not yet checked at the registrars. The guard in section 11 does not depend on it |
| Which emails belong to Paxofi or are shared | The CEO confirmed on 26 December 2026 that some domains were bought with Paxofi's email and some with the customer's own. The exact addresses are entered on the staff page before the switch is turned on |
| Which domains are Paxofi's own | Staff, on the page after the first pull |
| Privacy notice covers showing registrar-held domains and emailing their owners | **Confirmed by counsel**, as told by the CEO on 26 December 2026 |
| Namecheap list and contact calls, page sizes and call limits | Read calls on the real account; its documentation could not be read automatically |
| Spaceship list and contact calls | Built from its published documentation; a read on the real account is still needed. The key needs the scopes `domains:read` and `contacts:read` |
| Dynadot list call | Not confirmed; its domains are added by name (ED-22) |
| DomainNameAPI page size and call limit | One read of the live list in production |
| Which number turns DomainNameAPI's own renewal off | **Answered on its test system, 26 December 2026:** 1 reads back as `AutoRenew`, 2 as `AutoExpire`; the reply is 204. Only 2 is ever sent |
| Turning Spaceship's own renewal off | Built from its published documentation; not tried on a real account. The key also needs `domains:write` |
| Where to click at Namecheap, Dynadot and go54 | The PDF guide follows their help pages where one was found; not tried in our own accounts |

## 8. Residual risks

| ID | Risk | Position |
|---|---|---|
| ED-R1 | The email at the registrar belongs to someone other than the owner (a typing mistake, a former employee, a given-up mailbox) | The same person could already receive that domain's registry emails; ED-12 tells both sides |
| ED-R2 | Two staff members act together | Audited, emailed to both sides, and held for 7 days |
| ED-R3 | Production is off until January, so real lists cannot be read before then | Built and tried with simulated lists; the first real pull is part of launch week |

## 9. Review log

| Date | Change |
|---|---|
| 26 Dec 2026 | First version, before any code. The CEO asked for the feature and for staff control with pull and sync. |
| 26 Dec 2026 | CEO: sync every registrar, and let staff assign any domain found to its rightful customer without a matching email (ED-6, ED-11, ED-17). |
| 26 Dec 2026 | Approved by the CEO in chat: "Approve domains design, start building part 1". |
| 26 Dec 2026 | Part 1 built (section 10). |
| 26 Dec 2026 | CEO: start part 2, for every registrar and not only DomainNameAPI and Namecheap (ED-22); counsel confirms the privacy notice covers it; these customers paid by bank transfer, and from now on order, pay and renew in their PaxofiCloud portal (ED-14). |
| 26 Dec 2026 | Part 2 built (section 10). |
| 26 Dec 2026 | CEO: start part 3. Some domains were bought with Paxofi's own email, others with the customer's details. Automatic renewal is believed to be off; design a guard so that Paxofi never pays for a renewal the customer has not paid for. |
| 26 Dec 2026 | Part 3 built (section 10). Renewal guard proposed (section 11). |
| 26 Dec 2026 | Renewal guard approved by the CEO in chat: "Approve both designs, start building". Part 4 built (section 10). |

## 10. As built

### Part 1: sync and the staff page (migration 0077)

- `registrar_domains` holds what each registrar lists; `registrar_domain_syncs` holds the request from staff and the last result for each registrar. The provider worker (`ExistingDomainSync`) does a little in each loop: one registrar's list, or up to five owners a second apart. It stops a run at the first failed owner read, so it cannot hold up orders. After a refused key or a rate limit, the owner reads of that registrar rest for 10 minutes; a failed list is tried again after an hour.
- The sync respects an open breaker but never reports to it, so a failed pull cannot pause orders (E-10).
- ED-1: its clients carry a write guard that is always off, whatever the switches say.
- ED-3: only the masked email is stored. The keyed hash comes with part 3, which needs it and its key. The registrar's own reference is not stored: neither list has one that a later call needs.
- ED-4: a list is refused as `list_incomplete` when the number of domains read differs from the registrar's total, or the total changes between pages. An entry whose name cannot be read is counted and shown to staff.
- ED-5: `ExistingDomainSync` refuses to start with a real list outside production, or a simulated one in it.
- ED-6: DomainNameAPI and Namecheap are built. Spaceship followed in part 2.
- ED-17: domains a PaxofiCloud customer already holds are counted but not listed. *Assigned* comes with part 2.
- ED-18: Sync now works for all registrars or one. Syncing one domain comes with part 2, where the domain is read again before it is assigned.
- DomainNameAPI's list was tried on its test system on 26 December 2026. Only list status `0` (Active) has a known meaning; any other number shows as "Not active". Namecheap's calls have not been tried on a real account (section 7): a reply of another shape is an error, never an empty list.

### Part 2: assigning and unlinking (migration 0078)

- **All five registrars.** `ExistingDomainLinker` uses the single-domain read every registrar already has, so adding by name and assigning work the same for each. DomainNameAPI, Namecheap and Spaceship also give a list and the owner's email. Dynadot and go54 give neither here: their domains are added by name, the page warns staff to check the proof with extra care, and no email can go to the old owner (ED-12 is met for the account owner only).
- **ED-11.** `domain_assignments` keeps one row per proposal. The second person is required by the table itself, not only by the code. An approved link waits for the provider worker, which reads the domain at its registrar again. It fails if the domain is gone, has expired, or its masked owner email is no longer the one staff saw. No answer is tried six times, ten minutes apart. A failed link shows on the page for a week and can be proposed again.
- **E-05, ED-21.** The proof is stored once and shown only to staff with `domains.link`; it is never in the audit, logs or emails.
- **ED-12.** Both emails are queued in the transaction that creates the domain. For 7 days unlocking, transfer codes and contact changes answer `recently_linked`. On a test site the old owner is never emailed.
- **ED-13.** The present WHOIS privacy is not known, so My domains says "Not known" until the customer sets it here. The automatic lock and the 15-day email reminder for new registrations skip these domains.
- **ED-14.** A renewal is offered only while the registrar's own expiry date, read in the last 72 hours, agrees with ours within 4 days. Otherwise the customer is asked to contact support.
- **ED-15.** DNS changes answer `dns_elsewhere` until the domain uses our name servers.
- **ED-16.** The one live holder is `registrar_domains.linked_domain_id`, set under the lock of that row; a name that any customer here holds, at any registrar, is refused. Every store now locks the domain's own row. A test runs each kind of change on a domain without an order, and as another customer. Alerts to staff name the domain where they used to name the order.
- **ED-18.** Unlinking is refused while a renewal order, a change or a transfer out is open, or while the domain is on abuse hold. It marks the domain as having left, as a transfer out does, so pages, reminders and renewals stop. Syncing one domain is limited to 60 an hour for each staff member, not by the 10-minute rule, which protects the full lists.

### Part 3: matching, the code and the switch (migration 0079)

- **ED-3.** The keyed hash uses a key derived from the provider worker's own active key, so there is no new secret. Each row records which key made it. After a key change every owner is read again before anything is linked.
- **ED-8.** Once a minute the worker compares newly confirmed owner emails with the stored hashes; after a pull it compares the new hashes with the customers. Just before linking it reads the domain and its owner again. It links only to the one account whose owner has that confirmed email, and never while owners of that registrar are still unread, for a day at most.
- **Staff come first.** A domain that is hidden, waits for a second person, or was taken out of an account by staff is never matched or claimed.
- **ED-9.** `domain_shared_emails` holds single addresses and whole companies (`@example.com`). Changing it needs `domains.link` and a fresh sign-in code. The switch cannot be asked for or approved while the list is empty, and the matcher itself stops if the list becomes empty later. Domains bought with Paxofi's own email therefore always wait for staff.
- **ED-10.** The request is stored and answered before anything is looked up, and the worker does the rest, so status, wording and time do not depend on whether we hold the domain. The code is stored as an Argon2id hash. Besides the five tries for each code, an account has 25 tries an hour. The owner email is read again after the code; if it changed, nothing is linked. Claims are deleted after 30 days. Codes work with the switch off.
- **ED-12.** After a match or a code there is no 7-day hold: the person has shown control of the owner's mailbox, which staff links do not show. The old owner is emailed after a code too.
- **ED-20.** With the switch off, staff see "Matches a customer" on the domains it would link.
- Dynadot and go54 give no owner email here, so their domains are assigned by staff only.
- On a test site the owners are made up, so the code goes to the customer who asked.

### Part 4: the renewal guard (migration 0080)

- **ED-24.** `registrar_domains.renews_itself` is what the registrar said last. An unknown word from DomainNameAPI, or anything but true or false from Spaceship, is kept as not known. Namecheap's list is not read for it (ED-28).
- **ED-25.** `RenewalGuard` runs in the provider worker, after what customers and staff wait for, and changes one domain in each run. Its clients carry the normal write guard, so nothing is sent unless registrar writes are allowed in the settings and *Registrar writes* is on. The interface has no way to turn automatic renewal on. A failure, or an answer that it is still on, is tried again after 6 hours and shows on the page. Every domain in the account is in the daily list, so new registrations and transfers are covered at the next sync.
- **ED-26.** A domain without a customer is changed only after staff ask, with `domains.link` and a fresh code. *Registrar writes* must be on for that too.
- **ED-27.** `registrar_renewals_seen` keeps each move of the expiry by 360 days or more, from the list or from checking one domain. It is decided a day later: paid when our own renewals reach that date within 4 days, left open while a paid renewal order is running, otherwise unpaid. Staff are emailed once and it stays on the page until someone marks it as settled. For a domain linked from this list, only renewals paid here count, not the date it came with.
- Dynadot and go54 give no list. Their customers' domains are read daily by the older check (PROVISIONING PV-307), which emails staff when the expiry differs; they appear under "Renewed without payment" only when staff sync the domain on this page.
- **ED-28.** Staff press "I checked, it is off" for each of the three; the page asks again after 90 days. It records who and when, not a proof.
- **ED-30.** Audited: a setting that changes, a switch-off asked for and done, an unpaid renewal, one marked as settled, and a check by hand. A first reading that is off is not recorded.
- On test sites the setting is made up. The next simulated sync shows it on again, which exercises E-13.

## 11. Renewal guard: approved by the CEO on 26 December 2026

**Goal.** Paxofi never pays a registrar for a renewal that the customer has not paid for.

**What is true already.** PaxofiCloud asks a registrar to renew only for a paid order, and automatic renewal here first charges the customer. The gap is the registrar's own automatic renewal: it takes money from Paxofi's reseller balance without asking us.

| ID | Decision |
|---|---|
| ED-23 | **One rule.** PaxofiCloud alone starts renewals, and only after payment. The registrar's own automatic renewal should be off for every domain in our accounts. |
| ED-24 | **Look every day.** Where a registrar tells us its setting (DomainNameAPI and Spaceship do), the daily sync reads it. The staff page shows "Renews at the registrar" on each such domain and a count at the top. A setting that cannot be read shows as "Not known", never as off. |
| ED-25 | **Turn it off, for customers' domains.** For a domain that is in a customer's account here, the worker turns the registrar's setting off and reads it again to confirm. These customers get our expiry reminders, so the domain does not lapse in silence. It changes registrar settings, so it runs only while *Registrar writes* is on. New registrations and transfers are checked the same way. |
| ED-26 | **Never by itself for a domain without a customer.** Nobody would be reminded and the domain could be lost. Staff see it, and choose: assign it, or press "Turn off at registrar" (`domains.link`, fresh code). |
| ED-27 | **Notice an unpaid renewal.** When a registrar's expiry date moves forward by a period of a year or more and no paid renewal here explains it, staff get an alert and the domain is listed under "Renewed without payment". The customer is not charged for it by itself; staff decide. |
| ED-28 | **Registrars we cannot ask.** For Namecheap, Dynadot and go54, staff check the setting on the registrar's own site and record it on the page with the date; it is asked for again after 90 days. A PDF guide shows where to click. ED-27 still covers those whose expiry we can read. |
| ED-29 | **Lapsing is the customer's choice, with warning.** An unpaid domain expires as usual. Reminders go out as they do for every PaxofiCloud domain; the guard never shortens them. |
| ED-30 | **Audit.** Each reading that changes, each switch-off and each unpaid renewal is recorded with ids and fixed codes. |

| ID | Type | Threat | Control | Test |
|---|---|---|---|---|
| E-12 | D | The guard makes a domain lapse that nobody was watching | ED-26, ED-29 | A domain without a customer is never changed by the worker |
| E-13 | T | The setting is turned on again at the registrar | ED-24, ED-25 | The next daily reading turns it off again and records it |
| E-14 | R | A paid renewal is reported as unpaid | ED-27 | A paid renewal still running, or finished late, raises no alert |
| E-15 | T | A wrong value turns automatic renewal on | ED-25 | Only the confirmed "off" value is ever sent; the setting is read again afterwards |

**Confirmed before building ED-25:** the value that turns DomainNameAPI's setting off (section 7).

**Residual risk ED-R4:** between two daily readings a registrar can still renew one domain. ED-27 reports it the next day. Some registries also show a year more for a few weeks after expiry, before anyone has paid; such a domain may be reported although nothing was charged, and staff see that at the registrar.
