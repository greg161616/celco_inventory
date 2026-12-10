<?php

declare(strict_types=1);

require_once __DIR__ . '/catalog.php';

function format_stock_balance_quantities(array $record): array
{
    foreach (['available_qty', 'total_qty'] as $column) {
        $quantity = (string)$record[$column];
        if (str_contains($quantity, '.')) {
            $record[$column] = rtrim(rtrim($quantity, '0'), '.');
        }
    }
    return $record;
}

function render_stock_balance_view(string $formAction): void
{
    $query = string_value($_GET['q'] ?? '', 100, false);
    $categoryId = id_value($_GET['category'] ?? null, false);
    $supplyType = choice($_GET['supply_type'] ?? '', ['', ...MATERIAL_SUPPLY_TYPES]);
    $view = choice($_GET['view'] ?? '', ['', 'balances', 'costs']);
    $source = ' FROM v_material_availability a
        JOIN materials m ON m.id = a.material_id
        JOIN categories c ON c.id = m.category_id
        JOIN units u ON u.id = m.unit_id';
    $where = ' WHERE a.total_qty > 0';
    $bindings = [];
    if ($query !== null) {
        $where .= ' AND (a.material_code LIKE ? OR a.name LIKE ?)';
        $bindings = ['%' . $query . '%', '%' . $query . '%'];
    }
    if ($categoryId !== null) {
        $where .= ' AND m.category_id = ?';
        $bindings[] = $categoryId;
    }
    if ($supplyType !== '') {
        $where .= ' AND m.supply_type = ?';
        $bindings[] = $supplyType;
    }

    db()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    [$balances, $totals] = atomic(static function () use ($source, $where, $bindings) {
        $balances = rows("SELECT a.material_id, a.material_code, a.name, c.name AS category, m.supply_type, u.code AS unit,
            a.available_qty, a.total_qty - a.available_qty AS other_qty, a.total_qty,
            ROUND(price.unit_cost, 2) AS unit_cost, price.unit_cost AS recorded_cost, doc.document_no,
            CASE WHEN doc.document_type = 'OPENING' THEN price.unit_cost ELSE price.original_unit_cost END AS original_cost,
            CASE WHEN doc.document_type = 'RECEIPT' AND price.original_unit_cost IS NULL
                 THEN ROUND(price.unit_cost * 1.12, 2) END AS estimated_cost"
            . $source . " LEFT JOIN stock_document_lines price ON price.id = (
             SELECT l.id
             FROM stock_document_lines l JOIN stock_documents d ON d.id = l.document_id
             WHERE l.material_id = a.material_id AND l.unit_cost IS NOT NULL
               AND d.document_type IN ('RECEIPT', 'OPENING') AND d.status = 'POSTED'
               AND NOT EXISTS (SELECT 1 FROM stock_documents r WHERE r.reverses_document_id = d.id AND r.status = 'POSTED')
             ORDER BY d.posted_at DESC, d.id DESC, l.id DESC LIMIT 1)
             LEFT JOIN stock_documents doc ON doc.id = price.document_id"
            . $where . ' ORDER BY a.name, a.material_code' . page_limit(), $bindings);
        $totals = rows('SELECT u.code AS unit, COUNT(*) AS material_count,
            SUM(a.available_qty) AS available_qty, SUM(a.total_qty - a.available_qty) AS other_qty,
            SUM(a.total_qty) AS total_qty'
            . $source . $where . ' GROUP BY u.id, u.code ORDER BY u.code', $bindings);
        return [$balances, $totals];
    });

    echo '<p>On hand includes good, damaged, defective and scrap stock across all warehouses. '
        . 'Unit cost comes from the most recently posted receipt or opening balance with a recorded cost.</p>';
    echo '<form method="get" action="' . e(app_url($formAction)) . '" class="panel form-grid" data-material-filters>';
    field('view', 'View', $view ?: 'balances', 'select', ['balances' => 'Material balances', 'costs' => 'Original unit costs'], true);
    field('q', 'Material code or name', $query, 'search');
    $categories = array_column(rows('SELECT id, name FROM categories ORDER BY name'), 'name', 'id');
    field('category', 'Category', $categoryId, 'select', $categories);
    field('supply_type', 'Supply type', $supplyType, 'select', array_combine(MATERIAL_SUPPLY_TYPES, MATERIAL_SUPPLY_TYPES));
    echo '<div><button class="btn btn-primary">Search</button> ';
    if ($query !== null) {
        echo '<button type="button" class="btn btn-light" data-clear-material-search>Clear search</button>';
    }
    echo '</div></form>';

    $quantityColumns = ['unit' => 'Unit', 'available_qty' => 'Good stock', 'other_qty' => 'Other conditions', 'total_qty' => 'On hand'];
    $materialCount = (int)array_sum(array_column($totals, 'material_count'));
    echo '<small data-material-count>Page ' . e(page_num()) . ' of ' . e(max(1, (int)ceil($materialCount / 25))) . ' · ' . e($materialCount) . ' records</small>';
    echo '<div data-material-results>';
    $currency = ' (' . currency_symbol(setting('currency', 'PHP')) . ')';
    $materialColumns = ['material_code' => 'Material code', 'name' => 'Material'];
    if ($view === 'costs') {
        echo '<section><h2>Original unit costs</h2><p>Receipt originals include VAT. Opening balances show the cost entered. '
            . 'For older receipts without a saved original, the estimate assumes 12% VAT was removed. Check the invoice to confirm.</p>';
        $columns = $materialColumns + ['unit' => 'Unit', 'document_no' => 'Source document', 'original_cost' => 'Original unit cost' . $currency,
            'recorded_cost' => 'Recorded unit cost' . $currency, 'estimated_cost' => 'Estimated original' . $currency];
    } else {
        echo '<section class="balance-by-material"><h2>Material balances</h2>';
        $columns = $materialColumns + ['category' => 'Category', 'supply_type' => 'Supply type'] + $quantityColumns + ['unit_cost' => 'Unit cost' . $currency];
    }
    table_html($columns, array_map('format_stock_balance_quantities', $balances),
        static fn ($record) => dialog_link('modules/materials/index.php?id=' . $record['material_id'], 'View material'));
    pager($materialCount);
    echo '</section>';
    if ($totals && $view !== 'costs') {
        echo '<section class="balance-by-unit"><h2>Totals by unit</h2>';
        table_html($quantityColumns, array_map('format_stock_balance_quantities', $totals));
        echo '</section>';
    }
    echo '</div>';
}
