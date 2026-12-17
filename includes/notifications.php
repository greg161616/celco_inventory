<?php

declare(strict_types=1);
require_once __DIR__ . '/availability.php';
function notify_users(array $ids, string $type, string $message, ?int $material = null, ?int $request = null): void
{
    // A renamed material or request keeps the identity of its existing open alert.
    $byMessage = $material === null && $request === null;
    $query = 'INSERT INTO notifications(user_id,material_id,requisition_id,type,message)
              SELECT ?,?,?,?,? FROM DUAL WHERE NOT EXISTS(
              SELECT 1 FROM notifications WHERE user_id=? AND material_id<=>? AND requisition_id<=>? AND type=?'
              . ($byMessage ? ' AND message=?' : '') . ')';
    foreach (array_unique($ids) as $id) {
        $parameters = [$id,$material,$request,$type,$message,$id,$material,$request,$type];
        if ($byMessage) {
            $parameters[] = $message;
        }
        run_sql($query, $parameters);
    }
}
function recipients(string $permission): array
{
    return array_column(rows('SELECT u.id FROM users u JOIN role_permissions rp ON rp.role_id=u.role_id JOIN permissions p ON p.id=rp.permission_id WHERE p.code=? AND u.is_active=1', [$permission]), 'id');
}
function notify_stock(array $materials): void
{
    $ids = recipients('stock.receive');
    $availability = material_availability_sql();
    foreach ($materials as $material) {
        $a = row("SELECT material_code,name,available_qty,reorder_level FROM ($availability) a WHERE material_id=?", [$material]);
        $out = bccomp($a['available_qty'], '0', 2) === 0;
        $conditions = ['OUT_OF_STOCK' => $out,'LOW_STOCK' => !$out && bccomp($a['available_qty'], $a['reorder_level'], 2) <= 0,'DAMAGED' => (bool)scalar("SELECT id FROM inventory_stocks WHERE material_id=? AND stock_condition<>'GOOD' AND quantity>0 LIMIT 1", [$material])];
        foreach ($conditions as $type => $open) {
            if (!$open) {
                run_sql("UPDATE notifications SET type=CONCAT(type,'_RESOLVED') WHERE material_id=? AND type=?", [$material,$type]);
                continue;
            }
            if ($type !== 'DAMAGED' && setting('low_stock_alerts', '1') !== '1') {
                continue;
            }
            notify_users($ids, $type, $a['material_code'] . ' · ' . $a['name'] . ' · ' . strtolower(str_replace('_', ' ', $type)), (int)$material);
        }
    }
}
function notification_items(int $user, bool $recent = false): array
{
    $items = rows("SELECT n.id,n.created_at,n.message,n.read_at,n.type title,
            n.requisition_id,r.requested_by,m.material_code
        FROM notifications n LEFT JOIN requisitions r ON r.id=n.requisition_id
        LEFT JOIN materials m ON m.id=n.material_id AND m.is_active=1
        WHERE n.user_id=? ORDER BY n.id DESC" . ($recent ? ' LIMIT 6' : page_limit()), [$user]);
    foreach ($items as &$item) {
        $path = null;
        if ($item['requisition_id'] && (can_any(['stock.issue','requisition.approve']) ||
            (can('requisition.create') && (int)$item['requested_by'] === $user))) {
            $path = 'modules/requisitions/index.php?id=' . $item['requisition_id'];
            if ($item['title'] === 'AWAITING_ISSUE' && can('stock.issue')) {
                require_once __DIR__ . '/inventory.php';
                $draft = request_issue_draft((int)$item['requisition_id']);
                if ($draft) $path = 'modules/stock-transactions/index.php?type=ISSUE&id=' . $draft['id'];
            }
        } elseif ($item['material_code'] && can('inventory.view')) {
            $path = stock_balance_path(null, null, query: $item['material_code']);
        } elseif (($item['title'] === 'COUNT_REVIEW' && can('stock_count.approve')) || ($item['title'] === 'COUNT_RECOUNT' && can('stock_count.manage'))) {
            $path = 'modules/dashboard/index.php?task=count';
        }
        $item['url'] = $path ? app_url($path) : null;
        $item['is_read'] = $item['read_at'] !== null;
        $item['title'] = ucfirst(strtolower(str_replace('_', ' ', $item['title'])));
        unset($item['requisition_id'], $item['requested_by'], $item['material_code']);
    }
    return $items;
}

function recent_notifications(int $user): array
{
    return ['unread' => (int)scalar('SELECT COUNT(*) FROM notifications WHERE user_id=? AND read_at IS NULL', [$user]),
        'items' => notification_items($user, true)];
}
