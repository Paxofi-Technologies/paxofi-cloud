# Support procedure: customer two-step reset

For a customer who has lost **both** their authenticator app **and** every recovery code
(SRS IAM-013; design and threats in `docs/security/THREAT-MODEL-IDENTITY.md` §6.35).
Anyone who still has either one does not need this: they sign in with it and manage
two-step from the Security page.

Needs the `customer.mfa_reset` permission (Support; Super Admin has every permission)
and a working staff second factor, because every request, approval and cancel asks for a fresh code.

**Two people, always (since 22 Dec 2026, identity T-81).** One member asks for the reset and a
**different** member approves it. Nothing reaches the customer until the approval. So at least
two people need `customer.mfa_reset` before this can be used at all.

## 1. Before you ask

1. Open or link a support ticket. Its reference goes into the form and the audit log.
2. Get the **exact** sign-in email from the customer. Do not search for it or offer
   guesses: the console answers "not found" for every address that cannot be reset,
   on purpose (T-78).
3. Complete **at least two** of these checks and note what you saw in the ticket:

   | Check in the form | What counts |
   |---|---|
   | Wrote from the sign-in email address | The request came from the sign-in address itself, and the customer answered a reply sent to it. |
   | Confirmed a recent payment | The customer gave the amount and date of a recent payment, which you matched in the order history. |
   | Named domains on the account | The customer named domains on the account without being prompted. |
   | Phone call to the number on the account | You called the phone number already on the account (never a number given in the ticket) and the customer answered. |
   | Checked an ID document | The name on the account matches an ID the customer showed. Do not store a copy. |

   Stop and escalate to a Security Admin if the checks disagree, the customer is
   pressing for speed, or the request came soon after a change of sign-in email.

## 2. Ask for the reset

Staff console → **Two-step resets** → **Ask for a reset**. Enter the address, tick the
checks you completed, enter the ticket reference and your code. The row shows
**Needs a second person**. Nothing has been sent yet.

## 3. A second member approves

A different member with `customer.mfa_reset` opens the same page, reads the checks and the
ticket, and presses **Approve** with their own code, within **24 hours** of the request.
After that the request shows **Not approved in time** and must be asked again. Approve only
if the checks are enough for you too; if not, **Cancel** and say why in the ticket. The member
who asked sees no Approve button on their own request.

What happens after approval:

- The customer is emailed with a **Cancel this** link.
- Nothing changes for **24 hours**. After that, the reset is applied at the customer's
  next sign-in **with their correct password**: two-step and the recovery codes are
  removed and every other device is signed out.
- Tell the customer: wait 24 hours, sign in with the password, then turn two-step on
  again from Security and save the new recovery codes.
- For **48 hours after the reset is applied**, the account cannot unlock a domain, get a
  transfer code, change a domain's owner contact or change its name servers. This is on
  purpose (identity T-82): tell the customer, and do not try to work around it.

## 4. Cancelling

- The customer can cancel from the email link, or from the warning on their Security
  page if they can still sign in.
- Staff cancel from the list on the same console page (**Cancel**, with a fresh code),
  before or after approval. A request cancelled before approval sends the customer nothing.
  Cancel at once if the customer says they did not ask for it, and escalate.

## 5. What is recorded

Every request, approval, refusal, cancel and completion is in the audit log
(`identity.mfa_reset_*`), with both staff members, the checks and the ticket reference.
The console list shows the last 30 days with addresses masked.
