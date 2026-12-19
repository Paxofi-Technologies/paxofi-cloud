-- Domain transfer in (THREAT-MODEL-PROVISIONING.md §4.32, PV-258 to PV-272).
-- A transfer is an order line of kind domain_transfer_in, fulfilled by a
-- domain_transfer_in job. Its transfer code is kept, sealed to the provider
-- worker's key, in domain_transfers_in until it is no longer needed (PV-261,
-- PV-262). A completed transfer is one `domains` row for the line (PV-267).
ALTER TABLE order_lines DROP CHECK chk_order_lines_kind;
ALTER TABLE order_lines DROP CHECK chk_order_lines_renew_privacy;
ALTER TABLE order_lines
    ADD CONSTRAINT chk_order_lines_kind CHECK (kind IN ('domain_register', 'domain_renew', 'domain_transfer_in')),
    -- PV-141, PV-264: a renewal makes no privacy choice; a registration or a transfer in does.
    ADD CONSTRAINT chk_order_lines_renew_privacy CHECK (kind <> 'domain_renew' OR whois_privacy IS NULL),
    ADD KEY idx_order_lines_domain_kind (domain, kind);

ALTER TABLE provisioning_jobs DROP CHECK chk_provisioning_jobs_kind;
ALTER TABLE provisioning_jobs ADD CONSTRAINT chk_provisioning_jobs_kind CHECK (kind IN ('domain_register', 'domain_renew', 'domain_transfer_in'));

CREATE TABLE domain_transfers_in (
    order_id CHAR(32) CHARACTER SET ascii NOT NULL,
    line_no SMALLINT UNSIGNED NOT NULL,
    -- PV-261: crypto_box_seal to the provider worker's intake key, base64url; never readable by the web tier.
    sealed_auth_code VARCHAR(700) CHARACTER SET ascii NULL,
    code_purged_at DATETIME(6) NULL,
    created_at DATETIME(6) NOT NULL,
    sent_at DATETIME(6) NULL,
    completed_at DATETIME(6) NULL,
    PRIMARY KEY (order_id, line_no),
    KEY idx_domain_transfers_in_purge (code_purged_at, created_at),
    CONSTRAINT fk_domain_transfers_in_line FOREIGN KEY (order_id, line_no) REFERENCES order_lines (order_id, line_no),
    CONSTRAINT chk_domain_transfers_in_code CHECK (sealed_auth_code IS NULL OR sealed_auth_code REGEXP '^[A-Za-z0-9_-]{40,700}$'),
    -- PV-262: a code is either kept or purged, never both.
    CONSTRAINT chk_domain_transfers_in_purge CHECK ((sealed_auth_code IS NULL) = (code_purged_at IS NOT NULL)),
    CONSTRAINT chk_domain_transfers_in_completed CHECK (completed_at IS NULL OR (sent_at IS NOT NULL AND sealed_auth_code IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
