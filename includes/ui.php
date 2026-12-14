<?php

declare(strict_types=1);
function module_nav(): array
{
    $groups = [
        'Workspace' => ['dashboard' => ['Overview','grid-1x2','dashboard.view'],'notifications' => ['Notifications','bell','dashboard.view']],
        'Inventory' => [
            'stock-balance' => ['Stock balance','box-seam','inventory.view'],
            'stock-transactions' => ['Stock transactions','arrow-left-right',['stock.receive','stock.issue','stock.return','stock.transfer','stock.adjust','stock.dispose']],
            'requisitions' => ['Requisitions','clipboard-check',can('requisition.approve') ? 'requisition.approve' : (can('stock.issue') ? 'stock.issue' : 'requisition.create')],
            'stock-counts' => ['Physical counts','clipboard-data',can('stock_count.approve') ? 'stock_count.approve' : 'stock_count.manage'],
            'serials' => ['Serial register','upc-scan','inventory.view']
        ],
        'Directories' => [
            'materials' => ['Materials','boxes','inventory.view'],
            'categories' => ['Categories','tags','materials.manage'],
            'units' => ['Units','rulers','materials.manage'],
            'suppliers' => ['Suppliers','truck','materials.manage'],
            'warehouses' => ['Warehouses','building','inventory.view'],
            'departments' => ['Departments','diagram-3','materials.manage'],
            'employees' => ['Employees','people','materials.manage'],
            'projects' => ['Projects','briefcase','materials.manage']
        ],
        'Management' => ['reports' => ['Reports','bar-chart',['reports.view','audit.view']],'users' => ['Users & Roles','people','users.manage'],'settings' => ['Settings','gear','settings.manage']]
    ];
    $nav = [];
    foreach ($groups as $group => $items) {
        foreach ($items as $key => [$label,$icon,$permission]) {
            $nav[$key] = compact('group', 'label', 'icon', 'permission');
        }
    }
    return $nav;
}
function field(string $name, string $label, mixed $value = '', string $type = 'text', array $options = [], bool $required = false, ?int $minLength = null): void
{
    $value = form_state_value($name, $value);
    echo '<label class="field"><span>' . e($label) . '</span>';
    $attr = form_control_attributes($name, $type === 'select' ? 'form-select' : 'form-control');
    if ($required) $attr .= ' required';
    if ($minLength !== null) $attr .= ' minlength="' . $minLength . '"';
    if ($type === 'select') {
        echo '<select' . $attr . '><option value="">Select…</option>';
        foreach ($options as $key => $text) {
            echo '<option value="' . e($key) . '"' . ((string)$key === (string)$value ? ' selected' : '') . '>' . e($text) . '</option>';
        }
        echo '</select>';
    } elseif ($type === 'textarea') {
        echo '<textarea' . $attr . '>' . e($value) . '</textarea>';
    } else {
        echo '<input type="' . e($type) . '"' . $attr . ' value="' . e($value) . '">';
    }
    echo form_error_markup($name);
    echo '</label>';
}
function form_field_id(string $name): string
{
    return 'field-' . trim((string)preg_replace('/[^A-Za-z0-9_-]+/', '-', $name), '-');
}
function form_control_attributes(string $name, string $class = 'form-control'): string
{
    $error = form_state_error($name);
    $attributes = ' id="' . e(form_field_id($name)) . '" name="' . e($name) . '" class="' . e($class . ($error ? ' is-invalid' : '')) . '"';
    if ($error) {
        $attributes .= ' aria-invalid="true" aria-describedby="' . e(form_field_id($name) . '-error') . '"';
    }
    return $attributes;
}
function form_error_markup(string $name): string
{
    $error = form_state_error($name);
    return $error === null ? '' : '<small id="' . e(form_field_id($name) . '-error') . '" class="invalid-feedback d-block" data-field-error role="alert">' . e($error) . '</small>';
}
function form_validation_data_attribute(): string
{
    $errors = json_encode(form_state_errors(), JSON_THROW_ON_ERROR | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    return ' data-form-errors="' . e($errors) . '"';
}
function options_for(string $table, array $includeIds = []): array
{
    if ($table === 'roles') {
        return array_column(rows("SELECT id,CONCAT(name,' (',code,')') AS label FROM roles ORDER BY name,code"), 'label', 'id');
    }
    $label = match ($table) {
        'employees' => 'full_name','users' => 'username','materials' => "CONCAT(material_code,' · ',name)",'units' => "CONCAT(code,' · ',name)",default => 'name'
    };
    $where = match ($table) {
        'projects' => " WHERE status IN ('ACTIVE','PLANNED')",'units' => '',default => ' WHERE is_active=1'
    };
    $includeIds = array_values(array_unique(array_filter($includeIds)));
    if ($where && $includeIds) {
        $where .= ' OR id IN (' . implode(',', array_fill(0, count($includeIds), '?')) . ')';
    }
    return array_column(rows("SELECT id,$label label FROM $table$where ORDER BY label", $where ? $includeIds : []), 'label', 'id');
}
function table_html(array $columns, array $records, ?callable $action = null, bool $searchable = false): void
{
    $table = $searchable ? 'class="table" data-table' : 'class="table record-table"';
    echo '<div class="table-wrap table-responsive"><table ' . $table . ' role="table"><thead role="rowgroup"><tr role="row">';
    foreach ($columns as $label) {
        echo '<th scope="col" role="columnheader">' . e($label) . '</th>';
    }
    if ($action) {
        echo '<th scope="col" role="columnheader">Actions</th>';
    }
    echo '</tr></thead><tbody role="rowgroup">';
    foreach ($records as $record) {
        echo '<tr role="row">';
        foreach ($columns as $key => $label) {
            echo '<td role="cell">';
            if (!$searchable) echo '<span class="cell-label" aria-hidden="true">' . e($label) . '</span>';
            echo e($record[$key] ?? '—') . '</td>';
        }
        if ($action) {
            echo '<td class="row-actions" role="cell">';
            $action($record);
            echo '</td>';
        }
        echo '</tr>';
    }
    if (!$records) {
        echo '<tr role="row"><td role="cell" colspan="' . (count($columns) + ($action ? 1 : 0)) . '"><div class="empty-state"><i class="bi bi-inbox"></i> No records found.</div></td></tr>';
    }
    echo '</tbody></table></div>';
}
function page_link(string $path, string $label, string $class = 'btn btn-outline-primary', bool $dialog = false): void
{
    echo '<a class="' . e($class) . '" href="' . e(app_url($path)) . '"' . ($dialog ? ' data-open-dialog aria-haspopup="dialog"' : '') . '>' . e($label) . '</a> ';
}
function dialog_link(string $path, string $label, string $class = 'btn btn-outline-primary'): void
{
    page_link($path, $label, $class, true);
}
function page_num(): int
{
    return max(1, min(1000000, (int)($_GET['page'] ?? 1)));
}
function page_limit(): string
{
    return ' LIMIT 25 OFFSET ' . ((page_num() - 1) * 25);
}
function pager(int $total): void
{
    $pages = max(1, (int)ceil($total / 25));
    $page = page_num();
    echo '<nav class="pagination-bar" aria-label="Pagination">';
    foreach ([$page - 1 => 'Previous',$page + 1 => 'Next'] as $next => $label) {
        if ($next >= 1 && $next <= $pages) {
            echo '<a class="btn btn-light" href="?' . e(http_build_query(array_merge($_GET, ['page' => $next]))) . '">' . e($label) . '</a> ';
        }
    }
    echo '<small>Page ' . e($page) . ' of ' . e($pages) . ' · ' . e($total) . ' records</small></nav>';
}
function button_action(string $action, string $label, bool $confirm = false, string $detail = ''): void
{
    $destructive = in_array($action, ['delete','archive','cancel','reverse','reject','discard'], true);
    $confirm = $confirm || $action !== 'preview';
    echo '<button type="submit" class="btn ' . ($destructive ? 'btn-outline-danger' : 'btn-primary') . '" name="action" value="' . e($action) . '"'
        . ($confirm ? ' data-confirm="' . e($label) . '?"' : '') . ($destructive ? ' data-destructive' : '')
        . ($detail !== '' ? ' data-confirm-detail="' . e($detail) . '"' : '') . '>' . e($label) . '</button> ';
}
function print_button(): void
{
    echo '<button type="button" class="btn btn-outline-primary no-print" data-print>Print</button>';
}

function material_catalog(string $transactionType, bool $includeOutOfStock = false): array
{
    $inStockOnly = $transactionType !== 'RECEIPT' && !$includeOutOfStock;
    $select = "SELECT m.id,CONCAT(m.material_code,' · ',m.name) label,u.code unit,m.supply_type";
    $from = ' FROM materials m JOIN units u ON u.id=m.unit_id';
    if ($inStockOnly) {
        $select .= ', s.warehouse_id, s.stock_condition';
        $from .= ' JOIN inventory_stocks s ON s.material_id=m.id AND s.quantity>0'
            . match ($transactionType) {
                'ISSUE', 'REQUISITION' => " AND s.stock_condition='GOOD'",
                'DISPOSAL' => " AND s.stock_condition<>'GOOD'",
                default => ''
            }
            . ' JOIN warehouses w ON w.id=s.warehouse_id AND w.is_active=1';
    }
    $records = rows($select . $from . ' WHERE m.is_active=1 ORDER BY m.name,m.material_code');
    $locations = [];
    if ($inStockOnly) {
        foreach ($records as $stock) {
            $locations[$stock['id']][] = [(string)$stock['warehouse_id'], $stock['stock_condition']];
        }
    }
    return [$records,$locations,$inStockOnly];
}
function submitted_material_lines(): array
{
    $submitted = form_state_group('lines');
    $materialIds = [];
    foreach ($submitted as $index => $line) {
        $id = is_array($line) ? ($line['material_id'] ?? null) : null;
        if (ctype_digit((string)$index) && is_scalar($id) && filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false) {
            $materialIds[] = (int)$id;
        }
    }
    $materials = [];
    if ($materialIds) {
        $ids = array_values(array_unique($materialIds));
        $materials = array_column(rows('SELECT m.id,CONCAT(m.material_code,\' · \',m.name) material,u.code unit FROM materials m JOIN units u ON u.id=m.unit_id WHERE m.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids), null, 'id');
    }
    $allowed = ['material_id','quantity','unit_cost','original_unit_cost','direction','from_warehouse_id','from_condition',
        'to_warehouse_id','to_condition','requisition_item_id','return_of_line_id','serials','remarks','installation_name'];
    $lines = [];
    foreach ($submitted as $index => $line) {
        if (!ctype_digit((string)$index) || !is_array($line)) {
            continue;
        }
        $id = $line['material_id'] ?? null;
        $id = is_scalar($id) && filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) !== false ? (int)$id : '';
        $material = $materials[$id] ?? [];
        $restored = ['_form_index' => (int)$index,'material_id' => $id,
            'material' => $material['material'] ?? '', 'unit' => $material['unit'] ?? ''];
        foreach ($allowed as $key) {
            if (array_key_exists($key, $line) && (is_scalar($line[$key]) || $line[$key] === null)) {
                $restored[$key] = $line[$key];
            }
        }
        $lines[] = $restored;
    }
    return $lines;
}
function material_checklist(string $transactionType, array $selected = []): void
{
    [$records,$locations] = material_catalog($transactionType);
    $selected = array_fill_keys(array_map('strval', $selected), true);
    echo '<div class="material-choice-list" data-material-choice-list>';
    foreach (array_column($records, null, 'id') as $material) {
        $id = (string)$material['id'];
        $checked = isset($selected[$id]) ? ' checked' : '';
        $stock = array_key_exists($id, $locations)
            ? ' data-stock-locations="' . e(json_encode($locations[$id], JSON_THROW_ON_ERROR)) . '"'
            : '';
        echo '<label class="material-choice-option" data-material-option><input type="checkbox" value="' . e($id) . '" data-material-choice data-unit="' . e($material['unit']) . '" data-supply-type="' . e($material['supply_type']) . '"' . $stock . $checked . '><span><strong>' . e($material['label']) . '</strong><small>' . e($material['unit']) . '</small></span></label>';
    }
    echo '</div>';
}
function material_picker(string $name, string $transactionType, bool $includeOutOfStock = false): void
{
    $value = form_state_value($name);
    [$records,$locations,$inStockOnly] = material_catalog($transactionType, $includeOutOfStock);
    $stockAttr = $inStockOnly ? ' data-stock-locations="' . e(json_encode($locations, JSON_THROW_ON_ERROR)) . '"' : '';
    $placeholder = $inStockOnly && !$records ? 'No materials in stock' : 'Select…';
    echo '<div class="material-selection"><label class="field"><span>Material</span><select' . form_control_attributes($name, 'form-select') . $stockAttr . ' required><option value="">' . e($placeholder) . '</option>';
    foreach (array_column($records, null, 'id') as $material) {
        echo '<option value="' . e($material['id']) . '" data-unit="' . e($material['unit']) . '"' . ((string)$material['id'] === (string)$value ? ' selected' : '') . '>' . e($material['label']) . '</option>';
    }
    echo '</select>' . form_error_markup($name) . '</label><div class="stock-availability" data-stock-info role="status"></div></div>';
}
