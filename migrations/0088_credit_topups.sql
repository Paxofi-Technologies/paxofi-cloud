-- Adding funds to account credit (payments threat model §18, TF-4).
-- A top-up is what the customer asked to add; it is not an invoice and sells
-- nothing. It is written once and never changed: whether it is open, paid or
-- failed is read from its one payment attempt, so the two cannot disagree.
-- A payment attempt belongs to exactly one invoice or one top-up.
CREATE TABLE credit_topups (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    number VARCHAR(20) CHARACTER SET ascii NOT NULL,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    requested_by CHAR(32) CHARACTER SET ascii NOT NULL,
    amount_minor BIGINT NOT NULL,
    currency CHAR(3) CHARACTER SET ascii NOT NULL,
    created_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_credit_topups_number (number),
    KEY idx_credit_topups_account (account_id, created_at),
    CONSTRAINT fk_credit_topups_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    CONSTRAINT fk_credit_topups_identity FOREIGN KEY (requested_by) REFERENCES identities (id),
    CONSTRAINT chk_credit_topups_number CHECK (number REGEXP '^PXT-[0-9]{4}-[0-9]{6,12}$'),
    CONSTRAINT chk_credit_topups_currency CHECK (currency IN ('NGN', 'USD')),
    CONSTRAINT chk_credit_topups_amount CHECK (amount_minor > 0 AND amount_minor <= 10000000000000)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

ALTER TABLE payment_attempts
    MODIFY invoice_id CHAR(32) CHARACTER SET ascii NULL,
    ADD COLUMN topup_id CHAR(32) CHARACTER SET ascii NULL AFTER invoice_id,
    ADD UNIQUE KEY uq_payment_attempts_topup (topup_id),
    ADD CONSTRAINT fk_payment_attempts_topup FOREIGN KEY (topup_id) REFERENCES credit_topups (id),
    ADD CONSTRAINT chk_payment_attempts_subject CHECK ((invoice_id IS NULL) <> (topup_id IS NULL));

ALTER TABLE document_sequences
    DROP CHECK chk_document_sequences_kind,
    ADD CONSTRAINT chk_document_sequences_kind CHECK (kind IN ('order', 'invoice', 'credit', 'topup'));

ALTER TABLE journal_entries
    DROP CHECK chk_journal_entries_kind,
    ADD CONSTRAINT chk_journal_entries_kind CHECK (kind IN ('invoice_issued', 'reversal', 'payment', 'gateway_fee', 'overpayment', 'unallocated', 'refund', 'credit_note', 'credit_applied', 'credit_topup'));
