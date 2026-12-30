# Threat model: the notification bell

Written before the code. The CEO approved the plan in chat on 27 Dec 2026: a bell beside the cart for customers, then one in the staff
console where each person sees only the alerts for their role. Important emails keep going out.

## 1. What it is

The bell shows what *happened*. "Needs your attention" on the dashboard shows what the customer must still *do* and stays until it is solved
(THREAT-MODEL-COMMERCE.md CD-32). A notice is a title, a time and the part of the portal it belongs to. It is never the only message: every
notice comes from an email that is sent as well.

## 2. Decisions

| ID | Decision |
|---|---|
| NB-1 | **One source.** A notice is written where the email is queued (`EmailOutbox`), in the same transaction, so it exists only when the action and its email do. No other code writes notices. |
| NB-2 | **An allow-list of emails.** Only the templates in `CustomerNotices::AREAS` make a notice. Links and codes that sign someone in or prove an address (verification, password reset, email change, claim code), staff emails, and the plain "you signed in" email never do. A new template makes none until it is added. |
| NB-3 | **The title is the email's subject.** Nothing else of the email is kept: no link, token, code, name, device, place or amount from its body. A title that cannot be made is left out and logged; the email still goes. |
| NB-4 | **Whose it is.** The identity whose current email address the email went to, when it is active. No such identity, no notice; nothing tells the sender which. A copy sent to the contact address of a linked domain makes none, because that person may not own it here. |
| NB-5 | **Reading.** `GET /api/v1/notifications` and `POST /api/v1/notifications/read` belong to the signed-in identity only; there is no identity or account parameter. Another person's notice answers the same as an unknown one. Marking as read needs the CSRF token and changes only `read_at`. |
| NB-6 | **No timer.** The portal asks when a page is opened and when the bell is opened. Asking on a timer would keep an unattended session alive past its idle limit. |
| NB-7 | **No outside link and no HTML.** The answer names one of five areas (`billing`, `domains`, `hosting`, `security`, `support`); the portal maps it to its own page and leaves the button out when the role cannot open it. Titles are shown as text. |
| NB-8 | **90 days**, like sent emails (E-16): older notices are not shown and the mail worker deletes them daily. The list holds the newest 100. |
| NB-9 | **Staff.** The same place writes staff notices in their own table, for the active staff member the alert email went to. `StaffNotices::PAGES` lists the kinds and `kindsFor` the permissions that send each alert; they are checked again on every read, count and mark, so a removed role takes its old alerts away too. News about a member's own sign-in needs no permission. Sign-in codes, invitations and set-up links never make one. NB-3 to NB-8 hold here as well; the page a notice names opens only when the role may open it. |

## 3. Threats and tests

| ID | STRIDE | Threat | Controls | Test |
|---|---|---|---|---|
| N-1 | I | A customer reads another customer's notices | NB-4, NB-5 | `AuditIntegrationTest` (sign-in through the real web tier): two identities, each sees and marks only their own |
| N-2 | I | A one-time link or code can be read from the list or the table | NB-2, NB-3 | `CustomerNoticesTest`: every template with a token or code makes none, or a title without it |
| N-3 | S | A notice carries a phishing link or script | NB-3, NB-7 | Titles come from our templates with checked values; `NotificationBell.test.tsx` shows markup as text |
| N-4 | R | An intruder marks a security notice as read to hide it | The email is sent too; the activity list and audit trail are not changed by reading | Marking changes `read_at` only; runtime grant |
| N-5 | D | Notices pile up | NB-8, one row per email already sent | Retention test |
| N-6 | E | A session never goes idle because the page keeps asking | NB-6 | The component has no timer |
| N-7 | T | A failure to write a notice breaks a payment | NB-3; the insert is one row on a key, like the email's | `CustomerNoticesTest`: an unreadable title queues the email only |
| N-8 | I | A staff member keeps reading alerts of a role they no longer have, or another member's | NB-9: own identity only, kinds from the roles held now | `StaffNoticesIntegrationTest`, `StaffNoticesTest` (every role), `AdminRouteCoverageTest` |

## 4. Remaining risks

| ID | Risk | Handling |
|---|---|---|
| NB-R1 | Good news without an email, such as a finished domain transfer to us, makes no notice | Comes with the email for it; "payment received", "domain registered" and "hosting ready" have one (transactional email E-19) |
| NB-R2 | Titles hold domain names and invoice numbers in readable form, unlike the sealed emails | Both are readable in the orders tables already; 90 days |
| NB-R3 | Someone who changed their sign-in email keeps the notices of the old address | They belong to the person, not the address |
| NB-R4 | An alert about one order goes to several roles, so a member moved from one of them to another still sees the title (an order number) | Both roles may open that order anyway |

## 5. Review log

| Date | Change |
|---|---|
| 27 Dec 2026 | Written before the code; the plan was approved by the CEO in chat. |
| 27 Dec 2026 | Notices for a received payment, a registered domain and ready hosting, with their new emails (NB-R1). |
| 30 Dec 2026 | A fifth area, `support`, and the staff alert about tickets (THREAT-MODEL-SUPPORT.md SU-6); both titles hold only a ticket reference. |
| 30 Dec 2026 | The staff alert about serious differences (THREAT-MODEL-RECONCILIATION.md RC-11); its title holds only the kind of record. |
