-- The registrar's own automatic renewal, and renewals nobody paid for
-- (THREAT-MODEL-EXISTING-DOMAINS.md section 11, ED-23 to ED-30).
ALTER TABLE registrar_domains
    -- ED-24: what the registrar said last; NULL when it does not say.
    ADD COLUMN renews_itself TINYINT(1) NULL,
    -- ED-26: a staff member asked to turn it off, for a domain without a customer.
    ADD COLUMN renewal_off_by CHAR(32) CHARACTER SET ascii NULL,
    ADD COLUMN renewal_off_after DATETIME(6) NULL,
    ADD COLUMN renewal_off_code VARCHAR(32) CHARACTER SET ascii NULL,
    ADD KEY idx_registrar_domains_renews (renews_itself, registrar),
    ADD CONSTRAINT chk_registrar_domains_renews CHECK (renews_itself IS NULL OR renews_itself IN (0, 1));

-- ED-28: when staff last looked on the registrar's own site.
ALTER TABLE registrar_domain_syncs
    ADD COLUMN renewal_checked_at DATETIME(6) NULL,
    ADD COLUMN renewal_checked_by CHAR(32) CHARACTER SET ascii NULL,
    ADD CONSTRAINT chk_registrar_domain_syncs_checked CHECK ((renewal_checked_at IS NULL) = (renewal_checked_by IS NULL));

-- ED-27: the expiry moved forward at the registrar. Decided a day later:
-- 'paid' when a renewal here explains it, else 'unpaid' until staff close it.
CREATE TABLE registrar_renewals_seen (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    registrar_domain_id CHAR(32) CHARACTER SET ascii NOT NULL,
    expires_before DATETIME(6) NOT NULL,
    expires_at DATETIME(6) NOT NULL,
    seen_at DATETIME(6) NOT NULL,
    decide_at DATETIME(6) NOT NULL,
    state VARCHAR(8) CHARACTER SET ascii NOT NULL DEFAULT 'seen',
    closed_at DATETIME(6) NULL,
    closed_by CHAR(32) CHARACTER SET ascii NULL,
    UNIQUE KEY uq_registrar_renewals_seen (registrar_domain_id, expires_at),
    KEY idx_registrar_renewals_seen_state (state, decide_at),
    CONSTRAINT fk_registrar_renewals_seen_domain FOREIGN KEY (registrar_domain_id) REFERENCES registrar_domains (id),
    CONSTRAINT chk_registrar_renewals_seen_state CHECK (state IN ('seen', 'paid', 'unpaid', 'closed')),
    CONSTRAINT chk_registrar_renewals_seen_dates CHECK (expires_at > expires_before),
    CONSTRAINT chk_registrar_renewals_seen_closed CHECK ((state = 'closed') = (closed_at IS NOT NULL) AND (closed_at IS NULL) = (closed_by IS NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
