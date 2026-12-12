-- Refunds may give the reason suspected_fraud: rejecting an order held for
-- fraud review is a full refund (THREAT-MODEL-PROVISIONING.md PV-63).
ALTER TABLE refunds DROP CHECK chk_refunds_reason;
ALTER TABLE refunds ADD CONSTRAINT chk_refunds_reason CHECK (reason IN ('customer_request', 'duplicate_payment', 'not_delivered', 'provisioning_failed', 'goodwill', 'suspected_fraud', 'other'));
