-- Shared hosting, part 7c (THREAT-MODEL-HOSTING.md HO-46, HO-54, HO-70 to
-- HO-74): stops by staff, extra days for a late customer, and renewal from
-- account credit. Every CHECK guards NULLs, because a CHECK that evaluates to
-- NULL passes.
ALTER TABLE hosting_suspensions
    -- HO-54: which of the fixed reasons the customer is told.
    ADD COLUMN cause VARCHAR(12) CHARACTER SET ascii NULL,
    -- For staff only.
    ADD COLUMN note VARCHAR(500) NULL,
    ADD COLUMN opened_by CHAR(32) CHARACTER SET ascii NULL,
    ADD COLUMN closed_by CHAR(32) CHARACTER SET ascii NULL,
    ADD COLUMN close_note VARCHAR(500) NULL,
    ADD CONSTRAINT chk_hosting_suspensions_staff CHECK (
        (reason = 'billing' AND cause IS NULL AND note IS NULL AND opened_by IS NULL AND closed_by IS NULL AND close_note IS NULL)
        OR (reason = 'abuse' AND cause IS NOT NULL AND cause IN ('phishing', 'malware', 'spam', 'content') AND note IS NOT NULL AND opened_by IS NOT NULL)
        OR (reason = 'staff' AND cause IS NOT NULL AND cause IN ('security', 'overload', 'asked', 'other') AND note IS NOT NULL AND opened_by IS NOT NULL)
    ),
    ADD CONSTRAINT chk_hosting_suspensions_lifted CHECK (
        reason = 'billing'
        OR (closed_at IS NULL AND closed_by IS NULL AND close_note IS NULL)
        OR (closed_at IS NOT NULL AND closed_by IS NOT NULL AND close_note IS NOT NULL AND close_code IS NOT NULL AND close_code = 'lifted')
    );

-- HO-54, HO-72: more time for a late customer, once per service and paid period. Never edited.
CREATE TABLE hosting_extra_days (
    service_id CHAR(32) CHARACTER SET ascii NOT NULL,
    -- The end of the paid period whose renewal is late.
    term_end DATETIME(6) NOT NULL,
    days TINYINT UNSIGNED NOT NULL,
    note VARCHAR(500) NOT NULL,
    given_by CHAR(32) CHARACTER SET ascii NOT NULL,
    given_at DATETIME(6) NOT NULL,
    PRIMARY KEY (service_id, term_end),
    CONSTRAINT fk_hosting_extra_days_service FOREIGN KEY (service_id) REFERENCES hosting_services (id),
    CONSTRAINT chk_hosting_extra_days_days CHECK (days BETWEEN 1 AND 14)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- HO-46: the customer's choice, insert-only: the newest row per service counts, the older ones are the consent history.
CREATE TABLE hosting_credit_renewals (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    service_id CHAR(32) CHARACTER SET ascii NOT NULL,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    actor_id CHAR(32) CHARACTER SET ascii NOT NULL,
    enabled TINYINT(1) NOT NULL,
    terms_version VARCHAR(32) CHARACTER SET ascii NOT NULL,
    changed_at DATETIME(6) NOT NULL,
    KEY idx_hosting_credit_renewals_service (service_id, changed_at),
    CONSTRAINT fk_hosting_credit_renewals_service FOREIGN KEY (service_id) REFERENCES hosting_services (id),
    CONSTRAINT fk_hosting_credit_renewals_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    CONSTRAINT fk_hosting_credit_renewals_actor FOREIGN KEY (actor_id) REFERENCES identities (id),
    CONSTRAINT chk_hosting_credit_renewals_enabled CHECK (enabled IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- HO-46: one try per service, paid period and UTC day, claimed first and finished once.
CREATE TABLE hosting_credit_renewal_runs (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    service_id CHAR(32) CHARACTER SET ascii NOT NULL,
    term_end DATETIME(6) NOT NULL,
    run_date DATE NOT NULL,
    outcome VARCHAR(24) CHARACTER SET ascii NOT NULL,
    order_id CHAR(32) CHARACTER SET ascii NOT NULL,
    started_at DATETIME(6) NOT NULL,
    finished_at DATETIME(6) NULL,
    UNIQUE KEY uq_hosting_credit_renewal_runs_day (service_id, term_end, run_date),
    CONSTRAINT fk_hosting_credit_renewal_runs_service FOREIGN KEY (service_id) REFERENCES hosting_services (id),
    CONSTRAINT fk_hosting_credit_renewal_runs_order FOREIGN KEY (order_id) REFERENCES orders (id),
    CONSTRAINT chk_hosting_credit_renewal_runs_outcome CHECK (outcome IN ('started', 'renewed', 'insufficient_credit', 'consent_lapsed', 'failed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
