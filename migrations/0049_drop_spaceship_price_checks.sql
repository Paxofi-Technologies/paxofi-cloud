-- The retired Spaceship price check is removed (THREAT-MODEL-DOMAIN-PRICING.md
-- SP-12, closes R-12). Its history tables from migration 0019 are dropped,
-- the items first because they reference the checks. This cannot be undone:
-- the rows held only check outcomes, counts and test prices, no personal,
-- money or audit data, and were not exported (CEO decision, 14 Dec 2026).
-- The audit events of each check request stay in the audit log.
-- RuntimeGrants no longer names these tables, so the next grant reset leaves
-- the runtime user nothing on them.
DROP TABLE IF EXISTS spaceship_price_check_items;
DROP TABLE IF EXISTS spaceship_price_checks;
