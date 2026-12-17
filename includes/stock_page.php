<?php

declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once APP_ROOT . '/includes/inventory.php';
require_once APP_ROOT . '/includes/catalog.php';
require_once APP_ROOT . '/includes/notifications.php';
require_once APP_ROOT . '/includes/document_forms.php';
require_user();
$sourceModule = $module;
$moduleTypes = [
    'stock-in' => ['RECEIPT'],
    'stock-out' => ['ISSUE'],
    'returns' => ['RETURN'],
    'transfers' => ['TRANSFER'],
    'disposals' => ['DISPOSAL'],
    'adjustments' => ['ADJUSTMENT','OPENING'],
    'stock-transactions' => ['RECEIPT','ISSUE','RETURN','TRANSFER','ADJUSTMENT','OPENING','DISPOSAL']
];
$allTypes = $moduleTypes[$sourceModule] ?? [];
ensure($allTypes !== [], 'Unknown stock transaction module.');
$types = $sourceModule === 'stock-transactions'
    ? array_values(array_filter($allTypes, static fn($type) => can(DOCUMENT_PERMISSIONS[$type])))
    : $allTypes;
if (!$types) {
    deny();
}
$module = 'stock-transactions';
$type = choice($_GET['type'] ?? $types[0], $allTypes);
$referenceFields = STOCK_REFERENCE_FIELDS[$type] ?? [];
$user = require_permission(DOCUMENT_PERMISSIONS[$type]);
$actor = (int)$user['id'];
$base = "modules/$module/index.php?type=$type";
$typeLabels = [
    'RECEIPT' => 'Receiving',
    'ISSUE' => 'Issuance',
    'RETURN' => 'Returns',
    'TRANSFER' => 'Transfers',
    'ADJUSTMENT' => 'Adjustments',
    'OPENING' => 'Opening balance',
    'DISPOSAL' => 'Disposals'
];
$id = id_value($_GET['id'] ?? null, false);
$editVersion = $id && isset($_GET['edit']) ? draft_version($id) : null;
$creator = user_name_sql('u', 'd.created_by_name');
$poster = user_name_sql('p', 'd.posted_by_name');
$approver = user_name_sql('a', 'd.approved_by_name');
$doc = $id ? row("SELECT d.*,$creator creator,$poster poster,$approver approver
    FROM stock_documents d JOIN users u ON u.id=d.created_by LEFT JOIN users p ON p.id=d.posted_by
    LEFT JOIN users a ON a.id=d.approved_by WHERE d.id=? AND d.document_type=?", [$id,$type]) : null;
ensure(!$id || $doc, 'Document not found.');
$errorPath = $base . ($id ? '&id=' . $id : (isset($_GET['new']) ? '&new=1' : ''));
if ($id && $doc && can_edit_stock_document($doc, $actor) && in_array($_POST['action'] ?? '', ['edit','edit_posted','post'], true)) {
    $errorPath = $base . '&id=' . $id . '&edit=1';
}
post_action(function () use ($base, $id, $doc, $actor, $type) {
    $action = $_POST['action'] ?? '';
    if ($action === 'edit' || $action === 'edit_posted') {
        ensure($doc && can_edit_stock_document($doc, $actor), 'This transaction cannot be edited.');
        save_document($type, $_POST, $_POST['lines'] ?? [], $actor, $doc['document_no'], false, $id, editPosted: $action === 'edit_posted');
        return $base . '&id=' . $id;
    }
    if ($action === 'create') {
        $new = save_document($type, $_POST, $_POST['lines'] ?? [], $actor, submitted_number($type, $_POST));
        return $base . '&id=' . $new;
    }
    ensure((bool)$doc, 'Choose a document.');
    if ($action === 'post') {
        post_document($id, $actor, $type, (string)($_POST['version'] ?? ''));
    } elseif ($action === 'reverse') {
        require_permission('stock.reverse');
        reverse_document($id, $actor, (string)($_POST['reason'] ?? ''), $type);
    } elseif ($action === 'cancel') {
        atomic(function () use ($id, $actor, $doc) {
            ensure($doc && $doc['status'] === 'DRAFT' && can_edit_stock_document($doc, $actor), 'Only an authorized user may cancel this draft.');
            ensure(run_sql("UPDATE stock_documents SET status='CANCELLED' WHERE id=? AND status='DRAFT'", [$id])->rowCount() === 1, 'Draft is no longer available to cancel.');
            audit('CANCEL', 'stock_documents', $id);
        });
    } else {
        throw new InputError('Unknown action.');
    }
    return $base . '&id=' . $id;
}, $base . ($id ? '&id=' . $id : (isset($_GET['new']) ? '&new=1' : '')), $errorPath);
layout_start($typeLabels[$type], $module);
$currencyLabel = currency_symbol(setting('currency', 'PHP'));
$fulfillment = requisition_fulfillment_sql();
$editing = $doc && isset($_GET['edit']);
$editingPosted = $editing && $doc['status'] === 'POSTED';
if ($editing) {
    ensure(can_edit_stock_document($doc, $actor), 'This transaction cannot be edited.');
}
if ($doc && !$editing) {
    $reviewVersion = $doc['status'] === 'DRAFT' ? draft_version($id) : null;
    $reverse = row("SELECT d.document_no,d.posted_at,d.remarks,$poster reversed_by FROM stock_documents d
        JOIN users p ON p.id=d.posted_by WHERE d.reverses_document_id=? AND d.status='POSTED'", [$id]);
    $doc['display_status'] = $reverse ? 'REVERSED' : $doc['status'];
    $canEdit = can_edit_stock_document($doc, $actor);
    page_link($base, 'History', 'btn btn-outline-primary stock-history-link');
    document_print_controls($type, $id);
    echo '<article class="panel"><header class="d-flex align-items-center justify-content-between flex-wrap gap-2 mb-2"><h2 class="m-0">' . e($doc['document_no']) . '</h2>';
    if ($canEdit) {
        page_link($base . '&id=' . $id . '&edit=1', 'Edit', 'btn btn-primary no-print');
    }
    echo '</header><p>' . status_badge($doc['display_status'], $doc['document_no']) . ' <span class="text-secondary">·</span> ' . e($doc['document_date']) . ' · Created by ' . e($doc['creator']) . '</p><p>' . nl2br(e($doc['remarks'])) . '</p>';
    $context = row('SELECT s.name Supplier,dep.name Department,e.full_name Employee,p.name Project FROM stock_documents d LEFT JOIN suppliers s ON s.id=d.supplier_id LEFT JOIN departments dep ON dep.id=d.department_id LEFT JOIN employees e ON e.id=d.recipient_employee_id LEFT JOIN projects p ON p.id=d.project_id WHERE d.id=?', [$id]);
    if ($referenceFields) {
        foreach ($referenceFields as $key => $label) {
            $context[$label] = $doc[$key];
        }
    }
    $context += ['Reference' => $doc['external_reference'],'Approved by' => $doc['approver'],'Posted by' => $doc['poster'],'Posted at' => $doc['posted_at']];
    foreach (array_filter($context, static fn ($value) => $value !== null && $value !== '') as $k => $v) {
        echo '<p><b>' . e($k) . '</b> ' . e($v) . '</p>';
    }
    $lines = rows("SELECT l.id,m.material_code,CONCAT_WS(' · ',m.material_code,m.name,NULLIF(m.specification,'')) name,l.quantity,u.code unit,l.unit_cost,CONCAT(w1.name,' / ',l.from_condition) source,CONCAT(w2.name,' / ',l.to_condition) destination,l.requisition_item_id,l.return_of_line_id,l.remarks,
        COALESCE(stock.quantity,0) available, f.remaining_qty,req.request_no,req.id request_id,l.material_id,l.from_warehouse_id,(SELECT GROUP_CONCAT(s.serial_number ORDER BY s.serial_number SEPARATOR ', ') FROM stock_document_line_serials x JOIN material_serials s ON s.id=x.serial_id WHERE x.document_line_id=l.id) serials FROM stock_document_lines l JOIN materials m ON m.id=l.material_id JOIN units u ON u.id=m.unit_id LEFT JOIN warehouses w1 ON w1.id=l.from_warehouse_id LEFT JOIN warehouses w2 ON w2.id=l.to_warehouse_id
        LEFT JOIN inventory_stocks stock ON stock.material_id=l.material_id AND stock.warehouse_id=l.from_warehouse_id AND stock.stock_condition='GOOD'
        LEFT JOIN ($fulfillment) f ON f.requisition_item_id=l.requisition_item_id
        LEFT JOIN requisitions req ON req.id=f.requisition_id WHERE l.document_id=? ORDER BY l.id", [$id]);
    $lineColumns = [
        'id' => 'Line', 'name' => 'Material', 'quantity' => 'Quantity',
        'unit' => 'Unit',
        'unit_cost' => $type === 'RECEIPT' ? 'Unit cost, VAT-exclusive (' . $currencyLabel . ')' : 'Unit cost (' . $currencyLabel . ')'
    ];
    $shortage = false;
    if ($type === 'ISSUE') {
        $requestIds = array_unique(array_filter(array_column($lines, 'request_id')));
        $reviewers = requisition_approver_names($requestIds);
        if ($reviewers !== '') echo '<p><b>Request approved by</b> ' . e($reviewers) . '</p>';
        if (!empty($lines[0]['request_id'])) {
            page_link('modules/requisitions/index.php?id=' . $lines[0]['request_id'], 'Request ' . $lines[0]['request_no'], 'btn btn-outline-primary btn-sm mb-2');
            $lineColumns['remaining_qty'] = 'Open on request';
        }
        if ($doc['status'] === 'DRAFT') {
            $lineColumns['available'] = 'Good stock';
            $lineColumns['after_issue'] = 'After issue';
            $picked = [];
            foreach ($lines as &$line) {
                $key = $line['material_id'] . '-' . $line['from_warehouse_id'];
                $picked[$key] = bcadd($picked[$key] ?? '0', $line['quantity'], 2);
                $line['after_issue'] = bcsub($line['available'], $picked[$key], 2);
                if (bccomp($line['after_issue'], '0', 2) < 0) {
                    $shortage = true;
                    $line['after_issue'] = 'Short by ' . substr($line['after_issue'], 1);
                }
            }
            unset($line);
            if ($shortage) {
                echo '<p class="alert alert-warning">This draft exceeds available good stock. Edit the quantities for a partial issue or wait for more stock.</p>';
            }
        }
    }
    $optionalColumns = [
        'source' => 'From', 'destination' => 'To', 'serials' => 'Serials',
        'requisition_item_id' => 'Request line', 'return_of_line_id' => 'Issue line', 'remarks' => 'Remarks'
    ];
    foreach ($optionalColumns as $key => $label) {
        if (array_filter(array_column($lines, $key), static fn($value) => $value !== null && $value !== '')) {
            $lineColumns[$key] = $label;
        }
    }
    echo '<div class="stock-lines">';
    table_html($lineColumns, $lines);
    echo '</div>';
    if ($shortage) {
        require_once APP_ROOT . '/includes/shortages.php';
        render_shortages($lines, $doc['document_no']);
    }
    if ($reverse) {
        table_html(['document_no' => 'Reversal','reversed_by' => 'Reversed by','posted_at' => 'Posted','remarks' => 'Reason'], [$reverse]);
    }
    if ($type === 'ISSUE') {
        echo '<dl class="row row-cols-2 g-3 mt-1 mb-0">';
        foreach ($referenceFields as $key => $label) {
            echo '<div><dt>' . e($label) . '</dt><dd class="text-break mb-0">' . e($doc[$key] ?? '—') . '</dd></div>';
        }
        echo '</dl>';
    }
    echo '</article><form method="post" class="no-print">' . csrf_field();
    if ($doc['status'] === 'DRAFT') {
        echo '<input type="hidden" name="version" value="' . e($reviewVersion) . '">';
        if (!$shortage && ($type !== 'DISPOSAL' || $doc['created_by'] != $actor)) {
            $effect = implode(', ', array_map(static fn($l) => $l['material_code'] . ' ' . $l['quantity'] . ' ' . $l['unit'], array_slice($lines, 0, 3)));
            if (count($lines) > 3) $effect .= ' and ' . (count($lines) - 3) . ' more lines';
            button_action('post', $type === 'DISPOSAL' ? 'Approve and post' : 'Post document', true,
                $doc['document_no'] . ' · ' . $typeLabels[$type] . ' · ' . $effect . '. This updates stock immediately.');
        } elseif ($type === 'DISPOSAL') {
            echo '<p>A second authorized officer must approve this disposal.</p>';
        }
        if ($canEdit) {
            button_action('cancel', 'Cancel draft', true);
        }
    } elseif ($doc['status'] === 'POSTED' && !$reverse && can('stock.reverse')) {
        field('reason', 'Reason for reversal');
        button_action('reverse', 'Reverse document', true, 'Reverse the stock movements on ' . $doc['document_no'] . ' and retain the original document in history.');
    }
    echo '</form>';
    document_activity('stock_documents', $id);
} elseif (isset($_GET['new']) || $editing) {
    page_link($base, 'History', 'btn btn-outline-primary stock-history-link');
    $recentReceipt = $type === 'RECEIPT' && !$editing
        ? row("SELECT d.supplier_id,l.to_warehouse_id FROM stock_documents d JOIN stock_document_lines l ON l.document_id=d.id WHERE d.document_type='RECEIPT' AND d.status='POSTED' AND d.created_by=? ORDER BY d.id DESC,l.id ASC LIMIT 1", [$actor])
        : null;
    $receivingWarehouse = $type === 'RECEIPT'
        ? ($editing ? (int)(scalar('SELECT to_warehouse_id FROM stock_document_lines WHERE document_id=? ORDER BY id LIMIT 1', [$id]) ?: setting('default_warehouse')) : (int)($recentReceipt['to_warehouse_id'] ?? setting('default_warehouse')))
        : setting('default_warehouse');
    $condition = array_combine(CONDITIONS, CONDITIONS);
    $prefill = [];
    $hasLegacyReceiptCost = false;
    if ($editing) {
        $prefill = rows("SELECT l.*,CONCAT_WS(' · ',m.material_code,m.name,NULLIF(m.specification,'')) material,
            u.code unit,f.remaining_qty,IF(l.from_warehouse_id IS NULL,'IN','OUT') direction FROM stock_document_lines l JOIN materials m ON m.id=l.material_id
            JOIN units u ON u.id=m.unit_id LEFT JOIN ($fulfillment) f ON f.requisition_item_id=l.requisition_item_id
            WHERE l.document_id=? ORDER BY l.id", [$id]);
        $serials = rows('SELECT x.document_line_id,s.serial_number FROM stock_document_line_serials x JOIN material_serials s ON s.id=x.serial_id JOIN stock_document_lines l ON l.id=x.document_line_id WHERE l.document_id=? ORDER BY x.id', [$id]);
        $assigned = [];
        foreach ($serials as $s) {
            $assigned[$s['document_line_id']][] = $s['serial_number'];
        }
        foreach ($prefill as &$line) {
            $line['serials'] = implode("\n", $assigned[$line['id']] ?? []);
            if ($type === 'RECEIPT') {
                if ($line['original_unit_cost'] !== null) {
                    unset($line['unit_cost']);
                } elseif ($line['unit_cost'] !== null) {
                    $hasLegacyReceiptCost = true;
                }
            }
        }unset($line);
    } else {
        $prefill = submitted_material_lines();
    }
    $wh = options_for('warehouses', $editing ? [...array_column($prefill, 'from_warehouse_id'), ...array_column($prefill, 'to_warehouse_id')] : []);
    $selectedWarehouse = !$editing ? id_value($_GET['warehouse_id'] ?? null, false) : null;
    ensure(!$selectedWarehouse || isset($wh[$selectedWarehouse]), 'Choose an active warehouse.');
    $requestId = !$editing && $type === 'ISSUE' ? id_value($_GET['request'] ?? null, false) : null;
    if ($requestId) {
        require_once APP_ROOT . '/includes/requisitions.php';
        $request = request_access($requestId, $actor);
        ensure(in_array($request['status'], ['APPROVED','PARTIALLY_ISSUED'], true), 'Choose an approved request.');
        $existingDraft = request_issue_draft($requestId);
        ensure(!$existingDraft, 'A draft already exists. Open the request to review it.');
        $selectedWarehouse = (int)$request['warehouse_id'];
        $doc = ['department_id'=>$request['department_id'], 'project_id'=>$request['project_id'],
            'remarks'=>$request['purpose'], 'external_reference'=>$request['request_no'],
            'recipient_employee_id'=>scalar('SELECT employee_id FROM users WHERE id=?', [$request['requested_by']])];
        if (!$prefill) {
            foreach (request_lines($requestId) as $item) {
                if (bccomp($item['remaining_qty'],'0',2) <= 0) continue;
                $qty = bccomp($item['available'],$item['remaining_qty'],2) < 0 ? $item['available'] : $item['remaining_qty'];
                $prefill[] = $item + ['from_warehouse_id'=>$selectedWarehouse,'quantity'=>bccomp($qty,'0',2) > 0 ? $qty : ''];
            }
        }
    } elseif (!$editing && !$prefill && isset($_GET['material_id']) && in_array($type,['ISSUE','RECEIPT','TRANSFER'],true)) {
        $materialId = id_value($_GET['material_id']);
        $material = row("SELECT m.id material_id,CONCAT_WS(' · ',m.material_code,m.name,NULLIF(m.specification,'')) material,
            u.code unit FROM materials m JOIN units u ON u.id=m.unit_id WHERE m.id=? AND m.is_active=1", [$materialId]);
        ensure((bool)$material, 'Choose an active material.');
        if ($type === 'ISSUE' && !$selectedWarehouse) {
            $selectedWarehouse = (int)scalar("SELECT s.warehouse_id FROM inventory_stocks s JOIN warehouses w ON w.id=s.warehouse_id
                WHERE s.material_id=? AND w.is_active=1 AND s.stock_condition='GOOD' AND s.quantity>0
                ORDER BY s.warehouse_id=? DESC,s.quantity DESC,s.warehouse_id LIMIT 1", [$materialId,setting('default_warehouse')]) ?: null;
        }
        if ($type === 'TRANSFER') {
            $destination = id_value($_GET['destination'] ?? null);
            $qty = decimal_value($_GET['quantity'] ?? null, 2, true);
            ensure($selectedWarehouse && $destination !== $selectedWarehouse && isset($wh[$destination]), 'Choose different active locations for this transfer.');
            $now = inventory_balance($materialId, $selectedWarehouse);
            ensure(bccomp($now, $qty, 2) >= 0, 'The available quantity changed. Reopen the shortage to review the latest stock.');
            $material += ['from_warehouse_id'=>$selectedWarehouse,'to_warehouse_id'=>$destination,'quantity'=>$qty];
            $doc = ['external_reference'=>string_value($_GET['reference'] ?? '', 100, false)];
        }
        $prefill[] = $material;
    }
    if ($selectedWarehouse && $type === 'RECEIPT') $receivingWarehouse = $selectedWarehouse;
    $savedHeader = $editingPosted ? $doc : [];
    $requestLinkedDraft = ($editing || $requestId) && $type === 'ISSUE' && $prefill
        && count(array_filter($prefill, static fn($line) => $line['requisition_item_id'] !== null)) === count($prefill);
    $usesSourceWarehouse = in_array($type, ['ISSUE','TRANSFER','ADJUSTMENT','DISPOSAL'], true);
    $sourceWarehouse = form_state_value('source_warehouse_id', $prefill[0]['from_warehouse_id'] ?? $selectedWarehouse ?? setting('default_warehouse'));
    $returnWizard = $type === 'RETURN' && !$editing;
    echo '<form method="post" class="panel" data-lines-prefill="' . e(json_encode($prefill)) . '"' . form_validation_data_attribute() . ' data-lines-form data-material-wizard' . ($editingPosted ? ' data-edit-posted' : '') . ($requestLinkedDraft ? ' data-request-linked' : '') . ($returnWizard ? ' data-return-wizard data-return-warehouse' : '') . ' data-transaction="' . e($type) . '" data-lookup="' . e(app_url('api/lookup.php')) . '">' . csrf_field() . ($editing ? '<input type="hidden" name="version" value="' . e($editVersion) . '">' : submission_field($type));
    if ($returnWizard) {
        // Step 0: pick the issuance — rendered before the header fields so the header can be auto-filled.
        echo '<section data-issue-select><h2>Select issuance to return from</h2>';
        echo '<label class="field"><span>Search by document number, department or employee</span>';
        echo '<input class="form-control" type="search" data-issue-search placeholder="Search issues…"></label>';
        echo '<div class="issue-select-list" data-issue-list role="list" aria-live="polite"><p class="empty-state"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Loading issuances…</p></div>';
        echo '</section>';
    }
    echo '<div class="form-grid transaction-start">';
    if ($type === 'RECEIPT') field('warehouse_id', 'Receiving warehouse', $receivingWarehouse, 'select', $wh, true);
    if ($usesSourceWarehouse) field('source_warehouse_id', 'Source warehouse', $sourceWarehouse, 'select', $wh, $type !== 'ADJUSTMENT');
    field('document_date', 'Document date', $doc['document_date'] ?? date('Y-m-d'), 'date', [], true);
    echo '</div>';
    if ($requestLinkedDraft) echo '<p class="balance-note">Linked to ' . e($doc['external_reference']) . '. A partial issue keeps the remaining quantity open.</p>';
    $selectedMaterials = array_column($prefill, 'material_id');
    echo '<section data-material-picker' . ($returnWizard ? ' hidden data-return-materials-picker' : ($editing || $prefill ? ' hidden' : '')) . '>';
    material_picker_header();
    if ($returnWizard) {
        $returnableIssueLines = rows("SELECT issued.id,issued.material_id,issued.quantity-COALESCE(returned.quantity,0) remaining_quantity,
                issue_doc.id issue_document_id,issue_doc.document_no,material.material_code,material.supply_type,CONCAT_WS(' · ',material.name,NULLIF(material.specification,'')) name,unit.code
            FROM stock_document_lines issued
            JOIN stock_documents issue_doc ON issue_doc.id=issued.document_id
            JOIN materials material ON material.id=issued.material_id
            JOIN units unit ON unit.id=material.unit_id
            LEFT JOIN (
                SELECT returned_line.return_of_line_id,SUM(returned_line.quantity) quantity
                FROM stock_document_lines returned_line
                JOIN stock_documents return_doc ON return_doc.id=returned_line.document_id
                WHERE return_doc.document_type='RETURN' AND return_doc.status='POSTED'
                  AND NOT EXISTS (SELECT 1 FROM stock_documents reversal
                                  WHERE reversal.reverses_document_id=return_doc.id AND reversal.status='POSTED')
                GROUP BY returned_line.return_of_line_id
            ) returned ON returned.return_of_line_id=issued.id
            WHERE issue_doc.document_type='ISSUE' AND issue_doc.status='POSTED'
              AND issued.quantity>COALESCE(returned.quantity,0)
              AND NOT EXISTS (SELECT 1 FROM stock_documents reversal
                              WHERE reversal.reverses_document_id=issue_doc.id AND reversal.status='POSTED')
            ORDER BY issue_doc.id DESC,issued.id");
        echo '<div class="material-choice-list" data-material-choice-list>';
        $currentIssueDocument = null;
        $selectedReturnLines = array_map('strval', array_column($prefill, 'return_of_line_id'));
        foreach ($returnableIssueLines as $issueLine) {
            if ($currentIssueDocument !== $issueLine['issue_document_id']) {
                if ($currentIssueDocument !== null) {
                    echo '</div></section>';
                }
                $currentIssueDocument = $issueLine['issue_document_id'];
                echo '<section class="return-issue-group" data-issuance-group><h3 data-issuance-number>Issuance ' . e($issueLine['document_no']) . '</h3><div class="return-issue-materials">';
            }
            $materialLabel = $issueLine['material_code'] . ' · ' . $issueLine['name'];
            $checked = in_array((string)$issueLine['id'], $selectedReturnLines, true) ? ' checked' : '';
            echo '<label class="material-choice-option" data-material-option><input type="checkbox" value="' . e($issueLine['id']) . '" data-material-choice data-supply-type="' . e($issueLine['supply_type']) . '" data-code="' . e($issueLine['material_code']) . '" data-return-line-id="' . e($issueLine['id']) . '" data-return-material-id="' . e($issueLine['material_id']) . '" data-return-quantity="' . e($issueLine['remaining_quantity']) . '" data-material-label="' . e($materialLabel) . '" data-unit="' . e($issueLine['code']) . '"' . $checked . '><span><strong>' . e($materialLabel) . '</strong><small>Available to return: ' . e($issueLine['remaining_quantity'] . ' ' . $issueLine['code']) . '</small></span></label>';
        }
        if ($currentIssueDocument !== null) {
            echo '</div></section>';
        }
        echo '</div>';
    } else {
        material_checklist($type, $selectedMaterials);
    }
    echo '<p data-material-count role="status">Select one or more materials.</p><button type="button" class="btn btn-primary" data-material-proceed>Proceed to details</button></section><section data-material-details' . ($editing || $prefill ? '' : ' hidden') . '><h2>Material details</h2><button type="button" class="btn btn-outline-primary" data-material-back' . ($requestLinkedDraft || $editingPosted ? ' hidden' : '') . '>Change selected materials</button><div data-lines><fieldset class="panel" data-line data-material-wizard-line>';
    if (!$requestLinkedDraft) echo '<button type="button" class="btn btn-outline-danger material-line-remove" data-remove-line aria-label="Remove material line" title="Remove material line">×</button>';
    echo '<legend>Material line</legend><div class="form-grid">';
    if ($editingPosted) echo '<input type="hidden" name="lines[0][id]" value="">';
    material_picker('lines[0][material_id]', $type, $editingPosted);
    field('lines[0][quantity]', 'Quantity', '', 'text', [], true);
    if ($requestLinkedDraft && !$editingPosted && count($prefill) > 1) {
        echo '<label class="defer-line"><input type="checkbox" name="lines[0][defer]" value="1" data-defer> Issue this line later</label>';
    }
    if ($type === 'RECEIPT') {
        field('lines[0][original_unit_cost]', 'Original unit cost including 12% VAT (' . $currencyLabel . ')');
        if ($hasLegacyReceiptCost) {
            field('lines[0][unit_cost]', 'Previously recorded unit cost (used when original is blank)');
        }
    } elseif (in_array($type, ['OPENING','ISSUE','RETURN','DISPOSAL'], true)) {
        field('lines[0][unit_cost]', 'Unit cost (' . $currencyLabel . ')', '', 'text', [], $type === 'DISPOSAL');
    }
    if ($type === 'ADJUSTMENT') {
        field('lines[0][direction]', 'Direction', '', 'select', ['IN' => 'Increase','OUT' => 'Decrease'], true);
    }
    if (in_array($type, ['ISSUE','TRANSFER','ADJUSTMENT','DISPOSAL'], true)) {
        echo '<input type="hidden" name="lines[0][from_warehouse_id]" value="' . e($sourceWarehouse) . '">';
        condition_button_group('lines[0][from_condition]', $type === 'DISPOSAL' ? 'DAMAGED' : 'GOOD', $type === 'ISSUE' ? ['GOOD' => 'GOOD'] : $condition);
    }
    if ($type === 'RECEIPT') {
        echo '<input type="hidden" name="lines[0][to_warehouse_id]" value="' . e($receivingWarehouse) . '">';
    } elseif ($type === 'RETURN') {
        // Destination warehouse is a single header-level field (return_warehouse_id); hidden per-line, synced by JS.
        echo '<input type="hidden" name="lines[0][to_warehouse_id]" value="">';
    } elseif (in_array($type, ['OPENING','TRANSFER','ADJUSTMENT'], true)) {
        field('lines[0][to_warehouse_id]', 'Destination warehouse', setting('default_warehouse'), 'select', $wh);
    }
    if (in_array($type, ['RETURN','RECEIPT','OPENING','TRANSFER','ADJUSTMENT'], true)) {
        condition_button_group('lines[0][to_condition]', 'GOOD', $condition, false, $type === 'RECEIPT' ? 'Condition' : 'Destination condition');
    }
    if ($type === 'RETURN') {
        echo '<div class="damaged-return-warning" data-damaged-warning hidden role="alert"><i class="bi bi-exclamation-triangle-fill" aria-hidden="true"></i> <strong>Condition note:</strong> If this material was damaged during use, change the destination condition from Good before saving.</div>';
    }
    if ($type === 'ISSUE') {
        if ($requestLinkedDraft) {
            echo '<input type="hidden" name="lines[0][requisition_item_id]" value="">';
        } else {
            $opts = array_column(rows("SELECT f.requisition_item_id,CONCAT_WS(' · ',r.request_no,m.material_code,m.name,NULLIF(m.specification,''),CONCAT(f.remaining_qty,' ',u.code),w.name) label FROM ($fulfillment) f JOIN requisitions r ON r.id=f.requisition_id JOIN warehouses w ON w.id=r.warehouse_id JOIN materials m ON m.id=f.material_id JOIN units u ON u.id=m.unit_id WHERE r.status IN ('APPROVED','PARTIALLY_ISSUED') AND f.remaining_qty>0 ORDER BY r.id DESC"), 'label', 'requisition_item_id');
            field('lines[0][requisition_item_id]', 'Approved request line (blank for direct issue)', '', 'select', $opts);
        }
    }
    if ($type === 'RETURN') {
        echo '<input type="hidden" name="lines[0][return_of_line_id]" value="">';
    }
    field('lines[0][serials]', 'Scan or enter serials, one per line', '', 'textarea');
    field('lines[0][remarks]', 'Line remarks');
    echo '</div><div data-serial-options></div><button type="button" class="btn btn-light" data-remove-line>Remove line</button></fieldset></div><button type="button" class="btn btn-outline-primary" data-add-line' . ($requestLinkedDraft ? ' hidden' : '') . '>Add another material line</button></section>';
    echo '<div data-material-save' . ($editing || $prefill ? '' : ' hidden') . '>';
    echo '<h2' . ($returnWizard ? ' data-return-header-heading hidden' : '') . '>' . e(ucfirst(strtolower($type))) . ' details</h2>';
    $detailsGridClass = $type === 'RECEIPT'
        ? ' receipt-details-grid'
        : ($type === 'ISSUE' ? ' issue-details-grid' : '');
    echo '<div class="form-grid' . $detailsGridClass . '"' . ($returnWizard ? ' data-return-header-fields hidden' : '') . '>';
    field('external_reference', $type === 'RECEIPT' ? 'Delivery or other reference' : 'Delivery, PO or work reference', $doc['external_reference'] ?? '');
    if ($type === 'RECEIPT') {
        foreach ($referenceFields as $key => $label) {
            field($key, $label, $doc[$key] ?? '');
        }
        field('supplier_id', 'Supplier', $doc['supplier_id'] ?? $recentReceipt['supplier_id'] ?? '', 'select', options_for('suppliers', [$savedHeader['supplier_id'] ?? null]));
    }
    if ($type === 'ISSUE') {
        field('department_id', 'Department', $doc['department_id'] ?? '', 'select', options_for('departments', [$savedHeader['department_id'] ?? null]), $type === 'ISSUE');
        field('project_id', 'Project / work order', $doc['project_id'] ?? '', 'select', options_for('projects', [$savedHeader['project_id'] ?? null]));
        foreach ($referenceFields as $key => $label) {
            field($key, $label, $doc[$key] ?? '');
        }
    } elseif ($type === 'RETURN') {
        field('department_id', 'Department', $doc['department_id'] ?? '', 'select', options_for('departments', [$savedHeader['department_id'] ?? null]));
        field('recipient_employee_id', 'Returning employee', $doc['recipient_employee_id'] ?? '', 'select', options_for('employees', [$savedHeader['recipient_employee_id'] ?? null]), true);
        field('project_id', 'Project / work order', $doc['project_id'] ?? '', 'select', options_for('projects', [$savedHeader['project_id'] ?? null]));
        // Single shared destination warehouse — synced into every line's hidden to_warehouse_id by JS.
        $returnWarehouse = form_state_value('return_warehouse_id', $prefill[0]['to_warehouse_id'] ?? setting('default_warehouse'));
        field('return_warehouse_id', 'Destination warehouse', $returnWarehouse, 'select', $wh, true);
    }
    field('remarks', 'Purpose / inspection remarks', $doc['remarks'] ?? '', 'textarea', [], in_array($type, ['ISSUE','RETURN','ADJUSTMENT','DISPOSAL'], true));
    echo '</div>';
    echo '<fieldset class="mt-3"><legend>Slip signatories</legend>
        <p>Choose the employees whose names will appear on the slip. Leave Issued by or Approved by blank to use the recorded posting or approval.</p><div class="form-grid">';
    if ($type === 'ISSUE') {
        field('recipient_employee_id', 'Received by', $doc['recipient_employee_id'] ?? '', 'select', options_for('employees', [$savedHeader['recipient_employee_id'] ?? null]), true);
    } elseif (in_array($type, ['RECEIPT','TRANSFER','DISPOSAL'], true)) {
        field('recipient_employee_id', match ($type) {
            'RECEIPT' => 'Received by',
            'TRANSFER' => 'Received by',
            'DISPOSAL' => 'Retrieved by',
        }, $doc['recipient_employee_id'] ?? '', 'select', options_for('employees', [$savedHeader['recipient_employee_id'] ?? null]));
    }
    $activeEmployees = options_for('employees');
    foreach (SLIP_SIGNATORY_FIELDS as $key => $label) {
        $selected = $doc[$key] ?? null;
        $options = $selected !== null && !isset($activeEmployees[$selected]) ? options_for('employees', [$selected]) : $activeEmployees;
        field($key, $label, $selected, 'select', $options, placeholder: match ($key) {
            'issued_by_employee_id' => 'Automatic · posting user',
            'approved_by_employee_id' => 'Automatic · recorded approver',
            default => 'Select…'
        });
    }
    echo '</div></fieldset>';
    if ($editingPosted) {
        button_action('edit_posted', 'Save posted changes', true, 'Update this transaction and its stock records.');
    } else {
        button_action($editing ? 'edit' : 'create', 'Save draft for review', false);
    }
    echo '</div>';
    echo '</form>';
} else {
    echo '<nav class="stock-transaction-tabs" data-filter-tabs aria-label="Stock transaction types">';
    foreach ($types as $t) {
        echo '<a class="btn ' . ($t === $type ? 'btn-primary' : 'btn-outline-primary') . '" href="' . e(app_url("modules/$module/index.php?type=$t")) . '"' . ($t === $type ? ' aria-current="page"' : '') . '>' . e($typeLabels[$t]) . '</a> ';
    }
    echo '</nav><div class="list-actions">';
    page_link($base . '&new=1', 'New ' . $typeLabels[$type], 'btn btn-primary');
    echo '</div>';
    if ($type === 'DISPOSAL') {
        echo '<h2>Materials awaiting inspection or disposal</h2>';
        table_html(['material' => 'Material','warehouse' => 'Warehouse','stock_condition' => 'Condition','quantity' => 'On hand','unit' => 'Unit'], rows("SELECT m.name material,w.name warehouse,s.stock_condition,s.quantity,u.code unit FROM inventory_stocks s JOIN materials m ON m.id=s.material_id JOIN warehouses w ON w.id=s.warehouse_id JOIN units u ON u.id=m.unit_id WHERE s.stock_condition<>'GOOD' AND s.quantity>0 ORDER BY w.name,m.name LIMIT 100"));
    }
    echo '<form class="panel" method="get" data-live-filters><input type="hidden" name="type" value="' . e($type) . '">';
    field('q', 'Find document or reference', $_GET['q'] ?? '', 'search');
    echo '<button class="btn btn-light">Search</button></form><div data-filter-results>';
    $q = '%' . string_value($_GET['q'] ?? '', $referenceFields ? 120 : 100, false) . '%';
    $searchFields = ['document_no', 'external_reference', ...array_keys($referenceFields)];
    $args = [$type, ...array_fill(0, count($searchFields), $q)];
    $where = ' WHERE document_type=? AND (' . implode(' LIKE ? OR ', $searchFields) . ' LIKE ?)';
    table_html(
        ['document_no' => 'Document','document_date' => 'Date','display_status' => 'Status','external_reference' => 'Reference']
            + ($type === 'ISSUE' ? $referenceFields : []),
        rows('SELECT id,created_by,document_type,document_date,status,' . implode(',', $searchFields) . ",
            CASE WHEN EXISTS (SELECT 1 FROM stock_documents r WHERE r.reverses_document_id=stock_documents.id AND r.status='POSTED')
                 THEN 'REVERSED' ELSE status END AS display_status FROM stock_documents $where ORDER BY id DESC" . page_limit(),$args),
        function ($r) use ($base, $actor) {
            page_link($base . '&id=' . $r['id'], 'Review');
            if (can_edit_stock_document($r, $actor)) {
                page_link($base . '&id=' . $r['id'] . '&edit=1', 'Edit');
            }
        }
    );
    pager((int)scalar("SELECT COUNT(*) FROM stock_documents $where",$args));
    echo '</div>';
}
layout_end();
