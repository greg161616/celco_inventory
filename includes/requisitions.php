<?php

declare(strict_types=1);
require_once __DIR__ . '/inventory.php';
require_once __DIR__ . '/notifications.php';
require_once __DIR__ . '/catalog.php';
function create_request(array $input, array $lines, int $actor, string $number): int
{
    return atomic(function () use ($input, $lines, $actor, $number) {
        $requester = id_value($input['requested_by'] ?? $actor, true, 'requested_by');
        ensure($requester === $actor || can('users.manage'), 'Only account administrators may enter a request on behalf of another user.', 'requested_by');
        $profile = row("SELECT r.code,e.department_id FROM users u JOIN roles r ON r.id=u.role_id LEFT JOIN employees e ON e.id=u.employee_id WHERE u.id=? AND u.is_active=1 AND EXISTS(SELECT 1 FROM role_permissions rp JOIN permissions p ON p.id=rp.permission_id WHERE rp.role_id=r.id AND p.code='requisition.create')", [$requester]);
        ensure((bool)$profile, 'Choose an active requester with permission to request materials.', 'requested_by');
        $existing = row('SELECT id,requested_by FROM requisitions WHERE request_no=? FOR UPDATE', [$number]);
        if ($existing) {
            ensure($existing['requested_by'] == $requester, 'Request number already in use.');
            return (int)$existing['id'];
        }
        ensure(count($lines) > 0 && count($lines) <= 150, 'Add between one and 150 materials.', 'lines[0][material_id]');
        $supplyType = choice($input['supply_type'] ?? null, MATERIAL_SUPPLY_TYPES, 'supply_type');
        $department = active_ref('departments', $input['department_id'] ?? null, true, null, 'department_id');
        $assigned = $profile['department_id'];
        ensure($profile['code'] !== 'REQUESTER' || $assigned, 'Assign the requester to an employee and department first.', 'requested_by');
        ensure(!$assigned || $assigned == $department, 'Choose your assigned department.', 'department_id');
        $project = active_ref('projects', $input['project_id'] ?? null, false, null, 'project_id');
        if ($project) {
            $dep = scalar('SELECT department_id FROM projects WHERE id=?', [$project]);
            ensure(!$dep || $dep == $department, 'Project belongs to a different department.', 'project_id');
        }
        $id = insert_record('requisitions', ['request_no' => $number,'requested_by' => $requester,'requested_by_name' => actor_name($requester),'department_id' => $department,'project_id' => $project,'warehouse_id' => active_ref('warehouses', $input['warehouse_id'] ?? null, true, null, 'warehouse_id'),'supply_type' => $supplyType,'purpose' => string_value($input['purpose'] ?? '', 6000, true, 'purpose')]);
        foreach ($lines as $index => $line) {
            $prefix = 'lines[' . $index . ']';
            $m = active_ref('materials', $line['material_id'] ?? null, true, null, $prefix . '[material_id]');
            $q = decimal_value($line['quantity'] ?? null, 2, true, $prefix . '[quantity]');
            $material = row('SELECT m.supply_type,u.code unit FROM materials m JOIN units u ON u.id=m.unit_id WHERE m.id=?', [$m]);
            ensure($material['supply_type'] === $supplyType, 'Every material must match the selected supply type.', $prefix . '[material_id]');
            $unitCode = $material['unit'];
            $installationName = '';
            if (strcasecmp((string)$unitCode, 'M') === 0) {
                $installationName = string_value($line['installation_name'] ?? '', 255, false, $prefix . '[installation_name]');
                ensure($installationName !== null && $installationName !== '', 'Enter the installee or installation name for the material measured in meters.', $prefix . '[installation_name]');
            }
            if (scalar('SELECT is_serialized FROM materials WHERE id=? FOR UPDATE', [$m])) {
                ensure(bcmod($q, '1', 2) === '0.00', 'Serialized material requires a whole quantity.', $prefix . '[quantity]');
            }
            insert_record('requisition_items', ['requisition_id' => $id,'material_id' => $m,'requested_qty' => $q,'remarks' => string_value($line['remarks'] ?? '', 255, false, $prefix . '[remarks]'),'installation_name' => $installationName]);
        }
        audit('REQUEST_CREATE', 'requisitions', $id, ['requester' => $requester], $actor);
        return $id;
    });
}
function create_approved_request_issue_draft(array $request, int $actor, array $input): array
{
    $employee = scalar('SELECT e.id FROM users u JOIN employees e ON e.id=u.employee_id WHERE u.id=? AND e.is_active=1 AND e.department_id=?', [$request['requested_by'],$request['department_id']]);
    if (!$employee) {
        $employee = active_ref('employees', $input['recipient_employee_id'] ?? null, true, null, 'recipient_employee_id');
    }
    ensure((int)scalar('SELECT department_id FROM employees WHERE id=?', [$employee]) === (int)$request['department_id'], 'Choose a receiving employee in the request department.', 'recipient_employee_id');

    $lines = rows('SELECT i.id requisition_item_id,i.material_id,i.approved_qty FROM requisition_items i WHERE i.requisition_id=? AND i.approved_qty>0 ORDER BY i.id', [$request['id']]);
    ensure($lines !== [], 'Approve at least one material before generating an issuance.');
    $issueLines = [];
    foreach ($lines as $line) {
        $issueLines[] = [
            'material_id' => $line['material_id'],
            'quantity' => $line['approved_qty'],
            'from_warehouse_id' => $request['warehouse_id'],
            'from_condition' => 'GOOD',
            'requisition_item_id' => $line['requisition_item_id'],
            'serials' => ''
        ];
    }
    $header = [
        'document_date' => date('Y-m-d'),
        'recipient_employee_id' => $employee,
        'department_id' => $request['department_id'],
        'project_id' => $request['project_id'],
        'external_reference' => $request['request_no'],
        'remarks' => $request['purpose']
    ];
    try {
        $id = save_document('ISSUE', $header, $issueLines, $actor, doc_number('ISSUE'), false, null, true);
    } catch (InputError $error) {
        if (preg_match('/^lines\[(\d+)\]/', $error->field ?? '', $match) && isset($issueLines[(int)$match[1]]['requisition_item_id'])) {
            $field = 'approved[' . $issueLines[(int)$match[1]]['requisition_item_id'] . ']';
            throw new InputError($error->getMessage(), $error->getCode(), $error, $field);
        }
        throw $error;
    }
    $document = row('SELECT id,document_no FROM stock_documents WHERE id=?', [$id]);
    ensure((bool)$document, 'Generated issuance draft could not be loaded.');
    return $document;
}
function request_transition(int $id, string $action, int $actor, array $input): void
{
    atomic(function () use ($id, $action, $actor, $input) {
        $r = row('SELECT * FROM requisitions WHERE id=? FOR UPDATE', [$id]);
        ensure((bool)$r, 'Request not found.');
        $remarks = string_value($input['remarks'] ?? '', 4000, $action === 'reject', 'remarks');
        $entryUser = scalar("SELECT user_id FROM audit_logs WHERE entity_type='requisitions' AND entity_id=? AND action='REQUEST_CREATE' ORDER BY id LIMIT 1", [$id]);
        $owner = $actor == $r['requested_by'] || ($entryUser == $actor && can('users.manage'));
        if ($action === 'submit') {
            ensure(can('requisition.create') && $owner && $r['status'] === 'DRAFT', 'Only the requester can submit a draft.');
            $unavailable = scalar("SELECT m.name FROM requisition_items i JOIN materials m ON m.id=i.material_id
                JOIN warehouses w ON w.id=?
                LEFT JOIN inventory_stocks s ON s.material_id=i.material_id AND s.warehouse_id=w.id AND s.stock_condition='GOOD'
                WHERE i.requisition_id=? AND (m.is_active=0 OR w.is_active=0 OR COALESCE(s.quantity,0)<=0)
                ORDER BY i.id LIMIT 1", [$r['warehouse_id'], $id]);
            if ($unavailable !== false) {
                throw new InputError($unavailable . ' is unavailable at the selected warehouse.');
            }
            run_sql("UPDATE requisitions SET status='SUBMITTED',submitted_at=NOW() WHERE id=?", [$id]);
            notify_users(recipients('requisition.approve'), 'NEW_REQUEST', $r['request_no'] . ' awaits review.', null, $id);
        } else {
            $issueDraft = null;
            if ($action === 'cancel') {
                ensure(can('requisition.create') && $owner && in_array($r['status'], ['DRAFT','SUBMITTED'], true), 'Only the requester can cancel an eligible request.');
                $status = 'CANCELLED';
            } else {
                ensure(can('requisition.approve') && $actor != $r['requested_by'] && $r['status'] === 'SUBMITTED', 'A different authorized approver must review a submitted request.');
                $status = choice($action, ['approve','reject']) === 'approve' ? 'APPROVED' : 'REJECTED';
                if ($status === 'APPROVED') {
                    $some = false;
                    $firstApprovalField = null;
                    foreach (rows('SELECT i.id,i.requested_qty,m.is_serialized FROM requisition_items i JOIN materials m ON m.id=i.material_id WHERE i.requisition_id=? FOR UPDATE', [$id]) as $i) {
                        $field = 'approved[' . $i['id'] . ']';
                        $firstApprovalField ??= $field;
                        $q = decimal_value($input['approved'][$i['id']] ?? null, 2, false, $field);
                        ensure(bccomp($q, $i['requested_qty'], 2) <= 0, 'Approval exceeds the requested quantity.', $field);
                        ensure(!$i['is_serialized'] || bcmod($q, '1', 2) === '0.00', 'Serialized approval must be a whole quantity.', $field);
                        $some = $some || bccomp($q, '0', 2) > 0;
                        run_sql('UPDATE requisition_items SET approved_qty=? WHERE id=?', [$q,$i['id']]);
                    }ensure($some, 'Approve at least one material or reject the request.', $firstApprovalField);
                    $issueDraft = create_approved_request_issue_draft($r, $actor, $input);
                }
            }
            run_sql('UPDATE requisitions SET status=? WHERE id=?', [$status,$id]);
            insert_record('requisition_approvals', ['requisition_id' => $id,'decided_by' => $actor,'decided_by_name' => actor_name($actor),'decision' => $status,'remarks' => $remarks]);
            notify_users([(int)$r['requested_by']], $status, $r['request_no'] . ' · ' . strtolower($status), null, $id);
            if ($status === 'APPROVED') {
                notify_users(recipients('stock.issue'), 'AWAITING_ISSUE', $r['request_no'] . ' · issuance draft ' . $issueDraft['document_no'] . ' is ready for warehouse review.', null, $id);
            }
        }
        audit('REQUEST_' . strtoupper($action), 'requisitions', $id, ['remarks' => $remarks]);
    });
}
function request_access(int $id, int $actor): array
{
    $r = row('SELECT r.*,' . user_name_sql('u', 'r.requested_by_name') . ' requester,w.name warehouse,d.name department,p.name project FROM requisitions r JOIN users u ON u.id=r.requested_by JOIN warehouses w ON w.id=r.warehouse_id JOIN departments d ON d.id=r.department_id LEFT JOIN projects p ON p.id=r.project_id WHERE r.id=?',[$id]);
    if (!$r || ($r['requested_by'] != $actor && !can('stock.issue') && !can('requisition.approve'))) {
        deny();
    }return $r;
}
function request_lines(int $id): array
{
    $fulfillment = requisition_fulfillment_sql();
    return rows("SELECT f.*,m.material_code,CASE WHEN u.code='M' THEN i.installation_name ELSE '' END installation_name,CONCAT_WS(' · ',m.material_code,m.name,NULLIF(m.specification,'')) material,u.code unit,COALESCE(s.quantity,0) available FROM ($fulfillment) f JOIN requisitions r ON r.id=f.requisition_id JOIN requisition_items i ON i.id=f.requisition_item_id JOIN materials m ON m.id=f.material_id JOIN units u ON u.id=m.unit_id LEFT JOIN inventory_stocks s ON s.material_id=m.id AND s.stock_condition='GOOD' AND s.warehouse_id=r.warehouse_id WHERE r.id=? ORDER BY f.requisition_item_id",[$id]);
}
