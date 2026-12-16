<?php

declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/config/app.php';

require_user();
require_permission('stock.return');

$query = string_value($_GET['q'] ?? '', 100, false);
$where = " WHERE d.document_type='RETURN'";
$bindings = [];
if ($query !== null) {
    $where .= " AND (d.document_no LIKE ? OR CONCAT(m.material_code,' ',m.name) LIKE ? OR COALESCE(e.full_name,'') LIKE ?)";
    $term = '%' . $query . '%';
    $bindings = [$term,$term,$term];
}
$joins = ' FROM stock_documents d
    JOIN stock_document_lines l ON l.document_id=d.id
    JOIN materials m ON m.id=l.material_id
    JOIN units u ON u.id=m.unit_id
    LEFT JOIN employees e ON e.id=d.recipient_employee_id
    LEFT JOIN stock_document_lines original_line ON original_line.id=l.return_of_line_id
    LEFT JOIN stock_documents original_doc ON original_doc.id=original_line.document_id';
$total = (int)scalar("SELECT COUNT(*) $joins $where", $bindings);
$tickets = rows("SELECT d.id,d.document_no,d.document_date,
        CASE WHEN EXISTS (SELECT 1 FROM stock_documents reversal
                          WHERE reversal.reverses_document_id=d.id AND reversal.status='POSTED')
             THEN 'REVERSED' ELSE d.status END status,
        e.full_name returned_by,m.material_code,m.name material,l.quantity,u.code unit,
        original_doc.document_no original_issuance
    $joins $where
    ORDER BY d.document_date DESC,d.id DESC,l.id" . page_limit(), $bindings);

layout_start('Material Credit Ticket Summary', 'reports');
page_link('modules/reports/index.php', 'Back to Reports');
echo '<form class="panel form-grid" method="get" data-live-filters action="' . e(app_url('modules/reports/mct-summary.php')) . '">';
field('q', 'Find MCT number, material, or employee', $query);
echo '<div><button class="btn btn-primary">Search</button></div></form><div data-filter-results>';
$columns = [
    'document_no' => 'MCT No.',
    'document_date' => 'Date',
    'status' => 'Status',
    'returned_by' => 'Returned by',
    'material' => 'Material',
    'quantity' => 'Quantity',
    'unit' => 'Unit',
    'original_issuance' => 'Original issuance',
];
echo '<section class="panel"><h2>Material Credit Ticket Summary</h2>';
echo '<div class="table-wrap table-responsive"><table class="table record-table" role="table"><thead role="rowgroup"><tr role="row">';
foreach ($columns as $label) {
    echo '<th scope="col" role="columnheader">' . e($label) . '</th>';
}
echo '</tr></thead><tbody role="rowgroup">';
foreach ($tickets as $ticket) {
    $previewUrl = app_url('modules/reports/document.php?' . http_build_query([
        'type' => 'RETURN',
        'template' => 'credit',
        'id' => $ticket['id'],
        'format' => 'pdf-preview',
    ]));
    echo '<tr role="row">';
    foreach ($columns as $key => $label) {
        echo '<td role="cell"><span class="cell-label" aria-hidden="true">' . e($label) . '</span>';
        if ($key === 'document_no') {
            echo '<a href="' . e($previewUrl) . '">' . e($ticket[$key]) . '</a>';
        } else {
            echo e($ticket[$key] ?? '—');
        }
        echo '</td>';
    }
    echo '</tr>';
}
if (!$tickets) {
    echo '<tr role="row"><td role="cell" colspan="' . count($columns) . '"><div class="empty-state"><i class="bi bi-inbox"></i> No material credit tickets found.</div></td></tr>';
}
echo '</tbody></table></div></section>';
pager($total);
echo '</div>';
layout_end();
