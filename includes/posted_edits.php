<?php
declare(strict_types=1);

function serials_by_document_line(array $assignments): array
{
    $result = [];
    foreach ($assignments as $assignment) {
        $result[$assignment['document_line_id']][] = (int)$assignment['serial_id'];
    }
    foreach ($result as &$ids) sort($ids, SORT_NUMERIC);
    return $result;
}

function recalculate_stock_ledger(int $stockId): void
{
    $balance = '0.000';
    $movements = rows('SELECT id,quantity_delta,balance_after FROM stock_movements WHERE stock_id=?
        ORDER BY COALESCE(posting_order,id),id FOR UPDATE', [$stockId]);
    foreach ($movements as $movement) {
        $balance = bcadd($balance, $movement['quantity_delta'], 3);
        ensure(bccomp($balance, '0', 3) >= 0, 'This edit would leave insufficient stock for a posted movement.');
        if ($balance !== $movement['balance_after']) {
            run_sql('UPDATE stock_movements SET balance_after=? WHERE id=?', [$balance,$movement['id']]);
        }
    }
    run_sql('UPDATE inventory_stocks SET quantity=? WHERE id=?', [$balance,$stockId]);
}

function recalculate_serial_history(int $serialId): void
{
    $lines = rows("SELECT l.*,d.document_type,orig.document_type AS original_type,src.return_of_line_id AS reversed_return_issue
        FROM stock_document_line_serials x JOIN stock_document_lines l ON l.id=x.document_line_id
        JOIN stock_documents d ON d.id=l.document_id
        LEFT JOIN stock_documents orig ON orig.id=d.reverses_document_id
        LEFT JOIN stock_document_lines src ON src.id=l.reverses_line_id
        WHERE x.serial_id=? AND d.status='POSTED'
        ORDER BY (SELECT MAX(COALESCE(v.posting_order,v.id)) FROM stock_movements v WHERE v.document_line_id=l.id), l.id", [$serialId]);
    $state = ['PENDING',null,null];
    $issuedLine = null;
    foreach ($lines as $line) {
        [$expected,$next] = serial_transition($line, $line['document_type'], $line['original_type']);
        ensure($state == $expected, 'A serial number would be unavailable at its recorded location. Check its movement history.');
        if ($line['document_type'] === 'RETURN') {
            ensure($issuedLine == $line['return_of_line_id'], 'A posted serial return must still match its original issue.');
        }
        $issuedLine = $line['document_type'] === 'ISSUE' ? $line['id'] : $line['reversed_return_issue'];
        $state = $next;
    }
    run_sql('UPDATE material_serials SET state=?,warehouse_id=?,stock_condition=? WHERE id=?', [...$state,$serialId]);
}

/** Called inside the document transaction with the original and edited locations locked. */
function finish_posted_edit(int $id, int $actor, array $before, array $removed): void
{
    [$original,$previousLines,$previousAssignments] = $before;
    $previous = array_column($previousLines, null, 'id');
    $oldSerials = serials_by_document_line($previousAssignments);
    $after = stock_document_snapshot($id);
    [$document,$savedLines,$assignments] = $after;
    $current = array_diff_key(array_column($savedLines, null, 'id'), $removed);
    $newSerials = serials_by_document_line($assignments);
    $stockFields = array_flip(['material_id','quantity','from_warehouse_id','from_condition','to_warehouse_id','to_condition','return_of_line_id']);
    $changed = $removed;
    foreach ($current as $lineId => $line) {
        validate_posting_shape($document['document_type'], $line);
        if (!isset($previous[$lineId]) || array_intersect_key($line, $stockFields) !== array_intersect_key($previous[$lineId], $stockFields)
            || ($oldSerials[$lineId] ?? []) !== ($newSerials[$lineId] ?? [])) {
            $changed[$lineId] = $line;
        }
    }
    $affectedStocks = [];
    $affectedSerials = [];
    if ($changed) {
        ensure(!scalar('SELECT id FROM stock_counts WHERE adjustment_document_id=?', [$id]), 'Use a reviewed physical count to correct counted quantities or serials.');
        $stockIds = lock_stocks(array_merge(array_intersect_key($previous, $changed), array_intersect_key($current, $changed)));
        $moves = rows('SELECT v.*, COALESCE(v.posting_order,v.id) AS sequence_no
            FROM stock_movements v JOIN stock_document_lines l ON l.id=v.document_line_id WHERE l.document_id=? ORDER BY v.id', [$id]);
        ensure((bool)$moves, 'The original stock movements are missing. Reconcile this document first.');
        $lastPosition = max(array_column($moves, 'sequence_no'));
        $oldMoves = [];
        foreach ($moves as $move) $oldMoves[$move['document_line_id']][$move['direction']] = $move;
        foreach ($changed as $lineId => $line) {
            if (isset($previous[$lineId])) {
                foreach (['from'=>'OUT','to'=>'IN'] as $side => $direction) {
                    if (!$previous[$lineId][$side . '_warehouse_id']) continue;
                    $old = $oldMoves[$lineId][$direction] ?? null;
                    ensure($old && $old['stock_id'] == $stockIds[stock_key($previous[$lineId], $side)]
                        && bccomp(ltrim($old['quantity_delta'], '-'), $previous[$lineId]['quantity'], 3) === 0,
                        'The original line and its stock movements differ. Reconcile the document first.');
                }
            }
            foreach ($oldMoves[$lineId] ?? [] as $move) $affectedStocks[$move['stock_id']] = true;
            $affectedSerials = array_merge($affectedSerials, $oldSerials[$lineId] ?? [], $newSerials[$lineId] ?? []);
            run_sql('DELETE FROM stock_movements WHERE document_line_id=?', [$lineId]);
            if (isset($removed[$lineId])) {
                ensure(!scalar('SELECT id FROM stock_document_lines WHERE return_of_line_id=? LIMIT 1', [$lineId]), 'A return references this issue line. Keep the line or correct the return first.');
                run_sql('DELETE FROM stock_document_lines WHERE id=? AND document_id=?', [$lineId,$id]);
                continue;
            }
            foreach (['from'=>'OUT','to'=>'IN'] as $side => $direction) {
                if (!$line[$side . '_warehouse_id']) continue;
                $stock = $stockIds[stock_key($line, $side)];
                $affectedStocks[$stock] = true;
                $old = $oldMoves[$lineId][$direction] ?? null;
                insert_record('stock_movements', ['document_line_id'=>$lineId,'stock_id'=>$stock,'direction'=>$direction,
                    'quantity_delta'=>$direction === 'OUT' ? '-' . $line['quantity'] : $line['quantity'],'balance_after'=>'0',
                    'posted_at'=>$old['posted_at'] ?? $original['posted_at'],'posting_order'=>$old['sequence_no'] ?? $lastPosition]);
            }
        }
        foreach (array_keys($affectedStocks) as $stock) recalculate_stock_ledger((int)$stock);
        $affectedSerials = array_unique($affectedSerials);
        lock_rows('material_serials', $affectedSerials);
        foreach ($affectedSerials as $serial) recalculate_serial_history($serial);
        $places = implode(',', array_fill(0, count($affectedStocks), '?'));
        $counts = rows("SELECT id FROM stock_counts WHERE status IN ('COUNTING','REVIEWED') AND warehouse_id IN
            (SELECT warehouse_id FROM inventory_stocks WHERE id IN ($places))", array_keys($affectedStocks));
        foreach ($counts as $count) {
            audit('COUNT_SNAPSHOT_INVALIDATED', 'stock_counts', $count['id'], ['edited_document_id'=>$id], $actor);
        }
    }
    $type = $document['document_type'];
    if ($type === 'ISSUE') {
        $oldItems = array_filter(array_column($previousLines, 'requisition_item_id'));
        $requests = [];
        foreach ($current as $line) {
            if ($line['requisition_item_id']) {
                $request = validate_issuance($line, $document);
                $status = scalar('SELECT status FROM requisitions WHERE id=?', [$request]);
                ensure($status !== 'CLOSED' || in_array($line['requisition_item_id'], $oldItems), 'A closed requisition cannot receive a new issue.');
                if ($status !== 'CLOSED') $requests[$request] = true;
            }
        }
        foreach (array_keys($requests) as $request) refresh_fulfillment((int)$request);
        $returns = rows("SELECT l.* FROM stock_document_lines src JOIN stock_document_lines l ON l.return_of_line_id=src.id
            JOIN stock_documents d ON d.id=l.document_id WHERE src.document_id=? AND d.status='POSTED'
              AND NOT EXISTS (SELECT 1 FROM stock_documents r WHERE r.reverses_document_id=d.id AND r.status='POSTED')", [$id]);
        foreach ($returns as $return) validate_original_issue($return, ['id'=>$return['document_id'],'status'=>'POSTED']);
    } elseif ($type === 'RETURN') {
        foreach ($current as $line) validate_original_issue($line, $document);
    }
    if ($changed) {
        require_once __DIR__ . '/notifications.php';
        notify_stock(array_unique([...array_column($previousLines, 'material_id'), ...array_column($current, 'material_id')]));
    }
    $after[1] = array_values($current);
    $sections = ['document','lines','serials'];
    audit('EDIT_POSTED_' . $type, 'stock_documents', $id, ['before'=>array_combine($sections, $before),'after'=>array_combine($sections, $after)], $actor);
}
