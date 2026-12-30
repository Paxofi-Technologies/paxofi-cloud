-- Hosting sales: Off, Test customers only or On (THREAT-MODEL-OPERATING-SWITCHES.md
-- OS-25, THREAT-MODEL-HOSTING.md HO-93, HO-94). The hosting_sales switch has a
-- setting in order_level, like new_orders, and starts Off.
-- rollback: yes, older code reads only the new_orders settings and never the new row, value or table
ALTER TABLE operating_switches
    MODIFY order_level ENUM('on', 'backup', 'off', 'paused', 'test') NULL,
    DROP CHECK chk_operating_switches_level,
    ADD CONSTRAINT chk_operating_switches_level CHECK ((switch_key IN ('new_orders', 'hosting_sales')) = (order_level IS NOT NULL)),
    ADD CONSTRAINT chk_operating_switches_level_fits CHECK (order_level IS NULL OR (switch_key = 'new_orders' AND order_level <> 'test') OR (switch_key = 'hosting_sales' AND order_level IN ('on', 'test', 'off')));

ALTER TABLE operating_switch_changes
    MODIFY order_level ENUM('on', 'backup', 'off', 'paused', 'test') NULL,
    DROP CHECK chk_operating_switch_changes_level,
    ADD CONSTRAINT chk_operating_switch_changes_level CHECK ((switch_key IN ('new_orders', 'hosting_sales')) = (order_level IS NOT NULL)),
    ADD CONSTRAINT chk_operating_switch_changes_level_fits CHECK (order_level IS NULL OR (switch_key = 'new_orders' AND order_level <> 'test') OR (switch_key = 'hosting_sales' AND order_level IN ('on', 'test', 'off')));

INSERT INTO operating_switches (switch_key, scope, is_on, order_level, changed_at, changed_by, change_id) VALUES
    ('hosting_sales', '', 0, 'off', UTC_TIMESTAMP(6), 'migration', NULL);

-- HO-94: the customer accounts that may buy hosting while the setting is
-- "Test customers only". An entry is added or removed, never edited.
CREATE TABLE hosting_test_customers (
    account_id CHAR(32) CHARACTER SET ascii NOT NULL PRIMARY KEY,
    added_by CHAR(32) CHARACTER SET ascii NOT NULL,
    added_at DATETIME(6) NOT NULL,
    CONSTRAINT fk_hosting_test_customers_account FOREIGN KEY (account_id) REFERENCES accounts (id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_0900_ai_ci;
