<?php

declare(strict_types=1);

require_once __DIR__ . '/catalog.php';
require_once __DIR__ . '/availability.php';

function format_stock_balance_quantities(array $record): array
{
    foreach (['quantity', 'received_qty', 'available_qty', 'reorder_level', 'damaged_qty', 'defective_qty', 'scrap_qty', 'unit_cost', 'total_cost', 'original_cost', 'recorded_cost'] as $column) {
        if (!array_key_exists($column, $record) || $record[$column] === null) {
            continue;
        }
        [$whole, $fraction] = array_pad(explode('.', bcadd((string)$record[$column], '0', 2), 2), 2, '');
        $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole);
        $record[$column] = $whole . '.' . $fraction;
    }
    return $record;
}

function render_stock_balance_view(string $formAction): void
{
    $query = string_value($_GET['q'] ?? '', 100, false);
    $categoryId = id_value($_GET['category'] ?? null, false);
    $view = choice($_GET['view'] ?? '', ['', 'balances', 'costs']);
    $warehouse = id_value($_GET['warehouse_id'] ?? null, false);
    $warehouses = options_for('warehouses');
    ensure(!$warehouse || isset($warehouses[$warehouse]), 'Choose an active warehouse.');
    $levels = ['low' => 'Low stock', 'out' => 'Out of stock', 'ok' => 'OK', 'attention' => 'Low or out'];
    $level = choice($_GET['level'] ?? '', ['', ...array_keys($levels)]);
    $period = string_value($_GET['receipt_month'] ?? null, 7, false) ?? date('Y-m');
    $receiptsOnly = $period !== 'catalog';
    $posted = "d.status='POSTED' AND NOT EXISTS (
        SELECT 1 FROM stock_documents r WHERE r.reverses_document_id=d.id AND r.status='POSTED')";
    $receiptFilter = "d.document_type='RECEIPT' AND $posted";
    $receiptArgs = [];
    if ($receiptsOnly && $period !== 'all') {
        $month = DateTimeImmutable::createFromFormat('!Y-m', $period);
        ensure($month && $month->format('Y-m') === $period && $month->format('Y') >= 1000,
            'Choose a valid receipt month.', 'receipt_month');
        $receiptFilter .= ' AND d.document_date BETWEEN ? AND ?';
        $receiptArgs = [$month->format('Y-m-01'), $month->format('Y-m-t')];
    }
    if ($receiptsOnly && $warehouse) {
        $receiptFilter .= ' AND l.to_warehouse_id=?';
        $receiptArgs[] = $warehouse;
    }
    $warehouseArgs = $warehouse === null ? [] : [$warehouse];
    $sourceArgs = [...$warehouseArgs, ...$receiptArgs];
    $source = ' FROM (' . stock_availability_sql($warehouse !== null) . ') a
        JOIN materials m ON m.id=a.material_id
        JOIN categories c ON c.id=a.category_id
        JOIN units u ON u.id=a.unit_id';
    // Aggregate receipts first so repeated deliveries never multiply today's balance.
    if ($receiptsOnly) {
        $source .= " JOIN (
            SELECT l.material_id,SUM(l.quantity) received_qty,MAX(d.document_date) last_receipt
            FROM stock_documents d JOIN stock_document_lines l ON l.document_id=d.id
            WHERE $receiptFilter GROUP BY l.material_id
        ) received ON received.material_id=a.material_id";
    }
    $where = ' WHERE 1=1';
    $bindings = [];
    if ($level === 'attention') {
        $where .= " AND a.stock_level IN ('out','low')";
    } elseif ($level !== '') {
        $where .= ' AND a.stock_level=?';
        $bindings[] = $level;
    }
    if ($query !== null) {
        $where .= " AND LOCATE(?,CONCAT_WS(' ',a.material_code,a.name,m.specification))>0";
        $bindings[] = $query;
    }
    if ($categoryId !== null) {
        $where .= ' AND m.category_id = ?';
        $bindings[] = $categoryId;
    }
    db()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    [$balances, $totals, $months] = atomic(static function () use (
        $source, $sourceArgs, $where, $bindings, $warehouseArgs, $receiptsOnly, $receiptFilter, $receiptArgs, $posted, $view
    ) {
        $months = array_column(rows("SELECT DISTINCT DATE_FORMAT(d.document_date,'%Y-%m') receipt_month
            FROM stock_documents d WHERE d.document_type='RECEIPT' AND $posted"), 'receipt_month');
        $historyLocation = $warehouseArgs ? ' AND h.warehouse_id=?' : '';
        $receivedColumns = $receiptsOnly ? 'received.received_qty, received.last_receipt,' : '';
        $receivedTotal = $receiptsOnly ? 'SUM(received.received_qty) received_qty,' : '';
        // The unit-cost view follows the selected receipts. Current valuations retain the latest known cost.
        $receiptCost = $receiptsOnly && $view === 'costs';
        $priceFilter = $receiptCost ? $receiptFilter : "d.document_type IN ('RECEIPT','OPENING') AND $posted";
        $priceOrder = $receiptCost ? 'd.document_date DESC,' : '';
        $priceArgs = $receiptCost ? $receiptArgs : [];
        $balances = rows("SELECT a.material_id, a.material_code, a.name, m.specification, c.name AS category, u.code AS unit,
            $receivedColumns a.stock_level,a.reorder_level,a.available_qty,a.damaged_qty,a.defective_qty,a.scrap_qty,
            IF(a.total_qty=0,NOT EXISTS(SELECT 1 FROM inventory_stocks h JOIN stock_movements v ON v.stock_id=h.id
                WHERE h.material_id=a.material_id $historyLocation),0) needs_verification,
            a.total_qty AS quantity, ROUND(price.unit_cost, 2) AS unit_cost,
            ROUND(a.total_qty * price.unit_cost, 2) AS total_cost,
            price.unit_cost AS recorded_cost, doc.document_no,
            CASE WHEN doc.document_type = 'OPENING' THEN price.unit_cost ELSE price.original_unit_cost END AS original_cost"
            . $source . " LEFT JOIN stock_document_lines price ON price.id = (
             SELECT l.id
             FROM stock_document_lines l JOIN stock_documents d ON d.id = l.document_id
             WHERE l.material_id = a.material_id AND l.unit_cost IS NOT NULL AND $priceFilter
             ORDER BY $priceOrder d.posted_at DESC, d.id DESC, l.id DESC LIMIT 1)
             LEFT JOIN stock_documents doc ON doc.id = price.document_id"
            . $where . ' ORDER BY a.name, a.material_code' . page_limit(), [...$warehouseArgs, ...$sourceArgs, ...$priceArgs, ...$bindings]);
        $totals = rows("SELECT u.code AS unit, COUNT(*) AS material_count, $receivedTotal
            SUM(a.total_qty) AS quantity,SUM(a.available_qty) AS available_qty"
            . $source . $where . ' GROUP BY u.id, u.code ORDER BY u.code', [...$sourceArgs, ...$bindings]);
        return [$balances, $totals, $months];
    });

    $months[] = date('Y-m');
    if (isset($month)) $months[] = $period;
    rsort($months, SORT_STRING);
    $periods = [];
    foreach (array_unique($months) as $key) {
        $periods[$key] = (new DateTimeImmutable($key . '-01'))->format('F Y');
    }
    $periods += ['all'=>'All receipt months', 'catalog'=>'All active materials'];
    $periodLabel = $periods[$period];

    echo '<form method="get" action="' . e(app_url($formAction)) . '" class="panel form-grid balance-filters" data-live-filters>';
    field('q', 'Code, name or specification', $query, 'search');
    field('receipt_month', 'Receipt month', $period, 'select', $periods, true);
    field('view', 'View', $view ?: 'balances', 'select', ['balances' => 'Balances', 'costs' => 'Unit costs'], true);
    $categories = array_column(rows('SELECT id, name FROM categories ORDER BY name'), 'name', 'id');
    field('category', 'Category', $categoryId, 'select', $categories, placeholder: 'All categories');
    field('warehouse_id', 'Warehouse', $warehouse, 'select', $warehouses, placeholder: 'All warehouses');
    field('level', 'Stock level', $level, 'select', $levels, placeholder: 'All levels');
    echo '<div class="filter-actions"><button class="btn btn-primary">Search</button> ';
    page_link($formAction, 'Clear all', 'btn btn-light');
    echo '</div></form>';

    $quantityColumns = ['unit' => 'Unit'] + ($receiptsOnly ? ['received_qty'=>'Received'] : [])
        + ['quantity'=>'On hand now', 'available_qty'=>'Available now'];
    $materialCount = (int)array_sum(array_column($totals, 'material_count'));
    echo '<div data-filter-results><small>' . e($periodLabel) . ' · ' . e($warehouses[$warehouse] ?? 'All warehouses') . ' · ' . e($levels[$level] ?? 'All levels') . ' · Page ' . e(page_num()) . ' of ' . e(max(1, (int)ceil($materialCount / 25))) . ' · ' . e($materialCount) . ' records</small>';
    $currency = ' (' . currency_symbol(setting('currency', 'PHP')) . ')';
    $materialColumns = ['material_code' => 'Material code', 'name' => 'Material', 'specification' => 'Specification'];
    if ($view === 'costs') {
        echo '<section><h2>Original unit costs</h2><p>' . ($receiptsOnly
            ? 'Latest posted receipt in the selected period and warehouse. Original costs include VAT.'
            : 'Latest posted receipt or opening cost across all warehouses. Receipt originals include VAT. Opening balances show the cost entered.') . '</p>';
        $columns = $materialColumns + ['unit' => 'Unit'] + ($receiptsOnly ? ['received_qty'=>'Received'] : []) + ['document_no' => 'Source document', 'original_cost' => 'Original unit cost' . $currency,
            'recorded_cost' => 'Recorded unit cost' . $currency];
        table_html($columns, array_map('format_stock_balance_quantities', $balances),
            static fn ($record) => dialog_link('modules/materials/index.php?id=' . $record['material_id'], 'View'));
        pager($materialCount);
        echo '</section>';
    } else {
        echo '<section class="balance-by-material"><h2>' . ($receiptsOnly ? 'Materials received' : 'Material balances') . '</h2>'
            . '<p class="balance-note">' . ($receiptsOnly ? 'Received is the total of posted receipts by document date, excluding reversals. ' : '')
            . 'On hand and Available show current stock. Only good stock is available for issue. Estimates use the latest cost across all warehouses.</p>';
        $columns = ['name'=>'Material', 'stock_level'=>'Level']
            + ($receiptsOnly ? ['received_qty'=>'Received', 'available_qty'=>'Available now'] : ['available_qty'=>'Available', 'reorder_level'=>'Minimum'])
            + ['quantity'=>'On hand now', 'unit_cost'=>'Latest cost' . $currency, 'total_cost'=>'Estimate' . $currency];
        echo '<div class="table-wrap table-responsive"><table class="table record-table balance-table"><thead><tr>';
        foreach ($columns as $label) echo '<th scope="col">' . e($label) . '</th>';
        echo '<th scope="col">Actions</th></tr></thead><tbody>';
        foreach (array_map('format_stock_balance_quantities', $balances) as $record) {
            $mid = (int)$record['material_id'];
            $status = $record['stock_level'];
            $unit = ' ' . e($record['unit']);
            echo '<tr>';
            foreach ($columns as $key => $label) {
                $track = in_array($key, ['available_qty','quantity'], true)
                    ? ' data-update-key="stock-' . ($warehouse ?? 'all') . '-' . $mid . '-' . $key . '"' : '';
                echo '<td><span class="cell-label" aria-hidden="true">' . e($label) . '</span><div' . $track . '>';
                if ($key === 'name') {
                    echo '<strong>' . e($record['name']) . '</strong><small>' . e($record['material_code'] . ' · ' . $record['category']) . '</small>';
                    if ($record['needs_verification']) echo '<small class="stock-level-low">No movements · verify opening balance</small>';
                    if ($record['specification']) echo '<span class="balance-spec">' . e($record['specification']) . '</span>';
                } elseif ($key === 'stock_level') {
                    echo '<span class="stock-level-dot stock-level-' . e($status) . '"><i class="bi bi-circle-fill" aria-hidden="true"></i>' . e(['low'=>'Low','out'=>'Out','ok'=>'OK'][$status]) . '</span>';
                    if ($receiptsOnly) echo '<small>Min ' . e($record['reorder_level']) . $unit . '</small>';
                } elseif ($key === 'received_qty') {
                    echo e($record['received_qty']) . $unit . '<small>Last ' . e($record['last_receipt']) . '</small>';
                } elseif ($key === 'quantity') {
                    echo '<details><summary>' . e($record['quantity']) . $unit . '</summary>';
                    foreach (['damaged_qty' => 'Damaged', 'defective_qty' => 'Defective', 'scrap_qty' => 'Scrap'] as $column => $condition) {
                        echo '<small>' . e($condition . ' ' . $record[$column]) . $unit . '</small>';
                    }
                    echo '</details>';
                } elseif ($key === 'available_qty' || $key === 'reorder_level') {
                    echo e($record[$key]) . $unit;
                } else {
                    echo e($record[$key] ?? '—');
                }
                echo '</div></td>';
            }
            echo '<td class="row-actions">';
            $button = 'btn btn-sm btn-outline-primary';
            dialog_link('modules/materials/index.php?id=' . $mid, 'View', $button);
            $selection = '&new=1&material_id=' . $mid . ($warehouse ? '&warehouse_id=' . $warehouse : '');
            if (can('stock.receive')) page_link('modules/stock-transactions/index.php?type=RECEIPT' . $selection, 'Receive', $button);
            if ($status !== 'out' && can('stock.issue')) page_link('modules/stock-transactions/index.php?type=ISSUE' . $selection, 'Issue', $button);
            echo '</td></tr>';
        }
        if (!$balances) echo '<tr><td colspan="8" class="empty-state">' . ($receiptsOnly
            ? 'No posted receipts match these filters. Try another month or warehouse.'
            : 'No materials match these filters.') . '</td></tr>';
        echo '</tbody></table></div>';
        pager($materialCount);
        echo '</section>';
        if ($totals) {
            echo '<section class="balance-by-unit"><h2>Totals by unit</h2>';
            table_html($quantityColumns, array_map('format_stock_balance_quantities', $totals));
            echo '</section>';
        }
    }
    echo '</div>';
}
