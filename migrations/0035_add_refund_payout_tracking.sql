-- Gateway refund payouts (THREAT-MODEL-PAYMENTS.md PY-27 to PY-31). The
-- payments worker commits `submitted` before its single refund call, then
-- follows the refund on a bounded schedule. `payout_tries` caps staff
-- retries of a failed payout at 3.

ALTER TABLE refunds
    ADD COLUMN submitted_at DATETIME(6) NULL AFTER gateway_refund_id,
    ADD COLUMN checks TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER submitted_at,
    ADD COLUMN next_check_at DATETIME(6) NULL AFTER checks,
    ADD COLUMN payout_tries TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER next_check_at,
    ADD KEY idx_refunds_due (state, next_check_at),
    ADD CONSTRAINT chk_refunds_payout_tries CHECK (payout_tries <= 3),
    ADD CONSTRAINT chk_refunds_checks CHECK (checks <= 7),
    -- PY-27: only a gateway refund is ever submitted.
    ADD CONSTRAINT chk_refunds_submitted CHECK (state <> 'submitted' OR (destination = 'gateway' AND submitted_at IS NOT NULL AND next_check_at IS NOT NULL));
