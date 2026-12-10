<?php

declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/config/app.php';
require_permission('inventory.view');
require_once APP_ROOT . '/includes/bin_card.php';

$material = id_value($_GET['id'] ?? null, false);
$warehouse = id_value($_GET['warehouse_id'] ?? null, false);
$condition = choice($_GET['stock_condition'] ?? 'GOOD', CONDITIONS);
$from = ($_GET['from'] ?? '') === '' ? null : date_value($_GET['from']);
$to = ($_GET['to'] ?? '') === '' ? null : date_value($_GET['to']);
$month = $_GET['month'] ?? '';
$year = $_GET['year'] ?? '';
if ($month !== '' || $year !== '') {
    ensure($month !== '' && $year !== '', 'Choose both month and year.');
    $month = choice($month, array_map('strval', range(1, 12)));
    $year = choice($year, array_map('strval', range((int)date('Y') + 1, 2000)));
    $from = date_value($year . '-' . str_pad($month, 2, '0', STR_PAD_LEFT) . '-01');
    $to = (new DateTimeImmutable($from))->modify('last day of this month')->format('Y-m-d');
}
$format = choice($_GET['format'] ?? 'select', ['select', 'print', 'pdf']);

if ($format !== 'select') {
    ensure($material !== null, 'Choose a material for the bin card.');
    require_once APP_ROOT . '/includes/paper_layout.php';
    // Include the opening balance and movement listing from the same snapshot.
    db()->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
    $form = atomic(fn() => bin_card_form($material, $warehouse, $condition, $from, $to));
    paper_page($form, $format);
}

$materials = array_column(rows('SELECT id,CONCAT(material_code,\' · \',name) label FROM materials ORDER BY name,material_code'), 'label', 'id');
$warehouses = array_column(rows('SELECT id,CONCAT(code,\' · \',name) label FROM warehouses ORDER BY name,code'), 'label', 'id');
ensure(!$material || isset($materials[$material]), 'Material not found.');
ensure(!$warehouse || isset($warehouses[$warehouse]), 'Warehouse not found.');
if (!$warehouse && $material) {
    $warehouse = scalar('SELECT warehouse_id FROM inventory_stocks
        WHERE material_id=? ORDER BY (stock_condition=?) DESC, warehouse_id LIMIT 1', [$material,$condition]) ?: null;
}
layout_start('Bin card', 'materials');
if ($material) {
    dialog_link('modules/materials/index.php?id=' . $material, 'Material details');
}
if (!$materials) {
    echo '<p class="panel">Add a material to start its bin card.</p>';
    if (can('materials.manage')) {
        echo '<div class="list-actions">';
        dialog_link('modules/materials/index.php?edit=1', 'Add material', 'btn btn-primary');
        echo '</div>';
    }
} else {
    echo '<form method="get" class="panel"><div class="form-grid">';
    field('id', 'Stock No. / Name of item', $material, 'select', $materials, true);
    field('warehouse_id', 'Warehouse location', $warehouse, 'select', $warehouses);
    field('stock_condition', 'Condition', $condition, 'select', array_combine(CONDITIONS, CONDITIONS), true);
    field('from', 'Posted from', $from, 'date');
    field('to', 'Posted through', $to, 'date');
    echo '</div><div class="mt-3 d-flex gap-2 flex-wrap">';
    echo '<button name="format" value="print" class="btn btn-primary">Preview bin card</button>';
    echo '<button name="format" value="pdf" class="btn btn-outline-primary">Download PDF</button>';
    echo '</div></form>';
}
layout_end();
