-- Restore requests for expired domains (THREAT-MODEL-PROVISIONING.md §4.28,
-- PV-227 to PV-234). One row per domain and current expiry (PV-230): a second
-- request for the same term returns the first. Restore is not sold online;
-- the row tells staff a customer asked (PV-231, PV-232). IDs, the expiry and
-- the time only (PV-234). The runtime user may only SELECT and INSERT.

CREATE TABLE domain_restore_requests (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    domain_id CHAR(32) CHARACTER SET ascii NOT NULL,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    actor_id CHAR(32) CHARACTER SET ascii NOT NULL,
    expires_at DATETIME(6) NOT NULL,
    requested_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_domain_restore_requests_term (domain_id, expires_at),
    KEY idx_domain_restore_requests_account (account_id, requested_at),
    CONSTRAINT fk_domain_restore_requests_domain FOREIGN KEY (domain_id) REFERENCES domains (id),
    CONSTRAINT fk_domain_restore_requests_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    CONSTRAINT chk_domain_restore_requests_id CHECK (REGEXP_LIKE(id, '^[0-9a-f]{32}$', 'c')),
    CONSTRAINT chk_domain_restore_requests_actor CHECK (REGEXP_LIKE(actor_id, '^[0-9a-f]{32}$', 'c'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
