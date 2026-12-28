# PaxofiCloud Engineering Documentation

This repository contains implementation-facing engineering material only.

Authoritative product and architecture specifications remain in Notion. ClickUp is the execution system. GitHub is the source-control and engineering-change authority.

Do not copy uncontrolled product requirements into this repository.

## Architecture

- [Architecture decision register](architecture/README.md) — every decision record, its status, the baseline principles and what is still to be decided.

## Engineering references

- [PCF developer reference](engineering/PCF-DEVELOPER-REFERENCE.md) — the Paxofi Core Framework v1.1.0 API surface as implemented, and the capabilities PaxofiCloud must build on top of it.

- [Local development](engineering/LOCAL-DEVELOPMENT.md) — the Docker stack (PHP-FPM, Nginx, MySQL, Redis), first-run steps and everyday commands.
- [Database migrations](engineering/MIGRATIONS.md) — writing migrations and the rules `bin/paxoficloud migrate` enforces.
- [API contract](engineering/API-CONTRACT.md) — the rules of every HTTP route, what each customer route takes and answers, every error code, and how the contract may change.
- [Production go-live checklist](engineering/PRODUCTION-GO-LIVE.md) — settings, switches and checks needed before and after the first production release, including turning on real domain registrations.

## Security

- [Provider registry](engineering/PROVIDER-REGISTRY.md) — what each registrar and payment gateway can do, its limits, health checks and what happens when it is down.
- [Secrets and access register](engineering/SECRETS-AND-ACCESS.md) — every secret, what it opens, what to do in a leak, and the quarterly access review.
- [CI security gates](engineering/SECURITY-GATES.md) — gitleaks, Semgrep (with PaxofiCloud rules) and the architecture layering test; what each blocks and how to respond.

- [Identity threat model](security/THREAT-MODEL-IDENTITY.md) — STRIDE threat model for identity, sessions, tenant isolation and audit (Sprint 1). Identity PRs cite its threat IDs and add its tests.

## Frontend

- [Design system v1 and portal prototype](../frontend/README.md) — design tokens (Figma-importable), components and the sign-in, dashboard and domain-search screens.
