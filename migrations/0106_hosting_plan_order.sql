-- The order customers see hosting plans in (THREAT-MODEL-HOSTING.md HO-97).
-- Staff now choose it; until today every plan had order 0, so names decided. This starts
-- the plans cheapest first, by their lowest naira price for a month of the first term.
-- Nothing changes where an order was set already. updated_at stays, so open forms stay valid.
-- rollback: yes, older code already sorts by this column and never writes it
UPDATE catalogue_plans p
JOIN (
    SELECT q.id, ROW_NUMBER() OVER (PARTITION BY q.product_id ORDER BY q.month_price IS NULL, q.month_price, q.name, q.id) AS place
    FROM (
        SELECT x.id, x.product_id, x.name,
            (SELECT MIN(c.first_term_minor / CASE c.cycle WHEN 'monthly' THEN 1 WHEN 'quarterly' THEN 3 WHEN 'semiannual' THEN 6 WHEN 'annual' THEN 12 WHEN 'biennial' THEN 24 WHEN 'triennial' THEN 36 END)
             FROM catalogue_prices c
             JOIN catalogue_plan_cycles o ON o.plan_id = c.plan_id AND o.cycle = c.cycle AND o.offered = 1
             WHERE c.plan_id = x.id AND c.currency = 'NGN' AND c.effective_from <= UTC_TIMESTAMP(6)
               AND NOT EXISTS (SELECT 1 FROM catalogue_prices n WHERE n.plan_id = c.plan_id AND n.cycle = c.cycle AND n.currency = c.currency
                               AND n.effective_from <= UTC_TIMESTAMP(6) AND n.effective_from > c.effective_from)) AS month_price
        FROM catalogue_plans x
        JOIN catalogue_products pr ON pr.id = x.product_id
        WHERE pr.slug = 'web-hosting' AND NOT EXISTS (SELECT 1 FROM catalogue_plans s WHERE s.product_id = x.product_id AND s.sort_order <> 0)
    ) q
) r ON r.id = p.id
SET p.sort_order = r.place, p.updated_at = p.updated_at;
