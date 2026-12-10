ALTER TABLE materials
    ADD COLUMN supply_type ENUM('Office Supply', 'Material Supplies') NOT NULL
    DEFAULT (CASE WHEN UPPER(material_code) LIKE 'OFS-%' THEN 'Office Supply' ELSE 'Material Supplies' END);
