# Registrant data sent to registrars: lawful basis and data-processing terms

Status: **draft for counsel**, written 22 Dec 2026 (THREAT-MODEL-PROVISIONING §4.42, PV-355 to PV-358; domain management G-5, DM-12, DM-T20, R-47).
Counsel confirms the countries and the lawful basis below; the CEO records each registrar's data-processing terms in the table at the end.
Transfers in and owner contact changes stay switched off in production until all three are done.

## What is sent, and why

| | |
|---|---|
| **Data** | The registrant contact: name, organisation (if any), postal address, email address, phone number. Our registrars use the same contact for the admin, technical and billing roles. No payment data, no passwords, no sign-in data. |
| **Whose** | The person or organisation that holds the domain (the account's registrant contact). |
| **When** | Registering, renewing, transferring in and changing the owner contact of a domain. A transfer out sends nothing new. |
| **To whom** | The registrar that holds the domain, which passes it to the registry for the extension (for example Verisign for `.com`, NiRA for `.ng`). |
| **Purpose** | Registering and managing the domains the customer orders. Registries and ICANN require a registrant contact for every domain, so a domain cannot be registered without it. |
| **Lawful basis for the processing** | Contract: necessary to provide the service the customer ordered (NDPA 2023, section 25). |
| **Basis for sending it outside Nigeria** | Data-processing terms with each registrar that bind it to safeguards (NDPA 2023, Part VIII on cross-border transfers). Where those terms do not cover a transfer, the transfer is necessary to perform the contract with the customer, one of the bases Part VIII allows. Counsel to confirm the exact sections. |
| **Minimising** | Only the fields above; nothing goes to a registrar that does not hold the domain. Free WHOIS privacy is offered wherever the registrar supports it (PV-111), so the details are kept out of public lookups. |
| **Retention** | The registrar and the registry keep the contact as long as the domain is registered and for the period their own rules (and ICANN's) require. We keep our copy as long as the account is open (Privacy Policy section 7). |
| **Telling the customer** | Privacy Policy section 5 (version 2026-12-26), and a short notice with a tick box the customer must tick (PV-383) on checkout, on transfer in and on the owner contact form (PV-357). |

## Registrars

`RegistrantDataRecordTest` fails if the platform can register with a registrar that is not in this table, or that is missing from the list the Privacy Policy is written from (`frontend/src/lib/registrars.ts`).
ConnectReseller was dropped on 20 Dec 2026 and receives nothing.

| Registrar | Country (to confirm) | Data-processing terms | Where they are | Confirmed by | Date |
|---|---|---|---|---|---|
| domainnameapi | Turkey and the United Kingdom | To confirm: its GDPR Policy says resellers must accept its "Reseller Data Processing Agreement", not found on its public pages | GDPR Policy (names APINAME LTD, UK) and Reseller Agreement (names Atakonline Domain Hosting Internet and Information Technologies LTD), both read 26 Dec 2026; ask which company our contract is with | | |
| namecheap | United States | To confirm | Registration agreement and privacy policy, or a reseller data-processing addendum | | |
| dynadot | United States | To confirm | Reseller agreement / data-processing addendum | | |
| spaceship | United States | To confirm | Reseller agreement / data-processing addendum | | |
| go54 | Nigeria | Not a transfer outside Nigeria; reseller agreement still to cover processing | Reseller agreement | | |

When a registrar's terms are confirmed, replace "To confirm" with the document's name and version, and fill in who confirmed it and when. Keep the documents themselves out of this public repository.

## Before launch

- [ ] Counsel confirms the countries, the lawful basis and the Part VIII basis above.
- [x] Counsel approves Privacy Policy version 2026-12-22; the CEO records it on the pull request and sets `LEGAL_TEXT_APPROVED` back to true. (CEO confirmed counsel's approval in chat, 23 Dec 2026; PR #305.)
- [x] Counsel approves Privacy Policy version 2026-12-26 (the agreement tick, ICANN and data escrow, United Kingdom; PV-384) and confirms the tick's wording; the CEO records it and `LEGAL_TEXT_APPROVED` goes back to true. (CEO in chat, 26 Dec 2026: "The lawyer has approved".)
- [ ] Data-processing terms recorded for every registrar above.
- [ ] Only then: the transfer-in and "Owner contact changes" switches may be turned on in production.
