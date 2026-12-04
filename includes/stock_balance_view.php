<?php

declare(strict_types=1);
function render_stock_balance_view(string $formAction): void
{
    $query = string_value($_GET['q'] ?? '', 100, false);
    $source = ' FROM v_material_availability a
        JOIN materials m ON m.id = a.material_id
        JOIN units u ON u.id = m.unit_id
        WHERE a.total_qty > 0';
    $bindings = [];
    if ($query !== null) {
        $source .= ' AND (a.material_code LIKE ? OR a.name LIKE ?)';
        $bindings = ['%' . $query . '%', '%' . $query . '%'];
    }

    db()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    [$balances, $totals] = atomic(static function () use ($source, $bindings) {
        $balances = rows('SELECT a.material_id, a.material_code, a.name, u.code AS unit,
            a.available_qty, a.total_qty - a.available_qty AS other_qty, a.total_qty'
            . $source . ' ORDER BY a.name, a.material_code' . page_limit(), $bindings);
        $totals = rows('SELECT u.code AS unit, COUNT(*) AS material_count,
            SUM(a.available_qty) AS available_qty, SUM(a.total_qty - a.available_qty) AS other_qty,
            SUM(a.total_qty) AS total_qty'
            . $source . ' GROUP BY u.id, u.code ORDER BY u.code', $bindings);
        return [$balances, $totals];
    });

    echo '<p>On hand includes good, damaged, defective and scrap stock across all warehouses.</p>';
    echo '<form method="get" action="' . e(app_url($formAction)) . '" class="panel form-grid" data-material-filters>';
    echo '<input type="hidden" name="tab" value="balance">';
    field('q', 'Material code or name', $query, 'search');
    echo '<div><button class="btn btn-primary">Search</button> ';
    if ($query !== null) {
        echo '<button type="button" class="btn btn-light" data-clear-material-search>Clear search</button>';
    }
    echo '</div></form>';

    $quantityColumns = ['unit' => 'Unit', 'available_qty' => 'Good stock', 'other_qty' => 'Other conditions', 'total_qty' => 'On hand'];
    $materialCount = (int)array_sum(array_column($totals, 'material_count'));
    echo '<small data-material-count>Page ' . e(page_num()) . ' of ' . e(max(1, (int)ceil($materialCount / 25))) . ' · ' . e($materialCount) . ' records</small>';
    echo '<div data-material-results>';
    echo '<section class="balance-by-material"><h2>Material balances</h2>';
    table_html(['material_code' => 'Material code', 'name' => 'Material'] + $quantityColumns, $balances,
        static fn ($record) => dialog_link('modules/materials/index.php?id=' . $record['material_id'], 'View material'));
    pager($materialCount);
    echo '</section>';
    if ($totals) {
        echo '<section class="balance-by-unit"><h2>Totals by unit</h2>';
        table_html($quantityColumns, $totals);
        echo '</section>';
    }
    echo '</div>';
}
