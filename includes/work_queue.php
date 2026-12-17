<?php

declare(strict_types=1);
require_once __DIR__ . '/inventory.php';
require_once __DIR__ . '/availability.php';

/** Each authorized branch pairs a SELECT with its positional parameters.
 * @return array<string, array{string, list<int>}>
 */
function work_sources(int $actor, ?int $warehouse): array
{
    $sources = [];
    $location = $warehouse ? ' AND r.warehouse_id=?' : '';
    $locationArgs = $warehouse ? [$warehouse] : [];
    $request = "r.id, r.request_no ref, r.created_at started, r.status,
        CONCAT_WS(' · ',dep.name,w.name) context";
    $from = " FROM requisitions r JOIN departments dep ON dep.id=r.department_id JOIN warehouses w ON w.id=r.warehouse_id";
    if (can('requisition.approve')) {
        $sources['approve'] = ["SELECT 'approve' kind, $request, NULL draft, 0 shortage $from
            WHERE r.status='SUBMITTED' AND r.requested_by<>? $location", [$actor,...$locationArgs]];
    }
    if (can('stock.issue')) {
        $fulfillment = requisition_fulfillment_sql();
        $sources['issue'] = ["SELECT 'issue' kind, $request,
            (SELECT MAX(doc.id) FROM requisition_items i JOIN stock_document_lines l ON l.requisition_item_id=i.id
                JOIN stock_documents doc ON doc.id=l.document_id
                WHERE i.requisition_id=r.id AND doc.status='DRAFT' AND doc.document_type='ISSUE') draft,
            EXISTS(SELECT 1 FROM ($fulfillment) f
                LEFT JOIN inventory_stocks s ON s.material_id=f.material_id AND s.stock_condition='GOOD' AND s.warehouse_id=r.warehouse_id
                WHERE f.requisition_id=r.id GROUP BY f.material_id HAVING SUM(f.remaining_qty)>COALESCE(MAX(s.quantity),0)) shortage
            $from WHERE r.status IN ('APPROVED','PARTIALLY_ISSUED') $location", $locationArgs];
    }
    if (can('requisition.create')) {
        $states = can('stock.issue') ? "'SUBMITTED','DRAFT'" : "'SUBMITTED','DRAFT','APPROVED','PARTIALLY_ISSUED'";
        $sources['track'] = ["SELECT 'track' kind, $request, NULL draft, 0 shortage $from
            WHERE r.requested_by=? AND r.status IN ($states) $location", [$actor,...$locationArgs]];
    }
    $types = [];
    foreach (DOCUMENT_PERMISSIONS as $type => $permission) {
        if ($type !== 'REVERSAL' && can($permission)) $types[] = "'$type'";
    }
    if ($types) {
        $at = $warehouse ? " AND EXISTS(SELECT 1 FROM stock_document_lines l WHERE l.document_id=d.id
            AND (l.from_warehouse_id=? OR l.to_warehouse_id=?))" : '';
        $allowed = implode(',', $types);
        $sources['draft'] = ["SELECT 'draft' kind,d.id,d.document_no ref,d.created_at started,d.status,
                d.document_type context,NULL draft,
                (d.document_type='ISSUE' AND EXISTS(
                    SELECT 1 FROM stock_document_lines l LEFT JOIN inventory_stocks s
                        ON s.material_id=l.material_id AND s.warehouse_id=l.from_warehouse_id AND s.stock_condition='GOOD'
                    WHERE l.document_id=d.id GROUP BY l.material_id,l.from_warehouse_id
                    HAVING SUM(l.quantity)>COALESCE(MAX(s.quantity),0)
                )) shortage
            FROM stock_documents d WHERE d.status='DRAFT' AND d.document_type IN ($allowed) $at
            AND (d.document_type<>'ISSUE' OR NOT EXISTS(SELECT 1 FROM stock_document_lines l
                JOIN requisition_items i ON i.id=l.requisition_item_id JOIN requisitions r ON r.id=i.requisition_id
                WHERE l.document_id=d.id AND r.status IN ('APPROVED','PARTIALLY_ISSUED')))", $warehouse ? [$warehouse,$warehouse] : []];
    }
    $counts = [];
    if (can('stock_count.manage')) $counts[] = "(c.status='COUNTING' AND c.counted_by=?)";
    if (can('stock_count.approve')) $counts[] = "(c.status='REVIEWED' AND c.counted_by<>?)";
    if ($counts) {
        $sources['count'] = ["SELECT 'count' kind,c.id,c.count_no ref,c.created_at started,c.status,w.name context,NULL draft,0 shortage
            FROM stock_counts c JOIN warehouses w ON w.id=c.warehouse_id WHERE (" . implode(' OR ', $counts) . ')'
            . ($warehouse ? ' AND c.warehouse_id=?' : ''), [...array_fill(0,count($counts),$actor),...$locationArgs]];
    }
    if (can('users.manage')) {
        $sources['account'] = ["SELECT 'account' kind,u.id,u.username ref,u.created_at started,'SETUP' status,
            'Link an active employee and department' context,NULL draft,0 shortage
            FROM users u JOIN roles r ON r.id=u.role_id LEFT JOIN employees e ON e.id=u.employee_id
            LEFT JOIN departments d ON d.id=e.department_id
            WHERE u.is_active=1 AND r.code='REQUESTER' AND (COALESCE(e.is_active,0)=0 OR COALESCE(d.is_active,0)=0)" . ($warehouse ? ' AND 1=0' : ''), []];
    }
    return $sources;
}

function work_action(array $task): array
{
    $id = $task['id'];
    $stock = 'modules/stock-transactions/index.php?type=';
    $request = 'modules/requisitions/index.php?id=' . $id;
    return match ($task['kind']) {
        'approve' => ['Review request', $request],
        'issue' => $task['draft'] ? ['Review draft', $stock . 'ISSUE&id=' . $task['draft']]
            : ($task['shortage'] ? ['Review shortage', $request] : ['Prepare issue', $stock . 'ISSUE&new=1&request=' . $id]),
        'track' => ['Track request', $request],
        'draft' => ['Open draft', $stock . $task['context'] . '&id=' . $id],
        'count' => [$task['status'] === 'COUNTING' ? 'Resume count' : 'Review count', 'modules/stock-counts/index.php?id=' . $id],
        'account' => ['Manage account', 'modules/users/index.php?id=' . $id],
    };
}

function render_my_work(array $user): void
{
    $actor = (int)$user['id'];
    $warehouse = id_value($_GET['warehouse_id'] ?? null, false);
    $warehouses = options_for('warehouses');
    ensure(!$warehouse || isset($warehouses[$warehouse]), 'Choose an active warehouse.');
    $sources = work_sources($actor, $warehouse);
    $labels = ['approve'=>'Approvals','issue'=>'Issuance','track'=>'My requests','draft'=>'Other drafts','count'=>'Counts','account'=>'Account setup'];
    if (isset($sources['issue'])) {
        $labels['short'] = 'Shortages';
    }
    $filter = choice($_GET['task'] ?? '', ['', ...array_keys($labels)]);
    $q = string_value($_GET['q'] ?? '', 100, false);
    $canRequest = can('requisition.create');
    if ($canRequest && $user['role_code'] === 'REQUESTER' && !scalar("SELECT e.id FROM employees e JOIN departments d ON d.id=e.department_id
            WHERE e.id=? AND e.is_active=1 AND d.is_active=1", [$user['employee_id']])) {
        $canRequest = false;
        echo '<p class="alert alert-warning">Ask an administrator to link your account to an active employee and department before requesting materials.</p>';
    }
    echo '<form class="work-filters form-grid" data-live-filters method="get">';
    field('warehouse_id','Warehouse',$warehouse,'select',$warehouses,placeholder:'All warehouses');
    if ($sources) {
        field('task','Task',$filter,'select',array_intersect_key($labels,$sources + (isset($sources['issue']) ? ['short'=>true] : [])),placeholder:'All tasks');
        field('q','Reference or department',$q,'search');
    }
    echo '<div class="filter-actions"><button class="btn btn-primary">Apply</button>';
    page_link('modules/dashboard/index.php', 'Clear', 'btn btn-light');
    echo '</div></form><div data-filter-results>';
    $selected = $warehouse ? '&warehouse_id=' . $warehouse : '';
    echo '<div class="work-actions">';
    if (can('stock.receive')) page_link('modules/stock-transactions/index.php?type=RECEIPT&new=1' . $selected, 'Receive stock', 'btn btn-primary');
    if (can('stock.issue')) page_link('modules/stock-transactions/index.php?type=ISSUE&new=1' . $selected, 'Issue stock');
    if ($canRequest) page_link('modules/requisitions/index.php?new=1' . $selected, 'New request', can('stock.receive') ? 'btn btn-outline-primary' : 'btn btn-primary');
    echo '</div>';
    if (can('inventory.view')) {
        $summary = stock_summary($warehouse, null);
        echo '<div class="work-levels" aria-label="Availability by material">';
        foreach (['low'=>['Low stock','low'], 'unavailable'=>['Out of stock','out'], 'adequate'=>['Above minimum','ok'], 'total'=>['Active materials','']] as $key => [$label,$level]) {
            echo '<a class="work-level ' . $key . '" href="' . e(app_url(stock_balance_path($warehouse, null, $level))) . '">'
                . '<span>' . e($label) . '</span><strong data-metric="work-' . e($key) . '">' . e($summary[$key]) . '</strong><i class="bi bi-arrow-up-right" aria-hidden="true"></i></a>';
        }
        echo '</div>';
    }
    if (!$sources) {
        echo '</div>';
        return;
    }
    $shortOnly = $filter === 'short';
    $selectedSources = $shortOnly
        ? array_intersect_key($sources, ['issue'=>true,'draft'=>true])
        : ($filter ? array_intersect_key($sources, [$filter=>true]) : $sources);
    $source = implode(' UNION ALL ', array_column($selectedSources, 0));
    $args = array_merge(...array_column($selectedSources, 1));
    $from = " FROM ($source) tasks WHERE " . ($shortOnly ? 'shortage=1' : '1=1');
    if ($q !== null) {
        $from .= " AND LOCATE(?,CONCAT_WS(' ',ref,context,status))>0";
        $args[] = $q;
    }
    $total = $source ? (int)scalar("SELECT COUNT(*)$from", $args) : 0;
    $items = $total ? rows("SELECT *,TIMESTAMPDIFF(HOUR,started,NOW()) age_hours $from
        ORDER BY started,kind,id" . page_limit(), $args) : [];
    echo '<section class="work-list"><header><h2>Open tasks <span>' . e($total) . '</span></h2><small>Oldest first</small></header>';
    if (!$items) {
        echo '<div class="empty-state"><i class="bi bi-check2-circle" aria-hidden="true"></i> '
            . ($q || $warehouse || $filter ? 'No open tasks match these filters.' : 'You have no open tasks.') . '</div>';
    }
    foreach ($items as $item) {
        [$action, $href] = work_action($item);
        $hours = (int)$item['age_hours'];
        $age = $hours < 1 ? 'Under 1 h' : ($hours < 24 ? $hours . ' h' : intdiv($hours,24) . ' d');
        $context = $item['kind'] === 'draft' ? ucfirst(strtolower($item['context'])) : $item['context'];
        echo '<article class="work-task"><div><small>' . e($labels[$item['kind']]) . '</small><strong>' . e($item['ref']) . '</strong></div>'
            . '<span>' . e($context) . '</span><div>' . status_badge($item['status'], (string)$item['ref'])
            . ($item['shortage'] ? ' <span class="stock-level-dot stock-level-low">Short stock</span>' : '') . '</div>'
            . '<time title="' . e($item['started']) . '">' . e($age) . '</time>';
        page_link($href, $action, 'btn btn-outline-primary btn-sm');
        echo '</article>';
    }
    echo '</section>';
    if ($total > 25 || page_num() > 1) pager($total);
    if (!$filter && !$q && page_num() === 1 && !empty($summary['low']) && can_any(['stock.receive','stock.issue','stock.adjust'])) {
        $stock = low_stock_sql($warehouse !== null);
        $rows = rows("SELECT a.material_code,a.name,m.specification,a.available_qty,u.code unit,a.reorder_level
            FROM ($stock) a JOIN materials m ON m.id=a.material_id JOIN units u ON u.id=m.unit_id
            WHERE a.available_qty>0 ORDER BY a.available_qty / NULLIF(a.reorder_level,0),a.material_code LIMIT 5", $warehouse ? [$warehouse] : []);
        $base = stock_balance_path($warehouse, null, 'low');
        echo '<section class="work-list"><header><h2>Low stock</h2>';
        page_link($base, 'View all low stock', 'btn btn-sm btn-outline-primary');
        echo '</header>';
        foreach ($rows as $item) {
            $link = $base . '&q=' . rawurlencode($item['material_code']);
            echo '<a class="work-stock" href="' . e(app_url($link)) . '"><span><strong>' . e($item['material_code'] . ' · ' . $item['name'])
                . '</strong><small>' . e($item['specification']) . '</small></span><span>'
                . e($item['available_qty'] . ' ' . $item['unit']) . '<small>Min ' . e($item['reorder_level'] . ' ' . $item['unit']) . '</small></span></a>';
        }
        echo '</section>';
    }
    echo '</div>';
}
