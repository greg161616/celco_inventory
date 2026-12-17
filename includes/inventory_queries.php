<?php

declare(strict_types=1);

// Compose these SELECTs as derived tables. A warehouse scope adds one positional
// parameter in the stock join so materials without a stock row still total zero.
function material_availability_sql(bool $byWarehouse = false, bool $activeDetails = false): string
{
    $location = $byWarehouse ? ' AND s.warehouse_id=?' : '';
    $active = $activeDetails ? 'WHERE m.is_active=1' : '';
    $details = $activeDetails ? ",m.category_id,m.unit_id,
        SUM(CASE WHEN s.stock_condition='DAMAGED' THEN s.quantity ELSE 0 END) damaged_qty,
        SUM(CASE WHEN s.stock_condition='DEFECTIVE' THEN s.quantity ELSE 0 END) defective_qty,
        SUM(CASE WHEN s.stock_condition='SCRAP' THEN s.quantity ELSE 0 END) scrap_qty" : '';
    return "SELECT m.id material_id,m.material_code,m.name,m.reorder_level,
            COALESCE(SUM(CASE WHEN s.stock_condition='GOOD' THEN s.quantity ELSE 0 END),0) available_qty,
            COALESCE(SUM(s.quantity),0) total_qty $details
        FROM materials m LEFT JOIN inventory_stocks s ON s.material_id=m.id $location
        $active
        GROUP BY m.id,m.material_code,m.name,m.reorder_level,m.category_id,m.unit_id";
}

// The inclusive threshold includes zero. Screens with a separate Out category
// restrict this result to positive quantities.
function low_stock_sql(bool $byWarehouse = false): string
{
    $availability = material_availability_sql($byWarehouse, activeDetails: true);
    return "SELECT a.material_id,a.material_code,a.name,a.reorder_level,a.available_qty,a.total_qty
        FROM ($availability) a WHERE a.available_qty<=a.reorder_level";
}

function stock_availability_sql(bool $byWarehouse = false): string
{
    $availability = material_availability_sql($byWarehouse, activeDetails: true);
    return "SELECT b.material_id,b.material_code,b.name,b.category_id,b.unit_id,b.reorder_level,
            b.total_qty,b.available_qty,b.damaged_qty,b.defective_qty,b.scrap_qty,
            CASE WHEN b.available_qty=0 THEN 'out'
            WHEN b.available_qty<=b.reorder_level THEN 'low' ELSE 'ok' END stock_level
        FROM ($availability) b";
}

function requisition_fulfillment_sql(): string
{
    $issued = 'SUM(CASE WHEN d.id IS NOT NULL AND r.id IS NULL THEN l.quantity ELSE 0 END)';
    return "SELECT ri.id requisition_item_id,ri.requisition_id,ri.material_id,
            ri.requested_qty,ri.approved_qty,$issued issued_qty,
            CASE WHEN ri.approved_qty IS NULL THEN NULL ELSE ri.approved_qty-$issued END remaining_qty
        FROM requisition_items ri
        LEFT JOIN stock_document_lines l ON l.requisition_item_id=ri.id
        LEFT JOIN stock_documents d ON d.id=l.document_id AND d.document_type='ISSUE' AND d.status='POSTED'
        LEFT JOIN stock_documents r ON r.reverses_document_id=d.id AND r.status='POSTED'
        GROUP BY ri.id,ri.requisition_id,ri.material_id,ri.requested_qty,ri.approved_qty";
}

function stock_reconciliation_sql(): string
{
    $ledger = 'COALESCE(SUM(l.quantity_delta),0)';
    return "SELECT s.id stock_id,s.material_id,s.warehouse_id,s.stock_condition,
            s.quantity recorded_qty,$ledger ledger_qty,s.quantity-$ledger variance
        FROM inventory_stocks s LEFT JOIN stock_movements l ON l.stock_id=s.id
        GROUP BY s.id,s.material_id,s.warehouse_id,s.stock_condition,s.quantity";
}
