<?php

declare(strict_types=1);
require_once dirname(__DIR__) . '/config/app.php';
require_once APP_ROOT . '/includes/catalog.php';
require_permission(in_array($module, ['materials','warehouses'], true) ? 'inventory.view' : 'materials.manage');
$fields = catalogs()[$module];
if ($module === 'materials') {
    $paperLabels = ['material_code'=>'Stock No. / material code','name'=>'Name of item','specification'=>'Description / specifications','unit_id'=>'Unit of measure'];
    foreach ($paperLabels as $key => $label) $fields[$key][0] = $label;
    $fields = array_replace(array_fill_keys(['material_code','name','unit_id','specification','supply_type','category_id','reorder_level','is_serialized','is_active'], null), $fields);
}
$title = module_nav()[$module]['label'];
$singular = ['materials'=>'material','categories'=>'category','units'=>'unit','suppliers'=>'supplier','warehouses'=>'warehouse','departments'=>'department','employees'=>'employee','projects'=>'project'][$module];
$base = "modules/$module/index.php";
$id = id_value($_GET['id'] ?? null, false);
$edit = isset($_GET['edit']);
$manage = can('materials.manage');
if ($edit && !$manage) {
    deny();
}
$formParams = array_filter(['id' => $id, 'edit' => $edit ? 1 : null]);
$workbookDefaults = [];
if ($module === 'materials' && $edit && !$id && isset($_GET['snapshot'])) {
    require_permission('reports.view');
    require_once APP_ROOT . '/includes/monthly_workbooks.php';
    $snapshotId = choice($_GET['snapshot'], monthly_workbook_ids());
    $snapshot = monthly_workbook_data($snapshotId);
    $book = choice($_GET['source_book'] ?? '', array_keys($snapshot['books']));
    $sheets = $snapshot['books'][$book]['sheets'];
    $sheetIndex = (int)choice($_GET['sheet'] ?? '', array_map('strval', array_keys($sheets)));
    $sourceLine = id_value($_GET['line'] ?? null);
    try {
        $workbookDefaults = monthly_source_material($snapshot, $book, $sheetIndex, $sourceLine);
    } catch (DomainException $error) {
        throw new InputError($error->getMessage(), 0, $error);
    }
    $formParams += ['snapshot'=>$snapshotId, 'source_book'=>$book, 'sheet'=>$sheetIndex, 'line'=>$sourceLine];
}
post_action(function () use ($module, $id, $base) {
    require_permission('materials.manage');
    $action = $_POST['action'] ?? 'save';
    if ($action === 'archive' || $action === 'reactivate') {
        ensure($id !== null && isset(catalogs()[$module]['is_active']), 'Choose a record with an active status.');
        atomic(function () use ($module, $id, $action) {
            $active = (int)($action === 'reactivate');
            ensure(run_sql("UPDATE $module SET is_active=? WHERE id=? AND is_active=?", [$active,$id,1-$active])->rowCount() === 1, 'The record status changed. Reopen the record.');
            audit(strtoupper($action), $module, $id);
            if ($module === 'materials' && $active) {
                require_once APP_ROOT . '/includes/notifications.php';
                notify_stock([$id]);
            }
        });
        return $base . '?id=' . $id;
    }
    if ($action === 'delete') {
        ensure($id !== null && !isset(catalogs()[$module]['is_active']), 'Archive this record using its active status.');
        atomic(function () use ($module, $id) {
            ensure(run_sql("DELETE FROM $module WHERE id=?", [$id])->rowCount() === 1, 'This record no longer exists.');
            audit('DELETE', $module, $id);
        });
        return $base;
    }
    ensure($action === 'save', 'Choose a valid catalog action.');
    return $base . '?id=' . catalog_save($module, $_POST, $id);
}, $base . ($formParams ? '?' . http_build_query($formParams) : ''));
if ($module === 'materials' && !$id && !$edit && ($_GET['tab'] ?? '') === 'balance') {
    $query = http_build_query(array_intersect_key($_GET, ['q' => true, 'category' => true, 'supply_type' => true, 'page' => true, 'view' => true]));
    redirect_to('modules/stock-balance/index.php' . ($query === '' ? '' : '?' . $query));
}
$record = $id ? row("SELECT * FROM $module WHERE id=?", [$id]) : $workbookDefaults;
ensure(!$id || (bool)$record, 'Record not found.');
if ($module === 'employees' && isset($record['first_name'])) {
    $fields = ['employee_no' => $fields['employee_no']] + employee_name_fields() + $fields;
    unset($fields['full_name']);
}
layout_start($edit ? ($id ? 'Edit ' : 'Add ') . $singular : ($id ? ucfirst($singular) . ' details' : $title), $module);
if ($edit) {
    echo '<form method="post" class="panel' . ($module === 'materials' ? ' material-entry-sheet' : '') . '">' . csrf_field();
    if ($module === 'materials') {
        echo '<header class="material-sheet-head"><img src="' . e(app_url('api/logo.php')) . '" alt="">'
            . '<div><small>' . e(setting('company_name','Camotes Electric Cooperative, Inc.')) . '</small><h2>Bin card details</h2></div></header>';
    }
    echo '<div class="form-grid">';
    foreach ($fields as $key => [$label,$type,$arg]) {
        if ($module === 'materials' && $key === 'supply_type') echo '</div><h2>Inventory settings</h2><div class="form-grid">';
        $options = match ($type) {
            'ref' => options_for($arg),'bool' => [1 => 'Yes',0 => 'No'],'enum' => array_combine($arg, $arg),default => []
        };
        $value = $record[$key] ?? (in_array($type, ['bool','qty'], true) ? $arg : '');
        field($key, $label, $value, match ($type) {
            'ref','bool','enum' => 'select','memo' => 'textarea','email' => 'email','date' => 'date',default => 'text'
        }, $options, ($fields[$key][3] ?? true) && $type !== 'code');
    }
    echo '</div>';
    button_action('save', $module === 'materials' ? 'Save material' : 'Save record');
    echo '</form>';
} elseif ($id) {
    page_link($base, 'Back to list');
    if ($module === 'materials') dialog_link('modules/materials/bin-card.php?id=' . $id, 'Bin card');
    if ($manage) {
        dialog_link($base . '?id=' . $id . '&edit=1', 'Edit record');
    }
    echo '<dl class="panel">';
    foreach ($fields as $key => [$label,$type,$arg]) {
        $v = $record[$key];
        if ($type === 'ref' && $v) {
            $v = scalar("SELECT name FROM $arg WHERE id=?", [$v]);
        }if ($type === 'bool') {
            $v = $v ? 'Yes' : 'No';
        }
        echo '<dt>' . e($label) . '</dt><dd>' . e($v ?? '—') . '</dd>';
    } echo '</dl>';
    if ($manage) {
        echo '<form method="post">' . csrf_field();
        $name = $record['name'] ?? $record['full_name'];
        if (isset($fields['is_active'])) {
            $active = (bool)$record['is_active'];
            button_action($active ? 'archive' : 'reactivate', ($active ? 'Archive ' : 'Reactivate ') . $singular, true,
                $name . ($active ? ' will be marked inactive. Its history will remain available.' : ' will be available for new entries.'));
        } else {
            button_action('delete', 'Delete unused ' . $singular, true, 'Permanently delete ' . $name . '? Only unused records can be deleted.');
        }
        echo '</form>';
    }
    if (in_array($module, ['materials','warehouses'], true)) {
        $key = $module === 'materials' ? 's.material_id' : 's.warehouse_id';
        $join = ' FROM inventory_stocks s JOIN warehouses w ON w.id=s.warehouse_id JOIN materials m ON m.id=s.material_id JOIN units u ON u.id=m.unit_id';
        echo '<h2>Stock balances</h2>';
        table_html(['name' => 'Material','warehouse' => 'Warehouse','stock_condition' => 'Condition','quantity' => 'Quantity','unit' => 'Unit'], rows("SELECT m.name,w.name warehouse,s.stock_condition,s.quantity,u.code unit $join WHERE $key=? ORDER BY m.name,w.name", [$id]));
        echo '<h2>Recent movements</h2>';
        table_html(['document_no' => 'Document','posted_at' => 'Posted','quantity_delta' => 'Change','unit' => 'Unit','balance_after' => 'Balance'], rows("SELECT d.document_no,v.posted_at,v.quantity_delta,v.balance_after,u.code unit $join JOIN stock_movements v ON v.stock_id=s.id JOIN stock_document_lines l ON l.id=v.document_line_id JOIN stock_documents d ON d.id=l.document_id WHERE $key=? ORDER BY COALESCE(v.posting_order,v.id) DESC,v.id DESC LIMIT 50", [$id]));
    }
} else {
    if ($manage || $module === 'materials') {
        echo '<div class="list-actions">';
        if ($module === 'materials') {
            dialog_link('modules/materials/bin-card.php', 'Bin cards');
            if ($manage) {
                dialog_link('modules/materials/import.php', 'Import Excel');
            }
            page_link('modules/materials/export.php', 'Export Excel');
        }
        if ($module === 'employees' && $manage) {
            dialog_link('modules/employees/import.php', 'Import Excel');
        }
        if ($manage) {
            dialog_link($base . '?edit=1', $module === 'materials' ? 'Add material' : 'Add record', 'btn btn-primary');
        }
        echo '</div>';
    }
    $liveFilters = $module === 'materials';
    echo '<form method="get" class="panel form-grid"' . ($liveFilters ? ' data-material-filters action="' . e(app_url($base)) . '"' : '') . '>';
    field('q', 'Search', $_GET['q'] ?? '', $liveFilters ? 'search' : 'text');
    $where = [];
    $args = [];
    $q = string_value($_GET['q'] ?? '', 150, false);
    if ($q !== null) {
        $terms = [];
        foreach ($fields as $key => $def) {
            if (in_array($def[1], ['code','text','email','memo'], true)) {
                $terms[] = "t.$key LIKE ?";
                $args[] = '%' . $q . '%';
            }
        }$where[] = '(' . implode(' OR ', $terms) . ')';
    }
    if (isset($fields['is_active'])) {
        field('active', 'Status', $_GET['active'] ?? '', 'select', [1 => 'Active',0 => 'Inactive']);
        if (in_array($_GET['active'] ?? '', ['0','1'], true)) {
            $where[] = 't.is_active=?';
            $args[] = $_GET['active'];
        }
    }
    if ($module === 'materials') {
        $supplyType = $_GET['supply_type'] ?? '';
        if ($supplyType !== '') {
            $where[] = 't.supply_type=?';
            $args[] = choice($supplyType, MATERIAL_SUPPLY_TYPES);
        }
        field('supply_type', 'Supply type', $supplyType, 'select', array_combine(MATERIAL_SUPPLY_TYPES, MATERIAL_SUPPLY_TYPES));
        field('category', 'Category', $_GET['category'] ?? '', 'select', options_for('categories'));
        if (!empty($_GET['category'])) {
            $where[] = 't.category_id=?';
            $args[] = id_value($_GET['category']);
        }
    }
    if (!$liveFilters) {
        echo '<button class="btn btn-outline-primary">Filter</button>';
    }
    echo '</form>';
    if ($liveFilters) echo '<div data-material-results>';
    $where = $where ? ' WHERE ' . implode(' AND ', $where) : '';
    $cols = [];
    $select = ['t.id'];
    $joins = '';
    foreach ($fields as $key => [$label,$type,$arg]) {
        if ($type === 'memo') {
            continue;
        }
        $cols[$key] = $label;
        $expr = "t.$key";
        if ($type === 'ref') {
            $joins .= " LEFT JOIN $arg x_$key ON x_$key.id=t.$key";
            $expr = "x_$key.name";
        }
        if ($type === 'bool') {
            $expr = "IF(t.$key,'Yes','No')";
        }
        $select[] = "$expr AS $key";
    }
    table_html($cols, rows('SELECT ' . implode(',', $select) . " FROM $module t $joins $where ORDER BY t.id DESC" . page_limit(), $args), fn ($r) => dialog_link($base . '?id=' . $r['id'],'View'));
    pager((int)scalar("SELECT COUNT(*) FROM $module t $where",$args));
    if ($liveFilters) echo '</div><span class="visually-hidden" role="status" data-material-count></span>';
}
layout_end();
