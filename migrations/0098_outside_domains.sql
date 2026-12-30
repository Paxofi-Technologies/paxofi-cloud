-- DNS for domains registered elsewhere (THREAT-MODEL-PROVISIONING.md §4.51,
-- PV-402 to PV-413): the domains a customer has shown they control, and the
-- "DNS for outside domains" switch, which starts Off. Their records and
-- changes are kept in dns_records and dns_changes like any other zone, so a
-- domain_id there is a domains.id or an outside_domains.id. The runtime reads
-- and locks that row in the same transaction before it writes either.
-- rollback: yes, older code joins domains, so it never reads or sends an outside domain's rows
ALTER TABLE dns_records DROP FOREIGN KEY fk_dns_records_domain;
ALTER TABLE dns_changes DROP FOREIGN KEY fk_dns_changes_domain;
ALTER TABLE dns_record_flags DROP FOREIGN KEY fk_dns_record_flags_domain;

CREATE TABLE outside_domains (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    name VARCHAR(253) CHARACTER SET ascii NOT NULL,
    simulated TINYINT(1) NOT NULL,
    -- PV-403: published in DNS by the customer, so not a secret. New for every row.
    token CHAR(32) CHARACTER SET ascii NOT NULL,
    added_by CHAR(32) CHARACTER SET ascii NOT NULL,
    added_at DATETIME(6) NOT NULL,
    check_requested_at DATETIME(6) NULL,
    checked_at DATETIME(6) NULL,
    last_code VARCHAR(16) CHARACTER SET ascii NULL,
    verified_at DATETIME(6) NULL,
    -- PV-408: whether the domain was sent to our name servers at the last clear reading, and when it last was.
    uses_ours TINYINT(1) NULL,
    used_ours_at DATETIME(6) NULL,
    ns_checked_at DATETIME(6) NULL,
    suspended_at DATETIME(6) NULL,
    suspended_by CHAR(32) CHARACTER SET ascii NULL,
    suspend_reason VARCHAR(500) NULL,
    removed_at DATETIME(6) NULL,
    removed_reason VARCHAR(16) CHARACTER SET ascii NULL,
    -- When its zone was removed from our DNS servers; null while it may be there.
    zone_gone_at DATETIME(6) NULL,
    -- PV-404: one verified holder per name, and one open entry per account and name.
    active_name VARCHAR(253) CHARACTER SET ascii GENERATED ALWAYS AS (IF(verified_at IS NOT NULL AND removed_at IS NULL, name, NULL)) STORED,
    open_name VARCHAR(253) CHARACTER SET ascii GENERATED ALWAYS AS (IF(removed_at IS NULL, name, NULL)) STORED,
    UNIQUE KEY uq_outside_domains_active (active_name),
    UNIQUE KEY uq_outside_domains_open (account_id, open_name),
    KEY idx_outside_domains_name (name),
    KEY idx_outside_domains_check (check_requested_at),
    KEY idx_outside_domains_ns (removed_at, ns_checked_at),
    CONSTRAINT fk_outside_domains_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    CONSTRAINT chk_outside_domains_code CHECK (last_code IS NULL OR last_code IN ('verified', 'record_missing', 'no_answer', 'held_here')),
    CONSTRAINT chk_outside_domains_suspended CHECK ((suspended_at IS NULL) = (suspended_by IS NULL) AND (suspended_at IS NULL) = (suspend_reason IS NULL)),
    CONSTRAINT chk_outside_domains_removed CHECK ((removed_at IS NULL) = (removed_reason IS NULL)),
    CONSTRAINT chk_outside_domains_reason CHECK (removed_reason IS NULL OR removed_reason IN ('customer', 'proved_again', 'not_used', 'registered_here', 'moved_here'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

ALTER TABLE operating_switches
    DROP CHECK chk_operating_switches_level,
    ADD CONSTRAINT chk_operating_switches_level CHECK ((switch_key IN ('new_orders', 'hosting_sales', 'outside_dns')) = (order_level IS NOT NULL)),
    DROP CHECK chk_operating_switches_level_fits,
    ADD CONSTRAINT chk_operating_switches_level_fits CHECK (order_level IS NULL OR (switch_key = 'new_orders' AND order_level <> 'test') OR (switch_key IN ('hosting_sales', 'outside_dns') AND order_level IN ('on', 'test', 'off')));

ALTER TABLE operating_switch_changes
    DROP CHECK chk_operating_switch_changes_level,
    ADD CONSTRAINT chk_operating_switch_changes_level CHECK ((switch_key IN ('new_orders', 'hosting_sales', 'outside_dns')) = (order_level IS NOT NULL)),
    DROP CHECK chk_operating_switch_changes_level_fits,
    ADD CONSTRAINT chk_operating_switch_changes_level_fits CHECK (order_level IS NULL OR (switch_key = 'new_orders' AND order_level <> 'test') OR (switch_key IN ('hosting_sales', 'outside_dns') AND order_level IN ('on', 'test', 'off')));

INSERT INTO operating_switches (switch_key, scope, is_on, order_level, changed_at, changed_by, change_id) VALUES
    ('outside_dns', '', 0, 'off', UTC_TIMESTAMP(6), 'migration', NULL);
