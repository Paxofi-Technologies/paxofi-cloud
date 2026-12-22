-- Support-led two-step recovery needs a second member of staff (THREAT-MODEL-IDENTITY
-- §6.35 as amended 22 Dec 2026, T-81, T-82; THREAT-MODEL-PROVISIONING PV-343, PV-344).
-- A reset is first requested; nothing is sent and no clock runs until a different
-- member of staff approves it. Approval sets the 24-hour wait, the cancel link and the
-- approver. An unapproved request lapses after 24 hours (checked by the application).
-- Resets created before this migration were scheduled under the one-person rule:
-- they keep running and are marked approved at creation with no approver.
ALTER TABLE mfa_resets
    MODIFY effective_at DATETIME(6) NULL,
    MODIFY cancel_token_hash CHAR(64) CHARACTER SET ascii NULL,
    ADD COLUMN approved_by CHAR(32) CHARACTER SET ascii NULL AFTER reference,
    ADD COLUMN approved_at DATETIME(6) NULL AFTER approved_by;

UPDATE mfa_resets SET approved_at = created_at WHERE approved_at IS NULL;

ALTER TABLE mfa_resets
    ADD CONSTRAINT chk_mfa_resets_approval CHECK (
        (approved_at IS NULL AND approved_by IS NULL AND effective_at IS NULL AND cancel_token_hash IS NULL)
        OR (approved_at IS NOT NULL AND effective_at IS NOT NULL AND cancel_token_hash IS NOT NULL AND effective_at > approved_at)
    ),
    ADD CONSTRAINT chk_mfa_resets_second_person CHECK (approved_by IS NULL OR approved_by <> staff_id);
