<?php

declare(strict_types=1);
require_once __DIR__ . '/availability.php';

// Combine repeated picks for one material before comparing with the source balance.
function shortage_options(array $lines): array
{
    $needs = [];
    foreach ($lines as $line) {
        $material = (int)$line['material_id'];
        $warehouse = (int)$line['from_warehouse_id'];
        $key = $warehouse . '-' . $material;
        $needs[$key] ??= ['material'=>$material, 'warehouse'=>$warehouse, 'code'=>$line['material_code'],
            'name'=>$line['name'], 'unit'=>$line['unit'], 'available'=>$line['available'], 'needed'=>'0.00', 'sources'=>[]];
        $needs[$key]['needed'] = bcadd($needs[$key]['needed'], $line['quantity'], 2);
    }
    foreach ($needs as $key => $need) {
        $short = bcsub($need['needed'], $need['available'], 2);
        if (bccomp($short,'0',2) <= 0) unset($needs[$key]);
        else $needs[$key]['short'] = $short;
    }
    if (!$needs) return [];
    $ids = array_values(array_unique(array_column($needs, 'material')));
    $stock = rows("SELECT s.material_id,s.warehouse_id,w.name,s.quantity,m.reorder_level
        FROM inventory_stocks s JOIN warehouses w ON w.id=s.warehouse_id JOIN materials m ON m.id=s.material_id
        WHERE s.stock_condition='GOOD' AND s.quantity>0 AND w.is_active=1 AND m.is_active=1
        AND s.material_id IN (" . implode(',', array_fill(0,count($ids),'?')) . ")
        ORDER BY s.quantity DESC,w.name,w.id", $ids);
    foreach ($needs as &$need) {
        foreach ($stock as $row) {
            if ($row['material_id'] != $need['material'] || $row['warehouse_id'] == $need['warehouse']) continue;
            $qty = bccomp($need['short'], $row['quantity'], 2) <= 0 ? $need['short'] : $row['quantity'];
            $after = bcsub($row['quantity'], $qty, 2);
            $need['sources'][] = $row + ['suggested'=>$qty, 'after'=>$after];
        }
    }
    unset($need);
    return $needs;
}

function render_shortages(array $lines, string $reference): void
{
    if (!can('stock.issue')) return;
    $needs = shortage_options($lines);
    if (!$needs) return;
    echo '<section class="shortage-review"><h3>Resolve shortages</h3>'
        . '<p>Review other locations before replenishing. Suggested transfers are separate drafts and do not reserve stock.</p>';
    foreach ($needs as $need) {
        echo '<div class="shortage-item"><strong>' . e($need['name']) . '</strong> · Short by '
            . e($need['short'] . ' ' . $need['unit']) . '<small>Needed ' . e($need['needed'] . ' ' . $need['unit'])
            . ' · Available here ' . e($need['available'] . ' ' . $need['unit']) . '</small>';
        if (!$need['sources']) {
            echo '<p>No other active warehouse has good stock. Review replenishment or keep the short quantity open.</p>';
        }
        foreach ($need['sources'] as $source) {
            $unit = ' ' . $need['unit'];
            echo '<div class="supply-option"><span>' . e($source['name'] . ' · ' . $source['quantity'] . $unit . ' available')
                . '<small>' . e($source['after'] . $unit . ' after transfer · minimum ' . $source['reorder_level'] . $unit) . '</small>';
            if (bccomp($source['after'],$source['reorder_level'],2) <= 0) {
                echo '<strong class="stock-level-low">This source would be at or below its minimum.</strong>';
            }
            echo '</span>';
            if (can('stock.transfer')) {
                $url = 'modules/stock-transactions/index.php?' . http_build_query(['type'=>'TRANSFER','new'=>1,
                    'material_id'=>$need['material'],'warehouse_id'=>$source['warehouse_id'],'destination'=>$need['warehouse'],
                    'quantity'=>$source['suggested'],'reference'=>$reference]);
                page_link($url, 'Prepare transfer · ' . $source['suggested'] . $unit, 'btn btn-sm btn-outline-primary');
            }
            echo '</div>';
        }
        if (can('inventory.view')) page_link(stock_balance_path(null, null, query: $need['code']), 'View stock balance', 'btn btn-sm btn-light');
        echo '</div>';
    }
    echo '</section>';
}
