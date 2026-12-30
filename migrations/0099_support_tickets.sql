-- Support tickets (THREAT-MODEL-SUPPORT.md): the ticket, what was said, and
-- in a table of their own the internal notes, which no customer code reads (SU-4).
-- rollback: yes, older code never reads these tables
CREATE TABLE support_tickets (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    -- Random, so it does not tell how many tickets there are.
    reference CHAR(10) CHARACTER SET ascii NOT NULL,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    opened_by CHAR(32) CHARACTER SET ascii NOT NULL,
    department VARCHAR(16) CHARACTER SET ascii NOT NULL,
    priority VARCHAR(8) CHARACTER SET ascii NOT NULL,
    subject VARCHAR(150) NOT NULL,
    -- SU-3: what it is about, with the name copied; not a foreign key, because it may be one of three tables.
    service_type VARCHAR(8) CHARACTER SET ascii NULL,
    service_id CHAR(32) CHARACTER SET ascii NULL,
    service_name VARCHAR(253) CHARACTER SET ascii NULL,
    -- open: waiting for us. answered: waiting for the customer.
    status VARCHAR(8) CHARACTER SET ascii NOT NULL,
    assigned_to CHAR(32) CHARACTER SET ascii NULL,
    created_at DATETIME(6) NOT NULL,
    last_message_at DATETIME(6) NOT NULL,
    answer_due_at DATETIME(6) NOT NULL,
    first_answered_at DATETIME(6) NULL,
    -- SU-8: when the email about the missed target was sent.
    alerted_at DATETIME(6) NULL,
    closed_at DATETIME(6) NULL,
    closed_by VARCHAR(8) CHARACTER SET ascii NULL,
    UNIQUE KEY uq_support_tickets_reference (reference),
    KEY idx_support_tickets_account (account_id, last_message_at),
    KEY idx_support_tickets_status (status, last_message_at),
    KEY idx_support_tickets_due (alerted_at, first_answered_at, answer_due_at),
    KEY idx_support_tickets_closed (closed_at),
    CONSTRAINT fk_support_tickets_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    CONSTRAINT fk_support_tickets_opened_by FOREIGN KEY (opened_by) REFERENCES identities (id),
    CONSTRAINT fk_support_tickets_assigned FOREIGN KEY (assigned_to) REFERENCES staff_members (id),
    CONSTRAINT chk_support_tickets_department CHECK (department IN ('billing', 'technical', 'sales', 'abuse')),
    CONSTRAINT chk_support_tickets_priority CHECK (priority IN ('urgent', 'high', 'normal', 'low')),
    CONSTRAINT chk_support_tickets_subject CHECK (subject <> ''),
    CONSTRAINT chk_support_tickets_service CHECK ((service_type IS NULL) = (service_id IS NULL) AND (service_type IS NULL) = (service_name IS NULL)
        AND (service_type IS NULL OR service_type IN ('domain', 'hosting', 'invoice'))),
    CONSTRAINT chk_support_tickets_status CHECK (status IN ('open', 'answered', 'closed')),
    CONSTRAINT chk_support_tickets_closed CHECK ((status = 'closed') = (closed_at IS NOT NULL) AND (closed_at IS NULL) = (closed_by IS NULL)
        AND (closed_by IS NULL OR closed_by IN ('customer', 'staff')))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- What the customer and we said. Written once (SU-13).
CREATE TABLE support_messages (
    seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    ticket_id CHAR(32) CHARACTER SET ascii NOT NULL,
    -- Exactly one of the two wrote it.
    identity_id CHAR(32) CHARACTER SET ascii NULL,
    staff_id CHAR(32) CHARACTER SET ascii NULL,
    body TEXT NOT NULL,
    created_at DATETIME(6) NOT NULL,
    KEY idx_support_messages_ticket (ticket_id, seq),
    CONSTRAINT fk_support_messages_ticket FOREIGN KEY (ticket_id) REFERENCES support_tickets (id) ON DELETE CASCADE,
    CONSTRAINT fk_support_messages_identity FOREIGN KEY (identity_id) REFERENCES identities (id),
    CONSTRAINT fk_support_messages_staff FOREIGN KEY (staff_id) REFERENCES staff_members (id),
    CONSTRAINT chk_support_messages_author CHECK ((identity_id IS NULL) <> (staff_id IS NULL)),
    CONSTRAINT chk_support_messages_body CHECK (body <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- SU-4: for staff only.
CREATE TABLE support_notes (
    seq BIGINT UNSIGNED NOT NULL AUTO_INCREMENT PRIMARY KEY,
    ticket_id CHAR(32) CHARACTER SET ascii NOT NULL,
    staff_id CHAR(32) CHARACTER SET ascii NOT NULL,
    body TEXT NOT NULL,
    created_at DATETIME(6) NOT NULL,
    KEY idx_support_notes_ticket (ticket_id, seq),
    CONSTRAINT fk_support_notes_ticket FOREIGN KEY (ticket_id) REFERENCES support_tickets (id) ON DELETE CASCADE,
    CONSTRAINT fk_support_notes_staff FOREIGN KEY (staff_id) REFERENCES staff_members (id),
    CONSTRAINT chk_support_notes_body CHECK (body <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE support_saved_replies (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    title VARCHAR(80) NOT NULL,
    body TEXT NOT NULL,
    updated_by CHAR(32) CHARACTER SET ascii NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_support_saved_replies_title (title),
    CONSTRAINT fk_support_saved_replies_staff FOREIGN KEY (updated_by) REFERENCES staff_members (id),
    CONSTRAINT chk_support_saved_replies_text CHECK (title <> '' AND body <> '')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- News about a ticket in the customer's bell (THREAT-MODEL-NOTIFICATIONS.md NB-7).
ALTER TABLE customer_notices
    DROP CHECK chk_customer_notices_area,
    ADD CONSTRAINT chk_customer_notices_area CHECK (area IN ('billing', 'domains', 'hosting', 'security', 'support'));
