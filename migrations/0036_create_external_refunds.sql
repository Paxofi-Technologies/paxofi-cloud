-- Refunds made outside PaxofiCloud, e.g. in a gateway dashboard
-- (THREAT-MODEL-PAYMENTS.md §13, ER-1 to ER-6). A genuine refund webhook
-- marks the payment for a check; the payments worker lists the payment's
-- refunds on the gateway and records any that are not ours. Detection only:
-- nothing here is posted to the ledger or changes an invoice.

CREATE TABLE external_refund_checks (
    attempt_id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    -- NULL once there is nothing left to follow.
    due_at DATETIME(6) NULL,
    checks TINYINT UNSIGNED NOT NULL DEFAULT 0,
    requested_at DATETIME(6) NOT NULL,
    -- Flutterwave cannot be looked up: the last "unverified" alert, at most one a day.
    alerted_at DATETIME(6) NULL,
    KEY idx_external_refund_checks_due (due_at),
    CONSTRAINT fk_external_refund_checks_attempt FOREIGN KEY (attempt_id) REFERENCES payment_attempts (id),
    CONSTRAINT chk_external_refund_checks_checks CHECK (checks <= 5)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

CREATE TABLE external_refunds (
    id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    gateway VARCHAR(16) CHARACTER SET ascii NOT NULL,
    gateway_refund_id VARCHAR(20) CHARACTER SET ascii NOT NULL,
    attempt_id CHAR(32) CHARACTER SET ascii NOT NULL,
    account_id CHAR(32) CHARACTER SET ascii NOT NULL,
    invoice_id CHAR(32) CHARACTER SET ascii NOT NULL,
    amount_minor BIGINT NOT NULL,
    currency CHAR(3) CHARACTER SET ascii NOT NULL,
    status VARCHAR(10) CHARACTER SET ascii NOT NULL,
    first_seen_at DATETIME(6) NOT NULL,
    last_seen_at DATETIME(6) NOT NULL,
    UNIQUE KEY uq_external_refunds_gateway_id (gateway, gateway_refund_id),
    KEY idx_external_refunds_attempt (attempt_id),
    KEY idx_external_refunds_invoice (invoice_id),
    CONSTRAINT fk_external_refunds_attempt FOREIGN KEY (attempt_id) REFERENCES payment_attempts (id),
    CONSTRAINT fk_external_refunds_account FOREIGN KEY (account_id) REFERENCES accounts (id),
    CONSTRAINT fk_external_refunds_invoice FOREIGN KEY (invoice_id) REFERENCES invoices (id),
    CONSTRAINT chk_external_refunds_gateway CHECK (gateway IN ('paystack', 'flutterwave')),
    CONSTRAINT chk_external_refunds_gateway_id CHECK (gateway_refund_id REGEXP '^[1-9][0-9]{0,19}$'),
    CONSTRAINT chk_external_refunds_amount CHECK (amount_minor > 0 AND amount_minor <= 10000000000000),
    CONSTRAINT chk_external_refunds_currency CHECK (currency IN ('NGN', 'USD')),
    CONSTRAINT chk_external_refunds_status CHECK (status IN ('pending', 'completed', 'failed'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
