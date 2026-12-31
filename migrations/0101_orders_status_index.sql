-- The count of orders waiting for a staff check beside Orders in the staff
-- console menu (THREAT-MODEL-IDENTITY.md §6.39) reads orders by status on
-- every page change; without this index that is a scan of every order.
-- rollback: yes, older code never depends on an index
ALTER TABLE orders ADD KEY idx_orders_status (status);
