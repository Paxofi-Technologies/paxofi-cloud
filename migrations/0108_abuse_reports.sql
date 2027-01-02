-- Abuse reports from the public form and from our abuse mailbox
-- (THREAT-MODEL-ABUSE-REPORTS.md). The "Public abuse report form" switch
-- has no row, so it is off.
-- rollback: yes, older code never reads this table
CREATE TABLE abuse_reports (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    -- Random, so it does not tell how many reports there are.
    reference CHAR(10) CHARACTER SET ascii NOT NULL,
    kind VARCHAR(16) CHARACTER SET ascii NOT NULL,
    -- As the reporter typed it. Never opened or looked up by us (AB-8).
    address VARCHAR(1000) NOT NULL,
    -- The name in it, when it can be read as one.
    host VARCHAR(253) CHARACTER SET ascii NULL,
    details TEXT NOT NULL,
    reporter_name VARCHAR(100) NOT NULL,
    reporter_email VARCHAR(254) NOT NULL,
    -- Who typed it in from an email (AB-13); null for the form.
    entered_by CHAR(32) CHARACTER SET ascii NULL,
    state VARCHAR(8) CHARACTER SET ascii NOT NULL,
    created_at DATETIME(6) NOT NULL,
    due_at DATETIME(6) NOT NULL,
    taken_by CHAR(32) CHARACTER SET ascii NULL,
    taken_at DATETIME(6) NULL,
    -- AB-10: when the email about the missed target was sent.
    alerted_at DATETIME(6) NULL,
    closed_by CHAR(32) CHARACTER SET ascii NULL,
    closed_at DATETIME(6) NULL,
    result VARCHAR(8) CHARACTER SET ascii NULL,
    note TEXT NULL,
    UNIQUE KEY uq_abuse_reports_reference (reference),
    KEY idx_abuse_reports_state (state, due_at),
    KEY idx_abuse_reports_host (host),
    KEY idx_abuse_reports_closed (closed_at),
    CONSTRAINT fk_abuse_reports_entered FOREIGN KEY (entered_by) REFERENCES staff_members (id),
    CONSTRAINT fk_abuse_reports_taken FOREIGN KEY (taken_by) REFERENCES staff_members (id),
    CONSTRAINT fk_abuse_reports_closed FOREIGN KEY (closed_by) REFERENCES staff_members (id),
    CONSTRAINT chk_abuse_reports_reference CHECK (reference REGEXP '^A-[2-9A-Z]{8}$'),
    CONSTRAINT chk_abuse_reports_kind CHECK (kind IN ('phishing', 'malware', 'child_safety', 'spam', 'content', 'other')),
    CONSTRAINT chk_abuse_reports_state CHECK (state IN ('open', 'taken', 'closed')),
    CONSTRAINT chk_abuse_reports_text CHECK (address <> '' AND details <> '' AND reporter_name <> '' AND reporter_email <> ''),
    CONSTRAINT chk_abuse_reports_taken CHECK ((taken_by IS NULL) = (taken_at IS NULL) AND (state = 'open') = (taken_at IS NULL)),
    CONSTRAINT chk_abuse_reports_result CHECK ((state = 'closed') = (closed_at IS NOT NULL) AND (closed_at IS NULL) = (closed_by IS NULL)
        AND (closed_at IS NULL) = (result IS NULL) AND (closed_at IS NULL) = (note IS NULL)
        AND (result IS NULL OR result IN ('acted', 'not_ours', 'no_abuse')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
