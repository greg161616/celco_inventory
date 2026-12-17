<?php

declare(strict_types=1);

require_once __DIR__ . '/inventory.php';

function bin_card_template(): array
{
    return [
        'title' => 'Bin Card',
        'form_key' => 'bin-card',
        'meta' => array_fill_keys(['Form No.','Stock No.','Location','Name of item','Unit','Description','Maximum','Condition'],''),
        'columns' => ['date' => 'Date', 'reference' => 'Reference', 'receipts' => 'Receipts', 'issues' => 'Issues', 'balance' => 'Balance', 'poster' => 'Posted by'],
        'widths' => ['date'=>14,'reference'=>24,'receipts'=>12,'issues'=>12,'balance'=>13,'poster'=>25],
        'rows' => [], 'min_rows' => 20,
    ];
}

/**
 * Each running balance in the ledger belongs to one material, warehouse and
 * condition. A blank location is meaningful for a newly catalogued item.
 */
function bin_card_form(int $materialId, ?int $warehouseId, string $condition, ?string $from = null, ?string $to = null): array
{
    choice($condition, CONDITIONS);
    if ($from !== null) {
        date_value($from);
    }
    if ($to !== null) {
        date_value($to);
    }
    ensure($from === null || $to === null || $from <= $to, 'End date must be on or after the start date.');

    $material = row('SELECT m.material_code,m.name,m.specification,u.code unit_code,u.name unit_name
        FROM materials m JOIN units u ON u.id=m.unit_id WHERE m.id=?', [$materialId]);
    ensure($material !== null, 'Material not found.');
    $warehouse = null;
    if ($warehouseId !== null) {
        $warehouse = row('SELECT name,location FROM warehouses WHERE id=?', [$warehouseId]);
        ensure($warehouse !== null, 'Warehouse not found.');
    } else {
        ensure(!scalar('SELECT id FROM inventory_stocks WHERE material_id=? LIMIT 1', [$materialId]),
            'Select a warehouse to view the recorded stock movements.');
    }

    $entries = [];
    if ($warehouse !== null) {
        $ledger = " FROM inventory_stocks s JOIN stock_movements v ON v.stock_id=s.id
            JOIN stock_document_lines l ON l.id=v.document_line_id
            JOIN stock_documents d ON d.id=l.document_id LEFT JOIN users p ON p.id=d.posted_by
            WHERE s.material_id=? AND s.warehouse_id=? AND s.stock_condition=? AND d.status='POSTED'";
        $args = [$materialId, $warehouseId, $condition];
        if ($from !== null) {
            $opening = row('SELECT v.balance_after' . $ledger . ' AND v.posted_at<? ORDER BY COALESCE(v.posting_order,v.id) DESC,v.id DESC LIMIT 1', [...$args, $from]);
            if ($opening !== null) {
                $entries[] = ['date' => $from, 'reference' => 'Balance brought forward', 'receipts' => '', 'issues' => '', 'balance' => $opening['balance_after']];
            }
            $ledger .= ' AND v.posted_at>=?';
            $args[] = $from;
        }
        if ($to !== null) {
            $ledger .= ' AND v.posted_at<DATE_ADD(?, INTERVAL 1 DAY)';
            $args[] = $to;
        }
        $statement = run_sql('SELECT DATE(v.posted_at) AS date,d.document_no AS reference,
            CASE WHEN v.direction=\'IN\' THEN v.quantity_delta END AS receipts,
            CASE WHEN v.direction=\'OUT\' THEN -v.quantity_delta END AS issues,
            v.balance_after AS balance,' . user_name_sql('p','d.posted_by_name') . ' poster' . $ledger . ' ORDER BY COALESCE(v.posting_order,v.id),v.id LIMIT 5001', $args);
        foreach ($statement as $entry) {
            $entries[] = $entry;
        }
        ensure(count($entries) <= 5000, 'Select a shorter posting-date range to print this bin card.');
    }

    $location = $warehouse ? implode(' · ', array_filter([$warehouse['name'], $warehouse['location']], static fn($v) => $v !== null && $v !== '')) : '';
    $form = bin_card_template();
    $form['meta'] = array_replace($form['meta'], [
        'Stock No.' => $material['material_code'],
        'Location' => $location,
        'Name of item' => $material['name'],
        'Unit' => $material['unit_name'] . ' (' . $material['unit_code'] . ')',
        'Description' => $material['specification'] ?? '',
        'Condition' => $condition,
    ]);
    if ($from !== null) {
        $form['meta']['From'] = $from;
    }
    if ($to !== null) {
        $form['meta']['Through'] = $to;
    }

    $selection = array_filter([
        'id' => $materialId, 'warehouse_id' => $warehouseId,
        'stock_condition' => $condition, 'from' => $from, 'to' => $to,
    ], static fn($value) => $value !== null);
    $form['rows'] = $entries;
    $form['back'] = 'modules/materials/bin-card.php?' . http_build_query($selection);
    return $form;
}
