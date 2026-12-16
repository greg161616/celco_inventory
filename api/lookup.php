<?php

declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_user();
if (!array_filter(['inventory.view','stock.receive','stock.issue','stock.return','stock.transfer','stock.adjust','stock.dispose','stock_count.manage','requisition.create'], 'can')) {
    deny();
}
$q = string_value($_GET['q'] ?? '', 100, false) ?? '';
$kind = $_GET['kind'] ?? 'material';
$data = match ($kind) {
    'material-choice' => $q === '' ? [] : array_column(rows("SELECT m.id FROM materials m JOIN units u ON u.id=m.unit_id
        WHERE m.is_active=1 AND LOCATE(?, CONCAT_WS(' ',m.material_code,'·',m.name,m.specification,u.code))>0", [$q]), 'id'),
    'material' => id_value($_GET['material'] ?? null, false)
        ? rows("SELECT m.id,CONCAT_WS(' · ',m.material_code,m.name,NULLIF(m.specification,'')) label,u.code unit_code,u.name unit_name FROM materials m JOIN units u ON u.id=m.unit_id WHERE m.id=? AND m.is_active=1", [id_value($_GET['material'])])
        : rows("SELECT m.id,CONCAT_WS(' · ',m.material_code,m.name,NULLIF(m.specification,'')) label,u.code unit_code,u.name unit_name FROM materials m JOIN units u ON u.id=m.unit_id WHERE m.is_active=1 AND LOCATE(?,CONCAT_WS(' ',m.material_code,m.name,m.specification))>0 ORDER BY m.name,m.material_code LIMIT 40", [$q]),
    'serial' => rows("SELECT serial_number id,CONCAT(serial_number,' · ',state) label FROM material_serials WHERE material_id=? AND serial_number LIKE ? AND (? IS NULL OR warehouse_id=?) ORDER BY serial_number LIMIT 50", [id_value($_GET['material'] ?? null),'%' . $q . '%',id_value($_GET['warehouse'] ?? null, false),id_value($_GET['warehouse'] ?? null, false)]),
    'stock' => rows('SELECT w.name warehouse,s.stock_condition,s.quantity,u.code unit FROM inventory_stocks s
        JOIN warehouses w ON w.id=s.warehouse_id JOIN materials m ON m.id=s.material_id JOIN units u ON u.id=m.unit_id
        WHERE s.material_id=? AND w.is_active=1 AND (? IS NULL OR s.warehouse_id=?) ORDER BY w.name,s.stock_condition',
        [id_value($_GET['material'] ?? null),id_value($_GET['warehouse'] ?? null, false),id_value($_GET['warehouse'] ?? null, false)]),
    'issue' => (function () use ($q): array {
        $docId = id_value($_GET['issue_id'] ?? null, false);
        if ($docId) {
            // Load a single issue document's header for auto-fill.
            $doc = row("SELECT d.id,d.document_no,d.department_id,d.recipient_employee_id,d.project_id,
                            d.remarks,d.document_date,
                            dep.name department,e.full_name employee,p.name project,
                            MIN(l.from_warehouse_id) warehouse_id
                        FROM stock_documents d
                        LEFT JOIN departments dep ON dep.id=d.department_id
                        LEFT JOIN employees e ON e.id=d.recipient_employee_id
                        LEFT JOIN projects p ON p.id=d.project_id
                        LEFT JOIN stock_document_lines l ON l.document_id=d.id
                        WHERE d.id=? AND d.document_type='ISSUE' AND d.status='POSTED'
                        GROUP BY d.id,d.document_no,d.department_id,d.recipient_employee_id,
                                 d.project_id,d.remarks,d.document_date,
                                 dep.name,e.full_name,p.name", [$docId]);
            ensure((bool)$doc, 'Issue document not found.');
            return [$doc];
        }
        // List returnable issue documents (have at least one line with remaining returnable quantity).
        return rows("SELECT d.id,d.document_no,d.document_date,d.department_id,d.recipient_employee_id,d.project_id,
                        dep.name department,e.full_name employee,p.name project,
                        MIN(l.from_warehouse_id) warehouse_id,
                        COUNT(DISTINCT l.material_id) material_count,
                        SUM(l.quantity - COALESCE(ret.returned_qty,0)) remaining_qty
                    FROM stock_documents d
                    JOIN stock_document_lines l ON l.document_id=d.id
                    LEFT JOIN departments dep ON dep.id=d.department_id
                    LEFT JOIN employees e ON e.id=d.recipient_employee_id
                    LEFT JOIN projects p ON p.id=d.project_id
                    LEFT JOIN (
                        SELECT rl.return_of_line_id, SUM(rl.quantity) returned_qty
                        FROM stock_document_lines rl
                        JOIN stock_documents rd ON rd.id=rl.document_id
                        WHERE rd.document_type='RETURN' AND rd.status='POSTED'
                          AND NOT EXISTS (SELECT 1 FROM stock_documents rv
                                         WHERE rv.reverses_document_id=rd.id AND rv.status='POSTED')
                        GROUP BY rl.return_of_line_id
                    ) ret ON ret.return_of_line_id=l.id
                    WHERE d.document_type='ISSUE' AND d.status='POSTED'
                      AND NOT EXISTS (SELECT 1 FROM stock_documents rv
                                     WHERE rv.reverses_document_id=d.id AND rv.status='POSTED')
                      AND (? = '' OR d.document_no LIKE ? OR dep.name LIKE ? OR e.full_name LIKE ?)
                    GROUP BY d.id,d.document_no,d.document_date,d.department_id,d.recipient_employee_id,
                             d.project_id,dep.name,e.full_name,p.name
                    HAVING SUM(l.quantity - COALESCE(ret.returned_qty,0)) > 0
                    ORDER BY d.id DESC
                    LIMIT 50",
            [$q, '%'.$q.'%', '%'.$q.'%', '%'.$q.'%']);
    })(),
    default => throw new InputError('Unknown search.')
};
json_response(true,'Search complete.',$data);
