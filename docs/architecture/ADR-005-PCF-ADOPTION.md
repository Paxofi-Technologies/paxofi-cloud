# ADR-005: Paxofi Core Framework v1.1.0 as the only PHP framework

- **Status:** Accepted. Recorded on 28 Dec 2026 for a decision already in the code (Sprint 0, October 2026).
- **Scope:** All PHP code. Baseline principle B-02.
- **Date:** 2026-12-28 (recorded)

## Context

PaxofiCloud needs a kernel, a container, an HTTP pipeline and database and Redis plumbing. Paxofi has its own framework for this, the Paxofi Core Framework (PCF), also meant for Paxofi Pay. PCF is deliberately small: v1.1.0 has no sessions, CSRF protection, validation, migrations, rate limiting or role checks.

## Decision

1. PaxofiCloud runs on **PCF v1.1.0**, required at that exact version in `composer.json` and locked to its commit in `composer.lock`. No other PHP application framework is used.
2. What PCF lacks is built in PaxofiCloud behind our own interfaces, so it can move into PCF later.
3. `src/Domain` uses no PCF code. `src/Application` uses only `Paxofi\Core\Contracts\*`. `LayeringTest` fails the build otherwise (ADR-001).
4. A new PCF version is a reviewed change: PCF's tests, our tests and PHPStan run against it before the version is raised (`docs/engineering/PCF-INTEGRATION.md`).

## Alternatives

| Option | Why not |
|---|---|
| Laravel or Symfony as the framework | Ruled out by company policy. Would bring ready-made sessions, queues and migrations, and a much larger dependency set to follow |
| No framework | We would rebuild the kernel, container and database layer that PCF already has and tests |

## Consequences

- **Security:** few dependencies, but session, CSRF and rate-limit code is ours, so each part has threat-model entries and tests.
- **Operations:** PCF is a private repository. CI needs the read-only `PCF_READ_TOKEN`; without it a full build is not possible.
- **Rollback:** going back to an earlier PCF version is a `composer.lock` change. Replacing PCF would touch `Infrastructure` and `Http`, and the contracts used in `Application`.
