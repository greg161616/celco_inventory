-- Store every inventory quantity and monetary value with two decimal places.
ALTER TABLE inventory_stocks
    MODIFY COLUMN quantity DECIMAL(18,2) NOT NULL DEFAULT 0.00;

ALTER TABLE materials
    MODIFY COLUMN reorder_level DECIMAL(18,2) NOT NULL DEFAULT 0.00;

ALTER TABLE requisition_items
    MODIFY COLUMN requested_qty DECIMAL(18,2) NOT NULL,
    MODIFY COLUMN approved_qty DECIMAL(18,2) NULL;

ALTER TABLE stock_count_items
    MODIFY COLUMN system_qty DECIMAL(18,2) NOT NULL,
    MODIFY COLUMN counted_qty DECIMAL(18,2) NULL;

ALTER TABLE stock_document_lines
    MODIFY COLUMN quantity DECIMAL(18,2) NOT NULL,
    MODIFY COLUMN unit_cost DECIMAL(18,2) NULL,
    MODIFY COLUMN original_unit_cost DECIMAL(18,2) UNSIGNED NULL;

ALTER TABLE stock_movements
    MODIFY COLUMN quantity_delta DECIMAL(18,2) NOT NULL,
    MODIFY COLUMN balance_after DECIMAL(18,2) NOT NULL;
