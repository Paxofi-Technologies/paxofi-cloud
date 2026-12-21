-- Changing a domain's registrant contact (THREAT-MODEL-PROVISIONING.md
-- section 4.38, PV-322 to PV-328). Two tables, so the contact itself is never
-- in a job row (PV-327):
--   domain_contact_changes      the job: who asked, when, its state. No contact.
--   domain_registrant_contacts  the contact sent by one change, written once.
-- A domain's current contact is the one from its newest succeeded change;
-- a domain never changed here keeps the frozen invoice contact (PV-17).
-- `email_changed` says whether the change gave the registrant a new email
-- address, which restarts the registrar's 15-day verification (PV-330).
-- The runtime user may insert both and update only the job columns.
CREATE TABLE domain_contact_changes (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    domain_id CHAR(32) CHARACTER SET ascii NOT NULL,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    actor_id CHAR(32) CHARACTER SET ascii NOT NULL,
    email_changed TINYINT(1) NOT NULL,
    requested_at DATETIME(6) NOT NULL,
    state VARCHAR(12) CHARACTER SET ascii NOT NULL,
    attempts TINYINT UNSIGNED NOT NULL DEFAULT 0,
    next_attempt_at DATETIME(6) NULL,
    lease_token CHAR(32) CHARACTER SET ascii NULL,
    lease_expires_at DATETIME(6) NULL,
    last_code VARCHAR(32) CHARACTER SET ascii NULL,
    state_changed_at DATETIME(6) NOT NULL,
    KEY idx_domain_contact_changes_domain (domain_id, requested_at),
    KEY idx_domain_contact_changes_due (state, next_attempt_at),
    KEY idx_domain_contact_changes_lease (state, lease_expires_at),
    CONSTRAINT fk_domain_contact_changes_domain FOREIGN KEY (domain_id) REFERENCES domains (id),
    CONSTRAINT fk_domain_contact_changes_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    CONSTRAINT chk_domain_contact_changes_id CHECK (REGEXP_LIKE(id, '^[0-9a-f]{32}$', 'c')),
    CONSTRAINT chk_domain_contact_changes_email_changed CHECK (email_changed IN (0, 1)),
    CONSTRAINT chk_domain_contact_changes_state CHECK (state IN ('queued', 'running', 'retry_wait', 'succeeded', 'failed', 'needs_staff')),
    CONSTRAINT chk_domain_contact_changes_attempts CHECK (attempts <= 5),
    CONSTRAINT chk_domain_contact_changes_code CHECK (last_code IS NULL OR last_code REGEXP '^[a-z][a-z_]{0,31}$'),
    CONSTRAINT chk_domain_contact_changes_lease CHECK ((state = 'running') = (lease_token IS NOT NULL AND lease_expires_at IS NOT NULL)),
    CONSTRAINT chk_domain_contact_changes_due CHECK (state NOT IN ('queued', 'retry_wait') OR next_attempt_at IS NOT NULL)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- PV-324: the same limits as the invoice bill-to (BillingDetails), checked
-- again here: no control characters or angle brackets, a two-letter country,
-- an E.164 phone and a postcode, which every registrar needs (PV-79, PV-88).
CREATE TABLE domain_registrant_contacts (
    change_id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    domain_id CHAR(32) CHARACTER SET ascii NOT NULL,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    full_name VARCHAR(100) NOT NULL,
    company VARCHAR(100) NULL,
    email VARCHAR(254) NOT NULL,
    phone VARCHAR(16) CHARACTER SET ascii NOT NULL,
    address_line1 VARCHAR(120) NOT NULL,
    address_line2 VARCHAR(120) NULL,
    city VARCHAR(80) NOT NULL,
    region VARCHAR(80) NOT NULL,
    postcode VARCHAR(20) NOT NULL,
    country CHAR(2) CHARACTER SET ascii NOT NULL,
    created_at DATETIME(6) NOT NULL,
    KEY idx_domain_registrant_contacts_domain (domain_id),
    CONSTRAINT fk_domain_registrant_contacts_change FOREIGN KEY (change_id) REFERENCES domain_contact_changes (id),
    CONSTRAINT fk_domain_registrant_contacts_domain FOREIGN KEY (domain_id) REFERENCES domains (id),
    CONSTRAINT fk_domain_registrant_contacts_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    CONSTRAINT chk_domain_registrant_contacts_text CHECK (
        NOT REGEXP_LIKE(CONCAT_WS('', full_name, company, email, address_line1, address_line2, city, region, postcode), '[[:cntrl:]<>]')),
    CONSTRAINT chk_domain_registrant_contacts_email CHECK (REGEXP_LIKE(email, '^[^@[:space:]]+@[^@[:space:]]+[.][^@[:space:]]+$')),
    CONSTRAINT chk_domain_registrant_contacts_phone CHECK (REGEXP_LIKE(phone, '^[+][1-9][0-9]{6,14}$')),
    CONSTRAINT chk_domain_registrant_contacts_postcode CHECK (REGEXP_LIKE(postcode, '^[A-Za-z0-9 -]{1,20}$')),
    CONSTRAINT chk_domain_registrant_contacts_country CHECK (REGEXP_LIKE(country, '^[A-Z]{2}$', 'c'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
