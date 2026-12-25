-- New domain orders per registrar: On, Backup only, Off or Paused
-- (THREAT-MODEL-OPERATING-SWITCHES.md OS-14 to OS-19). The new_orders switch
-- has a setting in order_level; every other switch keeps is_on and has none.
-- go54 has two scopes: go54-ng for Nigerian extensions (never a backup,
-- because no other registrar may sell them) and go54 for all others.
ALTER TABLE operating_switches
    ADD COLUMN order_level ENUM('on', 'backup', 'off', 'paused') NULL AFTER is_on,
    ADD CONSTRAINT chk_operating_switches_level CHECK ((switch_key = 'new_orders') = (order_level IS NOT NULL)),
    ADD CONSTRAINT chk_operating_switches_level_on CHECK (order_level IS NULL OR is_on = (order_level = 'on')),
    ADD CONSTRAINT chk_operating_switches_level_ng CHECK (scope <> 'go54-ng' OR order_level IS NULL OR order_level <> 'backup');

ALTER TABLE operating_switch_changes
    ADD COLUMN order_level ENUM('on', 'backup', 'off', 'paused') NULL AFTER action,
    ADD CONSTRAINT chk_operating_switch_changes_level CHECK ((switch_key = 'new_orders') = (order_level IS NOT NULL));

-- OS-19: the starting settings (CEO decision, 24 Dec 2026).
INSERT INTO operating_switches (switch_key, scope, is_on, order_level, changed_at, changed_by, change_id) VALUES
    ('new_orders', 'domainnameapi', 1, 'on', UTC_TIMESTAMP(6), 'migration', NULL),
    ('new_orders', 'go54-ng', 1, 'on', UTC_TIMESTAMP(6), 'migration', NULL),
    ('new_orders', 'go54', 1, 'on', UTC_TIMESTAMP(6), 'migration', NULL),
    ('new_orders', 'namecheap', 0, 'backup', UTC_TIMESTAMP(6), 'migration', NULL),
    ('new_orders', 'dynadot', 0, 'backup', UTC_TIMESTAMP(6), 'migration', NULL),
    ('new_orders', 'spaceship', 0, 'backup', UTC_TIMESTAMP(6), 'migration', NULL);
