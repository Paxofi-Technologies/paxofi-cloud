# Threat model: support tickets

Written before the code. The CEO approved the design in chat on 30 Dec 2026 (SRS SUP-001, SUP-003, SUP-004). Attachments and answering by email come
later, each with its own review. The public abuse form has its own threat model (THREAT-MODEL-ABUSE-REPORTS.md).

## 1. What it is

A customer writes to us from the Support page of the portal and reads our answers there. Staff answer from the Support page of the staff console, where they
can also keep internal notes, saved replies, the person responsible and a target time for the first answer. Emails only say that something happened.

## 2. Decisions

| ID | Decision |
|---|---|
| SU-1 | **Whose it is.** A ticket belongs to the customer account of the session that opened it. Every member of the account reads it (`support.view`); everyone but the read-only role writes (`support.manage`). The account always comes from the session. Another account's ticket answers exactly like an unknown one. |
| SU-2 | **Text with four formats.** A subject of up to 150 characters and messages of up to 5,000. The message box formats bold, italic, bullet lists and numbered lists while one types. What is sent and kept is text in which a few marks stand for them (`**bold**`, `_italic_`, `- `, `1. `), never HTML. Both screens build the message from those marks as React elements, so HTML in a message is shown as typed. An address is not a link; there are no colours, pictures or files. Pasting brings in the words only. Control characters are refused. |
| SU-3 | **Linked service.** Optional: a domain, hosting or invoice of the same account, checked in our database. Its name is copied to the ticket. It gives nobody any access. |
| SU-4 | **Internal notes** are kept in their own table, `support_notes`. The customer's side of the code never reads that table, so a note cannot be shown by a forgotten filter. |
| SU-5 | **Never ask for secrets.** The form says not to send passwords, card numbers or transfer codes, and so does the staff page. A message that holds what looks like a full card number is refused and not kept, from either side, also with format marks between the digits. |
| SU-6 | **Emails carry no words from the ticket.** They hold the reference, the department and a link to the portal or console: when a ticket is received, answered or closed by us, and to staff when one arrives, when the customer writes again and when a target is missed. The customer's email goes to the person who opened the ticket, while they are active and still a member of the account. |
| SU-7 | **Who hears about it.** The member responsible; until there is one, the Support role and the role of the department (Billing; Provisioning operator for Technical; Abuse). With nobody in those roles, staff managers. |
| SU-8 | **First answer.** Urgent 1 hour and High 4 hours, day and night; Normal 12 and Low 24 working hours (Monday to Friday, 09:00 to 17:00 in Lagos). Changing the priority sets the target again from the time the ticket was opened. A ticket past its target is marked, and its team and the staff managers get one email. |
| SU-9 | **Staff access.** Every staff route needs `ticket.reply` and is checked on each request. Opening a ticket, replying, noting, changing and closing are audited with IDs and fixed codes, never the words. The customer sees "PaxofiCloud support", not the staff member's name. |
| SU-10 | **No other power.** A ticket or a reply changes nothing else: no order, refund, domain or sign-in. Those keep their own pages, permissions and fresh codes. Being signed in is the only proof of who wrote; staff never act on a request to change sign-in details from a ticket alone (IDENTITY §6.35 stays the way). |
| SU-11 | **Limits.** 10 new tickets and 30 replies an hour for an account, at most 20 tickets open at once, and 200 messages in a ticket. A member of staff may write 120 times an hour. While we have not answered yet, further messages from the customer do not send staff another email. |
| SU-12 | **Kept for 3 years** after closing (Privacy Policy section 2), then the ticket, its messages and its notes are deleted by the mail worker's daily run. An open ticket is not deleted. Writing in a closed ticket opens it again. |
| SU-13 | **Written once.** The runtime may add messages and notes but not change them. On a ticket it may change only the state columns. |

## 3. Threats and tests

| ID | STRIDE | Threat | Controls | Test |
|---|---|---|---|---|
| SU-T1 | I | A customer reads or answers another customer's ticket | SU-1; the account is part of every query | `TenantIsolationRouteTest`, `SupportIntegrationTest` |
| SU-T2 | I | An internal note reaches the customer | SU-4 | `SupportIntegrationTest`: a note's words are in no customer answer |
| SU-T3 | T | A message runs a script in the staff console or portal | SU-2: no HTML is read, stored or written, and the editor's elements are made one by one from the text; strict CSP | `richText.test.ts`, `RichText.test.tsx` and the screen tests show markup as text |
| SU-T4 | S | A message leads staff or a customer to a false site | SU-2 (no links), SU-6 | Screen tests; `EmailTemplatesTest`: nothing of the ticket's words in any email |
| SU-T5 | S | Someone asks staff in a ticket to change a sign-in or send a transfer code | SU-10 | Procedure; no staff route does either from a ticket |
| SU-T6 | D | A flood of tickets hides real ones or uses up our email | SU-11 | `SupportTicketsTest` |
| SU-T7 | I | A customer links another account's domain to learn whether it is held here | SU-3: unknown and foreign are refused alike | `SupportTicketsTest`, `SupportIntegrationTest` |
| SU-T8 | E | Staff without the permission read tickets, or a removed role keeps access | SU-9 | `AdminRouteCoverageTest`, `StaffSupportTicketsTest` |
| SU-T9 | R | A member of staff denies what they wrote | SU-9, SU-13 | Audit assertions in `StaffSupportTicketsTest`; runtime grants |
| SU-T10 | I | Passwords or card numbers pile up in tickets | SU-5, SU-12 | `SupportTextTest` |
| SU-T11 | D | A ticket waits and nobody notices | SU-7, SU-8 | `StaffSupportTicketsTest` |
| SU-T12 | T | Two members answer at once, or the customer writes while we close | The ticket's row is locked first in every change; the later write wins the state and no message is lost | `SupportIntegrationTest` |

## 4. Remaining risks

| ID | Risk | Handling |
|---|---|---|
| SU-R1 | A customer still sends a password or transfer code in words | The warning, staff guidance to have it changed, and deletion after 3 years. Messages cannot be edited |
| SU-R2 | Messages are readable in the database and its backups, like orders | Encrypted backups, database access rules (IDENTITY §6.22) |
| SU-R3 | Everyone may choose Urgent | Staff can change the priority; SU-11 limits the number |
| SU-R4 | Public holidays count as working days | The target is internal; review after launch |

## 5. Review log

| Date | Change |
|---|---|
| 30 Dec 2026 | Written before the code, from the design the CEO approved in chat. |
| 30 Dec 2026 | SU-2: bold, italic and lists in messages, asked for by the CEO in chat before the first release. |
