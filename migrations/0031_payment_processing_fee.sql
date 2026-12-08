-- Payment processing fee (THREAT-MODEL-PAYMENTS.md PY-20, PT-27 to PT-31).
-- payment_fee_settings: per gateway and currency, whether the customer pays
-- the gateway's fee and how it is worked out. No row means off. Bounds are
-- enforced here as well as in code (PT-28). Every change is audited.
CREATE TABLE payment_fee_settings (
    gateway VARCHAR(16) CHARACTER SET ascii NOT NULL,
    currency CHAR(3) CHARACTER SET ascii NOT NULL,
    enabled TINYINT(1) NOT NULL,
    percent_bp SMALLINT UNSIGNED NOT NULL,
    flat_minor INT UNSIGNED NOT NULL,
    flat_waived_below_minor BIGINT UNSIGNED NULL,
    cap_minor INT UNSIGNED NULL,
    updated_by CHAR(32) CHARACTER SET ascii NOT NULL,
    updated_at DATETIME(6) NOT NULL,
    PRIMARY KEY (gateway, currency),
    CONSTRAINT chk_payment_fee_settings_gateway CHECK (gateway IN ('paystack', 'flutterwave')),
    CONSTRAINT chk_payment_fee_settings_currency CHECK (currency IN ('NGN', 'USD')),
    CONSTRAINT chk_payment_fee_settings_bounds CHECK (percent_bp <= 500 AND flat_minor <= 50000
        AND (flat_waived_below_minor IS NULL OR flat_waived_below_minor <= 10000000)
        AND (cap_minor IS NULL OR (cap_minor > 0 AND cap_minor <= 1000000))),
    CONSTRAINT fk_payment_fee_settings_staff FOREIGN KEY (updated_by) REFERENCES staff_members (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;

-- The fee is part of the attempt's amount; this column says how much of it.
-- Written once with the attempt, never updated.
ALTER TABLE payment_attempts
    ADD COLUMN surcharge_minor BIGINT NOT NULL DEFAULT 0 AFTER amount_minor,
    ADD CONSTRAINT chk_payment_attempts_surcharge CHECK (surcharge_minor >= 0 AND surcharge_minor < amount_minor);

-- Income from the fee (credit), kept apart from product revenue.
INSERT INTO ledger_accounts (code, name, normal_side, per_customer) VALUES
    ('payment_surcharges', 'Payment processing fees charged', 'credit', 0);
