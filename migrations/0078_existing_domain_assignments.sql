-- Domains without an order, and staff assigning them to a customer
-- (THREAT-MODEL-EXISTING-DOMAINS.md ED-11 to ED-13, ED-16, ED-18, ED-22).
-- A domain bought here keeps its order line; one that was already in our
-- registrar account has none and says so.
ALTER TABLE domains
    MODIFY order_id CHAR(32) CHARACTER SET ascii NULL,
    MODIFY line_no SMALLINT UNSIGNED NULL,
    ADD COLUMN source VARCHAR(8) CHARACTER SET ascii NOT NULL DEFAULT 'order',
    ADD CONSTRAINT chk_domains_source CHECK (source IN ('order', 'existing')),
    ADD CONSTRAINT chk_domains_order CHECK ((source = 'order') = (order_id IS NOT NULL) AND (order_id IS NULL) = (line_no IS NULL));

-- The customer's domain made from this entry. The name at a registrar is unique
-- here, so it has one live holder at most.
ALTER TABLE registrar_domains
    ADD COLUMN linked_domain_id CHAR(32) CHARACTER SET ascii NULL,
    ADD CONSTRAINT fk_registrar_domains_linked FOREIGN KEY (linked_domain_id) REFERENCES domains (id);

-- One row per proposal to link or unlink. The proof is written once; it is
-- shown to staff and never copied to logs, emails or the audit.
CREATE TABLE domain_assignments (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    kind VARCHAR(6) CHARACTER SET ascii NOT NULL,
    registrar_domain_id CHAR(32) CHARACTER SET ascii NOT NULL,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    -- Unlink: the domain to take out. Link: the domain made, once done.
    domain_id CHAR(32) CHARACTER SET ascii NULL,
    proof VARCHAR(500) NOT NULL,
    state VARCHAR(8) CHARACTER SET ascii NOT NULL,
    proposed_by CHAR(32) CHARACTER SET ascii NOT NULL,
    proposed_at DATETIME(6) NOT NULL,
    decided_by CHAR(32) CHARACTER SET ascii NULL,
    decided_at DATETIME(6) NULL,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at DATETIME(6) NULL,
    last_code VARCHAR(32) CHARACTER SET ascii NULL,
    finished_at DATETIME(6) NULL,
    open_id CHAR(32) CHARACTER SET ascii GENERATED ALWAYS AS (CASE WHEN state IN ('proposed', 'approved') THEN registrar_domain_id END) STORED,
    UNIQUE KEY uq_domain_assignments_open (open_id),
    KEY idx_domain_assignments_due (state, next_attempt_at),
    KEY idx_domain_assignments_domain (domain_id, kind, state),
    CONSTRAINT fk_domain_assignments_entry FOREIGN KEY (registrar_domain_id) REFERENCES registrar_domains (id),
    CONSTRAINT fk_domain_assignments_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    CONSTRAINT fk_domain_assignments_domain FOREIGN KEY (domain_id) REFERENCES domains (id),
    CONSTRAINT chk_domain_assignments_kind CHECK (kind IN ('link', 'unlink')),
    CONSTRAINT chk_domain_assignments_state CHECK (state IN ('proposed', 'approved', 'done', 'declined', 'failed')),
    -- E-05: nothing goes ahead without a second person.
    CONSTRAINT chk_domain_assignments_second CHECK (state NOT IN ('approved', 'done', 'failed') OR (decided_by IS NOT NULL AND decided_by <> proposed_by)),
    CONSTRAINT chk_domain_assignments_decided CHECK ((state = 'proposed') = (decided_by IS NULL) AND (decided_by IS NULL) = (decided_at IS NULL)),
    CONSTRAINT chk_domain_assignments_finished CHECK ((state IN ('done', 'declined', 'failed')) = (finished_at IS NOT NULL)),
    CONSTRAINT chk_domain_assignments_domain CHECK (domain_id IS NOT NULL OR (kind = 'link' AND state <> 'done')),
    CONSTRAINT chk_domain_assignments_code CHECK (last_code IS NULL OR last_code REGEXP '^[a-z][a-z_]{0,31}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- ED-18, ED-22: one domain to read at its registrar, asked for by name.
CREATE TABLE registrar_domain_checks (
    registrar VARCHAR(32) CHARACTER SET ascii NOT NULL,
    name VARCHAR(253) CHARACTER SET ascii NOT NULL,
    requested_by CHAR(32) CHARACTER SET ascii NOT NULL,
    requested_at DATETIME(6) NOT NULL,
    checked_at DATETIME(6) NULL,
    -- NULL while waiting for its first answer; found, not_at_registrar, or why there is no answer.
    result VARCHAR(32) CHARACTER SET ascii NULL,
    PRIMARY KEY (registrar, name),
    KEY idx_registrar_domain_checks_due (checked_at, requested_at),
    CONSTRAINT chk_registrar_domain_checks_result CHECK (result IS NULL OR result REGEXP '^[a-z][a-z_]{0,31}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
