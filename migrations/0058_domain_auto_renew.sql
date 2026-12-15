-- Auto-renew from account credit (THREAT-MODEL-PROVISIONING.md §4.29,
-- PV-235 to PV-246; THREAT-MODEL-PAYMENTS.md §16, AR-1 to AR-5).

-- AR-1: an invoice paid from the customer's credit.
ALTER TABLE journal_entries
    DROP CHECK chk_journal_entries_kind,
    ADD CONSTRAINT chk_journal_entries_kind CHECK (kind IN ('invoice_issued', 'reversal', 'payment', 'gateway_fee', 'overpayment', 'unallocated', 'refund', 'credit_note', 'credit_applied'));

-- PV-235: the customer's choice, insert-only. The newest row per domain is the
-- current choice; the older rows are the consent history (identity, terms
-- version, time). The runtime user may only SELECT and INSERT.
CREATE TABLE domain_auto_renew (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    domain_id CHAR(32) CHARACTER SET ascii NOT NULL,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    actor_id CHAR(32) CHARACTER SET ascii NOT NULL,
    enabled TINYINT(1) NOT NULL,
    terms_version VARCHAR(32) CHARACTER SET ascii NOT NULL,
    changed_at DATETIME(6) NOT NULL,
    KEY idx_domain_auto_renew_domain (domain_id, changed_at),
    CONSTRAINT fk_domain_auto_renew_domain FOREIGN KEY (domain_id) REFERENCES domains (id),
    CONSTRAINT fk_domain_auto_renew_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    CONSTRAINT fk_domain_auto_renew_actor FOREIGN KEY (actor_id) REFERENCES identities (id),
    CONSTRAINT chk_domain_auto_renew_id CHECK (REGEXP_LIKE(id, '^[0-9a-f]{32}$', 'c')),
    CONSTRAINT chk_domain_auto_renew_enabled CHECK (enabled IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- PV-237: at most one run per domain, term (current expiry) and UTC day. The
-- row is claimed with outcome 'started' and finished once with the result.
CREATE TABLE domain_auto_renew_runs (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    domain_id CHAR(32) CHARACTER SET ascii NOT NULL,
    expires_at DATETIME(6) NOT NULL,
    run_date DATE NOT NULL,
    outcome VARCHAR(24) CHARACTER SET ascii NOT NULL,
    order_id CHAR(32) CHARACTER SET ascii NULL,
    started_at DATETIME(6) NOT NULL,
    finished_at DATETIME(6) NULL,
    UNIQUE KEY uq_domain_auto_renew_runs_day (domain_id, expires_at, run_date),
    CONSTRAINT fk_domain_auto_renew_runs_domain FOREIGN KEY (domain_id) REFERENCES domains (id),
    CONSTRAINT fk_domain_auto_renew_runs_order FOREIGN KEY (order_id) REFERENCES orders (id),
    CONSTRAINT chk_domain_auto_renew_runs_id CHECK (REGEXP_LIKE(id, '^[0-9a-f]{32}$', 'c')),
    CONSTRAINT chk_domain_auto_renew_runs_outcome CHECK (outcome IN ('started', 'renewed', 'insufficient_credit', 'consent_lapsed', 'not_renewable', 'failed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
