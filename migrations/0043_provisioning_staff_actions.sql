-- Staff actions on jobs that need staff (THREAT-MODEL-PROVISIONING.md §4.2,
-- PV-25 to PV-32). `loss_approved` lets one job skip the loss guard after a
-- member approved its price (PV-28). Every action appends a 'staff_action'
-- event whose code is the action (PV-31).
ALTER TABLE provisioning_jobs ADD COLUMN loss_approved TINYINT(1) NOT NULL DEFAULT 0 AFTER uncertain;
ALTER TABLE provisioning_jobs ADD CONSTRAINT chk_provisioning_jobs_loss_approved CHECK (loss_approved IN (0, 1));
ALTER TABLE provisioning_job_events DROP CHECK chk_provisioning_job_events_event;
ALTER TABLE provisioning_job_events ADD CONSTRAINT chk_provisioning_job_events_event
    CHECK (event IN ('created', 'claimed', 'succeeded', 'retry', 'failed', 'needs_staff', 'lease_expired', 'staff_action'));
