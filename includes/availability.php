<?php

declare(strict_types=1);

// Scope the stock join, not the material list. An absent location row means zero available.
function stock_availability_sql(?int $warehouse = null): string
{
    $location = $warehouse === null ? '' : " AND s.warehouse_id=$warehouse";
    return "SELECT b.*, CASE WHEN b.available_qty=0 THEN 'out'
                    WHEN b.available_qty<=b.reorder_level THEN 'low' ELSE 'ok' END stock_level
        FROM (SELECT m.id material_id,m.material_code,m.name,m.category_id,m.unit_id,m.reorder_level,
                COALESCE(SUM(s.quantity),0) total_qty,
                SUM(IF(s.stock_condition='GOOD',s.quantity,0)) available_qty,
                SUM(IF(s.stock_condition='DAMAGED',s.quantity,0)) damaged_qty,
                SUM(IF(s.stock_condition='DEFECTIVE',s.quantity,0)) defective_qty,
                SUM(IF(s.stock_condition='SCRAP',s.quantity,0)) scrap_qty
            FROM materials m LEFT JOIN inventory_stocks s ON s.material_id=m.id $location
            WHERE m.is_active=1
            GROUP BY m.id,m.material_code,m.name,m.category_id,m.unit_id,m.reorder_level) b";
}

function stock_summary(?int $warehouse, ?int $category): array
{
    $source = stock_availability_sql($warehouse);
    $filter = $category ? ' WHERE category_id=?' : '';
    $counts = row("SELECT COUNT(*) total,COUNT(IF(stock_level='low',1,NULL)) low,
        COUNT(IF(stock_level='out',1,NULL)) unavailable,COUNT(IF(stock_level='ok',1,NULL)) adequate
        FROM ($source) a$filter", $category ? [$category] : []);
    return array_map('intval', $counts);
}

// Dashboard counts and stock alerts cover the full active catalog, including items never received.
function stock_balance_path(?int $warehouse, ?int $category, string $level = '', string $query = ''): string
{
    $filters = array_filter(['receipt_month'=>'catalog', 'warehouse_id'=>$warehouse, 'category'=>$category, 'level'=>$level,
        'q'=>$query], static fn($value) => $value !== null && $value !== '');
    return 'modules/stock-balance/index.php?' . http_build_query($filters);
}
