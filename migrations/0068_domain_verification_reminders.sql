-- Registrant verification reminders (THREAT-MODEL-PROVISIONING.md section
-- 4.38, PV-330). After a registration or transfer in, the registrar emails
-- the registrant to confirm their address within 15 days; we remind the
-- account owner on day 1 and day 7. One row per domain, start and stage,
-- written in the same transaction as the email's outbox row, so a stage is
-- emailed at most once. `emailed` is 0 when there was no owner to email.
-- The runtime user may only SELECT and INSERT.
CREATE TABLE domain_verification_reminders (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    domain_id CHAR(32) CHARACTER SET ascii NOT NULL,
    started_at DATETIME(6) NOT NULL,
    stage VARCHAR(4) CHARACTER SET ascii NOT NULL,
    emailed TINYINT(1) NOT NULL,
    sent_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_domain_verification_reminders_stage (domain_id, started_at, stage),
    CONSTRAINT fk_domain_verification_reminders_domain FOREIGN KEY (domain_id) REFERENCES domains (id),
    CONSTRAINT chk_domain_verification_reminders_id CHECK (REGEXP_LIKE(id, '^[0-9a-f]{32}$', 'c')),
    CONSTRAINT chk_domain_verification_reminders_stage CHECK (stage IN ('d1', 'd7')),
    CONSTRAINT chk_domain_verification_reminders_emailed CHECK (emailed IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
