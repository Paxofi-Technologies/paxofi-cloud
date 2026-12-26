-- Refunds of an unspent top-up, and holds on an account's credit (payments
-- threat model §18, TF-10, TF-11).
-- A top-up has no invoice, so its refund has none either. Such a refund can
-- only go back to the payment it came from, never to credit.
ALTER TABLE refunds
    MODIFY invoice_id CHAR(32) CHARACTER SET ascii NULL,
    ADD CONSTRAINT chk_refunds_subject CHECK (invoice_id IS NOT NULL OR (attempt_id IS NOT NULL AND destination = 'gateway'));

ALTER TABLE external_refunds
    MODIFY invoice_id CHAR(32) CHARACTER SET ascii NULL;

-- TF-11: placed by one member of staff, lifted by another, never removed.
CREATE TABLE credit_holds (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    held_at DATETIME(6) NOT NULL,
    held_by CHAR(32) CHARACTER SET ascii NOT NULL,
    note VARCHAR(500) NOT NULL,
    lifted_at DATETIME(6) NULL,
    lifted_by CHAR(32) CHARACTER SET ascii NULL,
    lift_note VARCHAR(500) NULL,
    open_account CHAR(32) CHARACTER SET ascii GENERATED ALWAYS AS (CASE WHEN lifted_at IS NULL THEN account_id ELSE NULL END) STORED,
    UNIQUE KEY uq_credit_holds_open (open_account),
    KEY idx_credit_holds_account (account_id, held_at),
    CONSTRAINT fk_credit_holds_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    CONSTRAINT fk_credit_holds_held_by FOREIGN KEY (held_by) REFERENCES staff_members (id),
    CONSTRAINT fk_credit_holds_lifted_by FOREIGN KEY (lifted_by) REFERENCES staff_members (id),
    CONSTRAINT chk_credit_holds_lifted CHECK ((lifted_at IS NULL) = (lifted_by IS NULL) AND (lifted_at IS NULL) = (lift_note IS NULL)),
    CONSTRAINT chk_credit_holds_second_person CHECK (lifted_by IS NULL OR lifted_by <> held_by)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
