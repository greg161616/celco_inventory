<?php

declare(strict_types=1);
require_once dirname(__DIR__, 2) . '/config/app.php';
require_once APP_ROOT . '/includes/requisitions.php';
require_once APP_ROOT . '/includes/document_forms.php';
$user = require_permission(module_nav()['requisitions']['permission']);
$actor = (int)$user['id'];
$base = 'modules/requisitions/index.php';
$id = id_value($_GET['id'] ?? null, false);
$r = $id ? request_access($id, $actor) : null;
post_action(function () use ($base, $id, $actor) {
    $action = $_POST['action'] ?? '';
    if ($action === 'create') {
        require_permission('requisition.create');
        $requestId = atomic(function () use ($actor) {
            $requestId = create_request($_POST, $_POST['lines'] ?? [], $actor, submitted_number('REQ', $_POST));
            request_transition($requestId, 'submit', $actor, []);
            return $requestId;
        });
        return $base . '?id=' . $requestId;
    }
    ensure((bool)$id, 'Select a request.');
    request_transition($id, $action, $actor, $_POST);
    return $base . '?id=' . $id;
}, $base . ($id ? '?id=' . $id : (isset($_GET['new']) ? '?new=1' : '')));
layout_start('Material requisitions', 'requisitions');
if ($r) {
    page_link($base, 'All requests');
    document_print_controls('REQUISITION', $id);
    echo '<section class="panel"><h2>' . e($r['request_no']) . '</h2><p>' . status_badge($r['status'], $r['request_no']) . ' <span class="text-secondary">·</span> ' . e(implode(' · ', array_filter([$r['department'],'Requested by ' . $r['requester'],$r['warehouse'],$r['project'],$r['supply_type']]))) . '</p><p>' . e($r['purpose']) . '</p></section>';
    $lines = request_lines($id);
    $issueDraft = request_issue_draft($id);
    $columns = ['material' => 'Material', 'unit' => 'Unit'];
    if (array_filter($lines, fn ($line) => strcasecmp($line['unit'], 'M') === 0)) {
        $columns['installation_name'] = 'Installee / installation';
    }
    $mayReview = $actor != $r['requested_by'] && can('requisition.approve') && $r['status'] === 'SUBMITTED';
    if (!$mayReview) table_html($columns + ['available' => 'Available now','requested_qty' => 'Requested','approved_qty' => 'Approved','issued_qty' => 'Issued','remaining_qty' => 'Remaining'], $lines);
    echo '<form method="post" class="panel no-print">' . csrf_field();
    $entryUser = scalar("SELECT user_id FROM audit_logs WHERE entity_type='requisitions' AND entity_id=? AND action='REQUEST_CREATE' ORDER BY id LIMIT 1", [$id]);
    if (($actor == $r['requested_by'] || ($actor == $entryUser && can('users.manage'))) && can('requisition.create')) {
        if ($r['status'] === 'DRAFT') {
            button_action('submit', 'Submit for review');
        }if (in_array($r['status'], ['DRAFT','SUBMITTED'], true)) {
            button_action('cancel', 'Cancel request', true);
        }
    }
    if ($mayReview) {
        echo '<h2>Review quantities</h2><p>Approval creates a draft. Stock is checked again at posting. Enter zero to exclude a line.</p>';
        foreach ($lines as $l) {
            echo '<div class="approval-line"><div><strong>' . e($l['material']) . '</strong><small>' . e($l['installation_name']) . '</small></div>'
                . '<span>Requested <b>' . e($l['requested_qty'] . ' ' . $l['unit']) . '</b></span>'
                . '<span>Available <b>' . e($l['available'] . ' ' . $l['unit']) . '</b></span>';
            field('approved[' . $l['requisition_item_id'] . ']', 'Approve (' . $l['unit'] . ')', $l['requested_qty']);
            echo '</div>';
        }
        $requesterEmployee = scalar('SELECT e.id FROM users u JOIN employees e ON e.id=u.employee_id WHERE u.id=? AND e.is_active=1 AND e.department_id=?', [$r['requested_by'],$r['department_id']]);
        if (!$requesterEmployee) {
            $employeeOptions = array_column(rows('SELECT id,full_name label FROM employees WHERE is_active=1 AND department_id=? ORDER BY full_name', [$r['department_id']]), 'label', 'id');
            echo '<p>The requester has no active employee linked. Choose a receiving employee to generate the issuance draft if you approve this request.</p>';
            field('recipient_employee_id', 'Receiving employee (required to approve)', '', 'select', $employeeOptions);
        }
        field('remarks', 'Decision remarks', '', 'textarea');
        button_action('approve', 'Approve quantities', true);
        button_action('reject', 'Reject request', true);
    } elseif ($r['status'] === 'SUBMITTED') {
        echo '<p>Waiting for approval. Warehouse can release these materials after an approver other than the requester approves the quantities.</p>';
    }echo '</form>';
    if ($issueDraft) {
        echo '<p>Issuance draft ' . e($issueDraft['document_no']) . ' was generated after approval and is waiting for warehouse review.</p>';
        if (can('stock.issue')) {
            page_link('modules/stock-transactions/index.php?type=ISSUE&id=' . $issueDraft['id'], 'Review issuance draft');
        }
    } elseif (can('stock.issue') && in_array($r['status'], ['APPROVED','PARTIALLY_ISSUED'], true)) {
        page_link('modules/stock-transactions/index.php?type=ISSUE&new=1&request=' . $id, 'Prepare issuance');
    }
    if (can('stock.issue') && in_array($r['status'], ['APPROVED','PARTIALLY_ISSUED'], true)) {
        require_once APP_ROOT . '/includes/shortages.php';
        $open = array_map(static fn($line) => $line + ['name'=>$line['material'], 'from_warehouse_id'=>$r['warehouse_id'],
            'quantity'=>$line['remaining_qty']], $lines);
        render_shortages($open, $r['request_no']);
    }
    $decisions = rows('SELECT a.decided_at,' . user_name_sql('u', 'a.decided_by_name') . ' reviewer,a.decision,a.remarks FROM requisition_approvals a JOIN users u ON u.id=a.decided_by WHERE requisition_id=? ORDER BY a.id', [$id]);
    echo '<details class="panel" ' . ($decisions ? 'open' : '') . '><summary><strong>Decision history</strong> <span class="text-secondary">(' . count($decisions) . ')</span></summary>';
    if ($decisions) {
        table_html(['decided_at' => 'Time','reviewer' => 'Reviewer','decision' => 'Decision','remarks' => 'Remarks'], $decisions);
    } else {
        echo '<p class="empty-state">No decisions recorded yet.</p>';
    }
    echo '</details>';
    document_activity('requisitions', $id);
} elseif (isset($_GET['new'])) {
    require_permission('requisition.create');
    $prefill = submitted_material_lines();
    page_link($base, 'All requests');
    echo '<form class="panel" method="post" data-lines-form data-material-wizard data-requisition-form data-lines-prefill="' . e(json_encode($prefill)) . '"' . form_validation_data_attribute() . ' data-lookup="' . e(app_url('api/lookup.php')) . '">' . csrf_field() . submission_field('REQ') . '<p>Requester · ' . e($user['full_name']) . '</p><div class="form-grid">';
    if (can('users.manage')) {
        $requester = user_name_sql('u');
        $options = array_column(rows("SELECT u.id,CONCAT($requester,' (',u.username,')') username FROM users u WHERE u.is_active=1 AND EXISTS(SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id WHERE rp.role_id=u.role_id AND p.code='requisition.create') ORDER BY u.username"), 'username', 'id');
        field('requested_by', 'Requester', $actor, 'select', $options, true);
    }
    field('department_id', 'Department', $user['department_id'], 'select', options_for('departments'), true);
    field('warehouse_id', 'Warehouse', id_value($_GET['warehouse_id'] ?? null, false) ?? setting('default_warehouse'), 'select', options_for('warehouses'), true);
    field('supply_type', 'Supply type', '', 'select', array_combine(MATERIAL_SUPPLY_TYPES, MATERIAL_SUPPLY_TYPES), true);
    echo '</div><section data-material-picker><h2>Select materials</h2><label class="field"><span>Find material</span><input class="form-control" type="search" data-material-search placeholder="Search or scan a material code"></label>';
    material_checklist('REQUISITION', array_column($prefill, 'material_id'));
    echo '<p data-material-count role="status">Select one or more materials.</p><button type="button" class="btn btn-primary" data-material-proceed>Proceed to details</button></section><section data-material-details hidden><h2>Material details</h2><button type="button" class="btn btn-outline-primary" data-material-back>Change selected materials</button><div data-lines><fieldset class="panel" data-line data-material-wizard-line><button type="button" class="btn btn-outline-danger material-line-remove" data-remove-line aria-label="Remove material line" title="Remove material line">×</button><legend>Requested material</legend><div class="form-grid">';
    material_picker('lines[0][material_id]', 'REQUISITION');
    field('lines[0][quantity]', 'Requested quantity', '', 'text', [], true);
    $installationField = 'lines[0][installation_name]';
    echo '<label class="field" data-installation-field hidden><span>Installee / installation name</span><input type="text"' . form_control_attributes($installationField) . ' maxlength="255" value="' . e(form_state_value($installationField)) . '">' . form_error_markup($installationField) . '</label>';
    field('lines[0][remarks]', 'Remarks');
    echo '</div><button type="button" class="btn btn-light" data-remove-line>Remove line</button></fieldset></div></section><div data-material-save hidden>';
    echo '<h2>Request details</h2><div class="form-grid mb-3">';
    field('project_id', 'Project', '', 'select', options_for('projects'));
    field('purpose', 'Purpose', '', 'textarea', [], true);
    echo '</div>';
    button_action('create', 'Submit for approval');
    echo '</div></form>';
} else {
    if (can('requisition.create')) {
        echo '<div class="list-actions">';
        page_link($base . '?new=1', 'New request', 'btn btn-primary');
        echo '</div>';
    }
    // Status tab strip
    $statusTab = $_GET['status'] ?? '';
    $tabStatuses = ['', 'SUBMITTED', 'APPROVED', 'PARTIALLY_ISSUED', 'ISSUED', 'REJECTED', 'CANCELLED'];
    $tabLabels = ['' => 'All', 'SUBMITTED' => 'Submitted', 'APPROVED' => 'Approved', 'PARTIALLY_ISSUED' => 'Partially issued', 'ISSUED' => 'Issued', 'REJECTED' => 'Rejected', 'CANCELLED' => 'Cancelled'];
    echo '<nav class="stock-transaction-tabs" data-filter-tabs aria-label="Filter by status">';
    foreach ($tabStatuses as $ts) {
        $active = $statusTab === $ts;
        $href = $base . ($ts ? '?status=' . urlencode($ts) : '');
        echo '<a class="btn ' . ($active ? 'btn-primary' : 'btn-outline-primary') . '" href="' . e(app_url($href)) . '"' . ($active ? ' aria-current="page"' : '') . '>' . e($tabLabels[$ts]) . '</a> ';
    }
    echo '</nav>';
    $all = can('requisition.approve') || can('stock.issue');
    $q = '%' . string_value($_GET['q'] ?? '', 80, false) . '%';
    $where = ' WHERE r.request_no LIKE ?' . ($all ? '' : ' AND r.requested_by=?');
    $args = $all ? [$q] : [$q, $actor];
    $warehouse = id_value($_GET['warehouse_id'] ?? null, false);
    $category = id_value($_GET['category_id'] ?? null, false);
    if ($warehouse) {
        $where .= ' AND r.warehouse_id=?';
        $args[] = $warehouse;
    }
    if ($category) {
        $where .= ' AND EXISTS (SELECT 1 FROM requisition_items i JOIN materials m ON m.id=i.material_id WHERE i.requisition_id=r.id AND m.category_id=?)';
        $args[] = $category;
    }
    if ($statusTab !== '') {
        $where .= ' AND r.status=?';
        $args[] = $statusTab;
    }
    echo '<form class="panel form-grid" method="get" data-live-filters>';
    field('q', 'Find request number', $_GET['q'] ?? '', 'search');
    field('warehouse_id', 'Warehouse', $warehouse, 'select', options_for('warehouses'));
    field('category_id', 'Category', $category, 'select', options_for('categories'));
    if ($statusTab !== '') echo '<input type="hidden" name="status" value="' . e($statusTab) . '">';
    echo '<button class="btn btn-light">Search</button></form><div data-filter-results>';
    table_html(
        ['request_no' => 'Request', 'requester' => 'Requester', 'department' => 'Department', 'created_at' => 'Created', 'status' => 'Status'],
        rows("SELECT r.id,r.request_no," . user_name_sql('u','r.requested_by_name') . " requester,d.name department,r.created_at,r.status FROM requisitions r JOIN users u ON u.id=r.requested_by JOIN departments d ON d.id=r.department_id $where ORDER BY r.id DESC" . page_limit(), $args),
        fn ($x) => dialog_link($base . '?id=' . $x['id'], 'View')
    );
    pager((int)scalar("SELECT COUNT(*) FROM requisitions r JOIN users u ON u.id=r.requested_by JOIN departments d ON d.id=r.department_id $where", $args));
    echo '</div>';
}layout_end();
