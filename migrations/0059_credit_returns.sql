-- Return account credit when a renewal paid from credit cannot be delivered
-- (THREAT-MODEL-PROVISIONING.md PV-246, PV-253 to PV-257, closes R-45;
-- THREAT-MODEL-PAYMENTS.md §17, RC-1 to RC-5). An invoice paid from credit has
-- no payment attempt (AR-1), so its automatic refund names none: it goes back
-- to account credit with a credit note, and nowhere else. Every other refund
-- still belongs to exactly one payment attempt.
ALTER TABLE refunds MODIFY attempt_id CHAR(32) CHARACTER SET ascii NULL;
ALTER TABLE refunds ADD CONSTRAINT chk_refunds_credit_return CHECK (
    attempt_id IS NOT NULL OR (destination = 'credit' AND requested_via = 'compensation' AND reason = 'provisioning_failed')
);
