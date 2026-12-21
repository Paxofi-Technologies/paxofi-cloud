-- Abuse hold on a registered domain (THREAT-MODEL-PROVISIONING.md section
-- 4.39, PV-336 to PV-340). One row per hold. While a hold is open (no
-- released_at) the domain cannot be unlocked, given a transfer code, or have
-- its name servers or privacy changed; renewal stays allowed. A different
-- staff member lifts it (PV-338, checked here too). The free-text reasons are
-- for staff only and never go into an audit event, an email or a log
-- (PV-340). The runtime user may insert a hold and then only record the
-- registrar-side hold and the release; it may never delete one.
CREATE TABLE domain_abuse_holds (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    domain_id CHAR(32) CHARACTER SET ascii NOT NULL,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    category VARCHAR(20) CHARACTER SET ascii NOT NULL,
    reason VARCHAR(500) NOT NULL,
    placed_by CHAR(32) CHARACTER SET ascii NOT NULL,
    placed_at DATETIME(6) NOT NULL,
    registrar_hold_by CHAR(32) CHARACTER SET ascii NULL,
    registrar_hold_at DATETIME(6) NULL,
    released_by CHAR(32) CHARACTER SET ascii NULL,
    released_at DATETIME(6) NULL,
    release_reason VARCHAR(500) NULL,
    -- One open hold per domain.
    open_domain_id CHAR(32) CHARACTER SET ascii GENERATED ALWAYS AS (CASE WHEN released_at IS NULL THEN domain_id END) STORED,
    UNIQUE KEY uq_domain_abuse_holds_open (open_domain_id),
    KEY idx_domain_abuse_holds_domain (domain_id, placed_at),
    KEY idx_domain_abuse_holds_account (account_id, released_at),
    CONSTRAINT fk_domain_abuse_holds_domain FOREIGN KEY (domain_id) REFERENCES domains (id),
    CONSTRAINT chk_domain_abuse_holds_category CHECK (category IN ('phishing', 'malware', 'botnet', 'spam', 'illegal_content', 'fraud', 'other')),
    CONSTRAINT chk_domain_abuse_holds_reason CHECK (CHAR_LENGTH(reason) BETWEEN 1 AND 500),
    CONSTRAINT chk_domain_abuse_holds_registrar CHECK ((registrar_hold_by IS NULL) = (registrar_hold_at IS NULL)),
    CONSTRAINT chk_domain_abuse_holds_release CHECK (
        (released_at IS NULL AND released_by IS NULL AND release_reason IS NULL)
        OR (released_at IS NOT NULL AND released_by IS NOT NULL AND released_by <> placed_by
            AND release_reason IS NOT NULL AND CHAR_LENGTH(release_reason) BETWEEN 1 AND 500))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
