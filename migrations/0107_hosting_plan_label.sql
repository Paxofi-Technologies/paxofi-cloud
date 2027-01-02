-- A label staff can put on a plan, such as Popular (THREAT-MODEL-HOSTING.md HO-98).
-- rollback: yes, older code never reads or writes this column, and it has a default
ALTER TABLE catalogue_plans
    ADD COLUMN label VARCHAR(16) CHARACTER SET ascii NOT NULL DEFAULT 'none' AFTER description,
    ADD CONSTRAINT chk_catalogue_plans_label CHECK (label IN ('none', 'popular', 'recommended', 'best_value', 'new'));
