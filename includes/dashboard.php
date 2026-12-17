<?php

declare(strict_types=1);
require_once __DIR__ . '/availability.php';

function dashboard_data(array $input): array
{
    $warehouse = id_value($input['warehouse_id'] ?? null, false);
    $category = id_value($input['category_id'] ?? null, false);
    $from = date_value($input['from'] ?? date('Y-m-01', strtotime('-5 months')));
    $to = date_value($input['to'] ?? date('Y-m-d'));
    ensure($from <= $to, 'Start date must precede end date.');
    $catalog = $category ? ' AND m.category_id=?' : '';
    $categoryArgs = $category ? [$category] : [];
    $location = $warehouse ? ' AND s.warehouse_id=?' : '';
    $locationArgs = $warehouse ? [$warehouse] : [];
    $source = stock_availability_sql($warehouse !== null);
    $available = "SELECT a.*,u.code unit FROM ($source) a JOIN units u ON u.id=a.unit_id"
        . ($category ? ' WHERE a.category_id=?' : '');
    $summary = stock_summary($warehouse, $category);
    $stockArgs = [...$locationArgs,...$categoryArgs];
    $movement = " FROM stock_movements v JOIN inventory_stocks s ON s.id=v.stock_id JOIN materials m ON m.id=s.material_id JOIN units u ON u.id=m.unit_id JOIN warehouses w ON w.id=s.warehouse_id JOIN stock_document_lines l ON l.id=v.document_line_id JOIN stock_documents d ON d.id=l.document_id LEFT JOIN users poster ON poster.id=d.posted_by WHERE d.document_date BETWEEN ? AND ? $location $catalog";
    $moveArgs = [$from,$to,...$stockArgs];
    $req = ' FROM requisitions r WHERE 1=1';
    $requestArgs = [];
    if (!can('requisition.approve') && !can('stock.issue')) {
        $req .= ' AND r.requested_by=?';
        $requestArgs[] = current_user()['id'];
    }
    if ($warehouse) {
        $req .= ' AND r.warehouse_id=?';
        $requestArgs[] = $warehouse;
    }
    if ($category) {
        $req .= ' AND EXISTS (SELECT 1 FROM requisition_items ri JOIN materials m ON m.id=ri.material_id WHERE ri.requisition_id=r.id AND m.category_id=?)';
        $requestArgs[] = $category;
    }
    $metrics = [
        'Active materials' => $summary['total'],
        'Categories' => (int)scalar('SELECT COUNT(*) FROM categories WHERE is_active=1'),
        'Warehouses' => (int)scalar('SELECT COUNT(*) FROM warehouses WHERE is_active=1'),
        'Low stock' => $summary['low'],
        'Out of stock' => $summary['unavailable'],
        'Pending requests' => (int)scalar("SELECT COUNT(*) $req AND status='SUBMITTED'", $requestArgs),
        'Awaiting issuance' => (int)scalar("SELECT COUNT(*) $req AND status IN ('APPROVED','PARTIALLY_ISSUED')", $requestArgs),
        'Inventory valuation' => 'Unavailable'
    ];
    $charts = [
        'Monthly receipts and issues' => rows("SELECT DATE_FORMAT(d.document_date,'%Y-%m') label,COUNT(DISTINCT IF(d.document_type='RECEIPT',d.id,NULL)) Receipts,COUNT(DISTINCT IF(d.document_type='ISSUE',d.id,NULL)) Issues $movement GROUP BY label ORDER BY label", $moveArgs),
        'Materials by category' => rows("SELECT c.name label,COUNT(m.id) Materials FROM categories c JOIN materials m ON m.category_id=c.id WHERE m.is_active=1 $catalog GROUP BY c.id,c.name ORDER BY Materials DESC,c.name,c.id", $categoryArgs),
        'Requisition status' => rows("SELECT r.status label,COUNT(*) Requests $req GROUP BY r.status ORDER BY r.status", $requestArgs),
        'Warehouse inventory' => rows("SELECT w.name label,COUNT(DISTINCT m.id) Materials FROM inventory_stocks s JOIN warehouses w ON w.id=s.warehouse_id JOIN materials m ON m.id=s.material_id WHERE s.quantity>0 $location $catalog GROUP BY w.id,w.name", $stockArgs),
        'Frequently issued materials' => rows("SELECT CONCAT(m.material_code,' · ',m.name) label,COUNT(DISTINCT d.id) Issues $movement AND d.document_type='ISSUE' GROUP BY m.id,m.material_code,m.name ORDER BY Issues DESC,m.material_code,m.id LIMIT 8", $moveArgs),
        'Monthly transaction activity' => rows("SELECT DATE_FORMAT(d.document_date,'%Y-%m') label,COUNT(DISTINCT d.id) Documents $movement GROUP BY label ORDER BY label", $moveArgs)
    ];
    $today = rows("SELECT m.name Material,u.code Unit,d.document_type Type,SUM(l.quantity) Quantity $movement AND d.document_type IN ('RECEIPT','ISSUE') GROUP BY m.id,m.name,u.code,d.document_type", [date('Y-m-d'),date('Y-m-d'),...$stockArgs]);
    $tables = [
        'Recent movements' => rows("SELECT d.document_no Document,m.name Material,w.name Warehouse,v.quantity_delta Quantity,u.code Unit,v.posted_at Posted,
            " . user_name_sql('poster','d.posted_by_name') . " AS `Posted by` $movement ORDER BY COALESCE(v.posting_order,v.id) DESC,v.id DESC LIMIT 10", $moveArgs),
        'Low-stock warnings' => rows("SELECT material_code Code,name Material,unit Unit,available_qty Available,reorder_level Minimum FROM ($available) a WHERE stock_level='low' ORDER BY available_qty,name LIMIT 12", $stockArgs),
        'Pending requests' => rows("SELECT r.request_no Request,r.status Status,r.created_at Created $req AND r.status='SUBMITTED' ORDER BY r.id DESC LIMIT 8", $requestArgs),
        'Available stock' => rows("SELECT material_code Code,name Material,unit Unit,available_qty Available FROM ($available) a ORDER BY name,material_code LIMIT 15", $stockArgs),
        'Materials received and issued today' => $today,
        'Damaged and defective stock' => rows("SELECT m.name Material,u.code Unit,s.stock_condition `Condition`,SUM(s.quantity) Quantity FROM inventory_stocks s JOIN materials m ON m.id=s.material_id JOIN units u ON u.id=m.unit_id WHERE s.stock_condition IN ('DAMAGED','DEFECTIVE','SCRAP') AND s.quantity>0 $location $catalog GROUP BY m.id,m.name,u.code,s.stock_condition ORDER BY m.name LIMIT 20", $stockArgs)
    ];
    if (can('audit.view')) {
        $tables['Recent user activities'] = rows('SELECT a.created_at Time,' . user_name_sql('u','a.actor_name') . ' User,a.action Activity,a.entity_type Entity FROM audit_logs a LEFT JOIN users u ON u.id=a.user_id ORDER BY a.id DESC LIMIT 8');
    }
    return compact('metrics', 'charts', 'tables', 'warehouse', 'category');
}
function dashboard_panels(array $data): void
{
    $warehouse = $data['warehouse'];
    $category = $data['category'];
    $low = $data['metrics']['Low stock'];
    $out = $data['metrics']['Out of stock'];
    echo '<p class="balance-note">Stock levels are current. Dates filter movements and transaction charts.</p>';
    if (($low || $out) && can('inventory.view')) {
        echo '<div class="alert alert-warning d-flex flex-wrap align-items-center justify-content-between gap-2 mb-3" data-low-stock-banner>'
            . '<strong>' . e($low) . ' low · ' . e($out) . ' out of stock</strong>';
        page_link(stock_balance_path($warehouse,$category,'attention'), 'Review stock', 'btn btn-sm btn-warning');
        echo '</div>';
    }

    // KPI cards
    $alertKeys = ['Low stock', 'Out of stock', 'Pending requests', 'Awaiting issuance'];
    echo '<div class="stat-grid">';
    foreach ($data['metrics'] as $label => $value) {
        $isAlert = in_array($label, $alertKeys, true);
        $alertAttr = $isAlert ? ' data-alert' : '';
        $alertClass = $isAlert ? ' stat-card-alert' : '';
        $level = ['Low stock'=>'low','Out of stock'=>'out','Active materials'=>''][$label] ?? null;
        $link = $level !== null && can('inventory.view') ? stock_balance_path($warehouse,$category,$level) : null;
        echo ($link ? '<a href="' . e(app_url($link)) . '"' : '<article') . ' class="stat-card' . $alertClass . '"' . $alertAttr . '>'
            . '<span>' . e($label) . '</span>'
            . '<strong data-metric="analytics-' . e($label) . '">' . e($value) . '</strong>'
            . ($link ? '</a>' : '</article>');
    }
    echo '</div>';

    // Charts
    $chartTypes = [
        'Monthly receipts and issues'    => 'bar',
        'Materials by category'          => 'bar',   // rendered as horizontal via indexAxis
        'Requisition status'             => 'doughnut',
        'Warehouse inventory'            => 'bar',
        'Frequently issued materials'    => 'bar',   // horizontal
        'Monthly transaction activity'   => 'line',
    ];
    $horizontalCharts = ['Materials by category', 'Frequently issued materials'];

    echo '<div class="dashboard-grid">';
    foreach ($data['charts'] as $title => $records) {
        echo '<section class="panel"><h3 class="chart-title">' . e($title) . '</h3>';
        if ($records) {
            $type = $chartTypes[$title] ?? 'bar';
            $datasets = [];
            $keys = array_keys($records[0]);
            $dataKeys = array_filter($keys, fn ($k) => $k !== 'label');
            $palette = ['#0057b8','#ffd200','#16a34a','#f59e0b','#0369a1','#dc2626'];
            $i = 0;
            foreach ($dataKeys as $k) {
                $ds = ['label' => $k, 'data' => array_map('floatval', array_column($records, $k))];
                if ($type === 'doughnut') {
                    $ds['backgroundColor'] = array_slice($palette, 0, count($records));
                } else {
                    $ds['backgroundColor'] = $palette[$i % count($palette)];
                    $ds['borderColor'] = $palette[$i % count($palette)];
                    if ($type === 'line') {
                        $ds['fill'] = false;
                        $ds['tension'] = 0.3;
                    }
                }
                $datasets[] = $ds;
                $i++;
            }
            $options = [];
            if (in_array($title, $horizontalCharts, true)) {
                $options['indexAxis'] = 'y';
            }
            if ($type === 'doughnut') {
                $options['plugins'] = ['legend' => ['position' => 'bottom']];
            }
            $config = [
                'type'    => $type,
                'data'    => ['labels' => array_column($records, 'label'), 'datasets' => $datasets],
                'options' => (object)$options,
            ];
            echo '<div class="chart-box"><canvas role="img" aria-label="' . e($title) . ' chart" data-chart="' . e(json_encode($config)) . '"></canvas></div>';
            echo '<details class="chart-data"><summary>View data</summary>';
            table_html(['label'=>'Group'] + array_combine($dataKeys, $dataKeys), $records);
            echo '</details>';
        } else {
            echo '<div class="empty-state"><i class="bi bi-bar-chart" aria-hidden="true"></i> No activity in this selection.</div>';
        }
        echo '</section>';
    }
    echo '</div>';

    // Tables with clickable alert-card links for key tables
    $alertLink = [
        'Low-stock warnings'  => can('inventory.view') ? stock_balance_path($warehouse, $category, 'low') : null,
        'Pending requests'    => can_any(['requisition.create','requisition.approve','stock.issue']) ? 'modules/requisitions/index.php?' . http_build_query(array_filter(['status'=>'SUBMITTED','warehouse_id'=>$warehouse,'category_id'=>$category])) : null,
    ];
    foreach ($data['tables'] as $title => $records) {
        echo '<section class="panel">';
        $link = $alertLink[$title] ?? null;
        echo '<h2>' . e($title);
        if ($link) {
            echo ' <a class="btn btn-sm btn-outline-primary ms-2" href="' . e(app_url($link)) . '">View all</a>';
        }
        echo '</h2>';
        if ($records) {
            table_html(array_combine(array_keys($records[0]), array_keys($records[0])), $records);
        } else {
            echo '<p class="empty-state"><i class="bi bi-inbox" aria-hidden="true"></i> No records found.</p>';
        }
        echo '</section>';
    }
}
