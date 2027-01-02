# Support procedure: domain abuse reports

For reports that a domain registered through PaxofiCloud is used for phishing, malware,
a botnet, spam, illegal content or fraud (design and threats in
`docs/security/THREAT-MODEL-PROVISIONING.md` §4.39, PV-334 to PV-342).

Reports reach us through the form on `/report-abuse`, when its switch is on
(`docs/security/THREAT-MODEL-ABUSE-REPORTS.md`), and at **abuse@paxofi.com**: from registrars' abuse desks, from law
enforcement and from the public. The registrar we resell for expects us to act on what it
sends. If we do not, it may suspend the domain itself, or our whole reseller account.

Putting a domain on hold needs the `service.suspend.abuse` permission (the Abuse role;
Super Admin has every permission) and a working staff second factor, because every hold
action asks for a fresh code.

**Nothing happens automatically.** A report alone never suspends anything: a person reads
it, checks it, and decides (PV-342). That is what stops a false report from taking a
customer offline.

## 1. Triage: what first

Acknowledge every report within one working day, even if only to say it is being looked at.

| Priority | What | Act within |
|---|---|---|
| 1 | Child sexual abuse material | At once. Do not open, download or forward the material. Go to section 6. |
| 1 | Phishing, malware, botnet command and control | 24 hours |
| 2 | Spam sent from or advertising the domain; fraud (fake shop, advance-fee) | 3 working days |
| 3 | Trademark, copyright and content disputes | Not acted on by us. Reply with the template in section 5: these go to the courts, the hosting provider or the domain dispute policy. |

A registrar's abuse desk usually gives a deadline. Meet it, even when it is shorter than the
table above.

## 2. Check the report

1. Find the report on **Abuse reports** in the staff console and choose **Take it**. If it came by
   email, add it there first with **Add a report**. Its reference goes into every reason you write below.
2. Find the domain in the staff console (Orders, search by domain). If it is not ours, reply
   to the reporter that we are not the registrar and point them to the WHOIS/RDAP record.
3. Check the evidence yourself, from a safe machine:
   - **Phishing**: the page asks for passwords or card details while pretending to be another
     brand. Take a screenshot and note the full URL and the time (UTC).
   - **Malware**: an online scanner's result for the URL, with its date. Never download the file.
   - **Spam**: full message headers showing the domain in the sending path or the links.
4. When you are done, close the report with its result and a note of what you saw and when. Keep
   the reporter's own details in the report only: never in a hold reason, an email to the customer, or chat.

If you cannot confirm the abuse, do not place a hold. Reply to the reporter asking for more
evidence.

## 3. Put the domain on hold

1. Open the order and find the domain in the **Domains** table.
2. Choose **Put on abuse hold**. Pick the **category** (the customer sees it, in plain words)
   and write a **reason** (staff only): the report reference and a one-line summary.
   Enter your authenticator code.
3. What the hold does at once:
   - The customer can no longer unlock the domain, get a transfer code, or change its name
     servers or WHOIS privacy. Any such request still waiting is stopped.
   - Locking and **renewal stay allowed**, so the domain is not lost while you investigate.
   - My domains shows **"Suspended: contact support"** with the category.
   - The account owner gets one email naming the domain and the category, never your reason.
   - The action is in the audit log with you, the domain and the category.
4. **A change already at the registrar** (shown as "running" on the order page) may still
   finish. Check the order page a few minutes later; if a transfer code went out, make sure
   the registrar-side hold in step 5 is in place.

Our hold does **not** stop the domain resolving. For priority 1 cases, also do section 4.

## 4. Stop the domain resolving (registrar-side hold)

At launch this is done by hand in the registrar's own dashboard (PV-337):

1. Sign in to the registrar's reseller dashboard with your own staff login.
2. Find the domain and set the hold the registrar offers (often called **clientHold**,
   "suspend" or "hold"). Also make sure the domain is **locked** at the registrar.
3. Back in our console, choose **Record registrar hold** on the domain and enter your code.
   The order page then shows when it was held at the registrar.

The domain stops resolving once the registry publishes the change, which can take a few hours.

## 5. Tell people

- **The customer**: the hold email has already gone. When they reply, tell them the
  category, what would resolve it (for example, remove the phishing page and secure the
  site) and that a person reviews their answer. Do not name the reporter.
- **The reporter**: "Thank you for your report about <domain>. We have reviewed it and taken
  action under our Acceptable Use Policy." Do not share the customer's details or what action
  was taken beyond that.
- **The registrar's abuse desk**: reply on their ticket within their deadline with what you
  did and when (UTC).
- **Content and trademark disputes** (priority 3): "PaxofiCloud is the registrar's reseller
  for <domain>, not the host of its content. Disputes about content or trademarks are
  decided by the courts, the hosting provider, or the domain dispute policy for the
  extension. We will act on a court order or a dispute-policy decision."

## 6. When to involve counsel or the police

Stop and escalate to the CEO and counsel, and do not reply to anyone yourself, when:

- the report concerns child sexual abuse material (report it to the national hotline and
  the police as counsel directs; preserve only what you are told to preserve);
- the request comes from law enforcement or a court, or asks for customer data;
- the customer threatens legal action, or the report is part of a dispute between two parties;
- you are not sure the report is genuine.

## 7. Lift the hold

1. When the abuse is resolved, or the report turns out wrong, first remove any hold at the
   registrar (section 4 in reverse).
2. A **different** member from the one who placed the hold chooses **Lift hold** on the
   domain, writes a reason (report reference and how it was resolved) and enters their code.
   The console never offers the lift to the member who placed the hold, and the server and
   the database refuse it too (PV-338).
3. The customer can manage the domain again, and the owner gets one email.

## 8. Transfers in: fraud signals

Every paid transfer in already waits for a person to check it before it is sent to the
registrar (PV-287). The check screen shows what helps decide (PV-341): the account's age,
whether this is its first paid order, the billing country against the paying IP's country,
how many transfers in the account placed in the last 24 hours, and whether any of its
domains is on abuse hold. None of these refuses anything by itself. If several point the same
way, ask the customer for more before sending the transfer, and note what you saw in the ticket.
