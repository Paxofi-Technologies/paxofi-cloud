# Threat Model — Service status (is an outside API down right now?)

| | |
|---|---|
| Epics | OPS monitoring, INT-02 registrar, PAY gateways, notifications |
| Method | STRIDE per element of the data-flow diagram |
| Requirements | ACC-005 (`reports.view`), SEC-012 (outbound calls only to allow-listed hosts) |
| Standard | OWASP ASVS 5.0, Level 2 (status data holds no secrets or customer data) |
| Status | Written **before** its code (12 Dec 2026; down alerts 13 Dec 2026). Builds on THREAT-MODEL-PROVIDER-CONNECTIONS.md (PC-6 worker split) and THREAT-MODEL-DOMAIN-SEARCH.md (DS-29 to DS-31: lookup health and self-test, which stay where they are). |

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

- **Down alerts** (added 13 Dec 2026, SS-9 to SS-13): staff are emailed when a
  service turns *Down*, and once more when it answers again.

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
provider-worker: once a minute asks ns1 to ns3 at their fixed public addresses for the test zone's two records
                 (DNS over UDP port 53, no customer name, no credential) ─▶ Redis (outcome class and ms)
provider-worker: once a minute reads the summaries (SS-4) ─▶ Redis episode and cooldown keys
                 ─▶ email outbox (MySQL) ─▶ mail-worker ─▶ Provisioning Operators and staff managers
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
| SS-4 | **Bounded storage.** Per service: one hash with the latest call (when, outcome, code, ms), the latest success, the latest failure, and the number of failures in a row; it expires after 30 days. Plus one counter hash per service per hour, which expires after 26 hours. The fixed service list × 26 hours bounds the key count. |
| SS-5 | **Status rules.** *Down:* 3 or more `no_response` or `server_error` calls in a row. *Access refused:* the latest call was `auth_refused`. *Rate limited:* the latest call was `rate_limited`. *Errors:* 1 or 2 failures in a row, or any failure in the last hour. *Working:* the latest call succeeded and there were no failures in the last hour. *Not used in 24 hours:* no call recorded in that time. The page shows the reason and times, never a guess. |
| SS-6 | **Who can see it.** `GET /admin-api/v1/service-status` needs `reports.view` (Billing, Provisioning Operator, Catalogue, Finance and Super Admin hold it). The response is rebuilt from allow-listed values only: known service keys, known outcome classes, integer codes and times. |
| SS-7 | **Check now.** `POST /admin-api/v1/service-status/check` (`reports.view`, CSRF) starts one shared run. Only one run can be active, and a new one can start no sooner than 60 seconds after the last one started (Redis `SET NX` lock). Per staff member: 5 runs an hour. Every request is audited (`service_status.check_requested`), including refusals. The provider worker checks 3 services per loop, so customer availability checks never wait long. For each service it resolves the fixed host, refuses any non-public address (the ProviderHttpClient rules), and opens a TLS 1.2+ connection to port 443, verifying the certificate for that host. It sends no HTTP request and no credential. It records `reachable` with the time, or `unreachable` with a fixed reason code: `dns`, `non_public`, `connect` or `tls`. The run's results are kept 24 hours and shown to everyone who can see the page. |
| SS-8 | **Honest labels.** The page explains the difference between the two parts. *Recent calls* show what real calls saw, including refused keys. *Check now* only proves the provider worker can reach the service's host and that the certificate is valid. Real calls for email and payments come from their own workers on the same host and network, so a reachable result there is a good proxy, not proof. |
| SS-9 | **Detection off the call path.** The provider worker reads the service summaries (SS-4) at most once a minute and applies the SS-5 rules. Nothing is added to the real calls, so SS-3 still holds. Only *Down* (3 or more `no_response` or `server_error` calls in a row) raises an alert; the other states stay on the page (SS-R5). |
| SS-10 | **One alert per outage.** An outage is an *episode*: a Redis key per service (`SET NX`, 7-day expiry) created when the service is first seen *Down*. Only the call that creates it can send the down alert, and only if it also claims the service's 6-hour cooldown key (`SET NX`) and the shared limit of 10 alerts an hour. A service that stays *Down* raises no further email. The episode ends, with no email, when the service shows no call for 24 hours (*Not used*). If a Redis step fails, nothing is sent. |
| SS-11 | **One recovery note per alerted outage.** When the latest real call succeeds again with no outage calls in a row, the episode ends. If its down alert was sent, one `service-recovered` email goes to the same people, claimed once per episode (`SET NX`) and inside the same hourly limit. A flapping service therefore sends at most one down alert and one recovery note per 6 hours. |
| SS-12 | **Who is told, and what.** Active Provisioning Operators and staff managers (the PV-42 audience) through the email outbox, with the templates `service-down` and `service-recovered`. Parameters are the service key from `MonitoredService` (shown by its fixed label), the last failure class (`server_error` or `no_response`), the HTTP code when there was one, the number of failures in a row and UTC times. Never a URL, body, credential, domain or customer detail. The email links to the Service status page. |
| SS-13 | **Best effort and recorded.** The check never throws into the worker loop and never changes a job, a call or the status data. Each alert is logged as `service_status.alert` and audited (`service_status.alert`) with the service key, `down` or `recovered`, failures in a row and the number of staff emailed. A capped alert is logged as `service_status.alert_suppressed`. |
| SS-14 | **Our own DNS servers are checked, not just used** (ADR-003 rule 13). Nothing the platform does calls ns1 to ns3, so real calls cannot show their state. Once a minute the provider worker asks each one, at its own address, for the two TXT records of the test zone `dns-canary.paxoficloud.com`: `time` (when the hidden primary last wrote it) and `backup` (when the last good DNS backup was made). The four entries `ns1`, `ns2`, `ns3` and `dns_backup` join the fixed list (SS-1), so SS-4 to SS-6 and the alerts (SS-9 to SS-13) apply to them unchanged. |
| SS-15 | **What counts as a failure.** *No answer* within 3 seconds, after asking up to 3 times: `no_response`. An answer that is an error, has no authority or has no readable time: `server_error`. A time more than 5 minutes from now: the new class `old_data`, which means the server is up but no longer receives changes. The backup is judged on what the freshest server reports: older than 26 hours, or none yet, is `old_data`; when no server gives a fresh answer, nothing is recorded for the backup. `old_data` counts as an outage class, so three in a row (about 3 minutes) is *Down* and alerts once. |
| SS-16 | **Fixed targets, off until set.** `DNS_SERVER_ADDRESSES` (provider worker) lists exactly three different public IPv4 addresses, ns1 first. Empty means the servers do not exist here: nothing is asked or recorded, and the page says *Not checked yet*. Anything else malformed, or a non-public address, stops the check with a logged error and never sends a packet. Addresses rather than names, so that a fault in name lookup cannot hide or fake an outage. |
| SS-17 | **Answers are untrusted.** Each question goes out on its own connected UDP socket with a random ID, so only packets from that address and port are seen. An answer counts only if the ID and the question match; anything else is ignored and the wait goes on. The parser reads at most 4,096 bytes, checks every length, and keeps only a number of 1 to 12 digits. Nothing from an answer is stored or logged except the class and the time taken. |
| SS-18 | **Never in the way.** All questions go out together, so a check takes at most 3 seconds however many servers are down, once a minute. *Check now* (SS-7) skips these four entries: it tests HTTPS, which name servers do not speak. |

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
| SS-T9 | D | A flapping or long outage floods staff inboxes | SS-10 and SS-11: one episode per outage, a 6-hour cooldown per service, 10 alerts an hour in all, one recovery note per alerted episode | `ServiceDownAlertsTest` |
| SS-T10 | I | The alert email carries a URL, credential, customer domain or error text | SS-12: parameters are enum keys, fixed classes, integers and times; the template refuses anything else | `EmailTemplatesTest`, `ServiceDownAlertsTest` |
| SS-T11 | D | Alerting breaks or slows the provider worker, or a real call | SS-9 and SS-13: read-only on the status data, off the call path; every error is caught and logged; Redis failures send nothing | `ServiceDownAlertsTest` (failing Redis) |
| SS-T12 | S | Crafted Redis state triggers a false alert | Boundary 3 (Redis writers are trusted); summaries are validated on read; the worst case is one email to staff, capped by SS-10 | `ServiceDownAlertsTest` |
| SS-T13 | R | Nobody can tell who was told about an outage, or when | SS-13 audit event with the service, kind and member count | `ServiceDownAlertsTest` |
| SS-T14 | D | One of our DNS servers stops answering, or silently serves old data, and nobody notices because the other two carry on | SS-14, SS-15 | `NameServerChecksTest`, `UdpNameServerProbeTest` |
| SS-T15 | S/T | A forged or malformed DNS answer hides an outage, fakes one, or breaks the worker | SS-17; one forged answer changes one check, and *Down* needs three in a row | `UdpNameServerProbeTest` (wrong ID, wrong question, truncated and garbage packets) |
| SS-T16 | S/T | The setting points the check at an internal host | SS-16: public addresses only, checked before any packet; port 53 only | `NameServerAddressesTest` |
| SS-T17 | D | Dead DNS servers slow down the customer availability answers the same worker gives | SS-18: one shared 3-second limit, once a minute | `UdpNameServerProbeTest` (time limit) |
| SS-T18 | D | Nightly DNS backups stop and nobody notices until one is needed | SS-15: backup age read from the test zone, alert after 26 hours | `NameServerChecksTest` |

## 6. Residual risks

| ID | Risk | Why accepted |
|---|---|---|
| SS-R1 | Check now runs from the provider worker, not from the mail or payments worker | Same host and same egress network (deploy compose); real-call recording (SS-2) covers each worker's own view |
| SS-R2 | ~~Nobody is told when a service goes down; staff must open the page~~ | Closed 13 Dec 2026 by SS-9 to SS-13 |
| SS-R3 | A service the platform has not called in 24 hours shows no recent status | Check now covers it; the page says "not used in 24 hours" instead of "working" |
| SS-R4 | If every email provider is down at once, the down alert waits in the outbox until one answers | The outbox retries with failover across three providers; the page still shows the outage |
| SS-R5 | *Access refused* and *Rate limited* raise no email | They are shown on the page; a changed credential already emails staff (provider connections); a refused key usually follows a staff change |
| SS-R6 | An outage is noticed up to a minute after the third failed call, and only once the platform has called the service 3 times | Real calls drive the status by design (SS-2); Check now covers quiet services |
| SS-R7 | The check sees ns1 to ns3 from one place, over IPv4 and UDP only. A server reachable from there but not from elsewhere, or broken only over IPv6 or TCP, still shows *Working* | The rollout check (`deploy/dns/check.sh`) covers TCP and refusals at every change; an outside monitor from several countries is a later addition |
| SS-R8 | If the platform's own server or its network is down, no check runs and no email goes out | The platform is then down as a whole, which its outside heartbeat covers; the DNS servers keep answering without it |
| SS-R9 | Until the first nightly backup has run, *DNS backup* shows *Down* and staff get one email | True at that moment, and it proves the alert works; the recovery note follows the first good backup |

## 7. Review log

| Date | Change | By |
|---|---|---|
| 2026-12-12 | Baseline, written before code | Claude (security engineering) |
| 2026-12-13 | Down alerts (SS-9 to SS-13, SS-T9 to SS-T13, SS-R4 to SS-R6); SS-R2 closed. Written before code | Claude (security engineering) |
| 2026-12-24 | Checks of our own DNS servers (SS-14 to SS-18, SS-T14 to SS-T18, SS-R7 to SS-R9), from the DNS servers design approved by the CEO on 24 Dec 2026. Written before code | Claude (security engineering) |
