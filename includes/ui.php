<?php

declare(strict_types=1);
function module_nav(): array
{
    $groups = [
        'Workspace' => ['dashboard' => ['My work','grid-1x2','dashboard.view'],'notifications' => ['Notifications','bell','dashboard.view']],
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
        'Management' => ['reports' => ['Reports','bar-chart',['reports.view','audit.view']],'audit-logs' => ['Audit log','journal-text','audit.view'],'users' => ['Users & Roles','people','users.manage'],'settings' => ['Settings','gear','settings.manage']]
    ];
    $nav = [];
    foreach ($groups as $group => $items) {
        foreach ($items as $key => [$label,$icon,$permission]) {
            $nav[$key] = compact('group', 'label', 'icon', 'permission');
        }
    }
    return $nav;
}
function field(string $name, string $label, mixed $value = '', string $type = 'text', array $options = [], bool $required = false, ?int $minLength = null, string $placeholder = 'Select…'): void
{
    $value = form_state_value($name, $value);
    echo '<label class="field"><span>' . e($label) . '</span>';
    $attr = form_control_attributes($name, $type === 'select' ? 'form-select' : 'form-control');
    if ($required) $attr .= ' required';
    if ($minLength !== null) $attr .= ' minlength="' . $minLength . '"';
    if ($type === 'select') {
        echo '<select' . $attr . '><option value="">' . e($placeholder) . '</option>';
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
        'employees' => 'full_name','users' => 'username','materials' => "CONCAT_WS(' · ',material_code,name,NULLIF(specification,''))",'units' => "CONCAT(code,' · ',name)",default => 'name'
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
    $statusColumns = ['status', 'decision', 'display_status'];
    $conditionColumns = ['stock_condition', 'from_condition', 'to_condition', 'Condition'];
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
            $value = $record[$key] ?? null;
            if ($value !== null && $value !== '' && in_array($key, $statusColumns, true)) {
                echo status_badge((string)$value, $record['request_no'] ?? $record['document_no'] ?? $record['count_no'] ?? null);
            } elseif ($value !== null && $value !== '' && in_array($key, $conditionColumns, true)) {
                echo condition_chip((string)$value);
            } else {
                echo e($value ?? '—');
            }
            echo '</td>';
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
function button_action(string $action, string $label, ?bool $confirm = null, string $detail = ''): void
{
    $destructive = in_array($action, ['delete','archive','cancel','reverse','reject','discard'], true);
    $confirm = $destructive || ($confirm ?? !in_array($action, ['preview','one','all','save','edit'], true));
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
    $inStockOnly = !in_array($transactionType, ['RECEIPT','OPENING','ADJUSTMENT'], true) && !$includeOutOfStock;
    $select = "SELECT m.id,m.material_code,m.is_serialized,CONCAT_WS(' · ',m.material_code,m.name,NULLIF(m.specification,'')) label,u.code unit,m.supply_type";
    $from = ' FROM materials m JOIN units u ON u.id=m.unit_id';
    if ($inStockOnly) {
        $select .= ', s.warehouse_id, s.stock_condition, s.quantity';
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
            $locations[$stock['id']][] = [(string)$stock['warehouse_id'], $stock['stock_condition'], $stock['quantity']];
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
        $materials = array_column(rows('SELECT m.id,CONCAT_WS(\' · \',m.material_code,m.name,NULLIF(m.specification,\'\')) material,u.code unit FROM materials m JOIN units u ON u.id=m.unit_id WHERE m.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', $ids), null, 'id');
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
function material_supply_labels(): array
{
    $labels = [];
    foreach (array_reverse(MATERIAL_SUPPLY_TYPES) as $type) {
        $labels[$type] = str_replace('Spareparts', 'Spare Parts', $type);
    }
    return $labels;
}

function material_picker_header(): void
{
    echo '<h2>Select materials</h2>';
    echo '<div class="material-types" role="group" aria-label="Supply type">';
    foreach (material_supply_labels() as $type => $label) {
        $icon = $type === 'Field Materials' ? 'tools' : 'paperclip';
        echo '<button type="button" class="material-type" data-material-type="' . e($type) . '" aria-pressed="false">'
            . '<i class="bi bi-' . $icon . '" aria-hidden="true"></i><span>' . e($label) . '</span>'
            . '<span class="material-type-total" data-type-total></span></button>';
    }
    echo '</div><label class="field"><span>Find material</span><input class="form-control" type="search" data-material-search placeholder="Search or scan a material code"></label>'
        . '<p class="empty-state" data-material-empty hidden></p>';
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
        echo '<label class="material-choice-option" data-material-option><input type="checkbox" value="' . e($id) . '" data-material-choice data-code="' . e($material['material_code']) . '" data-unit="' . e($material['unit']) . '" data-supply-type="' . e($material['supply_type']) . '"' . $stock . $checked . '><span><strong>' . e($material['label']) . '</strong><small>' . e($material['unit']) . '</small></span></label>';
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
    $groups = [];
    foreach ($records as $material) {
        $groups[$material['supply_type']][$material['id']] = $material;
    }
    foreach (material_supply_labels() as $type => $label) {
        if (empty($groups[$type])) continue;
        echo '<optgroup label="' . e($label) . '">';
        foreach ($groups[$type] as $material) {
            echo '<option value="' . e($material['id']) . '" data-tracked="' . e($material['is_serialized']) . '" data-unit="' . e($material['unit']) . '"' . ((string)$material['id'] === (string)$value ? ' selected' : '') . '>' . e($material['label']) . '</option>';
        }
        echo '</optgroup>';
    }
    echo '</select>' . form_error_markup($name) . '</label><div class="stock-availability" data-stock-info role="status"></div></div>';
}

function status_badge(string $status, ?string $reference = null): string
{
    static $labels = [
        'DRAFT'            => 'Draft',
        'POSTED'           => 'Posted',
        'APPROVED'         => 'Approved',
        'ISSUED'           => 'Issued',
        'SUBMITTED'        => 'Submitted',
        'PARTIALLY_ISSUED' => 'Partially issued',
        'REJECTED'         => 'Rejected',
        'CANCELLED'        => 'Cancelled',
        'REVERSED'         => 'Reversed',
    ];
    $label = $labels[$status] ?? ucfirst(strtolower(str_replace('_', ' ', $status)));
    $key = $reference === null ? '' : ' data-update-key="status-' . e($reference) . '"';
    return '<span class="status-badge" data-status="' . e($status) . '"' . $key . '>' . e($label) . '</span>';
}

function condition_chip(string $condition): string
{
    static $labels = [
        'GOOD'      => 'Good',
        'DAMAGED'   => 'Damaged',
        'DEFECTIVE' => 'Defective',
        'SCRAP'     => 'Scrap',
    ];
    $label = $labels[$condition] ?? ucfirst(strtolower($condition));
    return '<span class="condition-chip" data-condition="' . e($condition) . '">' . e($label) . '</span>';
}

function condition_button_group(string $name, string $selected = 'GOOD', array $conditions = [], bool $required = false, string $label = ''): void
{
    if (!$conditions) {
        $conditions = array_combine(\CONDITIONS, \CONDITIONS);
    }
    if ($label === '') {
        $label = str_contains($name, 'from') ? 'Source condition' : 'Destination condition';
    }
    $error = form_state_error($name);
    $groupId = form_field_id($name);
    echo '<div class="field condition-btn-group-field">';
    echo '<span>' . e($label) . '</span>';
    echo '<div class="condition-btn-group" role="group" aria-label="' . e($label) . '" id="' . e($groupId) . '-group">';
    foreach ($conditions as $value => $display) {
        $active = (string)$value === (string)$selected ? ' active' : '';
        $extraClass = match ((string)$value) {
            'GOOD'      => ' cond-good',
            'DAMAGED'   => ' cond-damaged',
            'DEFECTIVE' => ' cond-defective',
            'SCRAP'     => ' cond-scrap',
            default     => '',
        };
        echo '<button type="button" class="btn condition-btn' . $extraClass . $active . '"'
            . ' data-condition-value="' . e($value) . '"'
            . ' data-condition-target="' . e($groupId) . '"'
            . ' aria-pressed="' . ($active ? 'true' : 'false') . '">'
            . e($display)
            . '</button>';
    }
    echo '</div>';
    echo '<input type="hidden" id="' . e($groupId) . '" name="' . e($name) . '" value="' . e($selected) . '"'
        . ($required ? ' required' : '')
        . ($error ? ' aria-invalid="true"' : '')
        . '>';
    echo form_error_markup($name);
    echo '</div>';
}
