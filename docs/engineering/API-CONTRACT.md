# API contract

The rules every PaxofiCloud HTTP route keeps, what each customer route takes and answers, and every error code. It implements the "Internal & External API Contract Specification v1.0" in Notion.

`tests/Unit/Docs/ApiContractTest.php` compares the tables with the code, and `tests/Integration/TenantIsolationRouteTest.php` compares them with real answers. A route, answer field or error code that is not here fails the build. The "Takes" column is compared only for the requests the tests send, so check the controller for a rarely used field.

## 1. The four surfaces

| Surface | Path | Who calls it | How it is protected |
| --- | --- | --- | --- |
| Customer API | `/api/v1/…` | Our own website and portal | Session cookie, role, CSRF token, `origin` |
| Staff API | `/admin-api/v1/…` | Our own staff console | Staff session on the staff host only, permission, CSRF token, `origin` |
| Webhooks | `/webhooks/…` | Payment gateways and email providers | Signature or credentials of that provider |
| Health | `/health/live`, `/health/ready` | Docker, the proxy, monitoring | No data: a status only |

There is no public API for other companies and there are no API keys for customers. Offering one needs its own design and threat model.

## 2. Rules for every customer route

**Format.** Requests and answers are JSON in UTF-8. A `GET` takes its input from the query string, a `POST` from one JSON object. Most routes refuse unknown fields, so a new optional field is sent only after the server knows it. Field names are `snake_case`. IDs are opaque lower-case hexadecimal text: compare them, never read meaning into them.

**Money** is a whole number of the smallest unit (kobo or cents) beside a `currency` of `NGN` or `USD`. Tax rates are basis points: `750` is 7.5%.

**Time** is UTC in ISO 8601.

**Who may call.** `public` needs no session. `signed in` needs a session and reaches only the person's own things. Anything else is a permission of the person's role in the account (THREAT-MODEL-IDENTITY §6.33). The account always comes from the session. No route takes an account ID, and another account's object answers exactly as one that does not exist.

**Writes** need three things: `origin` equal to the portal's address, `content-type: application/json`, and, when signed in, the session's `x-csrf-token` (from sign-in or `GET /api/v1/auth/session`).

**Sensitive writes** also ask for the password again and, with two-step verification on, a `code` or `recovery_code`.

**Caching.** Answers carry `cache-control: no-store`, except the catalogue (public, 5 minutes) and the domain prices (an `etag`, answered `304` when unchanged).

**Request ID.** Error answers carry a `request_id`. Support uses it to find the log lines.

## 3. Errors

Every refusal is `application/problem+json` (RFC 9457):

```json
{
  "type": "about:blank",
  "title": "Unprocessable Content",
  "status": 422,
  "code": "validation_failed",
  "errors": { "phone": "invalid" },
  "request_id": "d328ce45-4d859c3a-1f155525-777c779e"
}
```

- Decide on `code`, never on `title` or `detail`: those are words for people and may change.
- `errors` names the wrong fields. `detail` is present only when there is something to add.
- `429` carries `retry-after` in seconds.
- An error never contains a secret, a database message or a provider's own text.

## 4. Repeating a request safely

Five routes make an order or a payment and need an `idempotency-key` header, a new random value for each thing the customer decides to do:

- `POST /api/v1/checkout/orders`
- `POST /api/v1/payments`
- `POST /api/v1/credit/top-ups`
- `POST /api/v1/domains/renewal`
- `POST /api/v1/domains/transfer-in`

The first answer is `201`. The same key with the same request answers `200` with the same result and makes nothing new. The same key with a different request is `idempotency_key_reused`. After a timeout, repeat with the same key.

Other writes about money are safe in their own way: `POST /api/v1/payments/credit` pays an invoice once, `POST /api/v1/hosting/change/confirm` works once per change, and `POST /api/v1/hosting/comeback` makes one invoice.

## 5. Work that finishes later

`202` means "accepted", never "done". The answer shows the request as open, and the result is read again from the matching `GET`:

| Asked with | Read the result from |
| --- | --- |
| `POST /api/v1/domains/check` | `GET /api/v1/domains/check` |
| `POST /api/v1/payments/check` | `GET /api/v1/payments/detail` |
| `POST /api/v1/hosting/change` | `GET /api/v1/hosting/change` |
| `POST /api/v1/hosting/open` | `POST /api/v1/hosting/open/result` |
| `POST /api/v1/domains/privacy`, `POST /api/v1/domains/nameservers` | `GET /api/v1/domains` |
| `POST /api/v1/domains/lock`, `POST /api/v1/domains/transfer-code` | `GET /api/v1/domains/transfer-out` |
| `POST /api/v1/domains/contact` | `GET /api/v1/domains/contact` |
| the `POST /api/v1/domains/dns/…` writes | `GET /api/v1/domains/dns` |
| `POST /api/v1/credit/transfer-account` | `GET /api/v1/credit/transfer-account` |

A paid order is the same: `paid` is not `fulfilled`. Only the gateway's own confirmation marks an invoice paid. The page a customer returns to after paying proves nothing.

Four `202` answers are only words for the customer, on purpose: registering, resending the confirmation, asking for a password reset and linking an existing domain. They answer the same whether or not the address or domain is known.

Two more finish elsewhere: a new email address counts once the link sent to it is opened (`POST /api/v1/auth/email-change/confirm`), and a confirmed existing domain shows up in `GET /api/v1/domains`.

## 6. Lists

`page` runs from 1 to 9999. `GET /api/v1/orders` says `has_more` and reads a bad page as page 1. `GET /api/v1/domains` says `more` and refuses a bad page. The other lists are short and come whole.

## 7. Customer routes

"Takes" and "Answers with" name the top-level fields. The exact checks of each field are in the controller and its use case.

| Route | Access | Takes | Status | Answers with |
| --- | --- | --- | --- | --- |
| `POST /api/v1/auth/register` | public | `full_name`, `email`, `phone`, `password`, `accept_terms`, `turnstile_token` | 202 | `status` |
| `POST /api/v1/auth/verify-email` | public | `token` | 200 | `status` |
| `POST /api/v1/auth/resend-verification` | public | `email`, `turnstile_token` | 202 | `status` |
| `POST /api/v1/auth/password-reset/request` | public | `email`, `turnstile_token` | 202 | `status` |
| `POST /api/v1/auth/password-reset` | public | `token`, `password` | 200 | `status` |
| `POST /api/v1/auth/email-change/confirm` | public | `token` | 200 | `status` |
| `POST /api/v1/auth/email-change/revert` | public | `token` | 200 | `status` |
| `POST /api/v1/auth/mfa-reset/cancel` | public | `token` | 200 | `status` |
| `GET /api/v1/auth/challenge` | public | nothing | 200 | `turnstile_site_key` |
| `POST /api/v1/auth/sign-in` | public | `email`, `password`, `turnstile_token` | 200 | `status`, `csrf_token` |
| `POST /api/v1/auth/sign-in/mfa` | public | `code` or `recovery_code` | 200 | `status`, `csrf_token` |
| `GET /api/v1/catalogue` | public | nothing | 200 | `currencies`, `products` |
| `GET /api/v1/domains/search` | public | `name`, `tld` | 200 | `name`, `results`, `ideas`, `ideas_shown` |
| `GET /api/v1/domains/prices` | public | `q`, `category`, `page` | 200, 304 | `featured`, `categories`, `total`, `page`, `page_size`, `rows` |
| `POST /api/v1/domains/check` | public | `domains`, `ideas` | 202 | `id` |
| `GET /api/v1/domains/check` | public | `id` | 200 | `status`, `results` |
| `GET /api/v1/abuse-reports` | public | nothing | 200 | `open` |
| `POST /api/v1/abuse-reports` | public | `kind`, `address`, `details`, `name`, `email`, `turnstile_token` | 201 | `reference` |
| `GET /api/v1/auth/session` | signed in | nothing | 200 | `identity`, `csrf_token`, `role`, `permissions` |
| `POST /api/v1/auth/sign-out` | signed in | nothing | 204 | nothing |
| `GET /api/v1/account/mfa` | signed in | nothing | 200 | `totp_enabled`, `recovery_codes_left` |
| `POST /api/v1/account/mfa/totp/setup` | signed in | `password` | 200 | `secret`, `otpauth_uri` |
| `POST /api/v1/account/mfa/totp/confirm` | signed in | `code` | 200 | `status`, `recovery_codes` |
| `POST /api/v1/account/mfa/recovery-codes` | signed in | `password` | 200 | `recovery_codes` |
| `POST /api/v1/account/mfa/disable` | signed in | `password`, `code` or `recovery_code` | 200 | `status` |
| `GET /api/v1/account/activity` | signed in | nothing | 200 | `events` |
| `GET /api/v1/notifications` | signed in | nothing | 200 | `notifications`, `unread` |
| `POST /api/v1/notifications/read` | signed in | `id`, `older` | 200 | `notifications`, `unread` |
| `GET /api/v1/account/sessions` | signed in | nothing | 200 | `sessions` |
| `POST /api/v1/account/sessions/revoke` | signed in | `id`, `password`, `code` or `recovery_code` | 200 | `status` |
| `POST /api/v1/account/sessions/revoke-others` | signed in | `password`, `code` or `recovery_code` | 200 | `status`, `count` |
| `POST /api/v1/account/email` | signed in | `email`, `password`, `code` or `recovery_code` | 202 | `status` |
| `GET /api/v1/account/mfa/reset` | signed in | nothing | 200 | `reset_scheduled_for` |
| `POST /api/v1/account/mfa/reset/cancel` | signed in | nothing | 200 | `status` |
| `GET /api/v1/orders` | orders.view | `page` | 200 | `orders`, `page`, `has_more` |
| `GET /api/v1/orders/detail` | orders.view | `id` | 200 | `order` |
| `GET /api/v1/domains` | domains.view | `page` | 200 | `domains`, `page`, `more` |
| `GET /api/v1/orders/invoice` | billing.view | `id` | 200 | `invoice` |
| `GET /api/v1/orders/invoice/pdf` | billing.view | `id` | 200 | a PDF file |
| `GET /api/v1/orders/credit-note/pdf` | billing.view | `id` | 200 | a PDF file |
| `GET /api/v1/account/billing` | billing.view | nothing | 200 | `details`, `currency`, `currency_locked`, `tax`, `credit`, `credit_on_hold`, `countries` |
| `GET /api/v1/payments/options` | billing.view | `order_id` | 200 | `invoice_number`, `status`, `amount`, `currency`, `payable`, `gateways`, `fees`, `credit` |
| `GET /api/v1/payments/detail` | billing.view | `id` | 200 | `payment` |
| `POST /api/v1/payments` | payments.make | `order_id`, `gateway` | 201, 200 | `payment_id` |
| `POST /api/v1/payments/credit` | payments.make | `order_id` | 200 | `paid` |
| `POST /api/v1/payments/check` | payments.make | `payment_id` | 202 | `payment` |
| `GET /api/v1/credit/top-ups/options` | payments.make | `amount` | 200 | `enabled`, `currency`, `credit`, `on_hold`, `minimum`, `maximum`, `gateways`, `fees` |
| `GET /api/v1/credit/top-ups` | billing.view | nothing | 200 | `top_ups` |
| `POST /api/v1/credit/top-ups` | payments.make | `amount`, `gateway` | 201, 200 | `payment_id` |
| `GET /api/v1/credit/transfer-account` | payments.make | nothing | 200 | `enabled`, `state`, `account_number`, `account_name`, `bank_name`, `currency_ok` |
| `POST /api/v1/credit/transfer-account` | payments.make | `{}` | 202 | `state` |
| `GET /api/v1/cart` | orders.place | nothing | 200 | `lines`, `total`, `hosting` |
| `POST /api/v1/cart/domains` | orders.place | `domain` | 200 | `lines`, `total`, `hosting` |
| `POST /api/v1/cart/remove` | orders.place | `id` | 200 | `lines`, `total`, `hosting` |
| `GET /api/v1/hosting/plans` | orders.place | nothing | 200 | `available`, `plans`, `domains` |
| `POST /api/v1/cart/hosting` | orders.place | `plan`, `cycle`, `domain`, `source` | 200 | `lines`, `total`, `hosting` |
| `GET /api/v1/hosting/domain-proof` | orders.place | `domain` | 200 | `proof` |
| `POST /api/v1/hosting/domain-proof` | orders.place | `domain`, `check` | 200 | `proof` |
| `GET /api/v1/hosting/services` | hosting.view | nothing | 200 | `services` |
| `GET /api/v1/hosting/change` | hosting.manage | `service_id` | 200 | `plan`, `cycle`, `currency`, `price`, `paid_until`, `days_left`, `problem`, `plans`, `terms_version`, `change` |
| `POST /api/v1/hosting/change` | hosting.manage | `service_id`, `plan` | 202 | `change` |
| `POST /api/v1/hosting/change/confirm` | hosting.manage | `service_id`, `change`, `pay`, `credit`, `accept_terms` | 200 | `order_id`, `invoice_number` |
| `POST /api/v1/hosting/renewal` | hosting.manage | `service_id`, `renew` | 200 | `renews` |
| `GET /api/v1/hosting/renewal-credit` | payments.make | nothing | 200 | `credit`, `terms_version`, `services` |
| `POST /api/v1/hosting/renewal-credit` | payments.make | `service_id`, `enabled`, `accept_terms` | 200 | `enabled` |
| `GET /api/v1/hosting/comeback` | payments.make | `service_id` | 200 | `plan`, `cycle`, `price`, `tax`, `total`, `currency`, `kept_until`, `pay_days` |
| `POST /api/v1/hosting/comeback` | payments.make | `service_id`, `total` | 200 | `status` |
| `POST /api/v1/hosting/open` | hosting.manage | `service_id`, `app` | 202 | `request`, `key` |
| `POST /api/v1/hosting/open/result` | hosting.manage | `request`, `key` | 200 | `state`, `url`, `code` |
| `POST /api/v1/checkout/review` | orders.place | nothing | 201 | `id`, `status`, `expires_at`, `currency`, `lines`, `hosting`, `subtotal`, `tax`, `total`, `blocked`, `confirm_billing_country`, `billing_country`, `terms_version`, `auto_renew` |
| `GET /api/v1/checkout/review` | orders.place | `id` | 200 | `id`, `status`, `expires_at`, `currency`, `lines`, `hosting`, `subtotal`, `tax`, `total`, `blocked`, `confirm_billing_country`, `billing_country`, `terms_version`, `auto_renew` |
| `POST /api/v1/checkout/orders` | orders.place | `review_id`, `accept_terms`, `contact_consent`, `confirm_billing_country`, `whois_public`, `whois_public_consent` | 201, 200 | `order_id`, `order_number`, `invoice_number`, `status` |
| `POST /api/v1/orders/cancel` | orders.cancel | `order_id` | 200 | `order` |
| `POST /api/v1/domains/privacy` | domains.manage | `domain_id`, `privacy`, `consent` | 202 | `domain` |
| `POST /api/v1/domains/nameservers` | domains.manage | `domain_id`, `nameservers`, `password`, `code` or `recovery_code` | 202 | `domain` |
| `POST /api/v1/domains/restore` | domains.manage | `domain_id` | 201, 200 | `domain`, `replayed` |
| `GET /api/v1/domains/renewal` | domains.view | `domain_id` | 200 | `renewal` |
| `POST /api/v1/domains/renewal` | orders.place | `domain_id`, `accept_terms` | 201, 200 | `order_id`, `order_number`, `invoice_number`, `status` |
| `GET /api/v1/domains/transfer-in` | orders.place | `domain` | 200 | `transfer` |
| `POST /api/v1/domains/transfer-in` | orders.place | `domain`, `auth_code`, `privacy`, `public_consent`, `accept_terms`, `contact_consent` | 201, 200 | `order_id`, `order_number`, `invoice_number`, `status` |
| `GET /api/v1/domains/transfer-out` | domains.view | `domain_id` | 200 | `transfer_out` |
| `POST /api/v1/domains/lock` | domains.manage | `domain_id`, `locked`, `password`, `code` or `recovery_code` | 202 | `transfer_out` |
| `POST /api/v1/domains/transfer-code` | domains.manage | `domain_id`, `password`, `code` or `recovery_code` | 202 | `transfer_out` |
| `GET /api/v1/domains/contact` | domains.manage | `domain_id` | 200 | `contact`, `countries` |
| `POST /api/v1/domains/contact` | domains.manage | `domain_id`, `contact`, `contact_consent`, `password`, `code` or `recovery_code` | 202 | `contact` |
| `GET /api/v1/domains/transfers` | domains.view | nothing | 200 | `transfers` |
| `POST /api/v1/domains/existing` | domains.manage | `domain` | 202 | `claim_id` |
| `POST /api/v1/domains/existing/code` | domains.manage | `claim_id`, `code` | 202 | `status` |
| `GET /api/v1/domains/auto-renew` | domains.view | `page` | 200 | `auto_renew` |
| `POST /api/v1/domains/auto-renew` | payments.make | `domain_id`, `enabled`, `accept_terms` | 200 | `domain_id`, `enabled`, `changed` |
| `GET /api/v1/domains/dns` | domains.view | `domain_id` | 200 | `zone` |
| `POST /api/v1/domains/dns/records` | domains.manage | `domain_id`, `name`, `type`, `ttl`, `value`, `priority`, `weight`, `port`, `flags`, `tag` | 202 | `zone` |
| `POST /api/v1/domains/dns/records/update` | domains.manage | `domain_id`, `record_id`, `name`, `type`, `ttl`, `value`, `priority`, `weight`, `port`, `flags`, `tag` | 202 | `zone` |
| `POST /api/v1/domains/dns/records/delete` | domains.manage | `domain_id`, `record_id` | 202 | `zone` |
| `POST /api/v1/domains/dns/email/preview` | domains.manage | `domain_id`, `provider` and that provider's settings | 200 | `email` |
| `POST /api/v1/domains/dns/email` | domains.manage | `domain_id`, `provider` and that provider's settings, `plan`, `replace` | 202 | `zone` |
| `POST /api/v1/domains/dns/hosting/preview` | domains.manage | `domain_id`, `mail` | 200 | `hosting` |
| `POST /api/v1/domains/dns/hosting` | domains.manage | `domain_id`, `mail`, `plan`, `replace` | 202 | `zone` |
| `GET /api/v1/domains/outside` | domains.view | nothing | 200 | `can_add`, `can_transfer`, `limit`, `nameservers`, `domains` |
| `POST /api/v1/domains/outside` | domains.manage | `domain` | 200 | `can_add`, `can_transfer`, `limit`, `nameservers`, `domains` |
| `POST /api/v1/domains/outside/check` | domains.manage | `id` | 200 | `can_add`, `can_transfer`, `limit`, `nameservers`, `domains` |
| `POST /api/v1/domains/outside/remove` | domains.manage | `id` | 200 | `can_add`, `can_transfer`, `limit`, `nameservers`, `domains` |
| `GET /api/v1/support/tickets` | support.view | nothing | 200 | `tickets`, `services` |
| `GET /api/v1/support/tickets/detail` | support.view | `id` | 200 | `ticket`, `messages` |
| `POST /api/v1/support/tickets` | support.manage | `department`, `priority`, `subject`, `message`, `service_type`, `service_id` | 201 | `ticket`, `messages` |
| `POST /api/v1/support/tickets/reply` | support.manage | `id`, `message` | 200 | `ticket`, `messages` |
| `POST /api/v1/support/tickets/close` | support.manage | `id` | 200 | `ticket`, `messages` |
| `POST /api/v1/account/billing` | account.billing_details | `full_name`, `company`, `address_line1`, `address_line2`, `city`, `region`, `postcode`, `country`, `phone`, `tin` | 200 | `details`, `currency`, `currency_locked`, `tax`, `credit`, `credit_on_hold`, `countries` |

`POST /api/v1/auth/sign-in` answers `signed_in` with a `csrf_token`, or `mfa_required` without one.

## 8. Error codes

An unexpected HTTP error raised by the framework answers `http_` and its status.

| Code | Status | Meaning |
| --- | --- | --- |
| `abuse_form_closed` | 409 | The abuse report form is off; the page shows the email address. |
| `account_role_forbidden` | 403 | The person's role in the account does not have the permission this route needs. |
| `account_unavailable` | 403, 409 | The account cannot sign in, or cannot change its email address, at the moment. |
| `already_hosted` | 422 | The domain already has hosting. |
| `already_with_us` | 409 | The domain is already in this account. |
| `auto_renew_unavailable` | 409 | Renewal from credit cannot be turned on for this domain. |
| `below_gateway_minimum` | 422 | The amount is lower than the gateway accepts. |
| `billing_country_confirmation_required` | 422 | The visitor's country differs from the billing country; confirm it. |
| `billing_details_required` | 409, 422 | The billing details are missing. Top-ups answer 409, orders 422. |
| `billing_postcode_required` | 422 | The billing details have no postcode. |
| `body_too_large` | 413 | The body is over the size limit. |
| `cart_empty` | 422 | There is nothing to check out. |
| `cart_full` | 422 | The cart holds as many items as it can. |
| `cart_too_large` | 422 | The cart has more items than one order may have. |
| `challenge_required` | 403 | The bot check was missing or not passed. |
| `challenge_unavailable` | 503 | The bot check cannot be made now; try again. |
| `checkout_busy` | 429 | Another order of this account is being placed; try again shortly. |
| `code_not_accepted` | 422 | The code is wrong, too old, or belongs to no open request. |
| `contact_consent_required` | 422 | The customer must agree that the contact details go to the registrar. |
| `contact_support` | 409 | This change has to be made by our staff. |
| `contacts_change_pending` | 409 | A contact change is already running. |
| `contacts_change_unavailable` | 409 | The contact cannot be changed now. |
| `contacts_unchanged` | 409 | The contact is already the same. |
| `credit_limit` | 409 | The top-up would hold more credit than allowed. |
| `credit_not_enough` | 409 | The credit does not cover the invoice. |
| `credit_on_hold` | 409 | Staff have put the account's credit on hold. |
| `csrf_token_invalid` | 403 | The `x-csrf-token` header is missing or wrong. |
| `dns_cname_conflict` | 409 | A CNAME cannot share its name with another record. |
| `dns_email_confirm_removal` | 409 | Setting up removes records; send `replace` to agree. |
| `dns_email_plan_changed` | 409 | The records changed since the preview; preview again. |
| `dns_record_duplicate` | 409 | The same record exists. |
| `dns_record_not_found` | 404 | The zone has no such record. |
| `dns_record_unchanged` | 409 | The record is already the same. |
| `dns_spf_multiple` | 409 | The name has more than one SPF record; fix that first. |
| `dns_spf_too_many` | 409 | The SPF record would need more lookups than allowed. |
| `dns_unavailable` | 409 | This zone cannot be edited now. |
| `dns_zone_full` | 409 | The zone holds as many records as it can. |
| `domain_not_allowed` | 422 | We do not host this domain name, or keep its DNS. |
| `domain_not_found` | 404 | The account has no such domain. Another account's domain answers the same. |
| `domain_not_in_cart` | 422 | Hosting was asked for a new domain that is not in the cart. |
| `domain_not_yours` | 422 | Hosting was asked for a domain the account does not have. |
| `domain_suspended` | 409 | The domain is suspended. |
| `domain_unproven` | 422 | The customer has not yet proved the domain is theirs. |
| `email_change_cooldown` | 409 | The email address was changed a short time ago. |
| `email_change_link_invalid` | 400 | The link was used or has run out. |
| `email_not_verified` | 403 | The email address must be confirmed before signing in. |
| `email_unavailable` | 409 | This email address cannot be used. |
| `email_unconfirmed` | 409 | The email address must be confirmed first. |
| `gateway_unavailable` | 422 | This payment method is not available. |
| `hosting_not_ready` | 409 | The domain has no active hosting to point to. |
| `hosting_unavailable` | 422 | Hosting is not on sale. |
| `idempotency_key_invalid` | 400 | The `idempotency-key` header is missing or malformed. |
| `idempotency_key_reused` | 409 | The key was used before for a different request. |
| `internal_error` | 500 | Something failed on our side. `request_id` finds it in the logs. |
| `invalid` | 422 | The domain name of an existing-domain request is not usable. |
| `invalid_credentials` | 401 | The email address or password is wrong. It never says which. |
| `invalid_domain` | 422 | This is not a domain name we can use. |
| `invalid_name` | 400, 422 | The name, search or page is not usable. |
| `invoice_expired` | 409 | The invoice's payment time is over. |
| `invoice_not_found` | 404 | The account has no such invoice. |
| `invoice_not_payable` | 409 | The invoice is paid or closed. |
| `invoice_pdf_unavailable` | 503 | The PDF cannot be made now; try again. |
| `json_required` | 415 | A write must send `content-type: application/json`. |
| `line_not_found` | 404 | The cart has no such item. |
| `lock_unchanged` | 409 | The transfer lock is already set that way. |
| `malformed_json` | 400 | The body is not a JSON object. |
| `malformed_request` | 400 | A field is missing, unknown or of the wrong type. |
| `method_not_allowed` | 405 | The path exists, but not with this method. |
| `mfa_already_enabled` | 409 | Two-step verification is already on. |
| `mfa_not_enabled` | 409 | Two-step verification is off. |
| `mfa_reset_link_invalid` | 400 | The link was used or has run out. |
| `mfa_reset_not_found` | 404 | No reset of two-step verification is planned. |
| `mfa_ticket_invalid` | 401 | The first sign-in step has run out; start again. |
| `mfa_unavailable` | 503 | Two-step verification cannot be checked now. |
| `nameserver_needs_glue` | 422 | A nameserver under the domain itself needs an address record at the registry. |
| `nameservers_change_pending` | 409 | A nameserver change is already running. |
| `nameservers_change_unavailable` | 409 | The nameservers cannot be changed now. |
| `nameservers_unchanged` | 409 | The nameservers are already the same. |
| `not_account_owner` | 403 | Only the account's owner may do this. |
| `not_for_sale` | 422 | This name cannot be bought here. |
| `not_found` | 404 | The account has no such document. |
| `not_permitted` | 403 | The person may not do this in this account. |
| `not_signed_in` | 401 | There is no valid session. |
| `notification_not_found` | 404 | The person has no such notification. |
| `order_not_cancellable` | 409 | The order is paid or closed. |
| `order_not_found` | 404 | The account has no such order. |
| `origin_not_allowed` | 403 | A write must come from the portal's own `origin`. |
| `outside_dns_closed` | 409 | Domains registered elsewhere cannot be added now. |
| `outside_exists` | 409 | The account has added that domain already. |
| `outside_limit` | 409 | The account has as many domains registered elsewhere as it may. |
| `outside_own_domain` | 409 | The domain is registered with us in this account. |
| `outside_subdomain` | 422 | Only a whole domain can be added, not a part of one. |
| `outside_suspended` | 409 | Staff suspended the domain's DNS. |
| `owner_or_admin_only` | 403 | Only an owner or admin of the account may do this. |
| `payment_in_progress` | 409 | A payment for this order is still open. |
| `payment_not_found` | 404 | The account has no such payment. |
| `period_over` | 409 | The time to get the hosting back is over. |
| `plan_change_busy` | 409 | Another change of this hosting is running; try again. |
| `plan_change_not_ready` | 409 | The change has no price yet, or is closed. |
| `plan_change_pending` | 409 | A plan change is already open. |
| `plan_change_unavailable` | 409 | This hosting cannot change to that plan now. |
| `plan_not_for_sale` | 422 | The plan or period is not on sale. |
| `price_changed` | 409 | The price is no longer the one the customer saw; show it again. |
| `privacy_change_pending` | 409 | A privacy change is already running. |
| `privacy_change_unavailable` | 409 | Privacy cannot be changed for this domain. |
| `privacy_unchanged` | 409 | Privacy is already set that way. |
| `proof_not_found` | 404 | No proof of ownership was started for this domain. |
| `recent_email_change` | 409 | The email address changed recently; wait before this change. |
| `recent_sign_in_recovery` | 409 | The sign-in was recovered recently; wait before this change. |
| `recently_linked` | 409 | The domain was linked to the account recently; wait before this change. |
| `renewal_busy` | 429 | Another renewal of this domain is being placed; try again shortly. |
| `renewal_off` | 409 | Renewal is turned off for this hosting. |
| `renewal_paid` | 409 | The next period is already paid. |
| `renewal_payment_pending` | 409 | A renewal payment is still open. |
| `renewal_pending` | 409 | A renewal of this domain is already open. |
| `renewal_term_limit` | 422 | The registry does not allow a later end date. |
| `renewal_unavailable` | 422 | This domain cannot be renewed here now. |
| `renewal_window_closed` | 422 | It is too late to renew this domain. |
| `reset_link_invalid` | 400 | The link was used or has run out. |
| `restore_not_offered` | 409 | This domain cannot be restored. |
| `review_blocked` | 422 | An item in the review cannot be ordered. |
| `review_not_found` | 404 | The review does not exist or has run out. |
| `review_pending` | 409 | The review is still being checked. |
| `route_not_found` | 404 | There is no such route. |
| `service_not_active` | 409 | The hosting is not active. |
| `service_not_found` | 404 | The account has no such hosting. |
| `service_unavailable` | 503 | A part we need is down; try again. |
| `session_not_found` | 404 | The person has no such session. |
| `term_ending` | 409 | The paid period is about to end; renew first. |
| `terms_not_accepted` | 422 | The customer must accept the terms. |
| `throttled` | 429 | Too many PDF downloads. |
| `ticket_full` | 409 | The support ticket has as many messages as it may; open a new one. |
| `ticket_not_found` | 404 | The account has no such support ticket. |
| `too_many_attempts` | 429 | Too many tries at something that is guarded. |
| `too_many_open_attempts` | 409 | The invoice has as many open payments as allowed. |
| `too_many_open_tickets` | 409 | The account has as many open support tickets as it may. |
| `too_many_requests` | 429 | Too many requests in a period. |
| `top_up_amount` | 422 | The amount is outside the limits. |
| `top_up_off` | 409 | Top-ups are turned off. |
| `transfer_account_exists` | 409 | The account already has a transfer account, or one is on its way. |
| `transfer_accounts_off` | 409 | New bank transfer account numbers are switched off. |
| `transfer_busy` | 429 | Another transfer of this name is being placed; try again shortly. |
| `transfer_currency` | 409 | Bank transfer accounts take naira only; the account bills in another currency. |
| `transfer_out_pending` | 409 | A lock change or transfer code is already on its way. |
| `transfer_out_unavailable` | 409 | The lock or code of this domain cannot be changed now. |
| `transfer_pending` | 409 | The name already has an open transfer. |
| `transfer_unavailable` | 422 | This name cannot be transferred here. |
| `two_step_required` | 403 | Name servers, unlock, transfer code and owner contact need two-step verification on, unless staff allow password-only changes (PV-393, PV-394). |
| `unknown_extension` | 422 | We do not know this extension. |
| `use_sign_out` | 409 | The current session is ended with sign-out. |
| `validation_failed` | 422 | Fields are wrong; `errors` names each one. |
| `verification_link_invalid` | 400 | The link was used or has run out. |
| `whois_choice_invalid` | 422 | The privacy choice does not fit this name. |
| `whois_consent_required` | 422 | The customer must agree to publish the contact details. |
| `whois_privacy_unavailable` | 422 | Privacy is not offered for this extension. |

## 9. Example: from cart to paid

1. `POST /api/v1/cart/domains` with `{"domain": "example.com"}` answers `200` and the cart.
2. `POST /api/v1/checkout/review` with `{}` answers `201`. While `status` is not final, read `GET /api/v1/checkout/review?id=…`.
3. `POST /api/v1/checkout/orders` places the order:

   ```http
   POST /api/v1/checkout/orders
   content-type: application/json
   idempotency-key: <a new random value>
   x-csrf-token: …

   {"review_id": "…", "accept_terms": true, "contact_consent": true}
   ```

   ```json
   {"order_id": "…", "order_number": "…", "invoice_number": "…", "status": "pending_payment"}
   ```

   If the price moved, the answer is `409 price_changed` and nothing is ordered: make a new review.
4. `GET /api/v1/payments/options?order_id=…` lists the ways to pay.
5. `POST /api/v1/payments` with `{"order_id": "…", "gateway": "paystack"}` and a new key answers `201` and a `payment_id`.
6. `GET /api/v1/payments/detail?id=…` gives the `checkout_url` once the gateway has made it. The customer pays there.
7. The gateway's webhook reaches us, we ask the gateway itself, and only then is the invoice paid. `GET /api/v1/orders/detail?id=…` shows the order go on to `fulfilled`.

## 10. Staff API

The same format, errors and write rules. In addition:

- It exists only on the staff host. On any other host every path answers `404 not_found`.
- `src/Http/Admin/AdminRoutes.php` is the list of routes with the permission of each. `tests/Unit/Http/Admin/AdminRouteCoverageTest.php` holds a second copy, so a changed permission is always seen in review.
- A missing permission is `403 permission_denied`.
- Risky actions take a fresh `code`; the riskiest need a second member of staff (THREAT-MODEL-IDENTITY).

Its error codes are not in the table above: only our own console, released together with the server, reads them.

## 11. Webhooks

| Route | Proof of the sender |
| --- | --- |
| `POST /webhooks/paystack` | Signature over the raw body |
| `POST /webhooks/flutterwave` | Secret `verif-hash` header |
| `POST /webhooks/email/brevo` | Credentials |
| `POST /webhooks/email/postmark` | Credentials |
| `POST /webhooks/email/resend` | Signature |

- A good call answers `200 {"received": true}`; a repeated event changes nothing the second time.
- Refusals: `webhook_malformed` 400, `webhook_signature_invalid` 401 (payments), `webhook_credentials_invalid` 401 (email), `not_found` 404 for an email provider that is not set up, `rate_limited` 429 (email), `webhook_unavailable` 503 (payments).
- A payment webhook is a hint to look, not proof of payment: we verify each payment with the gateway (THREAT-MODEL-PAYMENTS).

## 12. Changing the contract

- Adding a route, an optional input or an answer field is allowed at any time. Clients must ignore answer fields they do not know.
- Removing or renaming a field, changing its type or meaning, making an input required, or changing the status of an existing code breaks the contract. It needs either both forms for a time or a new `/api/v2` route beside the old one. An open browser tab still runs the older portal just after a release.
- Every change updates this page in the same pull request; the tests fail otherwise.

## 13. Known unevenness

Kept as they are, because changing them would break open portal pages for no gain to customers:

- `has_more` in orders but `more` in domains.
- `malformed_json` on the sign-in and account routes but `malformed_request` elsewhere for the same mistake.
- `too_many_attempts`, `too_many_requests` and `throttled` all mean `429`; treat them alike.
- Domain renewal, transfer and privacy say `not_permitted`, billing and checkout say `not_account_owner`.
