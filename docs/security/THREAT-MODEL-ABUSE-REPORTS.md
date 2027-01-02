# Threat model: abuse reports

Written before the code. The CEO approved the design in chat on 2 Jan 2027 (SRS SUP-005). It adds a form to what §4.39 of
THREAT-MODEL-PROVISIONING.md has: the abuse mailbox, the runbook (`docs/engineering/DOMAIN-ABUSE-RUNBOOK.md`) and the abuse holds.

## 1. What it is

Anybody, without an account, can tell us on `/report-abuse` that a website, domain or email address is used for something harmful. Staff with the abuse
permission see the reports on the Abuse reports page of the staff console, take them, and close them with a result and a note.

## 2. Decisions

| ID | Decision |
|---|---|
| AB-1 | **A switch.** "Public abuse report form" (`abuse_form`) starts Off, and turning it on needs two people like every switch. While it is off, or cannot be read, the page shows `abuse@paxofi.com` instead. It stays off until the lawyer has approved the words of the Acceptable Use and Privacy Policies about it and two members hold the Abuse role. |
| AB-2 | **What is asked.** The address that is reported (up to 1,000 characters), its kind from a fixed list, what happened (up to 5,000), and the reporter's name and email address. No files and no account. Control characters and text-direction marks are refused. |
| AB-3 | **Against floods.** 5 reports an hour for a visitor's address and 10 a day for an email address, then the bot check (THREAT-MODEL-IDENTITY §6.12). Limits keep only hashes. |
| AB-4 | **The same answer.** A reference, whether the address is ours or not. |
| AB-5 | **The receipt holds only our words** and the reference: not the reporter's name, the address or the description, because anybody can type somebody else's email address. At most 3 a day for an address and 200 a day in all; above that the report is kept and no receipt is sent. |
| AB-6 | **Who sees them.** Every staff route needs `service.suspend.abuse` (the Abuse role, and Super Admin) and is checked on each request. Support and the other roles do not see reports, and no customer route reads them. A report is not a support ticket. |
| AB-7 | **Nothing happens by itself.** A report stops, holds and deletes nothing. Staff act with the abuse hold (PV-336), the hosting stop (HO-54) or the DNS switch (PV-411), which keep their own permissions, codes and records. |
| AB-8 | **Text, never a link.** The address and the description are shown as text. Our servers never open, resolve or look up what was reported. |
| AB-9 | **Is it ours?** The name is taken from the address as text, and compared with the domains, hosting and outside domains in our database when staff open the report. The reporter is not told. |
| AB-10 | **Target.** Somebody takes the report within 1 hour for phishing, harmful software and a child at risk, and within 24 hours for the rest, day and night. A report past its target is marked, and the Abuse role and the staff managers get one email for all that were missed since the last check. |
| AB-11 | **Who hears about a new one.** The Abuse role; with nobody in it, the staff managers. The email holds the reference and the kind only. At most 20 an hour, so a flood does not fill mailboxes; the count in the menu still shows all. |
| AB-12 | **States.** Open, being looked into, closed. Closing needs a result (we acted, not ours, no abuse found) and a note, and is final. |
| AB-13 | **Reports that come by email** are typed in by staff on the same page, so all are in one list. No receipt is sent for them. This works while the switch is off. |
| AB-14 | **Written once.** The runtime may change only the state columns of a report. |
| AB-15 | **Kept for 3 years** after closing, then deleted by the mail worker's daily run, like support tickets. An open report is not deleted. |
| AB-16 | **Record.** Receiving, opening, taking and closing are audited with IDs and fixed codes, never the words, the address or who reported. |

## 3. Threats and tests

| ID | STRIDE | Threat | Controls | Test |
|---|---|---|---|---|
| AB-T1 | D | A flood of reports hides real ones, or uses up our email | AB-3, AB-5, AB-10, AB-11 | `AbuseReportsTest` |
| AB-T2 | S | Somebody uses the form to send words of their own, or many emails, to another person | AB-5 | `AbuseReportsTest`, `EmailTemplatesTest` |
| AB-T3 | I | The form tells whether a domain is hosted or registered here | AB-4, AB-9 | `AbuseReportsTest`, `AbuseReportsIntegrationTest` |
| AB-T4 | T | A report runs a script in the staff console, or leads staff to a harmful page with one click | AB-8; React text only, strict CSP | `AbuseReports.test.tsx` |
| AB-T5 | S | Our server is made to open an address (SSRF) | AB-8: no code opens, resolves or fetches it | `ReportedAddressTest`; review |
| AB-T6 | D | A false report takes a customer offline | AB-7 | Procedure; no route from a report changes a service |
| AB-T7 | I | The customer learns who reported them | AB-6 | `AbuseReportsIntegrationTest` (route rules), `AdminRouteCoverageTest` |
| AB-T8 | E | Staff without the permission read reports, or a removed role keeps access | AB-6 | `AdminRouteCoverageTest`, `StaffAbuseReportsTest` |
| AB-T9 | R | A member of staff denies closing a report | AB-12, AB-14, AB-16 | `StaffAbuseReportsTest`; runtime grants |
| AB-T10 | D | A serious report waits and nobody notices | AB-10, AB-11 | `StaffAbuseReportsTest` |
| AB-T11 | T | Two members take or close the same report at once | The row is locked first; the second is told it is closed | `AbuseReportsIntegrationTest` |

## 4. Remaining risks

| ID | Risk | Handling |
|---|---|---|
| AB-R1 | Somebody reports under a false name or another person's address | Staff check the evidence themselves (runbook section 2). The address gets at most 3 receipts a day, with only our words |
| AB-R2 | A reporter describes illegal images in words, or copies an address of them | The form says not to send images. Staff follow section 6 of the runbook |
| AB-R3 | Reports are readable in the database and its backups | Encrypted backups, database access rules (IDENTITY §6.22) |
| AB-R4 | Nobody holds the Abuse role at night | AB-1: two members first; the staff managers are told about a missed target |

## 5. Review log

| Date | Change |
|---|---|
| 2 Jan 2027 | Written before the code, from the design the CEO approved in chat. "A child at risk" was added to the kinds because the runbook puts it first. |
