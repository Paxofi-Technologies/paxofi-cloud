-- Manual bank credit (THREAT-MODEL-PAYMENTS.md §22).
-- Money a customer paid by hand into a Paxofi bank account, recorded by one
-- member of staff and approved by another (MC-2), each stage by two people.
-- A row is never deleted; it moves pending_approval -> credited | rejected |
-- cancelled, and credited -> reversal_pending -> reversed | credited.
-- rollback: yes, older code never reads this table, the new ledger account or the new kinds
INSERT INTO ledger_accounts (code, name, normal_side, per_customer) VALUES
    ('bank_receipts', 'Money received in Paxofi bank accounts', 'debit', 0);

ALTER TABLE journal_entries
    DROP CHECK chk_journal_entries_kind,
    ADD CONSTRAINT chk_journal_entries_kind CHECK (kind IN ('invoice_issued', 'reversal', 'payment', 'gateway_fee', 'overpayment', 'unallocated', 'refund', 'credit_note', 'credit_applied', 'credit_topup', 'manual_credit'));

ALTER TABLE document_sequences
    DROP CHECK chk_document_sequences_kind,
    ADD CONSTRAINT chk_document_sequences_kind CHECK (kind IN ('order', 'invoice', 'credit', 'topup', 'manual'));

CREATE TABLE manual_credits (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    number VARCHAR(20) CHARACTER SET ascii NOT NULL,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    amount_minor BIGINT NOT NULL,
    currency CHAR(3) CHARACTER SET ascii NOT NULL,
    received_on DATE NOT NULL,
    bank_reference VARCHAR(64) CHARACTER SET ascii NOT NULL,
    sender_name VARCHAR(120) NOT NULL,
    receiving_last4 CHAR(4) CHARACTER SET ascii NOT NULL,
    note VARCHAR(500) NOT NULL,
    state VARCHAR(20) CHARACTER SET ascii NOT NULL,
    requested_by CHAR(32) CHARACTER SET ascii NOT NULL,
    requested_at DATETIME(6) NOT NULL,
    decided_by CHAR(32) CHARACTER SET ascii NULL,
    decided_at DATETIME(6) NULL,
    decision_note VARCHAR(500) NULL,
    entry_id CHAR(32) CHARACTER SET ascii NULL,
    reversal_reason VARCHAR(24) CHARACTER SET ascii NULL,
    reversal_note VARCHAR(500) NULL,
    reversal_requested_by CHAR(32) CHARACTER SET ascii NULL,
    reversal_requested_at DATETIME(6) NULL,
    reversal_decided_by CHAR(32) CHARACTER SET ascii NULL,
    reversal_decided_at DATETIME(6) NULL,
    reversal_entry_id CHAR(32) CHARACTER SET ascii NULL,
    state_changed_at DATETIME(6) NOT NULL,
    -- MC-5: a reference is free again once its request was rejected or cancelled.
    live_reference VARCHAR(64) CHARACTER SET ascii GENERATED ALWAYS AS (CASE WHEN state IN ('rejected', 'cancelled') THEN NULL ELSE bank_reference END) STORED,
    UNIQUE KEY uq_manual_credits_number (number),
    UNIQUE KEY uq_manual_credits_reference (live_reference),
    UNIQUE KEY uq_manual_credits_entry (entry_id),
    UNIQUE KEY uq_manual_credits_reversal_entry (reversal_entry_id),
    KEY idx_manual_credits_account (account_id, requested_at),
    KEY idx_manual_credits_state (state, requested_at),
    CONSTRAINT fk_manual_credits_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    CONSTRAINT fk_manual_credits_requested_by FOREIGN KEY (requested_by) REFERENCES staff_members (id),
    CONSTRAINT fk_manual_credits_decided_by FOREIGN KEY (decided_by) REFERENCES staff_members (id),
    CONSTRAINT fk_manual_credits_reversal_requested_by FOREIGN KEY (reversal_requested_by) REFERENCES staff_members (id),
    CONSTRAINT fk_manual_credits_reversal_decided_by FOREIGN KEY (reversal_decided_by) REFERENCES staff_members (id),
    CONSTRAINT fk_manual_credits_entry FOREIGN KEY (entry_id) REFERENCES journal_entries (id),
    CONSTRAINT fk_manual_credits_reversal_entry FOREIGN KEY (reversal_entry_id) REFERENCES journal_entries (id),
    CONSTRAINT chk_manual_credits_number CHECK (number REGEXP '^PXM-[0-9]{4}-[0-9]{6,12}$'),
    CONSTRAINT chk_manual_credits_currency CHECK (currency = 'NGN'),
    CONSTRAINT chk_manual_credits_amount CHECK (amount_minor >= 10000 AND amount_minor <= 500000000),
    CONSTRAINT chk_manual_credits_reference CHECK (bank_reference REGEXP '^[A-Z0-9./_-]{4,64}$'),
    CONSTRAINT chk_manual_credits_last4 CHECK (receiving_last4 REGEXP '^[0-9]{4}$'),
    CONSTRAINT chk_manual_credits_state CHECK (state IN ('pending_approval', 'rejected', 'cancelled', 'credited', 'reversal_pending', 'reversed')),
    CONSTRAINT chk_manual_credits_cancelled CHECK (state <> 'cancelled' OR decided_by = requested_by),
    CONSTRAINT chk_manual_credits_reason CHECK (reversal_reason IS NULL OR reversal_reason IN ('recorded_in_error', 'returned_to_customer', 'bank_recalled')),
    -- MC-2, MC-7: never the same member for both halves of a stage; only the asker cancels.
    -- A reversal that is rejected or cancelled clears its columns (the audit trail keeps it).
    CONSTRAINT chk_manual_credits_second_person CHECK (decided_by IS NULL OR decided_by <> requested_by OR state = 'cancelled'),
    CONSTRAINT chk_manual_credits_reversal_second_person CHECK (reversal_decided_by IS NULL OR reversal_decided_by <> reversal_requested_by),
    CONSTRAINT chk_manual_credits_decided CHECK ((state = 'pending_approval') = (decided_at IS NULL) AND (decided_at IS NULL) = (decided_by IS NULL)),
    CONSTRAINT chk_manual_credits_posted CHECK ((entry_id IS NOT NULL) = (state IN ('credited', 'reversal_pending', 'reversed'))),
    CONSTRAINT chk_manual_credits_reversal CHECK ((state = 'reversal_pending') <= (reversal_requested_by IS NOT NULL AND reversal_reason IS NOT NULL AND reversal_note IS NOT NULL AND reversal_requested_at IS NOT NULL)),
    CONSTRAINT chk_manual_credits_reversed CHECK ((reversal_entry_id IS NOT NULL) = (state = 'reversed') AND (state = 'reversed') <= (reversal_decided_by IS NOT NULL AND reversal_decided_at IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
