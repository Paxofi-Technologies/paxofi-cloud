-- Refunds and credit notes (THREAT-MODEL-PAYMENTS.md PY-22 to PY-26; SRS
-- PAY-009, INV-004, BR-17). A refund belongs to one settled payment attempt;
-- its amount, destination and requester are written once. Only the state
-- and the decision columns move. Credit notes are insert-only, numbered
-- gap-free per year like invoices (kind 'credit' in document_sequences).

ALTER TABLE document_sequences
    DROP CHECK chk_document_sequences_kind,
    ADD CONSTRAINT chk_document_sequences_kind CHECK (kind IN ('order', 'invoice', 'credit'));

ALTER TABLE journal_entries
    DROP CHECK chk_journal_entries_kind,
    ADD CONSTRAINT chk_journal_entries_kind CHECK (kind IN ('invoice_issued', 'reversal', 'payment', 'gateway_fee', 'overpayment', 'unallocated', 'refund', 'credit_note'));

CREATE TABLE refunds (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    attempt_id CHAR(32) CHARACTER SET ascii NOT NULL,
    invoice_id CHAR(32) CHARACTER SET ascii NOT NULL,
    destination VARCHAR(8) CHARACTER SET ascii NOT NULL,
    state VARCHAR(20) CHARACTER SET ascii NOT NULL,
    amount_minor BIGINT NOT NULL,
    currency CHAR(3) CHARACTER SET ascii NOT NULL,
    reason VARCHAR(24) CHARACTER SET ascii NOT NULL,
    note VARCHAR(500) NULL,
    needs_approval TINYINT(1) NOT NULL,
    requested_by CHAR(32) CHARACTER SET ascii NOT NULL,
    requested_at DATETIME(6) NOT NULL,
    approved_by CHAR(32) CHARACTER SET ascii NULL,
    approved_at DATETIME(6) NULL,
    closed_by CHAR(32) CHARACTER SET ascii NULL,
    closed_at DATETIME(6) NULL,
    gateway_refund_id VARCHAR(20) CHARACTER SET ascii NULL,
    failure_reason VARCHAR(32) CHARACTER SET ascii NULL,
    completed_at DATETIME(6) NULL,
    state_changed_at DATETIME(6) NOT NULL,
    KEY idx_refunds_attempt (attempt_id),
    KEY idx_refunds_invoice (invoice_id),
    KEY idx_refunds_state (state, requested_at),
    CONSTRAINT fk_refunds_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    CONSTRAINT fk_refunds_attempt FOREIGN KEY (attempt_id) REFERENCES payment_attempts (id),
    CONSTRAINT fk_refunds_invoice FOREIGN KEY (invoice_id) REFERENCES invoices (id),
    CONSTRAINT fk_refunds_requested_by FOREIGN KEY (requested_by) REFERENCES staff_members (id),
    CONSTRAINT fk_refunds_approved_by FOREIGN KEY (approved_by) REFERENCES staff_members (id),
    CONSTRAINT fk_refunds_closed_by FOREIGN KEY (closed_by) REFERENCES staff_members (id),
    CONSTRAINT chk_refunds_destination CHECK (destination IN ('gateway', 'credit')),
    CONSTRAINT chk_refunds_state CHECK (state IN ('pending_approval', 'approved', 'submitted', 'completed', 'rejected', 'cancelled', 'failed')),
    CONSTRAINT chk_refunds_amount CHECK (amount_minor > 0 AND amount_minor <= 10000000000000),
    CONSTRAINT chk_refunds_currency CHECK (currency IN ('NGN', 'USD')),
    CONSTRAINT chk_refunds_reason CHECK (reason IN ('customer_request', 'duplicate_payment', 'not_delivered', 'provisioning_failed', 'goodwill', 'other')),
    -- PY-23 four-eyes: a refund that needs approval moves past it only with an approver who is not the requester.
    CONSTRAINT chk_refunds_four_eyes CHECK (approved_by IS NULL OR (needs_approval = 1 AND approved_by <> requested_by)),
    CONSTRAINT chk_refunds_approved CHECK (needs_approval = 0 OR state IN ('pending_approval', 'rejected', 'cancelled') OR approved_by IS NOT NULL),
    CONSTRAINT chk_refunds_gateway_id CHECK (gateway_refund_id IS NULL OR gateway_refund_id REGEXP '^[0-9]{1,20}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE credit_notes (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    number VARCHAR(20) CHARACTER SET ascii NOT NULL,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    invoice_id CHAR(32) CHARACTER SET ascii NOT NULL,
    refund_id CHAR(32) CHARACTER SET ascii NOT NULL,
    currency CHAR(3) CHARACTER SET ascii NOT NULL,
    net_minor BIGINT NOT NULL,
    tax_minor BIGINT NOT NULL,
    surcharge_minor BIGINT NOT NULL,
    total_minor BIGINT NOT NULL,
    issued_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_credit_notes_number (number),
    UNIQUE KEY uq_credit_notes_refund (refund_id),
    KEY idx_credit_notes_invoice (invoice_id),
    KEY idx_credit_notes_account (account_id, issued_at),
    CONSTRAINT fk_credit_notes_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    CONSTRAINT fk_credit_notes_invoice FOREIGN KEY (invoice_id) REFERENCES invoices (id),
    CONSTRAINT fk_credit_notes_refund FOREIGN KEY (refund_id) REFERENCES refunds (id),
    CONSTRAINT chk_credit_notes_currency CHECK (currency IN ('NGN', 'USD')),
    CONSTRAINT chk_credit_notes_amounts CHECK (net_minor >= 0 AND tax_minor >= 0 AND surcharge_minor >= 0
        AND total_minor = net_minor + tax_minor + surcharge_minor AND total_minor > 0 AND total_minor <= 10000000000000),
    CONSTRAINT chk_credit_notes_number CHECK (number REGEXP '^CN-[0-9]{4}-[0-9]{6,}$')
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
