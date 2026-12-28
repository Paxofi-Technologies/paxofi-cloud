# Provider registry: registrars and payment gateways

What each outside provider can do for us, what our code requires of it, and
what happens when it fails (SRS PRV-001 to PRV-005, INT-01). It covers the
domains-first launch: five registrars and two payment gateways. Hosting, VPS
and DNS providers are added with their own roadmap sprints.

`ProviderRegistryDocTest` compares the tables in sections 2 and 3 with the
code, so a capability cannot be added, removed or switched on without this
page changing too.

## 1. The model

- **A capability is an interface.** Business code in `src/Application` asks for
  an interface, for example `DomainRenewer`, and never for a named provider.
  Adapters in `src/Integration` implement it. An adapter that cannot do
  something does not implement that interface; there are no "not supported"
  errors at run time. `LayeringTest` keeps providers out of the domain and
  application layers.
- **Built is not on.** Some calls are built but not confirmed against the real
  provider. Production uses only those in a list in the code
  (`PRODUCTION_RENEWS`, `PRODUCTION_TRANSFERS`, `PRODUCTION_LOCKS`,
  `PRODUCTION_CONTACTS`).
- **On also needs the switches.** Real registrar writes also need the deploy
  ceiling and the operating switch, which staff control
  ([operating switches](../security/THREAT-MODEL-OPERATING-SWITCHES.md), OS-3).
- **Outside production** every registrar that changes something is the
  simulator, and the gateways run in test mode.

## 2. Registrars

`on`: production may use it. `built`: coded, not used in production. `no`: not
built.

| Capability | domainnameapi | go54 | namecheap | dynadot | spaceship |
|---|---|---|---|---|---|
| `DomainPriceFeed` | on | on | on | on | on |
| `AvailabilityChecker` | on | on | on | on | on |
| `DomainRegistrar` | on | on | on | on | on |
| `DomainRenewer` | on | on | on | on | on |
| `DomainNameServerChanger` | on | on | on | on | on |
| `DomainReader` | on | on | on | on | on |
| `DomainPrivacyChanger` | on | no | on | on | on |
| `RegistrarDomainLister` | on | no | on | no | on |
| `RegistrarRenewalSetting` | on | no | no | no | on |
| `VerificationReader` | on | no | no | no | no |
| `DomainTransferrer` | built | no | no | no | no |
| `DomainLocker` | built | no | no | no | no |
| `DomainContactChanger` | built | no | no | no | no |

What the names mean, from the top: read prices; check that a name is free;
register; renew; change name servers; read a domain's state; hide the owner's
details in WHOIS; list every domain we hold; turn off the registrar's own
auto-renew; read whether the owner confirmed their email; transfer in; lock,
unlock and give the transfer code; change the owner contact.

Limits to know:

| Registrar | Limit |
|---|---|
| go54 | The only registrar for `.ng` and `*.ng` (GO-13). No free WHOIS privacy, so a private order never moves to it. Its replies are not documented, so a registration is confirmed by reading the domain back. |
| namecheap | It does not publish the error numbers of a registration, so an error we cannot name counts as uncertain, and only reading the domain decides. |
| dynadot | A `409` to a registration can mean that the domain is already ours, so it counts as uncertain. |
| spaceship | A registration is only "accepted" at first; reading the domain decides. |
| domainnameapi | The default for checking names. The only one built for transfers in, locks and contact changes; none of those is confirmed for production. |

## 3. Payment gateways

Both adapters implement the one interface `PaymentGateway`.

| | paystack | flutterwave |
|---|---|---|
| Currencies we collect | NGN | NGN |
| Smallest NGN payment we send | 50.00 | none published |
| Finds refunds made outside PaxofiCloud | yes | no |

- **Only `verify()` decides that money arrived** (PY-7). A webhook only tells
  us which payment to verify.
- Paystack signs its webhooks. Flutterwave sends a shared secret instead.
- Flutterwave has no documented way to look up refunds by payment (R-11), so
  `refundsFor()` answers "unknown", never "none".

## 4. Results every adapter returns

Provider text never leaves an adapter. A registrar call that changes something
returns a `JobOutcome`:

| Result | Meaning | What happens |
|---|---|---|
| `succeeded` | Done | The job closes |
| `retry` | A passing fault | Tried again later |
| `retry`, uncertain | The call may have reached the provider | The domain is read first; it is never blindly bought twice (PV-22) |
| `failed` | Refused, and certain that nothing was bought | The refund path starts |
| `needs_staff` | A person must decide | Staff are alerted |
| `deferred` | Not tried, because the provider's breaker is open | Due again later; the attempt is not used up |
| `waiting` | The provider confirmed that the work is under way | The state is read again later |

Transport faults carry a `ProviderErrorClass`: `RETRYABLE`,
`NON_RETRYABLE_INPUT`, `NON_RETRYABLE_ACCOUNT`, `PROVIDER_CAPACITY` or
`UNKNOWN`. Only the first and the fourth are retryable.

`ProviderErrorContractTest` gives every registrar and gateway the same seven
faults (a timeout, 401, 429, 500, a 502 page, an unreadable 200 and an empty
200). None may report a success or a refusal, and none may let provider text
out. One exception is approved: DomainNameAPI and Spaceship answer name server
and privacy changes with an empty 2xx, so there the status alone counts
(PV-119, PV-172, PV-207). Making the same change twice is harmless.

## 5. Health

- **Breakers.** Five failures in a row open a registrar's breaker for 5
  minutes, then for longer, up to an hour (PV-49 to PV-55). Registering and
  checking a name each have their own breaker as well (PV-374). If Redis is
  down, calls go ahead and the fault is logged.
- **Service status.** Every provider here is a `MonitoredService`, so its
  outages appear on the staff status page and raise an alert.

## 6. Credentials

Each provider is a case of `ProviderConnection`. Staff enter its key in the
admin console, and it is stored encrypted. Workers read it at the moment of
use, and business code never sees it. See
[provider credentials](PROVIDER-CREDENTIALS.md) and the
[secrets register](SECRETS-AND-ACCESS.md).

## 7. When a provider is down

| Work | What happens |
|---|---|
| New registration | It may move to another registrar when its own breaker is open. The next one in `RegistrarChoice::RANKING` takes it if it is healthy, its cost is within the price paid, its switch allows it and it can keep the domain private when the customer asked for that (PV-313 to PV-317, PV-374 to PV-382). |
| `.ng` registration | It waits for go54. Nobody else may sell it. |
| Renewal, name servers, privacy | It waits. The domain lives at one registrar, so nobody else can do it. |
| Payment | The customer can choose the other gateway. A payment that has started stays with its gateway until verified. |
| Refund | It stays with the gateway that took the payment. |

## 8. Adding a provider

1. Write or extend the threat model, and get it approved.
2. Add the `ProviderConnection` and `MonitoredService` cases.
3. Write the adapter for the interfaces it can do, with tests that use recorded
   or invented replies, never a live account.
4. Add it to `RegistrarChoice::REGISTERS`, or to `Gateway`.
5. Add its column here. The test tells you what is missing.
6. Confirm each write call against the real provider before adding it to a
   production list.
