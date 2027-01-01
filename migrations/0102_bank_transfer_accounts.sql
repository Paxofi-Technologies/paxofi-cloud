-- Bank transfer accounts from Paystack (THREAT-MODEL-PAYMENTS.md §21).
-- One receiving account number per PaxofiCloud account (BT-1). What is kept
-- is ours: the Paystack customer code and the account Paystack gave us, never
-- the customer's own bank details (BT-3, BT-4, PY-19). A failed request may be
-- asked again, which moves the row back to `requested`.
-- rollback: yes, older code never reads these tables
CREATE TABLE bank_transfer_accounts (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    gateway VARCHAR(16) CHARACTER SET ascii NOT NULL,
    requested_by CHAR(32) CHARACTER SET ascii NOT NULL,
    state VARCHAR(16) CHARACTER SET ascii NOT NULL,
    customer_code VARCHAR(32) CHARACTER SET ascii NULL,
    gateway_account_id VARCHAR(20) CHARACTER SET ascii NULL,
    account_number CHAR(10) CHARACTER SET ascii NULL,
    account_name VARCHAR(120) NULL,
    bank_name VARCHAR(80) NULL,
    failure_reason VARCHAR(32) CHARACTER SET ascii NULL,
    tries SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    claimed_at DATETIME(6) NULL,
    requested_at DATETIME(6) NOT NULL,
    issued_at DATETIME(6) NULL,
    state_changed_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_bank_transfer_accounts_account (account_id),
    UNIQUE KEY uq_bank_transfer_accounts_number (gateway, account_number),
    UNIQUE KEY uq_bank_transfer_accounts_customer (gateway, customer_code),
    KEY idx_bank_transfer_accounts_state (state, requested_at),
    CONSTRAINT fk_bank_transfer_accounts_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    CONSTRAINT fk_bank_transfer_accounts_identity FOREIGN KEY (requested_by) REFERENCES identities (id),
    CONSTRAINT chk_bank_transfer_accounts_gateway CHECK (gateway IN ('paystack')),
    CONSTRAINT chk_bank_transfer_accounts_state CHECK (state IN ('requested', 'active', 'failed')),
    CONSTRAINT chk_bank_transfer_accounts_customer CHECK (customer_code IS NULL OR customer_code REGEXP '^CUS_[a-z0-9]{6,28}$'),
    CONSTRAINT chk_bank_transfer_accounts_number CHECK (account_number IS NULL OR account_number REGEXP '^[0-9]{10}$'),
    CONSTRAINT chk_bank_transfer_accounts_gateway_id CHECK (gateway_account_id IS NULL OR gateway_account_id REGEXP '^[1-9][0-9]{0,19}$'),
    CONSTRAINT chk_bank_transfer_accounts_active CHECK (state <> 'active' OR (customer_code IS NOT NULL AND account_number IS NOT NULL AND gateway_account_id IS NOT NULL AND issued_at IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- Transfers to check (BT-5 to BT-11). A row is written once per Paystack
-- reference, by a genuine webhook or the nightly comparison, and only its
-- state and check columns move. `credited` names the payment attempt made
-- for it; no sender name, bank or account number is kept (BT-15).
CREATE TABLE bank_transfer_receipts (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    gateway VARCHAR(16) CHARACTER SET ascii NOT NULL,
    gateway_reference VARCHAR(100) CHARACTER SET ascii NOT NULL,
    source VARCHAR(16) CHARACTER SET ascii NOT NULL,
    payload_sha256 CHAR(64) CHARACTER SET ascii NULL,
    state VARCHAR(16) CHARACTER SET ascii NOT NULL,
    reason VARCHAR(32) CHARACTER SET ascii NULL,
    transfer_account_id CHAR(32) CHARACTER SET ascii NULL,
    attempt_id CHAR(32) CHARACTER SET ascii NULL,
    gateway_transaction_id VARCHAR(20) CHARACTER SET ascii NULL,
    amount_minor BIGINT NULL,
    currency CHAR(3) CHARACTER SET ascii NULL,
    checks SMALLINT UNSIGNED NOT NULL DEFAULT 0,
    next_check_at DATETIME(6) NULL,
    claimed_at DATETIME(6) NULL,
    received_at DATETIME(6) NOT NULL,
    state_changed_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_bank_transfer_receipts_reference (gateway, gateway_reference),
    UNIQUE KEY uq_bank_transfer_receipts_transaction (gateway, gateway_transaction_id),
    UNIQUE KEY uq_bank_transfer_receipts_attempt (attempt_id),
    KEY idx_bank_transfer_receipts_due (state, next_check_at),
    CONSTRAINT fk_bank_transfer_receipts_account FOREIGN KEY (transfer_account_id) REFERENCES bank_transfer_accounts (id),
    CONSTRAINT fk_bank_transfer_receipts_attempt FOREIGN KEY (attempt_id) REFERENCES payment_attempts (id),
    CONSTRAINT chk_bank_transfer_receipts_gateway CHECK (gateway IN ('paystack')),
    CONSTRAINT chk_bank_transfer_receipts_reference CHECK (gateway_reference REGEXP '^[A-Za-z0-9][A-Za-z0-9._=-]{0,99}$'),
    CONSTRAINT chk_bank_transfer_receipts_source CHECK (source IN ('webhook', 'reconciliation')),
    CONSTRAINT chk_bank_transfer_receipts_payload CHECK (payload_sha256 IS NULL OR payload_sha256 REGEXP '^[0-9a-f]{64}$'),
    CONSTRAINT chk_bank_transfer_receipts_state CHECK (state IN ('pending', 'credited', 'unplaced', 'unresolved')),
    CONSTRAINT chk_bank_transfer_receipts_transaction CHECK (gateway_transaction_id IS NULL OR gateway_transaction_id REGEXP '^[1-9][0-9]{0,19}$'),
    CONSTRAINT chk_bank_transfer_receipts_currency CHECK (currency IS NULL OR currency IN ('NGN', 'USD')),
    CONSTRAINT chk_bank_transfer_receipts_credited CHECK (state <> 'credited' OR (attempt_id IS NOT NULL AND transfer_account_id IS NOT NULL AND gateway_transaction_id IS NOT NULL AND amount_minor > 0 AND currency = 'NGN')),
    CONSTRAINT chk_bank_transfer_receipts_reason CHECK ((state IN ('unplaced', 'unresolved')) = (reason IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
