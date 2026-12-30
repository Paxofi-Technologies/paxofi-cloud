# Staff domain-control policy

What PaxofiCloud staff may and may not do to a customer's domain. Approved by the CEO on
22 Dec 2026. The design and threats are in `docs/security/THREAT-MODEL-PROVISIONING.md`
§4.40 (PV-343 to PV-347) and `docs/security/THREAT-MODEL-IDENTITY.md` §6.35 (T-81, T-82).

**The rule:** no member of staff can, alone, move a customer's domain to someone else.
Domains are stolen through insiders and through people who talk support into helping.

## Staff may

| Action | Where | Notes |
|---|---|---|
| Look at orders, domains and their history | Orders | Read only. |
| Retry, approve a price, register again or give up on a customer's own order | Orders → job actions | Works only on what the customer ordered and paid for. |
| Release an order held by the fraud check | Orders | |
| Cancel an unfulfilled order and refund it | Orders, Refunds | Approving a refund is its own permission (see the payments threat model). |
| Turn WHOIS privacy on | Orders, domain | Only on: it protects the customer. |
| Put a domain on abuse hold, and record the registrar's hold | Orders, domain | See `DOMAIN-ABUSE-RUNBOOK.md`. **Lifting** a hold needs a second person. |
| Send a customer's stuck DNS change again | Customer DNS | Sends the customer's own records as they stand; nothing is chosen or edited. Needs a fresh code. |
| Switch the DNS of a domain registered elsewhere off for abuse | Customer DNS | Its records are kept, not edited. Switching it **on** again needs a second person. |
| Ask for a customer's two-step reset | Two-step resets | **A second person must approve it.** See `SUPPORT-TWO-STEP-RESET.md`. |

## Staff never

- Unlock a domain, or see or send its transfer code.
- Change a domain's owner (registrant) contact or its name servers.
- Add, change or delete a customer's DNS records. Staff can read them (Customer DNS).
- Start a transfer out, or move a domain to another account.
- Change a customer's sign-in email or password, or sign in as a customer.
- Use a registrar's own dashboard on a customer's domain for anything but the manual
  abuse hold. Registrar dashboard logins are kept by Security Admins only.

The staff console has no button or route for any of these. A test
(`AdminRouteCoverageTest`) fails if one is added, and lists every staff action on customer
domains, orders and sign-in, so adding one is a reviewed policy change.

The customer does these things themselves, from My domains, with their password and their
second step. Each one emails the owner.

## When a customer cannot get in

| Lost | What the customer does |
|---|---|
| Password | "Forgot your password?" sends a link to the sign-in address. Two-step is still asked. |
| Authenticator app | Use a recovery code. |
| Authenticator app and every recovery code | Support asks for a two-step reset; a **second member approves**; the customer is emailed and has 24 hours to cancel. See `SUPPORT-TWO-STEP-RESET.md`. |
| The sign-in mailbox | The customer recovers the mailbox with their email provider. Staff cannot change the address. |

For **48 hours** after a sign-in email change or a support-led two-step reset, the account
cannot unlock a domain, get a transfer code, change a domain's owner contact or change its
name servers. Do not try to work around this: it gives the real owner time to notice.

## Disputes over who owns a domain

Staff do not decide them. Point the people involved to the registrar's or registry's
dispute process (for example the UDRP for generic domains), and involve counsel.
Keep the domain locked, and on abuse hold if there is fraud.

## Records

Every staff action above is in the audit log with who did it. Two-person actions record
both people.
