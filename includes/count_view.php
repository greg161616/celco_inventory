<?php

declare(strict_types=1);

// Keep every condition of a material together, including when searching or paging.
function count_materials(int $id, string $query, string $filter): array
{
    $args = [$id];
    $match = '';
    if ($query !== '') {
        $match = " AND LOCATE(?, CONCAT_WS(' ',m.material_code,m.name,m.specification))>0";
        $args[] = $query;
    }
    $rows = rows("SELECT i.*,m.material_code,m.is_serialized,u.code unit,
        CONCAT_WS(' · ',m.material_code,m.name,NULLIF(m.specification,'')) name,
        (i.counted_qty-i.system_qty) variance
        FROM stock_count_items i JOIN materials m ON m.id=i.material_id JOIN units u ON u.id=m.unit_id
        WHERE i.stock_count_id=? $match ORDER BY m.name,m.material_code,m.id,i.id", $args);
    $expectedSerials = count_expected_serials($id);
    $observations = [];
    foreach (rows('SELECT x.stock_count_item_id,s.serial_number FROM stock_count_item_serials x
        JOIN stock_count_items i ON i.id=x.stock_count_item_id JOIN material_serials s ON s.id=x.serial_id
        WHERE i.stock_count_id=? ORDER BY s.serial_number', [$id]) as $row) {
        $observations[$row['stock_count_item_id']][] = $row['serial_number'];
    }
    $groups = [];
    foreach ($rows as $line) {
        $material = $line['material_id'];
        $saved = $line['counted_qty'] !== null;
        $expected = $expectedSerials[$line['id']] ?? [];
        $observed = $observations[$line['id']] ?? [];
        $line['version'] = count_line_version($line, $observed);
        $line['serials'] = implode("\n", $observed);
        $line['missing'] = $saved ? implode(', ', array_udiff($expected,$observed,'strcasecmp')) : '';
        $line['unexpected'] = implode(', ', array_udiff($observed,$expected,'strcasecmp'));
        $serialDifference = $line['missing'] !== '' || $line['unexpected'] !== '';
        $line['difference'] = $serialDifference || ($saved && bccomp($line['variance'],'0',2) !== 0);
        $groups[$material]['lines'][] = $line;
        if (!$saved) $groups[$material]['open'] = true;
        if ($line['difference']) $groups[$material]['variance'] = true;
        if ($serialDifference) $groups[$material]['serial'] = true;
    }
    return $filter === '' ? $groups : array_filter($groups, static fn($group) => !empty($group[$filter]));
}

function render_count_lines(array $groups): void
{
    foreach ($groups as $group) {
        $first = $group['lines'][0];
        echo '<fieldset class="count-material" data-count-material data-code="' . e($first['material_code']) . '">'
            . '<legend>' . e($first['name']) . ' <small>' . e($first['unit']) . '</small></legend>';
        foreach ($group['lines'] as $line) {
            $key = 'items[' . $line['id'] . ']';
            echo '<div class="count-line' . ($line['difference'] ? ' count-difference' : '') . '" data-count-line="' . e($line['id']) . '">'
                . '<input type="hidden" data-count-version name="' . $key . '[version]" value="' . e($line['version']) . '">'
                . '<div>' . condition_chip($line['stock_condition']) . '<small>Snapshot ' . e($line['system_qty'] . ' ' . $line['unit']) . '</small></div>';
            field($key . '[quantity]', 'Counted', $line['counted_qty']);
            if ($line['is_serialized']) {
                field($key . '[serials]', 'Observed serials', $line['serials'], 'textarea');
            }
            field($key . '[remarks]', 'Explain differences', $line['remarks']);
            echo '<small data-count-state role="status">' . ($line['counted_qty'] === null ? 'Uncounted' : ($line['difference'] ? 'Difference' : 'Saved')) . '</small>';
            echo '</div>';
        }
        echo '</fieldset>';
    }
}

function render_count_workspace(array $count, bool $editable, string $base): void
{
    $id = (int)$count['id'];
    $print = isset($_GET['print']);
    $q = $print ? '' : string_value($_GET['q'] ?? '', 150, false) ?? '';
    $filters = ['open'=>'Uncounted','variance'=>'Discrepancies','serial'=>'Serial mismatches'];
    $filter = $print ? '' : choice($_GET['filter'] ?? '', ['', ...array_keys($filters)]);
    $groups = count_materials($id,$q,$filter);
    $progress = count_progress($id);
    $stale = in_array($count['status'], ['COUNTING','REVIEWED'], true) && !count_snapshot_current($id,(int)$count['warehouse_id']);
    $page = $print ? $groups : array_slice($groups,(page_num()-1)*25,25,true);
    if (!$print) {
        echo '<form method="get" class="panel form-grid count-filters" data-live-filters data-count-filters>'
            . '<input type="hidden" name="id" value="' . $id . '">';
        field('q','Find or scan material',$q,'search');
        field('filter','Show materials',$filter,'select',$filters,placeholder:'All materials');
        echo '<div class="filter-actions"><button class="btn btn-primary">Search</button>';
        page_link($base . '?id=' . $id, 'Clear', 'btn btn-light');
        echo '</div></form>';
    }
    echo '<div data-filter-results><div class="count-progress"><strong data-count-progress role="status">'
        . e($progress['completed'] . ' / ' . $progress['total']) . ' materials complete</strong>';
    if ($editable) echo '<span>Complete lines save automatically. Leave blanks uncounted or enter 0 to confirm zero.</span>';
    if (!$print && $progress['total'] > 0) {
        $ratio = $progress['completed'] / $progress['total'];
        echo '<div class="count-track no-print" aria-hidden="true"><span data-count-fill style="transform:scaleX('
            . e($ratio) . ')"></span></div>';
    }
    echo '</div><p data-stale-count role="alert" class="alert alert-warning"' . ($stale ? '' : ' hidden')
        . '>The warehouse changed after this snapshot. Keep this sheet for reference, cancel the count and start a fresh one.</p>';
    if ($count['status'] === 'COUNTING') {
        $note = scalar("SELECT JSON_UNQUOTE(JSON_EXTRACT(details,'$.reason')) FROM audit_logs
            WHERE entity_type='stock_counts' AND entity_id=? AND action='COUNT_RECOUNT' ORDER BY id DESC LIMIT 1", [$id]);
        if ($note) echo '<p class="alert alert-info"><strong>Reviewer requested a recount</strong> · ' . e($note) . '</p>';
    }
    if (!$groups) echo '<p class="empty-state">No materials match this selection.</p>';
    if ($editable && $page) {
        echo '<form method="post" data-count-form>' . csrf_field();
        render_count_lines($page);
        echo '<div class="count-save">';
        button_action('save','Save this page');
        echo '<small role="status" data-count-message></small></div></form>';
    } elseif ($page) {
        table_html(['name'=>'Material','stock_condition'=>'Condition','unit'=>'Unit','system_qty'=>'Snapshot','counted_qty'=>'Counted',
            'variance'=>'Discrepancy','serials'=>'Observed serials','missing'=>'Missing serials','unexpected'=>'Unexpected serials','remarks'=>'Explanation'],
            array_merge(...array_column($page,'lines')));
    }
    if (!$print) pager(count($groups));
    echo '</div>';
}
