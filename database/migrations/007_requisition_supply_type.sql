-- Keep each requisition classified by one supply type.
ALTER TABLE requisitions
    ADD COLUMN supply_type ENUM(
        'Office Supplies / Spareparts',
        'Field Materials'
    ) NOT NULL
    DEFAULT 'Field Materials'
    AFTER warehouse_id;

UPDATE requisitions r
JOIN (
    SELECT i.requisition_id, MIN(m.supply_type) AS supply_type
    FROM requisition_items i
    JOIN materials m ON m.id = i.material_id
    GROUP BY i.requisition_id
) classified ON classified.requisition_id = r.id
SET r.supply_type = classified.supply_type;
