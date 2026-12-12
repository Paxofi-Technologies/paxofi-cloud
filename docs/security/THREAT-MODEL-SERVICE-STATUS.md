# Threat Model — Service status (is an outside API down right now?)

| | |
|---|---|
| Epics | OPS monitoring, INT-02 registrar, PAY gateways, notifications |
| Method | STRIDE per element of the data-flow diagram |
| Requirements | ACC-005 (`reports.view`), SEC-012 (outbound calls only to allow-listed hosts) |
| Standard | OWASP ASVS 5.0, Level 2 (status data holds no secrets or customer data) |
| Status | Written **before** its code (12 Dec 2026). Builds on THREAT-MODEL-PROVIDER-CONNECTIONS.md (PC-6 worker split) and THREAT-MODEL-DOMAIN-SEARCH.md (DS-29 to DS-31: lookup health and self-test, which stay where they are). |

## 1. Scope

Staff need one page that answers "is any outside service down at the moment?",
without reading logs. The services are the APIs the platform calls over HTTPS:

- **Registrars:** DomainNameAPI, go54, Namecheap, Dynadot, Spaceship.
- **Payments:** Paystack, Flutterwave.
- **Email:** Brevo, Resend, Postmark.
- **Other:** exchange rates (ExchangeRate-API), Cloudflare Turnstile, Have I Been Pwned (breached passwords), the IANA RDAP directory. (The Hetzner adapter is not wired into a worker yet; it joins the list when it is.)

Domain lookups (the hundreds of RDAP and WHOIS servers, and DNS) are not
repeated here: they already have the lookup health table and the daily
self-test (DS-29 to DS-31), and the new page links to them. An SMTP relay
(E-13) is not an HTTPS API and is out of scope for now.

This model covers:

- **Recording real calls.** Every HTTPS call to a listed service records its outcome as it happens.
- **The Service status page,** read-only, in the admin console.
- **Check now.** A button that asks the provider worker to try to reach every service at once.

Out of scope: alerting staff by email when a service goes down. That is a
follow-up (SS-R2).

## 2. Assets

| Asset | Why it matters |
|---|---|
| Provider credentials | Must never reach the status data, the page, a log or the check |
| What customers do | URLs of outbound calls can carry domain names, payment references or password-hash prefixes; none of that may be kept |
| Availability of real calls | Recording must never slow down or break a payment, a registration or an email |
| Trust in the page | A wrong "working" hides an outage; a wrong "down" sends staff chasing nothing |

## 3. Data flow and trust boundaries

```
php / mail-worker / provider-worker / payments-worker
   adapter ──▶ MonitoredTransport(service) ──▶ ProviderHttpClient ──HTTPS──▶ provider API
                    │ outcome class, HTTP code, ms (no URL, no body, no headers)
                    ▼
                 Redis (data network)  ◀── one Lua script per call, errors ignored

Staff browser ──(Cloudflare Access + staff session + reports.view)──▶ php: GET service status
                                                                   └─▶ POST check now (CSRF, rate limit) ─▶ Redis run state
provider-worker: picks up the run, 3 services a loop: DNS (public addresses only) + TLS handshake to the
                 service's fixed host on 443, no HTTP request, no credential ─▶ Redis run state
```

Boundaries:
1. The browser is untrusted.
2. The provider APIs are outside the trust boundary; their answers are classified by HTTP status alone.
3. Redis is shared by the containers on the data network and trusted at the same level as today (DS-29).

## 4. Design decisions

| ID | Decision |
|---|---|
| SS-1 | **Fixed list of services.** A code enum (`MonitoredService`) names each service, its label and its group. Nothing else is recorded or shown. Each service's host comes from the adapter's own `endpoint()`, so the page and the check can never be pointed at another host (SEC-012). |
| SS-2 | **Record outcomes, not content.** A decorator around the transport (`MonitoredTransport`) records, per call: the service, the outcome class, the HTTP status code and the time taken. Outcome classes: `ok` (2xx or 3xx), `answered` (any other 4xx: the service is up and refused that one request), `auth_refused` (401 or 403), `rate_limited` (429), `server_error` (5xx), `no_response` (network, DNS, TLS, timeout, or reply too large). Never the URL, query, body, headers, credential ID or error message. |
| SS-3 | **Recording never gets in the way.** One Redis Lua call per outbound call, after the call returns. Any Redis error is swallowed, and the call's own result or exception is passed back unchanged. Lookup traffic to RDAP servers is not wrapped (DS-29 already counts it). |
| SS-4 | **Bounded storage.** Per service: one hash with the latest call (when, outcome, code, ms), the latest success, the latest failure, and the number of failures in a row; it expires after 30 days. Plus one counter hash per service per hour, which expires after 26 hours. 14 services × 26 hours bounds the key count. |
| SS-5 | **Status rules.** *Down:* 3 or more `no_response` or `server_error` calls in a row. *Access refused:* the latest call was `auth_refused`. *Rate limited:* the latest call was `rate_limited`. *Errors:* 1 or 2 failures in a row, or any failure in the last hour. *Working:* the latest call succeeded and there were no failures in the last hour. *Not used in 24 hours:* no call recorded in that time. The page shows the reason and times, never a guess. |
| SS-6 | **Who can see it.** `GET /admin-api/v1/service-status` needs `reports.view` (Billing, Provisioning Operator, Catalogue, Finance and Super Admin hold it). The response is rebuilt from allow-listed values only: known service keys, known outcome classes, integer codes and times. |
| SS-7 | **Check now.** `POST /admin-api/v1/service-status/check` (`reports.view`, CSRF) starts one shared run. Only one run can be active, and a new one can start no sooner than 60 seconds after the last one started (Redis `SET NX` lock). Per staff member: 5 runs an hour. Every request is audited (`service_status.check_requested`), including refusals. The provider worker checks 3 services per loop, so customer availability checks never wait long. For each service it resolves the fixed host, refuses any non-public address (the ProviderHttpClient rules), and opens a TLS 1.2+ connection to port 443, verifying the certificate for that host. It sends no HTTP request and no credential. It records `reachable` with the time, or `unreachable` with a fixed reason code: `dns`, `non_public`, `connect` or `tls`. The run's results are kept 24 hours and shown to everyone who can see the page. |
| SS-8 | **Honest labels.** The page explains the difference between the two parts. *Recent calls* show what real calls saw, including refused keys. *Check now* only proves the provider worker can reach the service's host and that the certificate is valid. Real calls for email and payments come from their own workers on the same host and network, so a reachable result there is a good proxy, not proof. |

## 5. Threats (STRIDE)

| ID | STRIDE | Threat | Mitigation | Test |
|---|---|---|---|---|
| SS-T1 | I | A credential, URL, customer domain, payment reference or error text is kept in the status data | SS-2: the decorator records class, code and ms only; the rebuilt response carries allow-listed values only (SS-6) | `MonitoredTransportTest` (records nothing from the request), `ServiceStatusTest` |
| SS-T2 | D | Recording slows down or breaks a real call when Redis is slow or down | SS-3: one Lua call after the response; all Redis errors swallowed; the original response or exception is returned unchanged | `MonitoredTransportTest` (failing Redis) |
| SS-T3 | S/T | Check now is turned into an SSRF probe of internal hosts | SS-1 and SS-7: fixed hosts from code, no input from the request except the CSRF token; non-public addresses refused before connecting; port 443 only; no request bytes sent | `ServiceReachabilityTest`, `ServiceCheckTest` |
| SS-T4 | D | Staff (or a stolen session) spam Check now and hammer the providers | SS-7: one shared run at a time, at most one start a minute, 5 an hour per staff member; 3 services per worker loop; a TLS handshake only | `ServiceCheckTest` |
| SS-T5 | E | Staff without `reports.view` see the page or start a check | Admin route table with `AdminRouteCoverageTest`; the permission is checked again in the application service | coverage test, `ServiceStatusTest` |
| SS-T6 | T | A crafted Redis value shows a false status or injects markup | Anything able to write Redis is already trusted (boundary 3); values are validated on read (SS-6), React escapes everything | `ServiceStatusTest` (malformed state is ignored) |
| SS-T7 | R | Nobody can tell who started a check | SS-7 audit with staff ID and request context, refusals included | `ServiceCheckTest` |
| SS-T8 | I | A wrong "working" hides an outage, or a credential-less check is misread as proof that the API works | SS-5 conservative rules (refused keys and rate limits shown as their own states); SS-8 wording on the page | `ServiceStatusTest`, page test |

## 6. Residual risks

| ID | Risk | Why accepted |
|---|---|---|
| SS-R1 | Check now runs from the provider worker, not from the mail or payments worker | Same host and same egress network (deploy compose); real-call recording (SS-2) covers each worker's own view |
| SS-R2 | Nobody is told when a service goes down; staff must open the page | Follow-up: a staff alert when a service turns *Down*, with a cooldown, through the existing staff alert email |
| SS-R3 | A service the platform has not called in 24 hours shows no recent status | Check now covers it; the page says "not used in 24 hours" instead of "working" |

## 7. Review log

| Date | Change | By |
|---|---|---|
| 2026-12-12 | Baseline, written before code | Claude (security engineering) |
