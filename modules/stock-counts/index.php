<?php

declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/config/app.php';
require_once APP_ROOT . '/includes/counts.php';
require_once APP_ROOT . '/includes/count_view.php';
$user = require_permission(module_nav()['stock-counts']['permission']);
$actor = (int)$user['id'];
$base = 'modules/stock-counts/index.php';
$id = id_value($_GET['id'] ?? null, false);
$counter = user_name_sql('u', 'c.counted_by_name');
$approver = user_name_sql('a', 'c.approved_by_name');
$c = $id ? row("SELECT c.*,w.name warehouse,$counter counter,$approver approver
    FROM stock_counts c JOIN warehouses w ON w.id=c.warehouse_id JOIN users u ON u.id=c.counted_by
    LEFT JOIN users a ON a.id=c.approved_by WHERE c.id=?", [$id]) : null;
ensure(!$id || $c, 'Count not found.');
post_action(function () use ($id, $base, $actor) {
    $action = $_POST['action'] ?? '';
    if ($action === 'create') {
        require_permission('stock_count.manage');
        return $base . '?id=' . open_count($_POST, $actor, submitted_number('COUNT', $_POST));
    }
    ensure((bool)$id, 'Choose a counting session.');
    if ($action === 'save' || $action === 'autosave') {
        require_permission('stock_count.manage');
        $items = $_POST['items'] ?? [];
        ensure(is_array($items) && $items && count($items) <= 100, 'Choose a page of count lines.');
        $changes = record_count_items($id, $actor, $items);
        if ($action === 'autosave') {
            $warehouse = (int)scalar('SELECT warehouse_id FROM stock_counts WHERE id=?', [$id]);
            json_response(true, 'Count saved.', $changes + ['progress'=>count_progress($id),
                'stale'=>!count_snapshot_current($id,$warehouse)]);
        }
        return $base . '?' . http_build_query(['id'=>$id,'page'=>page_num()] + array_intersect_key($_GET, ['filter'=>1,'q'=>1]));
    } else {
        count_transition($id, $action, $actor, (string)($_POST['recount_note'] ?? ''));
    }
    return $base . '?id=' . $id . '&page=' . page_num();
}, $base . ($id ? '?id=' . $id . '&page=' . page_num() : '?new=1'), function (Throwable $error) use ($id, $base): string {
    $page = page_num();
    if ($id && $error instanceof InputError && preg_match('/^items\[(\d+)\]\[quantity\]$/', $error->field ?? '', $match)) {
        $position = scalar(
            'SELECT row_position FROM (SELECT i.id,DENSE_RANK() OVER (ORDER BY m.name,m.material_code,m.id) row_position FROM stock_count_items i JOIN materials m ON m.id=i.material_id WHERE i.stock_count_id=?) ranked WHERE id=?',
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
    echo '<section class="panel"><h2>' . e($c['count_no']) . '</h2><p>' . e(implode(' · ', [$c['warehouse'],$c['count_date'],'Counted by ' . $c['counter']]))
        . ' · ' . status_badge($c['status'], $c['count_no']) . '</p><p>' . e($c['remarks']) . '</p>';
    if ($c['approver']) echo '<p>Approved by ' . e($c['approver']) . '</p>';
    if ($c['adjustment_document_id']) {
        echo '<p>Adjustment ' . e(scalar('SELECT document_no FROM stock_documents WHERE id=?', [$c['adjustment_document_id']])) . '</p>';
    }
    $form = $c['counted_by'] == $actor && $c['status'] === 'COUNTING' && can('stock_count.manage') && !isset($_GET['print']);
    echo '</section>';
    render_count_workspace($c, $form, $base);
    echo '<form method="post" class="no-print">' . csrf_field();
    if ($form) {
        button_action('submit', 'Submit count for review', true);
    }
    if ($c['status'] === 'REVIEWED' && $c['counted_by'] == $actor && can('stock_count.manage')) {
        button_action('reopen', 'Reopen for corrections', true);
    }
    if ($c['status'] === 'REVIEWED' && $c['counted_by'] != $actor && can('stock_count.approve')) {
        button_action('approve', 'Approve and post discrepancies', true);
        echo '<details class="recount-note"><summary>Return to counter</summary>';
        field('recount_note','What should be checked?', '', 'textarea');
        button_action('recount', 'Request recount', true, 'Return this session to the assigned counter without posting adjustments.');
        echo '</details>';
    }
    if (in_array($c['status'], ['COUNTING','REVIEWED'], true) && ($c['counted_by'] == $actor || can('stock_count.approve'))) {
        button_action('cancel', 'Cancel counting session', true);
    }
    echo '</form>';
    if (!isset($_GET['print'])) document_activity('stock_counts', $id);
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
    $counts = rows('SELECT c.id,c.count_no,w.name warehouse,c.count_date,c.status,
        (SELECT COUNT(DISTINCT material_id) FROM stock_count_items WHERE stock_count_id=c.id) total_items,
        (SELECT COUNT(DISTINCT material_id) FROM stock_count_items WHERE stock_count_id=c.id AND counted_qty IS NULL) open_items
        FROM stock_counts c JOIN warehouses w ON w.id=c.warehouse_id ORDER BY c.id DESC' . page_limit());
    foreach ($counts as &$count) {
        $total = (int)$count['total_items'];
        $recorded = $total - (int)$count['open_items'];
        $count['progress'] = $total > 0 ? $recorded . ' / ' . $total . ' materials' : '—';
    }
    unset($count);
    table_html(
        ['count_no' => 'Count', 'warehouse' => 'Warehouse', 'count_date' => 'Date', 'status' => 'Status', 'progress' => 'Progress'],
        $counts,
        fn ($r) => dialog_link($base . '?id=' . $r['id'], 'Open count')
    );
    pager((int)scalar('SELECT COUNT(*) FROM stock_counts'));
}
layout_end();
