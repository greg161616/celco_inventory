<?php

declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/config/app.php';
require_once APP_ROOT . '/includes/counts.php';
$user = require_permission(module_nav()['stock-counts']['permission']);
$actor = (int)$user['id'];
$base = 'modules/stock-counts/index.php';
$id = id_value($_GET['id'] ?? null, false);
$c = $id ? row('SELECT c.*,w.name warehouse,u.username counter FROM stock_counts c JOIN warehouses w ON w.id=c.warehouse_id JOIN users u ON u.id=c.counted_by WHERE c.id=?', [$id]) : null;
ensure(!$id || $c, 'Count not found.');
post_action(function () use ($id, $base, $actor) {
    $action = $_POST['action'] ?? '';
    if ($action === 'create') {
        require_permission('stock_count.manage');
        return $base . '?id=' . open_count($_POST, $actor, submitted_number('COUNT', $_POST));
    }
    ensure((bool)$id, 'Choose a counting session.');
    if ($action === 'save') {
        require_permission('stock_count.manage');
        record_count_items($id, $actor, $_POST['items'] ?? []);
    } else {
        count_transition($id, $action, $actor);
    }
    return $base . '?id=' . $id . '&page=' . page_num();
}, $base . ($id ? '?id=' . $id . '&page=' . page_num() : '?new=1'), function (Throwable $error) use ($id, $base): string {
    $page = page_num();
    if ($id && $error instanceof InputError && preg_match('/^items\[(\d+)\]\[quantity\]$/', $error->field ?? '', $match)) {
        $position = scalar(
            'SELECT row_position FROM (SELECT i.id,ROW_NUMBER() OVER (ORDER BY m.name,i.stock_condition,i.id) row_position FROM stock_count_items i JOIN materials m ON m.id=i.material_id WHERE i.stock_count_id=?) ranked WHERE id=?',
            [$id,(int)$match[1]]
        );
        if ($position !== false && $position !== null) {
            $page = intdiv((int)$position - 1, 25) + 1;
        }
    }
    return $base . ($id ? '?id=' . $id . '&page=' . $page : '?new=1');
});
layout_start($id ? 'Counting session' : (isset($_GET['new']) ? 'Start counting session' : 'Physical inventory'), 'stock-counts');
if ($c) {
    page_link($base, 'Counting sessions');
    page_link($base . '?id=' . $id . '&print=1', 'Full count sheet');
    print_button();
    echo '<section class="panel"><h2>' . e($c['count_no']) . '</h2><p>' . e(implode(' · ', [$c['warehouse'],$c['count_date'],$c['counter'],$c['status']])) . '</p><p>' . e($c['remarks']) . '</p>';
    if ($c['adjustment_document_id']) {
        echo '<p>Adjustment ' . e(scalar('SELECT document_no FROM stock_documents WHERE id=?', [$c['adjustment_document_id']])) . '</p>';
    }
    $form = $c['counted_by'] == $actor && $c['status'] === 'COUNTING' && can('stock_count.manage') && !isset($_GET['print']);
    $lines = rows("SELECT i.*,m.name,m.is_serialized,u.code unit,(i.counted_qty-i.system_qty) variance,(SELECT GROUP_CONCAT(s.serial_number ORDER BY s.id SEPARATOR '\n') FROM material_serials s JOIN stock_count_item_serials x ON x.serial_id=s.id WHERE x.stock_count_item_id=i.id) serials FROM stock_count_items i JOIN materials m ON m.id=i.material_id JOIN units u ON u.id=m.unit_id WHERE stock_count_id=? ORDER BY m.name,i.stock_condition,i.id" . (isset($_GET['print']) ? '' : page_limit()), [$id]);
    $snapshot = json_decode((string)scalar("SELECT details FROM audit_logs WHERE action='COUNT_SNAPSHOT' AND entity_type='stock_counts' AND entity_id=? ORDER BY id DESC LIMIT 1", [$id]), true) ?? [];
    foreach ($lines as &$countLine) {
        $expected = $snapshot['expected_serials'][$countLine['id']] ?? [];
        $observed = serial_names($countLine['serials'] ?? '');
        $countLine['missing'] = $countLine['counted_qty'] === null ? '' : implode(', ', array_udiff($expected, $observed, 'strcasecmp'));
        $countLine['unexpected'] = implode(', ', array_udiff($observed, $expected, 'strcasecmp'));
    }unset($countLine);
    echo '</section>';
    if ($form) {
        echo '<form method="post" class="panel">' . csrf_field();
        foreach ($lines as $line) {
            $key = 'items[' . $line['id'] . ']';
            echo '<fieldset><legend>' . e($line['name'] . ' · ' . $line['stock_condition'] . ' · ' . $line['system_qty'] . ' ' . $line['unit']) . '</legend><div class="form-grid">';
            field($key . '[quantity]', 'Counted quantity', $line['counted_qty']);
            if ($line['is_serialized']) {
                field($key . '[serials]', 'Observed serials', $line['serials'], 'textarea');
            }field($key . '[remarks]', 'Discrepancy explanation', $line['remarks']);
            echo '</div></fieldset>';
        }button_action('save', 'Save this page');
        echo '</form>';
    } else {
        table_html(['name' => 'Material','stock_condition' => 'Condition','unit' => 'Unit','system_qty' => 'Snapshot','counted_qty' => 'Counted','variance' => 'Discrepancy','serials' => 'Observed serials','missing' => 'Missing serials','unexpected' => 'Unexpected serials','remarks' => 'Explanation'], $lines);
    }
    if (!isset($_GET['print'])) {
        pager((int)scalar('SELECT COUNT(*) FROM stock_count_items WHERE stock_count_id=?', [$id]));
    }
    echo '<form method="post" class="no-print">' . csrf_field();
    if ($form) {
        button_action('submit', 'Submit count for review', true);
    }
    if ($c['status'] === 'REVIEWED' && $c['counted_by'] == $actor && can('stock_count.manage')) {
        button_action('reopen', 'Reopen for corrections', true);
    }
    if ($c['status'] === 'REVIEWED' && $c['counted_by'] != $actor && can('stock_count.approve')) {
        button_action('approve', 'Approve and post discrepancies', true);
    }
    if (in_array($c['status'], ['COUNTING','REVIEWED'], true) && ($c['counted_by'] == $actor || can('stock_count.approve'))) {
        button_action('cancel', 'Cancel counting session', true);
    }echo '</form>';
} elseif (isset($_GET['new'])) {
        require_permission('stock_count.manage');
        echo '<form method="post" class="panel">' . csrf_field() . submission_field('COUNT') . '<div class="form-grid">';
        field('warehouse_id', 'Warehouse', setting('default_warehouse'), 'select', options_for('warehouses'), true);
        field('count_date', 'Count date', date('Y-m-d'), 'date', [], true);
        field('remarks', 'Remarks');
        echo '</div>';
        button_action('create', 'Start counting session');
        echo '</form>';
} else {
    if (can('stock_count.manage')) {
        echo '<div class="list-actions">';
        dialog_link($base . '?new=1', 'Start counting session', 'btn btn-primary');
        echo '</div>';
    }
    table_html(['count_no' => 'Count','warehouse' => 'Warehouse','count_date' => 'Count date','status' => 'Status'], rows('SELECT c.id,c.count_no,w.name warehouse,c.count_date,c.status FROM stock_counts c JOIN warehouses w ON w.id=c.warehouse_id ORDER BY c.id DESC' . page_limit()), fn ($r) => dialog_link($base . '?id=' . $r['id'],'Open count'));
    pager((int)scalar('SELECT COUNT(*) FROM stock_counts'));
}layout_end();
