-- Webhook secrets of the payment gateways (payments threat model WK-1): a copy
-- of only the value that checks a webhook, encrypted under its own key ring
-- (PAYMENTS_WEBHOOK_KEYS). payments-web holds that ring and not the payments
-- ring, so it can check webhooks but never open a gateway key. The payments
-- worker writes the copies and can always make them again (WK-4).
-- Same shape as payment_gateway_credentials; review_due_on is not used.
CREATE TABLE payment_webhook_secrets (
    id VARCHAR(64) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    provider VARCHAR(32) CHARACTER SET ascii NOT NULL,
    environment VARCHAR(16) CHARACTER SET ascii NOT NULL,
    access_level VARCHAR(16) CHARACTER SET ascii NOT NULL,
    envelope VARCHAR(4096) CHARACTER SET ascii NOT NULL,
    key_id VARCHAR(32) CHARACTER SET ascii NOT NULL,
    review_due_on DATE NOT NULL,
    created_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6),
    updated_at DATETIME(6) NOT NULL DEFAULT CURRENT_TIMESTAMP(6) ON UPDATE CURRENT_TIMESTAMP(6),
    CONSTRAINT chk_payment_webhook_secrets_provider CHECK (provider IN ('paystack', 'flutterwave')),
    CONSTRAINT chk_payment_webhook_secrets_environment CHECK (environment IN ('dev', 'staging', 'prod')),
    CONSTRAINT chk_payment_webhook_secrets_access CHECK (access_level IN ('read-only', 'read-write'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
