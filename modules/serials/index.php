<?php

declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/config/app.php';
require_permission('inventory.view');
require_once APP_ROOT . '/includes/inventory.php';
layout_start('Serial register', 'serials');
$base = 'modules/serials/index.php';
$id = id_value($_GET['id'] ?? null, false);
if ($id) {
    $serial = row('SELECT s.id,s.serial_number,CONCAT_WS(\' · \',m.material_code,m.name,NULLIF(m.specification,\'\')) name,m.id material_id,s.state,w.name warehouse,s.stock_condition FROM material_serials s JOIN materials m ON m.id=s.material_id LEFT JOIN warehouses w ON w.id=s.warehouse_id WHERE s.id=?', [$id]);
    ensure((bool)$serial, 'Serial not found.');
    page_link($base, 'Serial register');
    echo '<h2>' . e($serial['serial_number']) . '</h2>';
    echo '<dl class="panel">';
    echo '<dt>Material</dt><dd>' . e($serial['name']) . '</dd>';
    echo '<dt>State</dt><dd>' . status_badge($serial['state']) . '</dd>';
    echo '<dt>Warehouse</dt><dd>' . e($serial['warehouse'] ?? '—') . '</dd>';
    echo '<dt>Condition</dt><dd>' . ($serial['stock_condition'] ? condition_chip($serial['stock_condition']) : '—') . '</dd>';
    echo '</dl>';
    // Movement timeline
    $movements = rows("SELECT d.document_no,d.document_type,d.posted_at,
        COALESCE(original.id,d.id) target_id,COALESCE(original.document_type,d.document_type) target_type,
        w1.name source_warehouse,l.from_condition,
        w2.name dest_warehouse,l.to_condition
        FROM stock_document_line_serials x
        JOIN stock_document_lines l ON l.id=x.document_line_id
        JOIN stock_documents d ON d.id=l.document_id
        LEFT JOIN stock_documents original ON original.id=d.reverses_document_id
        LEFT JOIN warehouses w1 ON w1.id=l.from_warehouse_id
        LEFT JOIN warehouses w2 ON w2.id=l.to_warehouse_id
        WHERE x.serial_id=? AND d.status='POSTED'
        ORDER BY d.posted_at ASC,d.id ASC", [$id]);
    if ($movements) {
        $typeIcons = [
            'RECEIPT'    => 'bi-box-arrow-in-down',
            'OPENING'    => 'bi-box-arrow-in-down',
            'ISSUE'      => 'bi-box-arrow-right',
            'RETURN'     => 'bi-box-arrow-in-left',
            'TRANSFER'   => 'bi-arrow-left-right',
            'ADJUSTMENT' => 'bi-sliders',
            'DISPOSAL'   => 'bi-trash',
            'REVERSAL'   => 'bi-arrow-counterclockwise',
        ];
        $typeLabels = [
            'RECEIPT' => 'Received','OPENING' => 'Opening','ISSUE' => 'Issued',
            'RETURN' => 'Returned','TRANSFER' => 'Transferred','ADJUSTMENT' => 'Adjusted',
            'DISPOSAL' => 'Disposed','REVERSAL' => 'Reversed',
        ];
        echo '<h2>Movement history</h2><ol class="serial-timeline">';
        foreach ($movements as $m) {
            $icon = $typeIcons[$m['document_type']] ?? 'bi-arrow-right';
            $label = $typeLabels[$m['document_type']] ?? $m['document_type'];
            $from = $m['source_warehouse'] ? $m['source_warehouse'] . ' · ' . $m['from_condition'] : null;
            $to = $m['dest_warehouse'] ? $m['dest_warehouse'] . ' · ' . $m['to_condition'] : null;
            $movement = array_filter([$from ? 'From: ' . $from : null, $to ? 'To: ' . $to : null]);
            $document = e($m['document_no']);
            if ($m['target_type'] !== 'REVERSAL' && can(DOCUMENT_PERMISSIONS[$m['target_type']])) {
                $link = 'modules/stock-transactions/index.php?type=' . $m['target_type'] . '&id=' . $m['target_id'];
                $document = '<a href="' . e(app_url($link)) . '">' . $document . '</a>';
            }
            echo '<li class="serial-timeline-item">'
                . '<span class="serial-timeline-icon"><i class="bi ' . e($icon) . '" aria-hidden="true"></i></span>'
                . '<div class="serial-timeline-body">'
                . '<strong>' . e($label) . '</strong> &mdash; ' . $document
                . '<div class="serial-timeline-meta">' . e(implode(' · ', $movement)) . '</div>'
                . '<small class="text-secondary">' . e($m['posted_at']) . '</small>'
                . '</div></li>';
        }
        echo '</ol>';
    } else {
        echo '<p class="empty-state"><i class="bi bi-clock-history" aria-hidden="true"></i> No posted movements recorded.</p>';
    }
} else {
    // State tab filter
    $stateFilter = $_GET['state'] ?? '';
    $states = ['' => 'All', 'IN_STOCK' => 'In stock', 'ISSUED' => 'Issued', 'DISPOSED' => 'Disposed', 'PENDING' => 'Pending'];
    echo '<nav class="stock-transaction-tabs" data-filter-tabs aria-label="Filter by state">';
    foreach ($states as $sv => $sl) {
        $active = $stateFilter === $sv;
        $href = $base . ($sv ? '?state=' . urlencode($sv) : '');
        echo '<a class="btn ' . ($active ? 'btn-primary' : 'btn-outline-primary') . '" href="' . e(app_url($href)) . '"' . ($active ? ' aria-current="page"' : '') . '>' . e($sl) . '</a> ';
    }
    echo '</nav>';
    echo '<form class="panel" method="get" data-live-filters data-serial-search>';
    field('q', 'Find material or serial', $_GET['q'] ?? '', 'search');
    if ($stateFilter !== '') echo '<input type="hidden" name="state" value="' . e($stateFilter) . '">';
    echo '<button class="btn btn-light">Search</button></form><div data-filter-results>';
    $q = '%' . string_value($_GET['q'] ?? '', 100, false) . '%';
    $where = ' FROM material_serials s JOIN materials m ON m.id=s.material_id LEFT JOIN warehouses w ON w.id=s.warehouse_id WHERE (s.serial_number LIKE ? OR m.name LIKE ? OR m.material_code LIKE ? OR m.specification LIKE ?)';
    $args = [$q, $q, $q, $q];
    if ($stateFilter !== '') {
        $where .= ' AND s.state=?';
        $args[] = $stateFilter;
    }
    table_html(
        ['serial_number' => 'Serial number', 'name' => 'Material', 'warehouse' => 'Warehouse', 'stock_condition' => 'Condition', 'state' => 'State'],
        rows('SELECT s.id,s.serial_number,CONCAT_WS(\' · \',m.material_code,m.name,NULLIF(m.specification,\'\')) name,w.name warehouse,s.stock_condition,s.state' . $where . ' ORDER BY s.id DESC' . page_limit(), $args),
        fn ($r) => dialog_link($base . '?id=' . $r['id'], 'History')
    );
    pager((int)scalar('SELECT COUNT(*)' . $where, $args));
    echo '</div>';
}
layout_end();
