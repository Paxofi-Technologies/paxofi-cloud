-- Domain expiry reminders (THREAT-MODEL-PROVISIONING.md §4.27, PV-219 to
-- PV-226). One row per domain, expiry and stage, written in the same
-- transaction as the reminder email's outbox row (PV-221), so a stage is
-- emailed at most once. A renewal moves the expiry and starts a fresh set.
-- `emailed` is 0 when the account had no active owner to email (PV-222).
-- The runtime user may only SELECT and INSERT.

CREATE TABLE domain_expiry_reminders (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    domain_id CHAR(32) CHARACTER SET ascii NOT NULL,
    expires_at DATETIME(6) NOT NULL,
    stage VARCHAR(8) CHARACTER SET ascii NOT NULL,
    emailed TINYINT(1) NOT NULL,
    sent_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_domain_expiry_reminders_stage (domain_id, expires_at, stage),
    CONSTRAINT fk_domain_expiry_reminders_domain FOREIGN KEY (domain_id) REFERENCES domains (id),
    CONSTRAINT chk_domain_expiry_reminders_id CHECK (REGEXP_LIKE(id, '^[0-9a-f]{32}$', 'c')),
    CONSTRAINT chk_domain_expiry_reminders_stage CHECK (stage IN ('d60', 'd30', 'd7', 'd1', 'expired')),
    CONSTRAINT chk_domain_expiry_reminders_emailed CHECK (emailed IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
