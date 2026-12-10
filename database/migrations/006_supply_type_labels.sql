-- Replace the old supply-type labels with the current inventory classifications.
ALTER TABLE materials
    MODIFY COLUMN supply_type ENUM(
        'Office Supply',
        'Material Supplies',
        'Office Supplies / Spareparts',
        'Field Materials'
    ) NOT NULL
    DEFAULT (CASE WHEN UPPER(material_code) LIKE 'OFS-%'
        THEN 'Office Supplies / Spareparts'
        ELSE 'Field Materials' END);

UPDATE materials
SET supply_type = CASE
    WHEN supply_type = 'Office Supply' THEN 'Office Supplies / Spareparts'
    ELSE 'Field Materials'
END;

ALTER TABLE materials
    MODIFY COLUMN supply_type ENUM(
        'Office Supplies / Spareparts',
        'Field Materials'
    ) NOT NULL
    DEFAULT (CASE WHEN UPPER(material_code) LIKE 'OFS-%'
        THEN 'Office Supplies / Spareparts'
        ELSE 'Field Materials' END);
