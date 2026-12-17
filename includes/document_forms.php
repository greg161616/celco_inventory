<?php
declare(strict_types=1);

require_once __DIR__ . '/requisitions.php';

const DOCUMENT_PAPER_TITLES = [
    'mrs' => 'Materials Requisition Slip',
    'office-request' => 'Office Supplies/Spare Parts Requisition Slip',
    'charge' => 'Material Charge Ticket',
    'office-issue' => 'Office Supplies/Spare Parts Issuance Slip',
    'receiving' => 'Materials & Supplies Receiving Report',
    'credit' => 'Material Credit Ticket',
    'salvage' => 'Material Salvage Ticket',
];

function document_templates(string $type): array
{
    $keys = match ($type) {
        'REQUISITION' => ['mrs','office-request'],
        'RECEIPT' => ['receiving'],
        'ISSUE' => ['charge','office-issue'],
        'RETURN' => ['credit','salvage'],
        'DISPOSAL' => ['salvage'],
        default => [],
    };
    $templates = [];
    foreach ($keys as $key) $templates[$key] = DOCUMENT_PAPER_TITLES[$key];
    return $templates;
}

/** Shared ruled form for blank stockroom stationery and completed inventory documents. */
function document_paper_template(string $template): array
{
    ensure(isset(DOCUMENT_PAPER_TITLES[$template]), 'Choose a CELCO document template.');
    $footer = [];
    $lineFields = [];
    $numberLabel = 'No.';
    $note = '';
    $meta = [];
    $columns = [];
    $widths = [];
    $signatures = [];
    $supplement = [];
    switch ($template) {
        case 'mrs':
        case 'office-request':
            $meta = ['Department','Date requested','Purpose','Warehouse'];
            $columns = ['item'=>'Item No.','description'=>'Description','quantity'=>'Qty.','price'=>'Unit cost','amount'=>'Amount','total'=>'Total'];
            $widths = ['item'=>7,'description'=>42,'quantity'=>12,'price'=>13,'amount'=>13,'total'=>13];
            $signatures = ['Requested by', $template === 'mrs' ? 'Issued by' : 'Recommended by', 'Approved by'];
            $lineFields = ['reference_cost'=>'Reference unit cost'];
            $supplement = $footer = $template === 'office-request' ? ['RR No.'] : [];
            break;
        case 'receiving':
            $meta = ['Supplier','Purchase Order No.','Address','Invoice No.','Date','Delivery Receipt No.','Section'];
            $columns = ['description'=>'Particular','unit'=>'Unit','delivered'=>'Delivery','accepted'=>'Accepted','price'=>'Unit cost','amount'=>'Total'];
            $widths = ['description'=>39,'unit'=>9,'delivered'=>12,'accepted'=>12,'price'=>14,'amount'=>14];
            $numberLabel = 'Receiving report No.';
            $lineFields = ['delivered'=>'Delivered quantity'];
            $footer = ['For','VATable sales','VAT amount'];
            $supplement = ['Section','Purchase Order No.','Invoice No.','Delivery Receipt No.','For'];
            $signatures = ['Prepared by','Checked by','Audited by','Approved by'];
            break;
        case 'charge':
            $meta = ['Requesting department','Date','Purpose','MRV Ref. No.'];
            $columns = ['item'=>'Stock No.','description'=>'Description','price'=>'Unit cost','quantity'=>'Project requirements','amount'=>'Total'];
            $widths = ['item'=>15,'description'=>40,'price'=>15,'quantity'=>15,'amount'=>15];
            $footer = ['Charge to','CWO No.','Requisition slip No.'];
            $supplement = ['MRV Ref. No.','Charge to','CWO No.'];
            $numberLabel = 'MCT No.';
            $note = 'I hereby certify that the materials/supplies requisitioned above are necessary and will be used solely for the above-stated purpose.';
            $signatures = ['Received by','Issued by','Approved by'];
            break;
        case 'office-issue':
            $meta = ['Department','Date requested','Purpose','Date issued'];
            $columns = ['item'=>'Item No.','description'=>'Description','quantity'=>'Qty.','price'=>'Unit cost','amount'=>'Amount','remarks'=>'Remarks'];
            $widths = ['item'=>8,'description'=>36,'quantity'=>12,'price'=>14,'amount'=>14,'remarks'=>16];
            $footer = ['Requisition slip No.','RR No.'];
            $supplement = ['RR No.'];
            $signatures = ['Issued by','Checked by','Approved by','Received by'];
            break;
        case 'credit':
        case 'salvage':
            $meta = ['From','Date'];
            $footer = ['Credit to','CWO No.','JO No.','MWO No.'];
            $supplement = ['From', ...$footer];
            if ($template === 'salvage') {
                $columns = ['description'=>'Description','accepted'=>'Quantity','unit'=>'Unit of measure','price'=>'Unit price','amount'=>'Total'];
                $widths = ['description'=>45,'accepted'=>13,'unit'=>14,'price'=>14,'amount'=>14];
                $signatures = ['Retrieved by','Received by','Checked by'];
                $numberLabel = 'MST No.';
            } else {
                $columns = ['item'=>'Stock No.','description'=>'Description','quantity'=>'Quantity','price'=>'Unit price','amount'=>'Amount'];
                $widths = ['item'=>15,'description'=>40,'quantity'=>15,'price'=>15,'amount'=>15];
                $signatures = ['Returned by','Received by','Posted by'];
                $numberLabel = 'MCT No.';
            }
            break;
    }
    return [
        'title'=>DOCUMENT_PAPER_TITLES[$template], 'form_key'=>$template, 'number_label'=>$numberLabel, 'number'=>'',
        'meta'=>array_fill_keys($meta,''), 'columns'=>$columns, 'widths'=>$widths, 'rows'=>[], 'total'=>'',
        'footer_fields'=>array_fill_keys($footer,''), 'signatures'=>array_fill_keys($signatures,''), 'note'=>$note,
        'bottom_fields'=>in_array($template, ['charge','office-issue'], true) ? array_fill_keys(STOCK_REFERENCE_FIELDS['ISSUE'], '') : [],
        'min_rows'=>$template === 'receiving' ? 10 : 19, 'landscape'=>$template === 'receiving',
        'supplement'=>$supplement, 'line_fields'=>$lineFields, 'manual_entries'=>5,
    ];
}

function document_default_template(string $type, int $id): ?string
{
    if ($type === 'REQUISITION') {
        $supplyType = scalar('SELECT supply_type FROM requisitions WHERE id=?', [$id]);
        return $supplyType === 'Office Supplies / Spareparts'
            ? 'office-request'
            : ($supplyType === 'Field Materials' ? 'mrs' : null);
    } elseif ($type === 'ISSUE') {
        $supplyTypes = array_column(rows('SELECT DISTINCT m.supply_type FROM stock_document_lines l JOIN materials m ON m.id=l.material_id WHERE l.document_id=?', [$id]), 'supply_type');
        if (count($supplyTypes) === 1) {
            return $supplyTypes[0] === 'Office Supplies / Spareparts'
                ? 'office-issue'
                : ($supplyTypes[0] === 'Field Materials' ? 'charge' : null);
        }
    } elseif ($type === 'DISPOSAL') {
        return 'salvage';
    }
    return null;
}

function document_print_controls(string $type, int $id): void
{
    $templates = document_templates($type);
    if (!$templates) {
        print_button();
        return;
    }
    $defaultTemplate = document_default_template($type, $id);
    if (count($templates) === 1) {
        $defaultTemplate = array_key_first($templates);
    }
    echo '<form class="panel form-grid no-print" method="get" action="' . e(app_url('modules/reports/document.php')) . '">';
    echo '<input type="hidden" name="id" value="' . $id . '"><input type="hidden" name="type" value="' . e($type) . '">';
    if ($defaultTemplate !== null) {
        echo '<input type="hidden" name="template" value="' . e($defaultTemplate) . '">';
    } else {
        field('template', 'CELCO paper form', array_key_first($templates), 'select', $templates, true);
    }
    echo '<div><button class="btn btn-primary" name="format" value="print">Print preview</button> ';
    echo '<button class="btn btn-outline-primary" name="format" value="pdf">PDF</button></div></form>';
}

/** Amounts remain decimal strings, rounded to cents per priced line. */
function paper_amount(string $quantity, string $unitCost): string
{
    return bcadd(bcmul($quantity, $unitCost, 7), '0.005', 2);
}

function paper_number(string $decimal, int $minScale = 0): string
{
    [$whole, $fraction] = array_pad(explode('.', $decimal, 2), 2, '');
    $whole = preg_replace('/\B(?=(\d{3})+(?!\d))/', ',', $whole);
    $fraction = str_pad(rtrim($fraction, '0'), $minScale, '0');
    return $whole . ($fraction === '' ? '' : '.' . $fraction);
}

function requisition_approver_names(array $requestIds): string
{
    if (!$requestIds) return '';
    $placeholders = implode(',', array_fill(0, count($requestIds), '?'));
    $reviewer = user_name_sql('u','a.decided_by_name');
    $approvers = rows("SELECT DISTINCT $reviewer AS name
        FROM requisition_approvals a JOIN users u ON u.id=a.decided_by
        WHERE a.id IN (SELECT MAX(id) FROM requisition_approvals
            WHERE decision='APPROVED' AND requisition_id IN ($placeholders) GROUP BY requisition_id)
        ORDER BY name", $requestIds);
    return implode(', ', array_column($approvers, 'name'));
}

function document_form(string $type, int $id, string $template, array $extras = []): array
{
    $titles = document_templates($type);
    ensure(isset($titles[$template]), 'Choose a paper form for this transaction.');
    $form = document_paper_template($template);
    if ($type === 'REQUISITION') {
        $user = require_permission(module_nav()['requisitions']['permission']);
        $doc = request_access($id, (int)$user['id']);
        $form['number'] = $doc['request_no'];
        $form['status'] = $doc['status'];
        $form['back'] = 'modules/requisitions/index.php?id=' . $id;
        $form['meta'] = ['Department' => $doc['department'], 'Date requested' => substr($doc['created_at'],0,10),
            'Purpose' => $doc['purpose'], 'Warehouse' => $doc['warehouse']];
        if ($doc['project']) $form['meta']['Project / work order'] = $doc['project'];
        $lines = rows('SELECT i.id,m.name,m.material_code,u.code unit,i.requested_qty quantity,
            CASE WHEN u.code=\'M\' AND i.installation_name <> \'\'
                THEN CONCAT_WS(\' · \', NULLIF(i.remarks,\'\'), CONCAT(\'Install at: \',i.installation_name))
                ELSE i.remarks END remarks,
            NULL unit_cost
            FROM requisition_items i JOIN materials m ON m.id=i.material_id JOIN units u ON u.id=m.unit_id
            WHERE i.requisition_id=? ORDER BY i.id', [$id]);
        $issuer = user_name_sql('u','d.posted_by_name');
        $issued = rows("SELECT DISTINCT $issuer issuer FROM requisition_items i
            JOIN stock_document_lines l ON l.requisition_item_id=i.id JOIN stock_documents d ON d.id=l.document_id
            JOIN users u ON u.id=d.posted_by
            WHERE i.requisition_id=? AND d.status='POSTED' AND d.document_type='ISSUE'
              AND NOT EXISTS(SELECT 1 FROM stock_documents rev WHERE rev.reverses_document_id=d.id AND rev.status='POSTED')", [$id]);
        $form['signatures']['Requested by'] = $doc['requester'];
        $form['signatures']['Approved by'] = requisition_approver_names([$id]);
        if ($template === 'mrs') $form['signatures']['Issued by'] = implode(', ',array_column($issued,'issuer'));
    } else {
        require_permission(DOCUMENT_PERMISSIONS[$type]);
        $creator = user_name_sql('c','d.created_by_name');
        $poster = user_name_sql('p','d.posted_by_name');
        $approver = user_name_sql('a','d.approved_by_name');
        $reversedBy = user_name_sql('ru','rev.posted_by_name');
        $doc = row("SELECT d.*,sp.name supplier,sp.address supplier_address,dep.name department,emp.full_name recipient,
            pj.name project,pj.project_code,$creator creator,$poster poster,
            $approver approver,rev.document_no reversal,$reversedBy reversed_by,
            issuer.full_name issue_issuer, authorizer.full_name issue_approver, checker.full_name issue_checker
            FROM stock_documents d JOIN users c ON c.id=d.created_by
            LEFT JOIN users p ON p.id=d.posted_by
            LEFT JOIN users a ON a.id=d.approved_by
            LEFT JOIN employees issuer ON issuer.id=d.issued_by_employee_id
            LEFT JOIN employees authorizer ON authorizer.id=d.approved_by_employee_id
            LEFT JOIN employees checker ON checker.id=d.checked_by_employee_id
            LEFT JOIN suppliers sp ON sp.id=d.supplier_id LEFT JOIN departments dep ON dep.id=d.department_id
            LEFT JOIN employees emp ON emp.id=d.recipient_employee_id LEFT JOIN projects pj ON pj.id=d.project_id
            LEFT JOIN stock_documents rev ON rev.reverses_document_id=d.id AND rev.status='POSTED'
            LEFT JOIN users ru ON ru.id=rev.posted_by
            WHERE d.id=? AND d.document_type=?", [$id,$type]);
        ensure((bool)$doc, 'Document not found.');
        $form['number'] = $doc['document_no'];
        $form['status'] = $doc['reversal'] ? 'REVERSED' : $doc['status'];
        $form['back'] = "modules/stock-transactions/index.php?type=$type&id=$id";
        $lines = rows("SELECT l.id,m.material_code,m.name,u.code unit,l.quantity,l.unit_cost,l.remarks,
            w1.name source,w2.name destination,l.from_condition,l.to_condition,r.id requisition_id,r.request_no,r.created_at requested_at,
            original.document_no issue_no FROM stock_document_lines l JOIN materials m ON m.id=l.material_id JOIN units u ON u.id=m.unit_id
            LEFT JOIN warehouses w1 ON w1.id=l.from_warehouse_id LEFT JOIN warehouses w2 ON w2.id=l.to_warehouse_id
            LEFT JOIN requisition_items ri ON ri.id=l.requisition_item_id LEFT JOIN requisitions r ON r.id=ri.requisition_id
            LEFT JOIN stock_document_lines src ON src.id=l.return_of_line_id LEFT JOIN stock_documents original ON original.id=src.document_id
            WHERE l.document_id=? ORDER BY l.id", [$id]);
        $serials = [];
        foreach (rows('SELECT x.document_line_id,s.serial_number FROM stock_document_line_serials x JOIN stock_document_lines l ON l.id=x.document_line_id
            JOIN material_serials s ON s.id=x.serial_id WHERE l.document_id=? ORDER BY x.id',[$id]) as $serial) {
            $serials[$serial['document_line_id']][] = $serial['serial_number'];
        }
        if ($template !== 'office-issue') $form['meta']['Date'] = $doc['document_date'];
        switch ($template) {
            case 'receiving':
                $form['meta']['Supplier'] = $doc['supplier'];
                $form['meta']['Address'] = $doc['supplier_address'];
                $form['meta']['Purchase Order No.'] = $doc['po_number'] ?? '';
                $form['meta']['Invoice No.'] = $doc['sales_invoice_number'] ?? '';
                $form['signatures']['Prepared by'] = $doc['creator'];
                $form['signatures']['Checked by'] = $doc['issue_checker'] ?: $form['signatures']['Checked by'];
                $form['signatures']['Approved by'] = $doc['issue_approver'] ?: $doc['approver'];
                break;
            case 'charge':
                $form['meta']['Requesting department'] = $doc['department'];
                $form['meta']['Purpose'] = $doc['remarks'];
                break;
            case 'office-issue':
                $dates = array_unique(array_map(static fn($date) => substr($date,0,10),array_filter(array_column($lines,'requested_at'))));
                $form['meta'] = ['Department'=>$doc['department'], 'Date requested'=>implode(', ',$dates),
                    'Purpose'=>$doc['remarks'], 'Date issued'=>$doc['document_date']];
                $form['signatures']['Checked by'] = $doc['issue_checker'] ?? '';
                break;
            case 'credit':
            case 'salvage':
                if ($template === 'credit') {
                    $form['signatures']['Returned by'] = $doc['recipient'];
                    $form['signatures']['Posted by'] = $doc['poster'];
                }
                if ($template === 'salvage') {
                    $form['signatures']['Retrieved by'] = $doc['recipient'];
                    $form['signatures']['Checked by'] = $doc['issue_checker'] ?: $doc['poster'];
                }
                if ($doc['remarks']) $form['meta']['Reason / remarks'] = $doc['remarks'];
                break;
        }
        if ($template !== 'receiving') $form['meta']['Prepared by'] = $doc['creator'];
        if ($doc['poster'] && $template !== 'credit') $form['meta']['Posted by'] = $doc['poster'];
        if ($doc['approver'] && $template === 'salvage') $form['meta']['Approved by'] = $doc['approver'];
        if ($type === 'ISSUE') {
            $requestIds = array_unique(array_filter(array_column($lines, 'requisition_id')));
            $recordedApproval = $doc['approver'] ?? requisition_approver_names($requestIds);
            $approvedBy = $doc['issue_approver'] ?? $recordedApproval;
            if ($recordedApproval && $approvedBy !== $recordedApproval) $form['meta']['Request approved by'] = $recordedApproval;
            $form['signatures']['Received by'] = $doc['recipient'];
            $form['signatures']['Issued by'] = $doc['issue_issuer'] ?? $doc['poster']
                ?? ($doc['status'] === 'CANCELLED' ? 'Cancelled before issuance' : 'Pending posting');
            $form['signatures']['Approved by'] = $approvedBy === '' ? 'No approval recorded' : $approvedBy;
            foreach (STOCK_REFERENCE_FIELDS['ISSUE'] as $key => $label) {
                $form['bottom_fields'][$label] = $doc[$key] ?? '';
            }
        }
        if ($doc['external_reference']) $form['meta']['External reference'] = $doc['external_reference'];
        if ($doc['project']) $form['meta']['Project / work order'] = $doc['project_code'] . ' · ' . $doc['project'];
        if ($doc['reversal']) {
            $form['meta']['Reversed by document'] = $doc['reversal'];
            $form['meta']['Reversed by'] = $doc['reversed_by'];
        }
        $requests = array_unique(array_filter(array_column($lines,'request_no')));
        $issues = array_unique(array_filter(array_column($lines,'issue_no')));
        if ($requests) $form['footer_fields']['Requisition slip No.'] = implode(', ', $requests);
        if ($issues) $form['footer_fields']['Original issuance'] = implode(', ', $issues);
    }

    $currency = setting('currency','PHP');
    $grand = '0.00';
    $fullyPriced = (bool)$lines;
    $form['line_labels'] = [];
    foreach ($lines as $index => $line) {
        $lid = $line['id'];
        $form['line_labels'][$lid] = $line['material_code'] . ' · ' . $line['name'];
        $input = $extras['lines'][$lid] ?? [];
        $price = $line['unit_cost'] ?? $input['reference_cost'] ?? null;
        $amount = $price !== null ? paper_amount($line['quantity'], $price) : null;
        if ($amount === null) $fullyPriced = false;
        else $grand = bcadd($grand, $amount, 2);
        $description = [$line['name']];
        if (!empty($serials[$lid])) $description[] = 'S# ' . implode(', ', $serials[$lid]);
        if (!empty($line['remarks']) && $template !== 'office-issue') $description[] = $line['remarks'];
        $wh = ($line['destination'] ?? null) ?: ($line['source'] ?? null);
        if ($wh) $description[] = $wh . ' · ' . ($line['to_condition'] ?: $line['from_condition']);
        $form['rows'][] = [
            'item' => in_array($template,['mrs','office-request','office-issue'],true) ? $index + 1 : $line['material_code'],
            'description' => implode("\n",$description), 'unit'=>$line['unit'],
            'quantity'=>paper_number($line['quantity']) . ' ' . $line['unit'],
            'accepted'=>paper_number($line['quantity']), 'delivered'=>isset($input['delivered']) ? paper_number($input['delivered']) : '',
            'price'=>$price !== null ? paper_number($price,2) : '', 'amount'=>$amount !== null ? paper_number($amount,2) : '',
            'total'=>'', 'remarks'=>$line['remarks'] ?? '',
        ];
    }
    $form['total'] = $fullyPriced ? $currency . ' ' . paper_number($grand,2) : '';
    if ($template === 'receiving' && $fullyPriced) {
        $form['footer_fields']['VATable sales'] = paper_number($grand, 2);
        $form['footer_fields']['VAT amount'] = paper_number(bcdiv(bcmul($grand, '0.12', 4), '1', 2), 2);
    }
    $certification = $form['note'];
    $form['note'] = 'Currency: ' . $currency;
    if ($type === 'REQUISITION' && !empty($extras['lines'])) $form['note'] .= '. Requisition prices are references supplied for this print copy.';
    if (!$fullyPriced) $form['note'] .= '. Unpriced lines leave the document total blank.';
    if ($certification !== '') $form['note'] .= "\n" . $certification;
    foreach ($form['supplement'] as $label) {
        $value = $extras['fields'][$label] ?? $form['meta'][$label] ?? '';
        if (array_key_exists($label,$form['meta'])) $form['meta'][$label] = $value;
        else $form['footer_fields'][$label] = $value;
    }
    return $form;
}

