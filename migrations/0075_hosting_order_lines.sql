-- Shared hosting, part 2 (THREAT-MODEL-HOSTING.md HO-7 to HO-10, HO-27 to
-- HO-30): a hosting plan as an order line, and the proof that a customer
-- controls a domain held elsewhere.
-- A hosting line has no registrar, exchange-rate set or years; its plan and
-- period are in order_line_hosting. Every CHECK guards NULLs, because a CHECK
-- that evaluates to NULL passes.
ALTER TABLE order_lines DROP CHECK chk_order_lines_kind;
ALTER TABLE order_lines DROP CHECK chk_order_lines_years;
ALTER TABLE order_lines DROP CHECK chk_order_lines_renew_privacy;
ALTER TABLE order_lines
    MODIFY registrar VARCHAR(32) CHARACTER SET ascii NULL,
    MODIFY fx_set_id CHAR(32) CHARACTER SET ascii NULL,
    ADD CONSTRAINT chk_order_lines_kind CHECK (kind IN ('domain_register', 'domain_renew', 'domain_transfer_in', 'hosting_create')),
    ADD CONSTRAINT chk_order_lines_years CHECK ((kind = 'hosting_create' AND years = 0) OR (kind <> 'hosting_create' AND years BETWEEN 1 AND 10)),
    ADD CONSTRAINT chk_order_lines_source CHECK ((kind = 'hosting_create') = (registrar IS NULL) AND (kind = 'hosting_create') = (fx_set_id IS NULL)),
    ADD CONSTRAINT chk_order_lines_renew_privacy CHECK (kind NOT IN ('domain_renew', 'hosting_create') OR whois_privacy IS NULL);

ALTER TABLE provisioning_jobs DROP CHECK chk_provisioning_jobs_kind;
ALTER TABLE provisioning_jobs ADD CONSTRAINT chk_provisioning_jobs_kind CHECK (kind IN ('domain_register', 'domain_renew', 'domain_transfer_in', 'hosting_create'));

-- What the customer bought, as it was on the day (ORD-002): insert-only.
CREATE TABLE order_line_hosting (
    order_id CHAR(32) CHARACTER SET ascii NOT NULL,
    line_no SMALLINT UNSIGNED NOT NULL,
    plan_id CHAR(32) CHARACTER SET ascii NOT NULL,
    plan_name VARCHAR(120) NOT NULL,
    package VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    cycle VARCHAR(16) CHARACTER SET ascii NOT NULL,
    months TINYINT UNSIGNED NOT NULL,
    domain_source VARCHAR(8) CHARACTER SET ascii NOT NULL,
    PRIMARY KEY (order_id, line_no),
    CONSTRAINT fk_order_line_hosting_line FOREIGN KEY (order_id, line_no) REFERENCES order_lines (order_id, line_no),
    CONSTRAINT fk_order_line_hosting_plan FOREIGN KEY (plan_id) REFERENCES catalogue_plans (id),
    CONSTRAINT chk_order_line_hosting_cycle CHECK ((cycle = 'monthly' AND months = 1) OR (cycle = 'annual' AND months = 12) OR (cycle = 'biennial' AND months = 24) OR (cycle = 'triennial' AND months = 36)),
    CONSTRAINT chk_order_line_hosting_source CHECK (domain_source IN ('cart', 'account', 'outside'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- HO-8: one TXT value per account and domain. The value is not a secret: it is published in DNS.
CREATE TABLE hosting_domain_proofs (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    domain VARCHAR(253) CHARACTER SET ascii NOT NULL,
    token CHAR(32) CHARACTER SET ascii NOT NULL,
    created_at DATETIME(6) NOT NULL,
    check_requested_at DATETIME(6) NULL,
    checked_at DATETIME(6) NULL,
    last_code VARCHAR(32) CHARACTER SET ascii NULL,
    verified_at DATETIME(6) NULL,
    UNIQUE KEY uq_hosting_domain_proofs_account (account_id, domain),
    KEY idx_hosting_domain_proofs_due (check_requested_at),
    CONSTRAINT fk_hosting_domain_proofs_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    CONSTRAINT chk_hosting_domain_proofs_code CHECK (last_code IS NULL OR last_code IN ('verified', 'record_missing', 'no_answer')),
    CONSTRAINT chk_hosting_domain_proofs_verified CHECK (verified_at IS NULL OR checked_at IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
