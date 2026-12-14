-- Domain renewal (THREAT-MODEL-PROVISIONING.md §4.18, PV-140 to PV-151).
-- A renewal is an order line of kind domain_renew that names the domain it
-- renews, fulfilled by a domain_renew job. A confirmed renewal is one
-- insert-only row in domain_renewals (PV-146); `domains` is never updated.
ALTER TABLE order_lines DROP CHECK chk_order_lines_kind;
ALTER TABLE order_lines
    ADD COLUMN renews_domain_id CHAR(32) CHARACTER SET ascii NULL,
    ADD KEY idx_order_lines_renews (renews_domain_id),
    ADD CONSTRAINT fk_order_lines_renews FOREIGN KEY (renews_domain_id) REFERENCES domains (id),
    ADD CONSTRAINT chk_order_lines_kind CHECK (kind IN ('domain_register', 'domain_renew')),
    -- PV-141: a renewal line names its domain and has no privacy choice; a registration names none.
    ADD CONSTRAINT chk_order_lines_renews CHECK ((kind = 'domain_renew') = (renews_domain_id IS NOT NULL)),
    ADD CONSTRAINT chk_order_lines_renew_privacy CHECK (kind = 'domain_register' OR whois_privacy IS NULL);

ALTER TABLE provisioning_jobs DROP CHECK chk_provisioning_jobs_kind;
ALTER TABLE provisioning_jobs ADD CONSTRAINT chk_provisioning_jobs_kind CHECK (kind IN ('domain_register', 'domain_renew'));

CREATE TABLE domain_renewals (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    domain_id CHAR(32) CHARACTER SET ascii NOT NULL,
    order_id CHAR(32) CHARACTER SET ascii NOT NULL,
    line_no SMALLINT UNSIGNED NOT NULL,
    years TINYINT UNSIGNED NOT NULL,
    expires_before DATETIME(6) NOT NULL,
    expires_at DATETIME(6) NOT NULL,
    simulated TINYINT(1) NOT NULL,
    renewed_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_domain_renewals_line (order_id, line_no),
    KEY idx_domain_renewals_domain (domain_id, expires_at),
    CONSTRAINT fk_domain_renewals_domain FOREIGN KEY (domain_id) REFERENCES domains (id),
    CONSTRAINT fk_domain_renewals_line FOREIGN KEY (order_id, line_no) REFERENCES order_lines (order_id, line_no),
    CONSTRAINT chk_domain_renewals_years CHECK (years BETWEEN 1 AND 10),
    CONSTRAINT chk_domain_renewals_dates CHECK (expires_at > expires_before),
    CONSTRAINT chk_domain_renewals_simulated CHECK (simulated IN (0, 1))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
