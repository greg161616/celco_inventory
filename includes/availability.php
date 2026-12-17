<?php

declare(strict_types=1);

require_once __DIR__ . '/inventory_queries.php';

function stock_summary(?int $warehouse, ?int $category): array
{
    $source = stock_availability_sql($warehouse !== null);
    $args = $warehouse === null ? [] : [$warehouse];
    if ($category) $args[] = $category;
    $filter = $category ? ' WHERE category_id=?' : '';
    $counts = row("SELECT COUNT(*) total,COUNT(IF(stock_level='low',1,NULL)) low,
        COUNT(IF(stock_level='out',1,NULL)) unavailable,COUNT(IF(stock_level='ok',1,NULL)) adequate
        FROM ($source) a$filter", $args);
    return array_map('intval', $counts);
}

// Dashboard counts and stock alerts cover the full active catalog, including items never received.
function stock_balance_path(?int $warehouse, ?int $category, string $level = '', string $query = ''): string
{
    $filters = array_filter(['receipt_month'=>'catalog', 'warehouse_id'=>$warehouse, 'category'=>$category, 'level'=>$level,
        'q'=>$query], static fn($value) => $value !== null && $value !== '');
    return 'modules/stock-balance/index.php?' . http_build_query($filters);
}
