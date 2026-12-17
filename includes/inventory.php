<?php

declare(strict_types=1);
require_once __DIR__ . '/inventory_queries.php';

const CONDITIONS = ['GOOD','DAMAGED','DEFECTIVE','SCRAP'];
const STOCK_REFERENCE_FIELDS = [
    'RECEIPT' => ['po_number' => 'PO number', 'sales_invoice_number' => 'Sales invoice number'],
    'ISSUE' => ['issuance_number' => 'Issuance number', 'entity_number' => 'Entity number'],
];
const ISSUE_SIGNATORY_FIELDS = [
    'issued_by_employee_id' => 'Issued by',
    'approved_by_employee_id' => 'Approved by',
    'checked_by_employee_id' => 'Checked by (office slip)',
];
const SLIP_SIGNATORY_FIELDS = ISSUE_SIGNATORY_FIELDS;
const DOCUMENT_PERMISSIONS = ['OPENING' => 'stock.adjust','RECEIPT' => 'stock.receive','ISSUE' => 'stock.issue','RETURN' => 'stock.return','TRANSFER' => 'stock.transfer','ADJUSTMENT' => 'stock.adjust','DISPOSAL' => 'stock.dispose','REVERSAL' => 'stock.reverse'];
function submission_field(string $kind): string
{
    $number = doc_number($kind);
    return '<input type="hidden" name="number" value="' . e($number) . '"><input type="hidden" name="signature" value="' . hash_hmac('sha256', $kind . '|' . $number, csrf_token()) . '">';
}
function submitted_number(string $kind, array $input): string
{
    $number = string_value($input['number'] ?? '', 50);
    ensure(hash_equals(hash_hmac('sha256', $kind . '|' . $number, csrf_token()), (string)($input['signature'] ?? '')), 'This draft form expired. Reload the form.');
    return $number;
}
function serial_names(mixed $value, ?string $field = null): array
{
    $items = is_array($value) ? $value : preg_split('/[\r\n,]+/', (string)$value);
    $names = [];
    foreach ($items as $item) {
        $name = string_value($item, 100, false, $field);
        if ($name !== null) {
            $names[] = $name;
        }
    }
    ensure(count($names) === count(array_unique(array_map('mb_strtolower', $names))), 'A serial number appears twice.', $field);
    return $names;
}
function vat_exclusive_unit_cost(string $gross): string
{
    $net = bcdiv(bcmul($gross, '100', 8), '112', 6);
    return bcadd(bcadd($net, '0.005', 6), '0', 2);
}
function weighted_average_cost(string $lastMonthCost, string $currentMonthCost, string $lastMonthQuantity, string $currentMonthQuantity): string
{
    foreach ([$lastMonthCost,$currentMonthCost,$lastMonthQuantity,$currentMonthQuantity] as $value) {
        ensure(is_numeric($value), 'Invalid monthly inventory amount or quantity.');
    }
    $totalCost = bcadd($lastMonthCost, $currentMonthCost, 8);
    $totalQuantity = bcadd($lastMonthQuantity, $currentMonthQuantity, 8);
    ensure(bccomp($totalQuantity, '0', 8) > 0, 'Total monthly quantity must be greater than zero.');
    $average = bcdiv($totalCost, $totalQuantity, 8);
    return bcadd(bcadd($average, '0.005', 8), '0', 2);
}
function document_line(string $type, array $line, array $previous = [], string $fieldPrefix = 'lines[0]', ?string $sourceWarehouseField = null): array
{
    $material = active_ref('materials', $line['material_id'] ?? null, true, $previous['material_id'] ?? null, $fieldPrefix . '[material_id]');
    $qty = decimal_value($line['quantity'] ?? null, 2, true, $fieldPrefix . '[quantity]');
    $from = in_array($type, ['ISSUE','TRANSFER','DISPOSAL'], true) || ($type === 'ADJUSTMENT' && ($line['direction'] ?? '') === 'OUT');
    $to = in_array($type, ['OPENING','RECEIPT','RETURN','TRANSFER'], true) || ($type === 'ADJUSTMENT' && ($line['direction'] ?? '') === 'IN');
    ensure($from || $to, 'Choose an adjustment direction.', $fieldPrefix . '[direction]');
    $srcField = $sourceWarehouseField ?? $fieldPrefix . '[from_warehouse_id]';
    $src = $from ? active_ref('warehouses', $line['from_warehouse_id'] ?? null, true, $previous['from_warehouse_id'] ?? null, $srcField) : null;
    $dst = $to ? active_ref('warehouses', $line['to_warehouse_id'] ?? null, true, $previous['to_warehouse_id'] ?? null, $fieldPrefix . '[to_warehouse_id]') : null;
    $sc = $from ? choice($line['from_condition'] ?? 'GOOD', CONDITIONS, $fieldPrefix . '[from_condition]') : null;
    $dc = $to ? choice($line['to_condition'] ?? 'GOOD', CONDITIONS, $fieldPrefix . '[to_condition]') : null;
    ensure($type !== 'ISSUE' || $sc === 'GOOD', 'Only good stock can be issued.', $fieldPrefix . '[from_condition]');
    ensure($type !== 'DISPOSAL' || $sc !== 'GOOD', 'Inspect and reclassify good stock before disposal.', $fieldPrefix . '[from_condition]');
    ensure(!$src || !$dst || $src !== $dst || $sc !== $dc, 'Choose different stock locations or conditions.', $fieldPrefix . '[to_condition]');
    $cost = ($line['unit_cost'] ?? '') !== '' ? decimal_value($line['unit_cost'], 2, false, $fieldPrefix . '[unit_cost]') : null;
    $request = $type === 'ISSUE' ? id_value($line['requisition_item_id'] ?? null, false, $fieldPrefix . '[requisition_item_id]') : null;
    $original = $type === 'RETURN' ? id_value($line['return_of_line_id'] ?? null, true, $fieldPrefix . '[material_id]') : null;
    return ['material_id' => $material,'quantity' => $qty,'unit_cost' => $cost,'from_warehouse_id' => $src,'from_condition' => $sc,'to_warehouse_id' => $dst,'to_condition' => $dc,'requisition_item_id' => $request,'return_of_line_id' => $original,'remarks' => string_value($line['remarks'] ?? null, 255, false, $fieldPrefix . '[remarks]')];
}
function insert_record(string $table, array $data): int
{
    run_sql("INSERT INTO $table (" . implode(',', array_keys($data)) . ') VALUES (' . implode(',', array_fill(0, count($data), '?')) . ')', array_values($data));
    return inserted_id();
}
function stock_document_snapshot(int $id): array
{
    $header = row('SELECT * FROM stock_documents WHERE id=?', [$id]);
    $lines = rows('SELECT * FROM stock_document_lines WHERE document_id=? ORDER BY id', [$id]);
    $serials = rows('SELECT x.document_line_id,x.serial_id FROM stock_document_line_serials x JOIN stock_document_lines l ON l.id=x.document_line_id WHERE l.document_id=? ORDER BY x.id', [$id]);
    return [$header,$lines,$serials];
}
function draft_version(int $id): string
{
    return hash('sha256', serialize(stock_document_snapshot($id)));
}
function can_edit_stock_document(array $document, int $actor): bool
{
    if ($document['status'] === 'POSTED') {
        $type = $document['document_type'];
        return $type !== 'REVERSAL' && can(DOCUMENT_PERMISSIONS[$type])
            && ($type !== 'DISPOSAL' || $document['created_by'] != $actor)
            && (isset($document['display_status']) ? $document['display_status'] === 'POSTED'
                : !scalar("SELECT id FROM stock_documents WHERE reverses_document_id=? AND status='POSTED'", [$document['id']]));
    }
    if ($document['status'] !== 'DRAFT') return false;
    if ((int)$document['created_by'] === $actor) {
        return true;
    }
    if ($document['document_type'] !== 'ISSUE' || !can('stock.issue')) {
        return false;
    }
    $lineCount = (int)scalar('SELECT COUNT(*) FROM stock_document_lines WHERE document_id=?', [$document['id']]);
    $unlinkedCount = (int)scalar('SELECT COUNT(*) FROM stock_document_lines WHERE document_id=? AND requisition_item_id IS NULL', [$document['id']]);
    return $lineCount > 0 && $unlinkedCount === 0;
}
function request_issue_draft(int $request, ?int $exclude = null): ?array
{
    return row("SELECT d.id,d.document_no FROM stock_documents d
        JOIN stock_document_lines l ON l.document_id=d.id JOIN requisition_items i ON i.id=l.requisition_item_id
        WHERE i.requisition_id=? AND d.document_type='ISSUE' AND d.status='DRAFT' AND d.id<>?
        ORDER BY d.id DESC LIMIT 1", [$request, $exclude ?? 0]);
}

function save_document(string $type, array $header, array $lines, int $actor, string $number, bool $countAdjustment = false, ?int $editId = null, bool $allowIncompleteIssueSerials = false, bool $editPosted = false): int
{
    ensure(isset(DOCUMENT_PERMISSIONS[$type]) && $type !== 'REVERSAL', 'Invalid transaction type.');
    return atomic(function () use ($type, $header, $lines, $actor, $number, $countAdjustment, $editId, $allowIncompleteIssueSerials, $editPosted) {
        ensure(!$editPosted || $editId !== null, 'Select a posted transaction to edit.');
        $requiredRequestItems = [];
        $before = null;
        if ($existing = row('SELECT id,created_by,document_type,status FROM stock_documents WHERE document_no=? FOR UPDATE', [$number])) {
            if (!$editId) {
                ensure($existing['created_by'] == $actor && $existing['document_type'] === $type, 'Document number already used.');
                return (int)$existing['id'];
            }
            ensure($existing['id'] == $editId && $existing['document_type'] === $type && $existing['status'] === ($editPosted ? 'POSTED' : 'DRAFT') && can_edit_stock_document($existing, $actor), 'This transaction cannot be edited.');
            $before = stock_document_snapshot($editId);
            ensure(hash_equals(hash('sha256', serialize($before)), (string)($header['version'] ?? '')), 'This transaction changed. Reload before editing.');
            if ($type === 'ISSUE') {
                $allowIncompleteIssueSerials = $allowIncompleteIssueSerials || (int)scalar('SELECT COUNT(*) FROM stock_document_lines WHERE document_id=? AND requisition_item_id IS NOT NULL', [$editId]) > 0;
                $requestItems = array_column(rows('SELECT requisition_item_id FROM stock_document_lines WHERE document_id=? ORDER BY id', [$editId]), 'requisition_item_id');
                if ($requestItems && !in_array(null, $requestItems, true)) {
                    $requiredRequestItems = array_map('strval', $requestItems);
                }
            }
        }
        ensure(!$editId || is_array($before), 'Transaction not found.');
        ensure(count($lines) > 0 && (count($lines) <= 150 || ($countAdjustment && $type === 'ADJUSTMENT') || ($editPosted && count($lines) <= count($before[1]))), 'Add between one and 150 material lines.', 'lines[0][material_id]');
        $deferredItems = [];
        if ($type === 'ISSUE' && !$editPosted) {
            foreach ($lines as $key => $input) {
                if (empty($input['defer'])) continue;
                $itemId = id_value($input['requisition_item_id'] ?? null);
                ensure(!$editId || in_array((string)$itemId, $requiredRequestItems, true), 'Only linked request lines can be deferred.');
                $deferredItems[] = (string)$itemId;
                unset($lines[$key]);
            }
            ensure($lines !== [], 'Keep at least one material on this issue. The other lines can be issued later.');
        }
        $original = $editPosted ? $before[0] : [];
        $header += $original;
        $employee = active_ref('employees', $header['recipient_employee_id'] ?? null, in_array($type, ['ISSUE','RETURN'], true), $original['recipient_employee_id'] ?? null, 'recipient_employee_id');
        $department = active_ref('departments', $header['department_id'] ?? null, $type === 'ISSUE', $original['department_id'] ?? null, 'department_id');
        $project = active_ref('projects', $header['project_id'] ?? null, false, $original['project_id'] ?? null, 'project_id');
        if ($employee && $department && (!$editPosted || $employee != $original['recipient_employee_id'] || $department != $original['department_id'])) {
            ensure(scalar('SELECT department_id FROM employees WHERE id=?', [$employee]) == $department, 'Employee belongs to another department.', 'recipient_employee_id');
        }
        if ($project && $department && (!$editPosted || $project != $original['project_id'] || $department != $original['department_id'])) {
            $dep = scalar('SELECT department_id FROM projects WHERE id=?', [$project]);
            ensure(!$dep || $dep == $department, 'Project belongs to another department.', 'project_id');
        }
        $data = ['document_no' => string_value($number, 50),'document_type' => $type,'document_date' => date_value($header['document_date'] ?? '', 'document_date'),'created_by' => $actor,'supplier_id' => active_ref('suppliers', $header['supplier_id'] ?? null, false, $original['supplier_id'] ?? null, 'supplier_id'),'recipient_employee_id' => $employee,'department_id' => $department,'project_id' => $project,'external_reference' => string_value($header['external_reference'] ?? '', 100, false, 'external_reference'),'remarks' => string_value($header['remarks'] ?? '', 6000, in_array($type, ['RETURN','DISPOSAL','ISSUE','ADJUSTMENT'], true), 'remarks')];
        foreach (array_keys(STOCK_REFERENCE_FIELDS[$type] ?? []) as $field) {
            if (array_key_exists($field, $header)) {
                $data[$field] = string_value($header[$field], 120, false, $field);
            }
        }
        foreach (array_keys(SLIP_SIGNATORY_FIELDS) as $field) {
            if (array_key_exists($field, $header)) {
                $data[$field] = active_ref('employees', $header[$field], false, $before[0][$field] ?? null, $field);
            }
        }
        $oldLines = $editPosted ? array_column($before[1], null, 'id') : [];
        $prepared = [];
        foreach ($lines as $key => $input) {
            $lineId = $editPosted ? id_value($input['id'] ?? null, false, 'lines[' . $key . '][id]') : null;
            $prior = $oldLines[$lineId] ?? [];
            ensure($lineId === null || $prior, 'A submitted line belongs to another transaction.', 'lines[' . $key . '][material_id]');
            if ($prior && !array_key_exists('unit_cost', $input) && !array_key_exists('original_unit_cost', $input)) {
                $lines[$key]['unit_cost'] = $input['unit_cost'] = $prior['unit_cost'];
                $lines[$key]['original_unit_cost'] = $prior['original_unit_cost'];
            }
            $sourceWarehouseField = array_key_exists('source_warehouse_id', $header) ? 'source_warehouse_id' : null;
            if ($sourceWarehouseField !== null) {
                $input['from_warehouse_id'] = $header[$sourceWarehouseField];
            }
            $prepared[$key] = document_line($type, $input, $prior, 'lines[' . $key . ']', $sourceWarehouseField);
        }
        if ($editPosted) {
            require_once __DIR__ . '/posted_edits.php';
            $allLines = [...$before[1], ...array_values($prepared)];
            lock_rows('warehouses', [...array_column($allLines, 'from_warehouse_id'), ...array_column($allLines, 'to_warehouse_id')]);
            lock_rows('materials', array_column($allLines, 'material_id'));
            unset($data['created_by']);
        }
        if ($editId) {
            ensure(isset($existing['id']), 'Draft not found.');
            $id = $editId;
            run_sql('UPDATE stock_documents SET ' . implode('=?,', array_keys($data)) . '=? WHERE id=?', [...array_values($data),$id]);
            run_sql('DELETE x FROM stock_document_line_serials x JOIN stock_document_lines l ON l.id=x.document_line_id WHERE l.document_id=?', [$id]);
            if (!$editPosted) run_sql('DELETE FROM stock_document_lines WHERE document_id=?', [$id]);
        } else {
            $data['created_by_name'] = actor_name($actor);
            $id = insert_record('stock_documents', $data);
        }
        $used = [];
        $requestId = null;
        $submittedRequestItems = [];
        foreach ($lines as $key => $input) {
            $line = $prepared[$key];
            if ($type === 'RECEIPT') {
                // Older create forms submitted a gross unit_cost. Older edit forms submitted the saved net cost.
                $gross = $input['original_unit_cost'] ?? ($editId ? null : $line['unit_cost']);
                $line['original_unit_cost'] = null;
                if ($gross !== null && $gross !== '') {
                    $line['original_unit_cost'] = decimal_value($gross, 2, false, 'lines[' . $key . '][original_unit_cost]');
                    $line['unit_cost'] = vat_exclusive_unit_cost($line['original_unit_cost']);
                }
            }
            if ($requiredRequestItems) {
                ensure($line['requisition_item_id'] && in_array((string)$line['requisition_item_id'], $requiredRequestItems, true), 'Keep every approved request line linked to its issuance.', 'lines[' . $key . '][requisition_item_id]');
            }
            if ($line['requisition_item_id']) {
                $submittedRequestItems[] = (string)$line['requisition_item_id'];
                $req = scalar('SELECT requisition_id FROM requisition_items WHERE id=?', [$line['requisition_item_id']]);
                ensure($req && (!$requestId || $req == $requestId), 'Choose items on the same requisition.', 'lines[' . $key . '][requisition_item_id]');
                $requestId = $req;
            }
            $lid = $editPosted ? id_value($input['id'] ?? null, false, 'lines[' . $key . '][id]') : null;
            if ($lid !== null) {
                ensure(isset($oldLines[$lid]), 'A submitted line has changed or belongs to another transaction.', 'lines[' . $key . '][material_id]');
                unset($oldLines[$lid]);
                run_sql('UPDATE stock_document_lines SET ' . implode('=?,',array_keys($line)) . '=? WHERE document_id=? AND id=?', [...array_values($line), $id, $lid]);
            } else {
                $lid = insert_record('stock_document_lines', ['document_id' => $id] + $line);
            }
            $serialized = scalar('SELECT is_serialized FROM materials WHERE id=? FOR UPDATE', [$line['material_id']]);
            $names = serial_names($input['serials'] ?? '', 'lines[' . $key . '][serials]');
            $serialsMatch = $serialized
                ? (!$editPosted && $type === 'ISSUE' && $allowIncompleteIssueSerials) || bccomp($line['quantity'], (string)count($names), 2) === 0
                : !$names;
            ensure($serialsMatch, 'Serial count must match the whole-number quantity for tracked material.', 'lines[' . $key . '][serials]');
            foreach ($names as $name) {
                $sid = scalar('SELECT id FROM material_serials WHERE material_id=? AND serial_number=?', [$line['material_id'],$name]);
                if (!$sid && !$line['from_warehouse_id'] && $type !== 'RETURN') {
                    $sid = insert_record('material_serials', ['material_id' => $line['material_id'],'serial_number' => $name]);
                }
                ensure((bool)$sid && !isset($used[$sid]), 'Invalid or repeated serial number on this document.', 'lines[' . $key . '][serials]');
                $used[$sid] = true;
                insert_record('stock_document_line_serials', ['document_line_id' => $lid,'serial_id' => $sid]);
            }
        }
        if ($requiredRequestItems) {
            $accounted = [...$submittedRequestItems, ...$deferredItems];
            sort($accounted);
            sort($requiredRequestItems);
            ensure($accounted === $requiredRequestItems, 'Keep every approved request line linked or explicitly defer it.', 'lines[0][requisition_item_id]');
        }
        if ($requestId) {
            if (!$editId && !$allowIncompleteIssueSerials) {
                lock_rows('requisitions', [$requestId]);
                ensure(!request_issue_draft((int)$requestId, $id), 'A draft already exists for this request. Open the existing draft from My work.');
            }
            ensure(count($submittedRequestItems) === count($lines), 'Use separate documents for direct and requisition issues.', 'lines[0][requisition_item_id]');
        }
        if ($editPosted) {
            finish_posted_edit($id, $actor, $before, $oldLines);
        } else {
            audit(($editId ? 'EDIT_' : 'DRAFT_') . $type, 'stock_documents', $id);
        }
        return $id;
    });
}
function stock_snapshot(int $stockId): array
{
    $reconciliation = stock_reconciliation_sql();
    return row("SELECT recorded_qty,ledger_qty,variance FROM ($reconciliation) s WHERE stock_id=?", [$stockId]) ?? [];
}
function inventory_balance(int $material, int $warehouse, string $condition = 'GOOD'): string
{
    return (string)(scalar('SELECT quantity FROM inventory_stocks WHERE material_id=? AND warehouse_id=? AND stock_condition=?', [$material,$warehouse,$condition]) ?: '0.00');
}
function stock_locations(array $lines): array
{
    $locations = [];
    foreach ($lines as $line) {
        foreach (['from','to'] as $side) {
            if ($w = $line[$side . '_warehouse_id']) {
                $key = stock_key($line, $side);
                $locations[$key] = [$line['material_id'],$w,$line[$side . '_condition']];
            }
        }
    }
    ksort($locations, SORT_STRING);
    return $locations;
}
function stock_key(array $line, string $side): string
{
    return sprintf('%020d:%020d:%s', $line['material_id'], $line[$side . '_warehouse_id'], $line[$side . '_condition']);
}
function lock_stocks(array $lines): array
{
    $ids = [];
    foreach (stock_locations($lines) as $key => $tuple) {
        run_sql('INSERT INTO inventory_stocks(material_id,warehouse_id,stock_condition) VALUES(?,?,?) ON DUPLICATE KEY UPDATE id=id', $tuple);
        $id = (int)scalar('SELECT id FROM inventory_stocks WHERE material_id=? AND warehouse_id=? AND stock_condition=? FOR UPDATE', $tuple);
        ensure(bccomp(stock_snapshot($id)['variance'], '0', 2) === 0, 'Stock and ledger differ. Reconcile before posting.');
        $ids[$key] = $id;
    }return $ids;
}
function move_stock(int $line, int $stock, string $direction, string $qty, string $field = 'lines[0][quantity]'): void
{
    $delta = $direction === 'OUT' ? '-' . $qty : $qty;
    $balance = (string)scalar('SELECT quantity FROM inventory_stocks WHERE id=? FOR UPDATE', [$stock]);
    $after = bcadd($balance, $delta, 2);
    ensure(bccomp($after, '0', 2) >= 0, 'Insufficient stock in the selected warehouse and condition.', $field);
    run_sql('UPDATE inventory_stocks SET quantity=? WHERE id=?', [$after,$stock]);
    insert_record('stock_movements', ['document_line_id' => $line,'stock_id' => $stock,'direction' => $direction,'quantity_delta' => $delta,'balance_after' => $after]);
}
function serial_state(array $line, string $side, string $outside): array
{
    return $line[$side . '_warehouse_id'] ? ['IN_STOCK',$line[$side . '_warehouse_id'],$line[$side . '_condition']] : [$outside,null,null];
}
function serial_transition(array $line, string $type, ?string $originalType): array
{
    $before = match ($type) {
        'RETURN' => 'ISSUED','REVERSAL' => ($originalType === 'ISSUE' ? 'ISSUED' : 'DISPOSED'),default => 'PENDING'
    };
    $after = match ($type) {
        'ISSUE' => 'ISSUED','REVERSAL' => ($originalType === 'RETURN' ? 'ISSUED' : 'PENDING'),default => 'DISPOSED'
    };
    return [serial_state($line, 'from', $before), serial_state($line, 'to', $after)];
}
function move_serials(array $line, string $type, ?string $originalType = null, string $fieldPrefix = 'lines[0]'): void
{
    $serials = rows('SELECT s.id,s.state,s.warehouse_id,s.stock_condition,s.material_id FROM stock_document_line_serials x JOIN material_serials s ON s.id=x.serial_id WHERE x.document_line_id=? ORDER BY s.id FOR UPDATE', [$line['id']]);
    $tracked = scalar('SELECT is_serialized FROM materials WHERE id=?', [$line['material_id']]);
    ensure($tracked ? bccomp((string)count($serials), $line['quantity'], 2) === 0 : !$serials, 'Quantity and serial assignments differ.', $fieldPrefix . '[serials]');
    [[$expect,$warehouse,$condition],[$state,$destination,$newCondition]] = serial_transition($line, $type, $originalType);
    foreach ($serials as $s) {
        ensure($s['material_id'] == $line['material_id'] && $s['state'] === $expect && $s['warehouse_id'] == $warehouse && $s['stock_condition'] === $condition, 'Serial number is unavailable at the expected location.', $fieldPrefix . '[serials]');
        if ($type === 'RETURN') {
            ensure((bool)scalar('SELECT id FROM stock_document_line_serials WHERE document_line_id=? AND serial_id=?', [$line['return_of_line_id'],$s['id']]), 'Serial was not on the original issue.', $fieldPrefix . '[serials]');
            $latest = scalar("SELECT l.id FROM stock_document_line_serials x JOIN stock_document_lines l ON l.id=x.document_line_id JOIN stock_documents d ON d.id=l.document_id LEFT JOIN stock_documents r ON r.reverses_document_id=d.id AND r.status='POSTED' WHERE x.serial_id=? AND d.status='POSTED' AND d.document_type<>'REVERSAL' AND r.id IS NULL ORDER BY (SELECT MAX(COALESCE(v.posting_order,v.id)) FROM stock_movements v WHERE v.document_line_id=l.id) DESC, l.id DESC LIMIT 1", [$s['id']]);
            ensure($latest == $line['return_of_line_id'], 'Serial has a later issue.', $fieldPrefix . '[serials]');
        }
        run_sql('UPDATE material_serials SET state=?,warehouse_id=?,stock_condition=? WHERE id=?', [$state,$destination,$newCondition,$s['id']]);
    }
}
function validate_original_issue(array $line, array $doc, string $fieldPrefix = 'lines[0]'): void
{
    $source = row("SELECT l.material_id,l.quantity,d.id,d.document_type,d.status,d.recipient_employee_id FROM stock_document_lines l JOIN stock_documents d ON d.id=l.document_id WHERE l.id=? FOR UPDATE", [$line['return_of_line_id']]);
    ensure($source && $source['document_type'] === 'ISSUE' && $source['status'] === 'POSTED' && $source['material_id'] == $line['material_id'], 'Choose a posted issue line for this material.', $fieldPrefix . '[material_id]');
    ensure(!scalar("SELECT id FROM stock_documents WHERE reverses_document_id=? AND status='POSTED'", [$source['id']]), 'The original issue has been reversed.', $fieldPrefix . '[material_id]');
    if (($doc['status'] ?? '') === 'POSTED') {
        $positions = row('SELECT MIN(CASE WHEN document_line_id=? THEN COALESCE(posting_order,id) END) AS issuance,
            MIN(CASE WHEN document_line_id=? THEN COALESCE(posting_order,id) END) AS returned
            FROM stock_movements WHERE document_line_id IN (?,?)',
            [$line['return_of_line_id'],$line['id'],$line['return_of_line_id'],$line['id']]);
        ensure($positions['issuance'] !== null && $positions['returned'] !== null && $positions['issuance'] < $positions['returned'],
            'Choose an issue that was posted before this return.', $fieldPrefix . '[material_id]');
    }
    $returned = scalar("SELECT COALESCE(SUM(l.quantity),0) FROM stock_document_lines l JOIN stock_documents d ON d.id=l.document_id LEFT JOIN stock_documents r ON r.reverses_document_id=d.id AND r.status='POSTED' WHERE l.return_of_line_id=? AND (d.status='POSTED' OR d.id=?) AND r.id IS NULL", [$line['return_of_line_id'],$doc['id']]);
    ensure(bccomp($returned, $source['quantity'], 2) <= 0, 'Cumulative returns exceed the original issue.', $fieldPrefix . '[quantity]');
}
function validate_issuance(array $line, array $doc, string $fieldPrefix = 'lines[0]'): int
{
    $item = row('SELECT ri.material_id,r.id,r.status,r.warehouse_id,r.department_id,r.project_id FROM requisition_items ri JOIN requisitions r ON r.id=ri.requisition_id WHERE ri.id=? FOR UPDATE', [$line['requisition_item_id']]);
    $posted = $doc['status'] === 'POSTED';
    $statuses = $posted ? ['APPROVED','PARTIALLY_ISSUED','ISSUED','CLOSED'] : ['APPROVED','PARTIALLY_ISSUED'];
    ensure($item && in_array($item['status'], $statuses, true) && $item['material_id'] == $line['material_id'] && $item['warehouse_id'] == $line['from_warehouse_id'] && $item['department_id'] == $doc['department_id'] && $item['project_id'] == $doc['project_id'], 'Requisition, warehouse, project, department and material must match an approved request.', $fieldPrefix . '[requisition_item_id]');
    $fulfillment = requisition_fulfillment_sql();
    $remaining = scalar("SELECT remaining_qty FROM ($fulfillment) f WHERE requisition_item_id=?", [$line['requisition_item_id']]);
    // The issued total already includes the corrected quantity of a posted issue.
    $total = $posted ? '0' : scalar('SELECT SUM(quantity) FROM stock_document_lines WHERE document_id=? AND requisition_item_id=?', [$doc['id'],$line['requisition_item_id']]);
    ensure($remaining !== null && bccomp($total, $remaining, 2) <= 0, 'Issue exceeds remaining approved quantity.', $fieldPrefix . '[quantity]');
    return (int)$item['id'];
}
function refresh_fulfillment(int $request): void
{
    $fulfillment = requisition_fulfillment_sql();
    $s = row("SELECT SUM(remaining_qty) remaining,SUM(issued_qty) issued FROM ($fulfillment) f WHERE requisition_id=?", [$request]);
    $status = bccomp($s['remaining'], '0', 2) === 0 ? 'ISSUED' : (bccomp($s['issued'], '0', 2) > 0 ? 'PARTIALLY_ISSUED' : 'APPROVED');
    run_sql('UPDATE requisitions SET status=? WHERE id=?', [$status,$request]);
}
function validate_posting_shape(string $type, array $line, string $fieldPrefix = 'lines[0]'): void
{
    $from = $line['from_warehouse_id'] !== null;
    $to = $line['to_warehouse_id'] !== null;
    $valid = match ($type) {
        'RECEIPT', 'OPENING' => !$from && $to,
        'ISSUE' => $from && !$to && $line['from_condition'] === 'GOOD',
        'DISPOSAL' => $from && !$to && $line['from_condition'] !== 'GOOD',
        'RETURN' => !$from && $to && $line['return_of_line_id'] !== null,
        'TRANSFER' => $from && $to,
        'ADJUSTMENT' => $from !== $to,
        'REVERSAL' => $line['reverses_line_id'] !== null,
        default => false,
    };
    ensure($valid, 'Document type, condition and stock locations do not agree. Review the draft.', $fieldPrefix . '[from_condition]');
    ensure($type === 'ISSUE' || $line['requisition_item_id'] === null, 'Only an issuance can fulfill a request.', $fieldPrefix . '[requisition_item_id]');
    ensure($type === 'RETURN' || $line['return_of_line_id'] === null, 'Only a return can reference an issued line.', $fieldPrefix . '[material_id]');
}
function post_document(int $id, int $actor, ?string $expectedType = null, ?string $expectedVersion = null): void
{
    atomic(function () use ($id, $actor, $expectedType, $expectedVersion) {
        $doc = row('SELECT * FROM stock_documents WHERE id=? FOR UPDATE', [$id]);
        ensure($doc && (!$expectedType || $doc['document_type'] === $expectedType), 'Document not found in this module.');
        if ($doc['status'] === 'POSTED') {
            return;
        }
        ensure($doc['status'] === 'DRAFT', 'Only a draft can be posted.');
        if ($expectedVersion !== null) {
            ensure(hash_equals(draft_version($id), $expectedVersion), 'The draft changed during review. Reopen it to confirm the latest quantities.');
        }
        $type = $doc['document_type'];
        if ($type === 'DISPOSAL') {
            ensure($doc['created_by'] != $actor, 'A second authorized officer must approve disposal.');
        }
        $lines = rows('SELECT * FROM stock_document_lines WHERE document_id=? ORDER BY id FOR UPDATE', [$id]);
        ensure((bool)$lines, 'Add a material line.', 'lines[0][material_id]');
        $warehouses = [...array_column($lines, 'from_warehouse_id'),...array_column($lines, 'to_warehouse_id')];
        lock_rows('warehouses', $warehouses);
        lock_rows('materials', array_column($lines, 'material_id'));
        foreach (array_filter(array_unique($warehouses)) as $w) {
            active_ref('warehouses', $w);
        }
        foreach (array_unique(array_column($lines, 'material_id')) as $m) {
            active_ref('materials', $m);
        }
        $original = $type === 'REVERSAL' ? scalar('SELECT document_type FROM stock_documents WHERE id=?', [$doc['reverses_document_id']]) : null;
        $stocks = lock_stocks($lines);
        $requests = [];
        foreach ($lines as $lineIndex => $line) {
            $fieldPrefix = 'lines[' . $lineIndex . ']';
            validate_posting_shape($type, $line, $fieldPrefix);
            if ($type === 'ISSUE' && $line['requisition_item_id']) {
                $requests[] = validate_issuance($line, $doc, $fieldPrefix);
            }
            if ($type === 'RETURN') {
                validate_original_issue($line, $doc, $fieldPrefix);
            }
            move_serials($line, $type, $original ?: null, $fieldPrefix);
            foreach (['from' => 'OUT','to' => 'IN'] as $side => $dir) {
                if ($line[$side . '_warehouse_id']) {
                    move_stock((int)$line['id'], $stocks[stock_key($line, $side)], $dir, $line['quantity'], $fieldPrefix . '[quantity]');
                }
            }
        }
        $name = actor_name($actor);
        run_sql("UPDATE stock_documents SET status='POSTED',posted_by=?,posted_by_name=?,posted_at=NOW(),
            approved_by=IF(document_type='DISPOSAL',?,approved_by),
            approved_by_name=IF(document_type='DISPOSAL',?,approved_by_name) WHERE id=?", [$actor,$name,$actor,$name,$id]);
        foreach (array_unique($requests) as $request) {
            refresh_fulfillment($request);
            $updated = row('SELECT requested_by,request_no,status FROM requisitions WHERE id=?', [$request]);
            require_once __DIR__ . '/notifications.php';
            $message = $updated['status'] === 'ISSUED' ? 'issued in full' : 'partially issued · remaining quantities are open';
            notify_users([(int)$updated['requested_by']], $updated['status'], $updated['request_no'] . ' · ' . $message, null, (int)$request);
        }
        audit('POST_' . $type, 'stock_documents', $id, ['number' => $doc['document_no']]);
        require_once __DIR__ . '/notifications.php';
        notify_stock(array_unique(array_column($lines, 'material_id')));
    });
}
function reverse_document(int $id, int $actor, string $reason, ?string $expectedType = null): int
{
    return atomic(function () use ($id, $actor, $reason, $expectedType) {
        $doc = row('SELECT * FROM stock_documents WHERE id=? FOR UPDATE', [$id]);
        ensure($doc && $doc['status'] === 'POSTED' && $doc['document_type'] !== 'REVERSAL' && (!$expectedType || $doc['document_type'] === $expectedType), 'Choose a posted original document.');
        ensure(!scalar('SELECT id FROM stock_documents WHERE reverses_document_id=?', [$id]), 'Document already reversed.');
        ensure(!scalar('SELECT id FROM stock_counts WHERE adjustment_document_id=?', [$id]), 'Use another reviewed count to correct a posted physical count.');
        $lines = rows('SELECT * FROM stock_document_lines WHERE document_id=? ORDER BY id DESC', [$id]);
        lock_rows('warehouses', [...array_column($lines, 'from_warehouse_id'),...array_column($lines, 'to_warehouse_id')]);
        // Conservatively reverse in ledger order so later consumption or serial movements cannot be invalidated.
        $dependent = scalar("SELECT 1
            FROM stock_document_lines original_line
            JOIN stock_movements original_move ON original_move.document_line_id=original_line.id
            JOIN stock_movements later ON later.stock_id=original_move.stock_id
                AND (COALESCE(later.posting_order,later.id),later.id) > (COALESCE(original_move.posting_order,original_move.id),original_move.id)
            JOIN stock_document_lines later_line ON later_line.id=later.document_line_id
            JOIN stock_documents later_doc ON later_doc.id=later_line.document_id
            WHERE original_line.document_id=? AND later_doc.id<>? AND later_doc.document_type<>'REVERSAL'
              AND NOT EXISTS (SELECT 1 FROM stock_documents reversal
                              WHERE reversal.reverses_document_id=later_doc.id AND reversal.status='POSTED')
            LIMIT 1", [$id,$id]);
        ensure(!$dependent, 'Later movements exist at this stock location. Review dependent transactions.');
        ensure(!scalar("SELECT 1 FROM stock_document_lines src JOIN stock_document_lines child ON child.return_of_line_id=src.id JOIN stock_documents d ON d.id=child.document_id WHERE src.document_id=? AND d.status='POSTED' AND NOT EXISTS(SELECT 1 FROM stock_documents r WHERE r.reverses_document_id=d.id AND r.status='POSTED') LIMIT 1", [$id]), 'An outstanding return depends on this issue.');
        $new = insert_record('stock_documents',['document_no' => doc_number('REVERSAL'),'document_type' => 'REVERSAL','document_date' => date('Y-m-d'),'created_by' => $actor,'created_by_name' => actor_name($actor),'reverses_document_id' => $id,'remarks' => string_value($reason,6000)]);
        $requests = [];
        foreach ($lines as $l) {
            $line = insert_record('stock_document_lines',['document_id' => $new,'material_id' => $l['material_id'],'quantity' => $l['quantity'],'unit_cost' => $l['unit_cost'],'from_warehouse_id' => $l['to_warehouse_id'],'from_condition' => $l['to_condition'],'to_warehouse_id' => $l['from_warehouse_id'],'to_condition' => $l['from_condition'],'reverses_line_id' => $l['id']]);
            run_sql('INSERT INTO stock_document_line_serials(document_line_id,serial_id) SELECT ?,serial_id FROM stock_document_line_serials WHERE document_line_id=?',[$line,$l['id']]);
            if ($l['requisition_item_id']) {
                $requests[] = (int)scalar('SELECT requisition_id FROM requisition_items WHERE id=? FOR UPDATE',[$l['requisition_item_id']]);
            }
        }
        lock_rows('requisitions',$requests);
        post_document($new,$actor,'REVERSAL');
        foreach (array_unique($requests) as $r) {
            refresh_fulfillment($r);
        }return $new;
    });
}
